<?php
/**
 * Where-used + display-size scanner (the plugin's signature feature).
 *
 * For each image attachment it records every place the image is used and, where
 * the markup/blocks tell us, the intended display size versus the real file
 * size — flagging "serving a 4000px file in a 300px slot". Results are cached in
 * the dedicated usage table (see usage-db.php).
 *
 * The scan is BATCHED through the queue runner; this file only knows how to scan
 * ONE attachment and how to (incrementally) re-scan a single post. It is never
 * run synchronously over the whole library.
 *
 * Reliability tiers (high → heuristic):
 *  - Featured image      via _thumbnail_id postmeta (most reliable link).
 *  - Block editor images via parse_blocks() (core/image, gallery, cover, media-text).
 *  - Classic content     via wp-image-{ID} classes + /uploads/ URLs in post_content.
 *  - Page builders       via Elementor `_elementor_data`, Divi/WPBakery shortcodes.
 *  - ACF / generic meta  heuristically: numeric attachment-ID meta + upload URLs.
 * Builder/meta detection runs inside the same per-attachment pass and simply finds
 * nothing (no errors) when a builder is not installed.
 *
 * @package LynbroImageOptimizer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Scan a single attachment: find where it is used and record display sizes.
 *
 * Strategy: rather than scanning all content per attachment (O(N×M)), we look
 * the image up through the reliable reverse indexes WordPress already keeps —
 * the featured-image meta — and through a bounded content search for its ID/URL.
 *
 * @param int $attachment_id Attachment ID.
 * @return array{status:string,locations:int}
 */
function lynbro_image_optimizer_scan_attachment( $attachment_id ) {
	$attachment_id = absint( $attachment_id );
	if ( ! $attachment_id || ! wp_attachment_is_image( $attachment_id ) ) {
		return array(
			'status'    => 'skipped',
			'locations' => 0,
		);
	}

	// Refresh this attachment's rows.
	lynbro_image_optimizer_usage_clear_attachment( $attachment_id );

	list( $file_w, $file_h ) = lynbro_image_optimizer_file_dimensions( $attachment_id );
	$locations               = 0;

	// 1. Featured image (most reliable).
	$locations += lynbro_image_optimizer_scan_featured( $attachment_id, $file_w, $file_h );

	// 2. Content usage (blocks + classic).
	$locations += lynbro_image_optimizer_scan_content( $attachment_id, $file_w, $file_h );

	// 3. Page builders + custom fields (Elementor / Divi / WPBakery / ACF / meta).
	$locations += lynbro_image_optimizer_scan_builders( $attachment_id, $file_w, $file_h );

	// 4. Orphan: if nowhere found, record a soft "unused" marker.
	if ( 0 === $locations ) {
		lynbro_image_optimizer_usage_insert(
			array(
				'attachment_id' => $attachment_id,
				'location_type' => 'orphan',
				'object_id'     => 0,
				'object_type'   => 'none',
				'file_w'        => $file_w,
				'file_h'        => $file_h,
				'context'       => __( 'Not found in content (may be used in theme/CSS).', 'lynbro-image-optimizer' ),
			)
		);
	}

	return array(
		'status'    => 'scanned',
		'locations' => $locations,
	);
}

/**
 * Intrinsic dimensions of the full-size file.
 *
 * @param int $attachment_id Attachment ID.
 * @return array{0:int,1:int} [width, height].
 */
function lynbro_image_optimizer_file_dimensions( $attachment_id ) {
	$meta = wp_get_attachment_metadata( $attachment_id );
	if ( is_array( $meta ) && ! empty( $meta['width'] ) && ! empty( $meta['height'] ) ) {
		return array( (int) $meta['width'], (int) $meta['height'] );
	}
	$path = get_attached_file( $attachment_id );
	if ( $path && file_exists( $path ) ) {
		$size = @getimagesize( $path );
		if ( $size ) {
			return array( (int) $size[0], (int) $size[1] );
		}
	}
	return array( 0, 0 );
}

