<?php
/**
 * On-page context builder for the AI metadata module.
 *
 * For a given image attachment, this assembles the *grounding* context the model
 * needs to write correct, page-appropriate metadata and to judge whether the
 * image actually fits where it is used:
 *
 *  - where the image is used (pages/posts, from the cached usage table),
 *  - the block type it sits in (core/image, cover, media-text…),
 *  - nearby text: the page title, the closest preceding heading, and the
 *    paragraph/caption immediately around the image,
 *  - the page's language/locale, so the metadata is written in the right tongue.
 *
 * It reuses the where-used cache (usage-db.php) and parses the post content with
 * parse_blocks() to extract local context. Everything is read-only.
 *
 * @package LynbroImageOptimizer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Fetch cached usage rows for one attachment (prepared query).
 *
 * @param int $attachment_id Attachment ID.
 * @param int $limit         Max rows.
 * @return array<int,object>
 */
function lynbro_image_optimizer_ai_usage_rows( $attachment_id, $limit = 10 ) {
	global $wpdb;
	$attachment_id = absint( $attachment_id );
	$limit         = min( 50, max( 1, absint( $limit ) ) );
	if ( ! $attachment_id ) {
		return array();
	}
	$table = lynbro_image_optimizer_usage_table();
	$rows  = $wpdb->get_results( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom plugin table; direct query is intentional and the table name comes from $wpdb->prefix.
		$wpdb->prepare(
			"SELECT location_type, object_id, object_type, context FROM {$table} WHERE attachment_id = %d ORDER BY id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table from $wpdb->prefix; values bound.
			$attachment_id,
			$limit
		)
	);
	return is_array( $rows ) ? $rows : array();
}

/**
 * Build the full context array for an attachment.
 *
 * @param int $attachment_id Attachment ID.
 * @return array<string,mixed>
 */
function lynbro_image_optimizer_ai_build_context( $attachment_id ) {
	$attachment_id = absint( $attachment_id );

	$context = array(
		'attachment_id' => $attachment_id,
		'filename'      => '',
		'current_alt'   => '',
		'current_title' => '',
		'current_caption'     => '',
		'current_description' => '',
		'locale'        => get_locale(),
		'usages'        => array(),
	);

	if ( ! $attachment_id ) {
		return $context;
	}

	$file                       = get_attached_file( $attachment_id );
	$context['filename']        = $file ? basename( $file ) : '';
	$context['current_alt']     = (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true );
	$att                        = get_post( $attachment_id );
	if ( $att ) {
		$context['current_title']       = (string) $att->post_title;
		$context['current_caption']     = (string) $att->post_excerpt;
		$context['current_description'] = (string) $att->post_content;
	}

	$rows = lynbro_image_optimizer_ai_usage_rows( $attachment_id );
	foreach ( $rows as $row ) {
		$object_id = absint( $row->object_id );
		$usage     = array(
			'location_type' => (string) $row->location_type,
			'object_id'     => $object_id,
			'page_title'    => '',
			'page_topic'    => '',
			'block_type'    => '',
			'nearby_heading'    => '',
			'nearby_text'       => '',
			'locale'        => $context['locale'],
		);

		if ( $object_id && in_array( $row->object_type, array( 'post', '' ), true ) ) {
			$post = get_post( $object_id );
			// Text the current user may not read never goes into the prompt.
			if ( $post && ! current_user_can( 'read_post', $object_id ) ) {
				continue;
			}
			if ( $post ) {
				$usage['page_title'] = (string) $post->post_title;
				$usage['locale']     = lynbro_image_optimizer_ai_post_locale( $object_id );
				$usage['page_topic'] = lynbro_image_optimizer_ai_page_topic( $post );

				$near = lynbro_image_optimizer_ai_nearby_for_attachment( $post->post_content, $attachment_id );
				$usage['block_type']     = $near['block_type'];
				$usage['nearby_heading'] = $near['heading'];
				$usage['nearby_text']    = $near['text'];
			}
		} else {
			$usage['page_title'] = (string) $row->context;
		}

		$context['usages'][] = $usage;
	}

	// Use the first usage's locale as the metadata language when available.
	if ( ! empty( $context['usages'][0]['locale'] ) ) {
		$context['locale'] = $context['usages'][0]['locale'];
	}

	/**
	 * Filter the assembled AI context for an attachment.
	 *
	 * @param array $context       Context.
	 * @param int   $attachment_id Attachment ID.
	 */
	return apply_filters( 'lynbro_image_optimizer_ai_context', $context, $attachment_id );
}

/**
 * Best-effort locale of a post (Polylang/WPML aware, else site locale).
 *
 * @param int $post_id Post ID.
 * @return string
 */
function lynbro_image_optimizer_ai_post_locale( $post_id ) {
	$lang = '';
	if ( function_exists( 'pll_get_post_language' ) ) {
		$lang = (string) pll_get_post_language( $post_id, 'locale' );
	} elseif ( function_exists( 'apply_filters' ) ) {
		// WPML's own documented filter — intentionally not our prefix.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		$wpml = apply_filters( 'wpml_post_language_details', null, $post_id );
		if ( is_array( $wpml ) && ! empty( $wpml['locale'] ) ) {
			$lang = (string) $wpml['locale'];
		}
	}
	return '' !== $lang ? $lang : get_locale();
}

/**
 * Derive a short page topic from a post: title + a trimmed plain-text excerpt.
 *
 * @param WP_Post $post Post object.
 * @return string
 */