/**
 * Compute the oversize ratio (×10 integer) from file vs displayed dimensions.
 *
 * Accounts for a 2× retina allowance: a 300px slot may legitimately serve 600px.
 * Returns 0 when the displayed size is unknown.
 *
 * @param int $file_w      File width.
 * @param int $file_h      File height.
 * @param int $displayed_w Display width.
 * @param int $displayed_h Display height.
 * @return int Ratio ×10 (e.g. 33 = 3.3×), 0 if unknown.
 */
function lynbro_image_optimizer_oversize_ratio( $file_w, $file_h, $displayed_w, $displayed_h ) {
	if ( $displayed_w < 1 && $displayed_h < 1 ) {
		return 0;
	}
	$retina = 2; // Allow up to 2× for high-DPI screens before flagging.
	$ratio_w = $displayed_w > 0 ? ( $file_w / ( $displayed_w * $retina ) ) : 0;
	$ratio_h = $displayed_h > 0 ? ( $file_h / ( $displayed_h * $retina ) ) : 0;
	$ratio   = max( $ratio_w, $ratio_h );
	return $ratio > 0 ? (int) round( $ratio * 10 ) : 0;
}

/**
 * Record featured-image usage of this attachment.
 *
 * @param int $attachment_id Attachment ID.
 * @param int $file_w        File width.
 * @param int $file_h        File height.
 * @return int Number of locations recorded.
 */
function lynbro_image_optimizer_scan_featured( $attachment_id, $file_w, $file_h ) {
	global $wpdb;

	$post_ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom plugin table; direct query is intentional and the table name comes from $wpdb->prefix.
		$wpdb->prepare(
			"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_thumbnail_id' AND meta_value = %d LIMIT 500",
			$attachment_id
		)
	);

	$count = 0;
	foreach ( (array) $post_ids as $post_id ) {
		$post_id = absint( $post_id );
		// Intended display: the theme's "large"/featured size is unknown statically,
		// so we leave displayed size unknown (0) — the front-end sampler can refine.
		lynbro_image_optimizer_usage_insert(
			array(
				'attachment_id' => $attachment_id,
				'location_type' => 'featured',
				'object_id'     => $post_id,
				'object_type'   => 'post',
				'file_w'        => $file_w,
				'file_h'        => $file_h,
				'context'       => get_the_title( $post_id ),
			)
		);
		$count++;
	}
	return $count;
}

/**
 * Record content usage (block editor + classic) of this attachment.
 *
 * Finds candidate posts cheaply via a LIKE on the attachment ID / file name,
 * then parses each candidate precisely (blocks first, classic markup fallback)
 * to extract the intended display dimensions.
 *
 * @param int $attachment_id Attachment ID.
 * @param int $file_w        File width.
 * @param int $file_h        File height.
 * @return int Number of locations recorded.
 */
function lynbro_image_optimizer_scan_content( $attachment_id, $file_w, $file_h ) {
	global $wpdb;

	$basename = wp_basename( (string) get_attached_file( $attachment_id ) );
	// Strip the extension so size-suffixed variants (-300x200) also match.
	$stem     = preg_replace( '/\.[a-zA-Z0-9]+$/', '', $basename );

	$like_class = '%' . $wpdb->esc_like( 'wp-image-' . $attachment_id ) . '%';
	$like_file  = '%' . $wpdb->esc_like( $stem ) . '%';

	$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom plugin table; direct query is intentional and the table name comes from $wpdb->prefix.
		$wpdb->prepare(
			"SELECT ID, post_title, post_content FROM {$wpdb->posts}
			 WHERE post_status IN ( 'publish', 'draft', 'pending', 'private', 'future' )
			   AND post_type NOT IN ( 'attachment', 'revision' )
			   AND ( post_content LIKE %s OR post_content LIKE %s )
			 LIMIT 500",
			$like_class,
			$like_file
		)
	);

	$count = 0;
	foreach ( (array) $rows as $row ) {
		$dims  = lynbro_image_optimizer_extract_display_size( $row->post_content, $attachment_id, $stem );
		$ratio = lynbro_image_optimizer_oversize_ratio( $file_w, $file_h, $dims['w'], $dims['h'] );

		lynbro_image_optimizer_usage_insert(
			array(
				'attachment_id' => $attachment_id,
				'location_type' => $dims['source'], // block|content.
				'object_id'     => absint( $row->ID ),
				'object_type'   => 'post',
				'displayed_w'   => $dims['w'],
				'displayed_h'   => $dims['h'],
				'file_w'        => $file_w,
				'file_h'        => $file_h,
				'oversize_ratio' => $ratio,
				'context'       => (string) $row->post_title,
			)
		);
		$count++;
	}
	return $count;
}