function lynbro_image_optimizer_ai_page_topic( $post ) {
	$text = wp_strip_all_tags( strip_shortcodes( (string) $post->post_content ) );
	$text = preg_replace( '/\s+/', ' ', $text );
	$text = trim( $text );
	return mb_substr( $text, 0, 400 );
}

/**
 * Walk parsed blocks to find the attachment and capture the surrounding context:
 * the block type, the closest preceding heading, and nearby paragraph/caption.
 *
 * @param string $content       Post content (raw).
 * @param int    $attachment_id Attachment ID.
 * @return array{block_type:string,heading:string,text:string}
 */
function lynbro_image_optimizer_ai_nearby_for_attachment( $content, $attachment_id ) {
	$result = array(
		'block_type' => '',
		'heading'    => '',
		'text'       => '',
	);

	if ( ! function_exists( 'has_blocks' ) || ! has_blocks( $content ) ) {
		// Classic content: grab a plain-text window as nearby text.
		$plain          = wp_strip_all_tags( strip_shortcodes( (string) $content ) );
		$plain          = trim( preg_replace( '/\s+/', ' ', $plain ) );
		$result['text'] = mb_substr( $plain, 0, 300 );
		return $result;
	}

	$blocks = parse_blocks( $content );
	// Flatten the top-level blocks into an ordered list (recursing inner blocks),
	// tracking the last heading/paragraph we passed before the image block.
	$state = array(
		'last_heading'   => '',
		'last_paragraph' => '',
		'found'          => false,
	);
	lynbro_image_optimizer_ai_walk_context_blocks( $blocks, $attachment_id, $state, $result );

	if ( '' === $result['heading'] ) {
		$result['heading'] = $state['last_heading'];
	}
	if ( '' === $result['text'] ) {
		$result['text'] = $state['last_paragraph'];
	}

	$result['heading'] = mb_substr( $result['heading'], 0, 160 );
	$result['text']    = mb_substr( $result['text'], 0, 300 );
	return $result;
}

/**
 * Recursive helper: track headings/paragraphs in document order and, when the
 * image block is reached, snapshot the nearby context and any caption.
 *
 * @param array $blocks        Parsed blocks.
 * @param int   $attachment_id Attachment ID.
 * @param array $state         Running state (by reference).
 * @param array $result        Result (by reference).
 * @return void
 */
function lynbro_image_optimizer_ai_walk_context_blocks( $blocks, $attachment_id, &$state, &$result ) {
	$image_blocks = array( 'core/image', 'core/cover', 'core/media-text' );

	foreach ( (array) $blocks as $block ) {
		if ( $state['found'] ) {
			return;
		}
		$name  = $block['blockName'] ?? '';
		$attrs = $block['attrs'] ?? array();

		if ( 'core/heading' === $name ) {
			$state['last_heading'] = trim( wp_strip_all_tags( (string) ( $block['innerHTML'] ?? '' ) ) );
		} elseif ( 'core/paragraph' === $name ) {
			$p = trim( wp_strip_all_tags( (string) ( $block['innerHTML'] ?? '' ) ) );
			if ( '' !== $p ) {
				$state['last_paragraph'] = $p;
			}
		}

		if ( in_array( $name, $image_blocks, true ) && (int) ( $attrs['id'] ?? 0 ) === $attachment_id ) {
			$result['block_type'] = $name;
			// Capture an inline caption if present in the block markup.
			$html = (string) ( $block['innerHTML'] ?? '' );
			if ( preg_match( '/<figcaption[^>]*>(.*?)<\/figcaption>/is', $html, $m ) ) {
				$result['text'] = trim( wp_strip_all_tags( $m[1] ) );
			}
			$state['found'] = true;
			return;
		}

		if ( ! empty( $block['innerBlocks'] ) ) {
			lynbro_image_optimizer_ai_walk_context_blocks( $block['innerBlocks'], $attachment_id, $state, $result );
		}
	}
}

/**
 * Format the context into a compact text block for the prompt.
 *
 * @param array $context Context array.
 * @return string
 */
function lynbro_image_optimizer_ai_format_context( array $context ) {
	$lines   = array();
	$lines[] = sprintf( 'Image file: %s', $context['filename'] );
	$lines[] = sprintf( 'Write all metadata in this locale: %s', $context['locale'] );

	if ( '' !== $context['current_alt'] ) {
		$lines[] = sprintf( 'Current alt text: %s', $context['current_alt'] );
	}

	if ( empty( $context['usages'] ) ) {
		$lines[] = 'This image is not currently used on any page (orphan). Describe it from the image alone.';
	} else {
		$lines[] = 'Used on the following page(s):';
		$i = 0;
		foreach ( $context['usages'] as $usage ) {
			$i++;
			if ( $i > 5 ) {
				break;
			}
			$lines[] = sprintf( '- Page: "%s"', $usage['page_title'] );
			if ( '' !== $usage['block_type'] ) {
				$lines[] = sprintf( '  Block type: %s', $usage['block_type'] );
			}
			if ( '' !== $usage['nearby_heading'] ) {
				$lines[] = sprintf( '  Nearby heading: %s', $usage['nearby_heading'] );
			}
			if ( '' !== $usage['nearby_text'] ) {
				$lines[] = sprintf( '  Nearby text: %s', $usage['nearby_text'] );
			}
			if ( '' !== $usage['page_topic'] ) {
				$lines[] = sprintf( '  Page topic: %s', $usage['page_topic'] );
			}
		}
	}

	return implode( "\n", $lines );
}