/**
 * Extract the intended display dimensions of an attachment within content.
 *
 * Tries, in order: Gutenberg block attributes (width/height/sizeSlug), then
 * classic HTML width/height attributes, then the size suffix on the file URL
 * (e.g. -300x200). Returns 0/0 when nothing can be determined.
 *
 * @param string $content       Post content.
 * @param int    $attachment_id Attachment ID.
 * @param string $stem          File name without extension.
 * @return array{w:int,h:int,source:string}
 */
function lynbro_image_optimizer_extract_display_size( $content, $attachment_id, $stem ) {
	// --- Block editor ---
	if ( function_exists( 'has_blocks' ) && has_blocks( $content ) ) {
		$blocks = parse_blocks( $content );
		$found  = lynbro_image_optimizer_walk_blocks_for_image( $blocks, $attachment_id );
		if ( null !== $found ) {
			return array(
				'w'      => (int) $found['w'],
				'h'      => (int) $found['h'],
				'source' => 'block',
			);
		}
	}

	// --- Classic: width="x" height="y" near our wp-image-{ID} ---
	if ( preg_match( '/wp-image-' . $attachment_id . '[^>]*?width="(\d+)"[^>]*?height="(\d+)"/i', $content, $m )
		|| preg_match( '/width="(\d+)"[^>]*?height="(\d+)"[^>]*?wp-image-' . $attachment_id . '/i', $content, $m ) ) {
		return array(
			'w'      => (int) $m[1],
			'h'      => (int) $m[2],
			'source' => 'content',
		);
	}

	// --- URL size suffix: file-300x200.jpg ---
	$stem_q = preg_quote( $stem, '/' );
	if ( preg_match( '/' . $stem_q . '-(\d+)x(\d+)\.[a-zA-Z0-9]+/', $content, $m ) ) {
		return array(
			'w'      => (int) $m[1],
			'h'      => (int) $m[2],
			'source' => 'content',
		);
	}

	return array(
		'w'      => 0,
		'h'      => 0,
		'source' => 'content',
	);
}

/**
 * Recursively walk parsed blocks to find our attachment and its display size.
 *
 * @param array $blocks        Parsed blocks.
 * @param int   $attachment_id Attachment ID.
 * @return array{w:int,h:int}|null
 */
function lynbro_image_optimizer_walk_blocks_for_image( $blocks, $attachment_id ) {
	$image_blocks = array( 'core/image', 'core/cover', 'core/media-text' );

	foreach ( (array) $blocks as $block ) {
		$name  = $block['blockName'] ?? '';
		$attrs = $block['attrs'] ?? array();

		if ( in_array( $name, $image_blocks, true ) && (int) ( $attrs['id'] ?? 0 ) === $attachment_id ) {
			return array(
				'w' => (int) ( $attrs['width'] ?? 0 ),
				'h' => (int) ( $attrs['height'] ?? 0 ),
			);
		}

		// Gallery / columns / group: recurse into inner blocks.
		if ( ! empty( $block['innerBlocks'] ) ) {
			$found = lynbro_image_optimizer_walk_blocks_for_image( $block['innerBlocks'], $attachment_id );
			if ( null !== $found ) {
				return $found;
			}
		}

		// core/gallery stores ids on the block in older formats.
		if ( 'core/gallery' === $name && ! empty( $attrs['ids'] ) && in_array( $attachment_id, array_map( 'absint', (array) $attrs['ids'] ), true ) ) {
			return array(
				'w' => 0,
				'h' => 0,
			);
		}
	}
	return null;
}

/**
 * Record page-builder + custom-field usage of this attachment.
 *
 * Closes the "possibly unused" gap on real shops: many images live only in
 * Elementor/Divi/WPBakery layouts or in ACF/custom fields, never in post_content.
 * Each source below degrades gracefully — if a builder is not installed the
 * candidate query simply matches nothing and we record nothing (no errors).
 *
 * The whole pass is BATCHED through the existing scan queue (one attachment at a
 * time) and uses bounded LIKE pre-filters so we never load the whole DB.
 *
 * @param int $attachment_id Attachment ID.
 * @param int $file_w        File width.
 * @param int $file_h        File height.
 * @return int Number of locations recorded.
 */
function lynbro_image_optimizer_scan_builders( $attachment_id, $file_w, $file_h ) {
	$count  = 0;
	$count += lynbro_image_optimizer_scan_elementor( $attachment_id, $file_w, $file_h );
	$count += lynbro_image_optimizer_scan_divi_wpbakery( $attachment_id, $file_w, $file_h );
	$count += lynbro_image_optimizer_scan_meta( $attachment_id, $file_w, $file_h );
	return $count;
}

/**
 * Detect Elementor usage of this attachment.
 *
 * Elementor stores the whole page layout as a JSON string in the `_elementor_data`
 * postmeta. We pre-filter candidate rows with a bounded LIKE on the attachment ID
 * or its file stem, then parse each JSON blob and walk it for either an attachment
 * id (`"id":N` near image/gallery/background settings) or an uploads URL we can map
 * back to this attachment.
 *
 * @param int $attachment_id Attachment ID.
 * @param int $file_w        File width.
 * @param int $file_h        File height.
 * @return int Locations recorded.
 */
function lynbro_image_optimizer_scan_elementor( $attachment_id, $file_w, $file_h ) {
	global $wpdb;

	$stem      = lynbro_image_optimizer_attachment_stem( $attachment_id );
	$like_id   = '%' . $wpdb->esc_like( '"id":' . $attachment_id ) . '%';
	$like_idsp = '%' . $wpdb->esc_like( '"id": ' . $attachment_id ) . '%';
	$like_file = '%' . $wpdb->esc_like( $stem ) . '%';

	$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bounded candidate pre-filter; values bound.
		$wpdb->prepare(
			"SELECT post_id, meta_value FROM {$wpdb->postmeta}
			 WHERE meta_key = '_elementor_data'
			   AND ( meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s )
			 LIMIT 300",
			$like_id,
			$like_idsp,
			$like_file
		)
	);

	$count = 0;
	foreach ( (array) $rows as $row ) {
		$data = json_decode( (string) $row->meta_value, true );
		if ( ! is_array( $data ) ) {
			continue;
		}
		if ( ! lynbro_image_optimizer_elementor_uses( $data, $attachment_id, $stem ) ) {
			continue;
		}
		$post_id = absint( $row->post_id );
		lynbro_image_optimizer_usage_insert(
			array(
				'attachment_id' => $attachment_id,
				'location_type' => 'elementor',
				'object_id'     => $post_id,
				'object_type'   => 'post',
				'file_w'        => $file_w,
				'file_h'        => $file_h,
				'context'       => get_the_title( $post_id ),
			)
		);
		$count++;
	}
	return $count;
}

/**
 * Recursively decide whether an Elementor JSON tree references our attachment.
 *
 * Matches either a numeric `id` equal to the attachment (Elementor stores images
 * as `{"id":N,"url":"…"}`) or an uploads URL whose file name contains our stem.
 *
 * @param mixed  $node          Decoded JSON node (array/scalar).
 * @param int    $attachment_id Attachment ID.
 * @param string $stem          File name without extension.
 * @return bool
 */
function lynbro_image_optimizer_elementor_uses( $node, $attachment_id, $stem ) {
	if ( ! is_array( $node ) ) {
		return false;
	}

	foreach ( $node as $key => $value ) {
		if ( 'id' === $key && is_numeric( $value ) && (int) $value === $attachment_id ) {
			return true;
		}
		if ( 'url' === $key && is_string( $value ) && '' !== $stem
			&& false !== strpos( $value, '/wp-content/uploads/' )
			&& false !== strpos( $value, $stem ) ) {
			return true;
		}
		if ( is_array( $value ) && lynbro_image_optimizer_elementor_uses( $value, $attachment_id, $stem ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Detect Divi / Divi Builder and WPBakery usage of this attachment.
 *
 * Both store their layout as shortcodes in post_content, so we pre-filter on the
 * attachment ID, its stem and the relevant shortcode names, then confirm a precise
 * match per row. Divi: `[et_pb_image src="…"]`, `_background_image="…"`,
 * `gallery_ids="1,2,3"`. WPBakery: `[vc_single_image image="N"]`, `images="1,2,3"`.
 *
 * @param int $attachment_id Attachment ID.
 * @param int $file_w        File width.
 * @param int $file_h        File height.
 * @return int Locations recorded.
 */
function lynbro_image_optimizer_scan_divi_wpbakery( $attachment_id, $file_w, $file_h ) {
	global $wpdb;

	$stem      = lynbro_image_optimizer_attachment_stem( $attachment_id );
	$like_file = '%' . $wpdb->esc_like( $stem ) . '%';
	$like_id   = '%' . $wpdb->esc_like( (string) $attachment_id ) . '%';
	$like_divi = '%' . $wpdb->esc_like( 'et_pb_' ) . '%';
	$like_vc   = '%' . $wpdb->esc_like( '[vc_' ) . '%';

	$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bounded candidate pre-filter; values bound.
		$wpdb->prepare(
			"SELECT ID, post_title, post_content FROM {$wpdb->posts}
			 WHERE post_status IN ( 'publish', 'draft', 'pending', 'private', 'future' )
			   AND post_type NOT IN ( 'attachment', 'revision' )
			   AND ( post_content LIKE %s OR post_content LIKE %s )
			   AND ( post_content LIKE %s OR post_content LIKE %s )
			 LIMIT 300",
			$like_divi,
			$like_vc,
			$like_id,
			$like_file
		)
	);

	$count = 0;
	foreach ( (array) $rows as $row ) {
		$source = lynbro_image_optimizer_shortcode_uses( (string) $row->post_content, $attachment_id, $stem );
		if ( ! $source ) {
			continue;
		}
		lynbro_image_optimizer_usage_insert(
			array(
				'attachment_id' => $attachment_id,
				'location_type' => $source, // 'divi' | 'wpbakery'.
				'object_id'     => absint( $row->ID ),
				'object_type'   => 'post',
				'file_w'        => $file_w,
				'file_h'        => $file_h,
				'context'       => (string) $row->post_title,
			)
		);
		$count++;
	}
	return $count;
}

/**
 * Whether Divi/WPBakery shortcodes in content reference our attachment.
 *
 * Conservative: requires the ID inside a known image/gallery/background attribute
 * (so a stray number in body text never matches) or the file stem inside an
 * `et_pb_image`/`vc_single_image` src.
 *
 * @param string $content       Post content.
 * @param int    $attachment_id Attachment ID.
 * @param string $stem          File name without extension.
 * @return string '' (no match) | 'divi' | 'wpbakery'.
 */
function lynbro_image_optimizer_shortcode_uses( $content, $attachment_id, $stem ) {
	$id = (int) $attachment_id;

	// --- WPBakery (checked first: its `image="N"` is unambiguous) ---
	// [vc_single_image image="N"].
	if ( preg_match( '/\[vc_single_image[^\]]*\bimage="' . $id . '"/i', $content ) ) {
		return 'wpbakery';
	}
	// images="1,2,3" (gallery / masonry).
	if ( preg_match_all( '/\bimages="([0-9,\s]+)"/i', $content, $wm ) ) {
		foreach ( $wm[1] as $list ) {
			if ( in_array( $id, array_map( 'absint', explode( ',', $list ) ), true ) ) {
				return 'wpbakery';
			}
		}
	}

	// --- Divi ---
	// Single-value id attributes inside an et_pb_ shortcode: image_id, logo_image_id,
	// src_image_id, _background_image_id, etc. (scoped to et_pb_ so a stray vc_/plain
	// `image="N"` never counts as Divi).
	if ( preg_match( '/\[et_pb_[a-z_]+[^\]]*(?:image|logo)_id="' . $id . '"/i', $content )
		|| preg_match( '/\[et_pb_[a-z_]+[^\]]*_background_image_id="' . $id . '"/i', $content ) ) {
		return 'divi';
	}
	// Divi gallery_ids="1,2,3".
	if ( preg_match_all( '/gallery_ids="([0-9,\s]+)"/i', $content, $gm ) ) {
		foreach ( $gm[1] as $list ) {
			if ( in_array( $id, array_map( 'absint', explode( ',', $list ) ), true ) ) {
				return 'divi';
			}
		}
	}
	// Divi src / background_image by file stem (URL-based).
	if ( '' !== $stem
		&& preg_match( '/\[et_pb_[a-z_]+[^\]]*(?:src|_background_image)="[^"]*' . preg_quote( $stem, '/' ) . '[^"]*"/i', $content ) ) {
		return 'divi';
	}

	return '';
}

/**
 * Heuristically detect ACF / generic custom-field usage of this attachment.
 *
 * Two conservative signals:
 *  1. A postmeta value that is EXACTLY this attachment's numeric ID (ACF image
 *     fields store the bare attachment ID). We skip our own meta and core meta
 *     (keys starting with `_lynbro` / `_wp_` / `_edit` / `_thumbnail`) to avoid
 *     re-counting featured images and internal state.
 *  2. A postmeta value containing an uploads URL whose file name is our stem
 *     (ACF "Image URL" return format, generic URL fields).
 *
 * Both are bounded by a LIKE pre-filter and an outer LIMIT, and recorded as the
 * 'acfmeta' (heuristic) source so the report can label it honestly.
 *
 * @param int $attachment_id Attachment ID.
 * @param int $file_w        File width.
 * @param int $file_h        File height.
 * @return int Locations recorded.
 */
function lynbro_image_optimizer_scan_meta( $attachment_id, $file_w, $file_h ) {
	global $wpdb;

	$stem      = lynbro_image_optimizer_attachment_stem( $attachment_id );
	$id_str    = (string) $attachment_id;
	$like_url  = '%' . $wpdb->esc_like( '/wp-content/uploads/' ) . '%' . $wpdb->esc_like( $stem ) . '%';

	$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bounded candidate pre-filter; values bound.
		$wpdb->prepare(
			"SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta}
			 WHERE meta_key NOT LIKE %s
			   AND meta_key <> '_thumbnail_id'
			   AND meta_key <> '_elementor_data'
			   AND ( meta_value = %s OR ( %s <> '' AND meta_value LIKE %s ) )
			 LIMIT 200",
			$wpdb->esc_like( '_lynbro' ) . '%',
			$id_str,
			$stem,
			$like_url
		)
	);

	// One row per post (a field may repeat); de-dupe on object id.
	$seen  = array();
	$count = 0;
	foreach ( (array) $rows as $row ) {
		$key = (string) $row->meta_key;
		// Skip core/internal meta we already cover or that is not user content.
		// (ACF field-key meta starts with `_`; the readable value meta does not —
		// either can hold the ID, so we only drop known-core prefixes.)
		if ( '' === $key
			|| 0 === strncmp( $key, '_wp_', 4 )
			|| 0 === strncmp( $key, '_edit', 5 )
			|| 0 === strncmp( $key, '_menu_item', 10 ) ) {
			continue;
		}
		$post_id = absint( $row->post_id );
		if ( ! $post_id || isset( $seen[ $post_id ] ) ) {
			continue;
		}
		$post = get_post( $post_id );
		if ( ! $post || 'attachment' === $post->post_type || 'revision' === $post->post_type ) {
			continue;
		}
		$seen[ $post_id ] = true;
		lynbro_image_optimizer_usage_insert(
			array(
				'attachment_id' => $attachment_id,
				'location_type' => 'acfmeta',
				'object_id'     => $post_id,
				'object_type'   => 'post',
				'file_w'        => $file_w,
				'file_h'        => $file_h,
				'context'       => get_the_title( $post_id ),
			)
		);
		$count++;
	}
	return $count;
}

/**
 * File-name stem (without extension) of an attachment, used for URL matching.
 *
 * @param int $attachment_id Attachment ID.
 * @return string
 */
function lynbro_image_optimizer_attachment_stem( $attachment_id ) {
	$basename = wp_basename( (string) get_attached_file( $attachment_id ) );
	return (string) preg_replace( '/\.[a-zA-Z0-9]+$/', '', $basename );
}

/**
 * Incremental re-scan when a post is saved: refresh rows for that post and any
 * attachments it references. Keeps the cache fresh without a full rescan.
 *
 * @param int $post_id Saved post ID.
 * @return void
 */
function lynbro_image_optimizer_rescan_post( $post_id ) {
	if ( empty( lynbro_image_optimizer_get_option( 'scan_enabled', 1 ) ) ) {
		return;
	}
	if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
		return;
	}
	$post = get_post( $post_id );
	if ( ! $post || 'attachment' === $post->post_type ) {
		return;
	}

	// Drop this post's existing rows, then re-derive referenced attachments.
	lynbro_image_optimizer_usage_clear_object( 'post', $post_id );

	$ids = array();
	if ( has_post_thumbnail( $post_id ) ) {
		$ids[] = (int) get_post_thumbnail_id( $post_id );
	}
	if ( preg_match_all( '/wp-image-(\d+)/', (string) $post->post_content, $m ) ) {
		foreach ( $m[1] as $id ) {
			$ids[] = (int) $id;
		}
	}
	// Builder shortcodes (Divi/WPBakery) in content: pull bare attachment IDs so
	// their rows refresh on save without waiting for the next full rescan.
	if ( preg_match_all( '/(?:\bimage|gallery_ids|images|_background_image_id|logo_image_id)="([0-9,\s]+)"/i', (string) $post->post_content, $bm ) ) {
		foreach ( $bm[1] as $list ) {
			foreach ( explode( ',', $list ) as $id ) {
				$ids[] = (int) trim( $id );
			}
		}
	}
	// Elementor: parse the page JSON for attachment IDs.
	$elementor = get_post_meta( $post_id, '_elementor_data', true );
	if ( is_string( $elementor ) && '' !== $elementor && preg_match_all( '/"id":\s*(\d+)/', $elementor, $em ) ) {
		foreach ( $em[1] as $id ) {
			$ids[] = (int) $id;
		}
	}
	$ids = array_unique( array_filter( $ids ) );

	foreach ( $ids as $attachment_id ) {
		// Re-scan the attachment fully (cheap: bounded queries) to refresh all its rows.
		lynbro_image_optimizer_scan_attachment( $attachment_id );
	}
}
add_action( 'save_post', 'lynbro_image_optimizer_rescan_post', 20 );

/**
 * Clean the cache when a post or attachment is deleted.
 *
 * @param int $post_id Deleted post ID.
 * @return void
 */
function lynbro_image_optimizer_on_delete_post( $post_id ) {
	$post = get_post( $post_id );
	if ( $post && 'attachment' === $post->post_type ) {
		lynbro_image_optimizer_usage_clear_attachment( $post_id );
	} else {
		lynbro_image_optimizer_usage_clear_object( 'post', $post_id );
	}
}
add_action( 'before_delete_post', 'lynbro_image_optimizer_on_delete_post' );
