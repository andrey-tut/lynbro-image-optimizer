<?php
/**
 * Responsive device-size analysis — the signature "candy" feature.
 *
 * Measures how large each image ACTUALLY renders on desktop / tablet / mobile
 * (× the device pixel ratio), recommends the optimal stored width, flags images
 * shipped far larger than they are ever displayed, and powers one-click
 * right-sizing. Everything is local: an admin-triggered crawl loads the site's
 * own front-end pages inside hidden, same-origin iframes at three viewport
 * widths; a tiny front-end script measures every <img>/background image and
 * posts the rendered sizes back to a nonce-protected REST endpoint.
 *
 * Flow:
 *  1. Admin opens the Device sizes view and clicks "Run device scan".
 *  2. JS (admin/device-scan.js) asks this module for the list of pages to crawl
 *     (REST: /pages) — derived from the where-used table — plus a per-scan token.
 *  3. For each page × breakpoint, JS sizes a hidden iframe and loads the page
 *     with the scan token in the query string.
 *  4. The page (only when the valid token is present, and only for a logged-in
 *     admin) enqueues the measurement script, which reports sizes back here
 *     (REST: /measure). We store the MAX per attachment per breakpoint.
 *  5. The recommendation engine reads those measurements to compute the optimal
 *     stored width and the potential byte savings.
 *
 * Security: every REST route requires the management capability and a nonce;
 * the measurement route additionally validates the per-scan token, bounds every
 * number, whitelists breakpoints, validates attachment IDs and stores no PII.
 *
 * @package LynbroImageOptimizer
 */

defined( 'ABSPATH' ) || exit;

/**
 * REST namespace for the device-scan routes.
 */
if ( ! defined( 'LYNBRO_IMAGE_OPTIMIZER_REST_NS' ) ) {
	define( 'LYNBRO_IMAGE_OPTIMIZER_REST_NS', 'lynbro-image-optimizer/v1' );
}

/**
 * Option holding the active scan token + expiry (so the measurement script only
 * runs during a real admin scan, never for ordinary visitors).
 */
if ( ! defined( 'LYNBRO_IMAGE_OPTIMIZER_SCAN_TOKEN_OPTION' ) ) {
	define( 'LYNBRO_IMAGE_OPTIMIZER_SCAN_TOKEN_OPTION', 'lynbro_image_optimizer_scan_token' );
}

/**
 * Query var the measurement script keys off.
 */
if ( ! defined( 'LYNBRO_IMAGE_OPTIMIZER_SCAN_FLAG' ) ) {
	define( 'LYNBRO_IMAGE_OPTIMIZER_SCAN_FLAG', 'lio_devscan' );
}

/* -------------------------------------------------------------------------
 * Scan token
 * ---------------------------------------------------------------------- */

/**
 * Mint a fresh per-scan token, valid for a short window, and persist it.
 *
 * The token gates the front-end measurement script: it only activates when the
 * exact current token is present in the URL. Tokens are single-scan and expire
 * quickly so a leaked URL cannot keep the sampler running.
 *
 * @return string The new token.
 */
function lynbro_image_optimizer_new_scan_token() {
	$token = wp_generate_password( 32, false, false );
	update_option(
		LYNBRO_IMAGE_OPTIMIZER_SCAN_TOKEN_OPTION,
		array(
			'token'   => $token,
			'expires' => time() + 30 * MINUTE_IN_SECONDS,
		),
		false
	);
	return $token;
}

/**
 * Whether the supplied token matches the active, unexpired scan token.
 *
 * @param string $token Candidate token.
 * @return bool
 */
function lynbro_image_optimizer_valid_scan_token( $token ) {
	$token = (string) $token;
	if ( '' === $token ) {
		return false;
	}
	$stored = get_option( LYNBRO_IMAGE_OPTIMIZER_SCAN_TOKEN_OPTION, array() );
	if ( ! is_array( $stored ) || empty( $stored['token'] ) || empty( $stored['expires'] ) ) {
		return false;
	}
	if ( time() > (int) $stored['expires'] ) {
		return false;
	}
	return hash_equals( (string) $stored['token'], $token );
}

/* -------------------------------------------------------------------------
 * Pages to crawl
 * ---------------------------------------------------------------------- */

/**
 * Build the list of front-end URLs to crawl, derived from the where-used table.
 *
 * We prefer pages that actually contain images (object_id from the usage cache),
 * ranked by how many images they use, then fall back to the site's most recent
 * public posts/pages and the front page. The list is capped at the configured
 * maximum so the crawl never hammers the site.
 *
 * @return array<int,array{id:int,url:string,title:string}>
 */
function lynbro_image_optimizer_scan_pages() {
	global $wpdb;

	$max   = (int) lynbro_image_optimizer_get_option( 'device_max_pages', 20 );
	$max   = max( 1, min( 200, $max ) );
	$table = lynbro_image_optimizer_usage_table();

	// Posts that the usage scan found images on, busiest first.
	// $table comes from $wpdb->prefix (never user input); values below are bound.
	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$post_ids = $wpdb->get_col( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom plugin table; direct query is intentional and the table name comes from $wpdb->prefix.
		$wpdb->prepare(
			"SELECT object_id FROM {$table}
			 WHERE object_type = %s AND object_id > 0
			 GROUP BY object_id
			 ORDER BY COUNT(*) DESC
			 LIMIT %d",
			'post',
			$max
		)
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$post_ids = array_map( 'absint', (array) $post_ids );

	$pages = array();

	// Always include the front page first.
	$front_url = home_url( '/' );
	$pages[]   = array(
		'id'    => 0,
		'url'   => $front_url,
		'title' => __( 'Front page', 'lynbro-image-optimizer' ),
	);

	foreach ( $post_ids as $pid ) {
		if ( count( $pages ) >= $max ) {
			break;
		}
		if ( 'publish' !== get_post_status( $pid ) ) {
			continue;
		}
		$url = get_permalink( $pid );
		if ( ! $url ) {
			continue;
		}
		$pages[] = array(
			'id'    => $pid,
			'url'   => $url,
			'title' => get_the_title( $pid ),
		);
	}

	// If the usage cache is empty, fall back to recent public content.
	if ( count( $pages ) < 2 ) {
		$recent = get_posts(
			array(
				'post_type'      => array( 'post', 'page' ),
				'post_status'    => 'publish',
				'posts_per_page' => $max - 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		foreach ( (array) $recent as $pid ) {
			if ( count( $pages ) >= $max ) {
				break;
			}
			$url = get_permalink( $pid );
			if ( $url ) {
				$pages[] = array(
					'id'    => (int) $pid,
					'url'   => $url,
					'title' => get_the_title( $pid ),
				);
			}
		}
	}

	/**
	 * Filter the list of pages the device scan crawls.
	 *
	 * @param array $pages List of { id, url, title }.
	 */
	return apply_filters( 'lynbro_image_optimizer_scan_pages', array_slice( $pages, 0, $max ) );
}

/* -------------------------------------------------------------------------
 * REST API
 * ---------------------------------------------------------------------- */

/**
 * Register the device-scan REST routes.
 *
 * @return void
 */
function lynbro_image_optimizer_register_rest() {
	register_rest_route(
		LYNBRO_IMAGE_OPTIMIZER_REST_NS,
		'/start',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'lynbro_image_optimizer_rest_start',
			'permission_callback' => 'lynbro_image_optimizer_rest_can_manage',
		)
	);

	register_rest_route(
		LYNBRO_IMAGE_OPTIMIZER_REST_NS,
		'/measure',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'lynbro_image_optimizer_rest_measure',
			'permission_callback' => 'lynbro_image_optimizer_rest_can_manage',
		)
	);

	register_rest_route(
		LYNBRO_IMAGE_OPTIMIZER_REST_NS,
		'/results',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => 'lynbro_image_optimizer_rest_results',
			'permission_callback' => 'lynbro_image_optimizer_rest_can_manage',
		)
	);
}
add_action( 'rest_api_init', 'lynbro_image_optimizer_register_rest' );

/**
 * REST permission callback: must be able to manage the plugin.
 *
 * Nonce verification for cookie-authenticated REST requests is handled by core
 * (the X-WP-Nonce header / _wpnonce); here we enforce the capability.
 *
 * @return bool
 */
function lynbro_image_optimizer_rest_can_manage() {
	return lynbro_image_optimizer_user_can_manage();
}

/**
 * REST: start a device scan. Clears prior measurements, mints a token, returns
 * the page list and the breakpoints to crawl.
 *
 * @return WP_REST_Response
 */
function lynbro_image_optimizer_rest_start() {
	lynbro_image_optimizer_device_truncate();
	$token = lynbro_image_optimizer_new_scan_token();

	return rest_ensure_response(
		array(
			'token'       => $token,
			'flag'        => LYNBRO_IMAGE_OPTIMIZER_SCAN_FLAG,
			'pages'       => array_values( lynbro_image_optimizer_scan_pages() ),
			'breakpoints' => lynbro_image_optimizer_breakpoints(),
		)
	);
}

/**
 * The three breakpoints to crawl, as { key, width }.
 *
 * @return array<int,array{key:string,width:int}>
 */
function lynbro_image_optimizer_breakpoints() {
	return array(
		array(
			'key'   => 'desktop',
			'width' => (int) lynbro_image_optimizer_get_option( 'device_desktop_w', 1440 ),
		),
		array(
			'key'   => 'tablet',
			'width' => (int) lynbro_image_optimizer_get_option( 'device_tablet_w', 768 ),
		),
		array(
			'key'   => 'mobile',
			'width' => (int) lynbro_image_optimizer_get_option( 'device_mobile_w', 390 ),
		),
	);
}

/**
 * Resolve an attachment ID from a front-end image URL.
 *
 * Strips any WordPress -WxH size suffix (e.g. photo-1024x683.jpg -> photo.jpg)
 * and a trailing next-gen extension (.webp/.avif), then asks core to map the
 * URL back to its attachment. Returns 0 when the URL is off-site or unknown.
 *
 * @param string $url Image URL as seen on the front end.
 * @return int Attachment ID, or 0.
 */
function lynbro_image_optimizer_url_to_attachment_id( $url ) {
	$url = trim( $url );
	if ( '' === $url ) {
		return 0;
	}
	// Drop a generated next-gen sibling extension so the base file is matched.
	$url = (string) preg_replace( '/\.(webp|avif)$/i', '', $url );
	// Strip an intermediate-size suffix: name-1024x683.jpg -> name.jpg.
	$base = (string) preg_replace( '/-\d+x\d+(\.[a-zA-Z0-9]+)$/', '$1', $url );

	$id = (int) attachment_url_to_postid( $base );
	if ( ! $id && $base !== $url ) {
		// Fall back to the exact (sized) URL in case it was registered directly.
		$id = (int) attachment_url_to_postid( $url );
	}
	return $id > 0 ? $id : 0;
}

/**
 * REST: ingest one page's worth of measurements for one breakpoint.
 *
 * The payload is produced by the front-end measurement script. Every field is
 * validated and bounded; unknown attachment IDs and out-of-range sizes are
 * dropped. When markup carries no ID, the image URL is resolved server-side.
 * No URLs, titles or other PII are stored — only attachment ID and rendered
 * widths.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response
 */
function lynbro_image_optimizer_rest_measure( WP_REST_Request $request ) {
	$token = (string) $request->get_param( 'token' );
	if ( ! lynbro_image_optimizer_valid_scan_token( $token ) ) {
		return rest_ensure_response(
			array(
				'ok'      => false,
				'stored'  => 0,
				'message' => 'invalid-token',
			)
		);
	}

	$breakpoint = sanitize_key( (string) $request->get_param( 'breakpoint' ) );
	if ( ! in_array( $breakpoint, array( 'desktop', 'tablet', 'mobile' ), true ) ) {
		return rest_ensure_response(
			array(
				'ok'      => false,
				'stored'  => 0,
				'message' => 'bad-breakpoint',
			)
		);
	}

	$dpr   = (float) $request->get_param( 'dpr' );
	$dpr   = max( 1.0, min( 4.0, $dpr ) ); // Bound DPR to a sane range.
	$items = $request->get_param( 'items' );
	if ( ! is_array( $items ) ) {
		$items = array();
	}

	// Hard cap the number of items processed per request to avoid abuse.
	$items  = array_slice( $items, 0, 500 );
	$stored = 0;

	foreach ( $items as $item ) {
		if ( ! is_array( $item ) ) {
			continue;
		}
		$att_id = absint( $item['id'] ?? 0 );
		$css_w  = (int) round( (float) ( $item['w'] ?? 0 ) );
		$css_w  = max( 0, min( 10000, $css_w ) ); // Bound CSS px.

		// Many themes render featured/content images without a wp-image-{ID}
		// class (e.g. the post thumbnail). When the front-end script could not
		// determine the ID from markup, fall back to resolving it from the image
		// URL — stripping any -WxH size suffix — so the scan still covers them.
		if ( ! $att_id && ! empty( $item['u'] ) ) {
			$att_id = lynbro_image_optimizer_url_to_attachment_id( (string) $item['u'] );
		}

		if ( ! $att_id || $css_w < 1 ) {
			continue;
		}
		// Validate the attachment exists and is an image before storing anything.
		if ( ! wp_attachment_is_image( $att_id ) ) {
			continue;
		}

		$dpr_w = (int) round( $css_w * $dpr );
		$dpr_w = max( 0, min( 20000, $dpr_w ) );

		lynbro_image_optimizer_device_merge( $att_id, $breakpoint, $css_w, $dpr_w );
		$stored++;
	}

	return rest_ensure_response(
		array(
			'ok'     => true,
			'stored' => $stored,
		)
	);
}

/**
 * REST: a compact results snapshot for the admin UI (counts only).
 *
 * @return WP_REST_Response
 */
function lynbro_image_optimizer_rest_results() {
	global $wpdb;
	$table     = lynbro_image_optimizer_device_table();
	$measured  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table from $wpdb->prefix.
	$summary   = lynbro_image_optimizer_device_summary();

	return rest_ensure_response(
		array(
			'measured'  => $measured,
			'oversized' => (int) $summary['oversized'],
			'waste'     => size_format( (int) $summary['waste_bytes'], 1 ),
		)
	);
}

/* -------------------------------------------------------------------------
 * Recommendation engine
 * ---------------------------------------------------------------------- */

/**
 * Compute the recommendation for one attachment from its device measurements.
 *
 * Optimal stored width = the largest device-px width measured across all three
 * breakpoints (this is the most pixels the image is ever asked to fill on a
 * real screen), capped at the original intrinsic width (we never recommend
 * upscaling). Potential savings are estimated by scaling the current stored
 * bytes by the area ratio (width², since height scales with width at a fixed
 * aspect ratio) — a deliberately conservative, local estimate, no re-encode.
 *
 * @param int $attachment_id Attachment ID.
 * @return array{
 *   measured:bool, stored_w:int, optimal_w:int,
 *   desktop_dpr_w:int, tablet_dpr_w:int, mobile_dpr_w:int,
 *   oversized:bool, current_bytes:int, est_saving:int, ratio:float
 * }|null Null when the image has no usable measurement.
 */
function lynbro_image_optimizer_recommendation( $attachment_id ) {
	$attachment_id = absint( $attachment_id );
	$row           = lynbro_image_optimizer_device_get( $attachment_id );
	if ( null === $row ) {
		return null;
	}

	list( $file_w ) = lynbro_image_optimizer_file_dimensions( $attachment_id );
	$file_w         = (int) $file_w;
	if ( $file_w < 1 ) {
		return null;
	}

	$desktop = (int) ( $row['desktop_dpr_w'] ?? 0 );
	$tablet  = (int) ( $row['tablet_dpr_w'] ?? 0 );
	$mobile  = (int) ( $row['mobile_dpr_w'] ?? 0 );
	$need    = max( $desktop, $tablet, $mobile );

	if ( $need < 1 ) {
		return null;
	}

	// Never recommend a width larger than the original file.
	$optimal = min( $need, $file_w );

	$current_bytes = (int) lynbro_image_optimizer_attachment_bytes( $attachment_id );

	// Estimated saving from shrinking the stored width to optimal. Bytes scale
	// roughly with pixel area; at a fixed aspect ratio area ∝ width².
	$est_saving = 0;
	if ( $optimal < $file_w && $current_bytes > 0 ) {
		$area_ratio = ( $optimal * $optimal ) / ( $file_w * $file_w );
		$est_saving = (int) round( $current_bytes * ( 1 - $area_ratio ) );
		$est_saving = max( 0, $est_saving );
	}

	/**
	 * Filter the oversize threshold (file width ÷ needed width) above which an
	 * image counts as oversized in the device-size report.
	 *
	 * @param float $threshold     Default 1.25 (ship ≥25% more pixels than needed).
	 * @param int   $attachment_id Attachment being evaluated.
	 */
	$threshold = (float) apply_filters( 'lynbro_image_optimizer_device_oversize_threshold', 1.25, $attachment_id );
	$threshold = max( 1.05, $threshold );

	$ratio     = $optimal > 0 ? ( $file_w / $optimal ) : 0.0;
	$oversized = ( $ratio >= $threshold );

	return array(
		'measured'      => true,
		'stored_w'      => $file_w,
		'optimal_w'     => $optimal,
		'desktop_dpr_w' => $desktop,
		'tablet_dpr_w'  => $tablet,
		'mobile_dpr_w'  => $mobile,
		'oversized'     => $oversized,
		'current_bytes' => $current_bytes,
		'est_saving'    => $est_saving,
		'ratio'         => round( $ratio, 2 ),
	);
}

/**
 * Site-wide device-measurement summary for the Statistics tab.
 *
 * @return array{measured:int,oversized:int,waste_bytes:int}
 */
function lynbro_image_optimizer_device_summary() {
	global $wpdb;
	$table = lynbro_image_optimizer_device_table();

	$ids = $wpdb->get_col( "SELECT attachment_id FROM {$table}" ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table from $wpdb->prefix.

	$measured  = 0;
	$oversized = 0;
	$waste     = 0;

	foreach ( (array) $ids as $id ) {
		$rec = lynbro_image_optimizer_recommendation( (int) $id );
		if ( null === $rec ) {
			continue;
		}
		$measured++;
		if ( $rec['oversized'] ) {
			$oversized++;
			$waste += (int) $rec['est_saving'];
		}
	}

	return array(
		'measured'    => $measured,
		'oversized'   => $oversized,
		'waste_bytes' => $waste,
	);
}

/**
 * Attachment IDs flagged oversized by the device measurements (for bulk action).
 *
 * @return int[]
 */
function lynbro_image_optimizer_oversized_attachment_ids() {
	global $wpdb;
	$table = lynbro_image_optimizer_device_table();
	$ids   = $wpdb->get_col( "SELECT attachment_id FROM {$table}" ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table from $wpdb->prefix.

	$out = array();
	foreach ( (array) $ids as $id ) {
		$rec = lynbro_image_optimizer_recommendation( (int) $id );
		if ( null !== $rec && $rec['oversized'] ) {
			$out[] = (int) $id;
		}
	}
	return $out;
}

/* -------------------------------------------------------------------------
 * Right-size action
 * ---------------------------------------------------------------------- */

/**
 * Resize one attachment's stored full-size file down to its optimal width and
 * regenerate the intermediate sizes / srcset so responsive images still cover
 * every breakpoint.
 *
 * The pristine original is always backed up first (so the action is reversible
 * via the existing restore flow). We resize a working copy of the full-size
 * file to the optimal width, then ask WordPress to regenerate its sizes — that
 * rebuild is what keeps srcset/sizes correct for the smaller source.
 *
 * @param int $attachment_id Attachment ID.
 * @return array{status:string,saved:int,message:string}
 */
function lynbro_image_optimizer_rightsize_attachment( $attachment_id ) {
	$attachment_id = absint( $attachment_id );

	$rec = lynbro_image_optimizer_recommendation( $attachment_id );
	if ( null === $rec ) {
		return array(
			'status'  => 'skipped',
			'saved'   => 0,
			'message' => __( 'No measurement for this image yet.', 'lynbro-image-optimizer' ),
		);
	}
	if ( ! $rec['oversized'] ) {
		return array(
			'status'  => 'skipped',
			'saved'   => 0,
			'message' => __( 'Already an appropriate size.', 'lynbro-image-optimizer' ),
		);
	}

	$mime = get_post_mime_type( $attachment_id );
	if ( ! in_array( $mime, lynbro_image_optimizer_supported_mimes(), true ) ) {
		return array(
			'status'  => 'skipped',
			'saved'   => 0,
			'message' => __( 'Unsupported format.', 'lynbro-image-optimizer' ),
		);
	}

	$path = get_attached_file( $attachment_id );
	if ( ! $path || ! file_exists( $path ) ) {
		return array(
			'status'  => 'error',
			'saved'   => 0,
			'message' => __( 'Source file missing.', 'lynbro-image-optimizer' ),
		);
	}

	$caps = lynbro_image_optimizer_capabilities();
	if ( 'none' === $caps['library'] ) {
		return array(
			'status'  => 'error',
			'saved'   => 0,
			'message' => __( 'No image library available on this server.', 'lynbro-image-optimizer' ),
		);
	}

	// Always back up the pristine original so right-sizing is reversible.
	lynbro_image_optimizer_backup_original( $attachment_id, $path );

	$before = (int) lynbro_image_optimizer_attachment_bytes( $attachment_id );

	// A small safety margin above the measured need keeps text/edges crisp.
	/**
	 * Filter the headroom multiplier applied to the optimal width before
	 * right-sizing (e.g. 1.1 keeps 10% extra pixels for safety).
	 *
	 * @param float $headroom      Default 1.1.
	 * @param int   $attachment_id Attachment being right-sized.
	 */
	$headroom  = (float) apply_filters( 'lynbro_image_optimizer_rightsize_headroom', 1.1, $attachment_id );
	$target_w  = (int) ceil( $rec['optimal_w'] * max( 1.0, $headroom ) );
	$target_w  = min( $target_w, $rec['stored_w'] ); // Never upscale.

	if ( $target_w >= $rec['stored_w'] ) {
		return array(
			'status'  => 'skipped',
			'saved'   => 0,
			'message' => __( 'No meaningful reduction available.', 'lynbro-image-optimizer' ),
		);
	}

	$editor = wp_get_image_editor( $path );
	if ( is_wp_error( $editor ) ) {
		return array(
			'status'  => 'error',
			'saved'   => 0,
			'message' => __( 'Could not open the image for resizing.', 'lynbro-image-optimizer' ),
		);
	}

	// Resize the full-size file to the target width (height auto, no crop).
	lynbro_image_optimizer_apply_rotation( $editor );
	$editor->resize( $target_w, null, false );

	// Apply the web-sufficient quality floor for the source format.
	$quality = ( 'image/jpeg' === $mime )
		? (int) lynbro_image_optimizer_get_option( 'quality_jpeg', 82 )
		: 0;
	/**
	 * Filter the effective quality used when right-sizing an image.
	 *
	 * @param int    $quality       Quality (1-100); 0 means "library default".
	 * @param string $mime          Source MIME type.
	 * @param int    $attachment_id Attachment being right-sized.
	 */
	$quality = (int) apply_filters( 'lynbro_image_optimizer_rightsize_quality', $quality, $mime, $attachment_id );
	if ( $quality > 0 ) {
		$editor->set_quality( max( 1, min( 100, $quality ) ) );
	}

	$saved_file = $editor->save( $path, $mime );
	if ( is_wp_error( $saved_file ) ) {
		return array(
			'status'  => 'error',
			'saved'   => 0,
			'message' => __( 'Resizing failed.', 'lynbro-image-optimizer' ),
		);
	}

	// Regenerate intermediate sizes from the now-smaller full-size file so
	// WordPress responsive images (srcset/sizes) stay correct.
	require_once ABSPATH . 'wp-admin/includes/image.php';
	$old_meta = wp_get_attachment_metadata( $attachment_id, true );
	$was_done = lynbro_image_optimizer_is_done( $attachment_id );
	if ( $was_done ) {
		// The files were just encoded at the right quality; the upload hook would compress them once more.
		remove_filter( 'wp_generate_attachment_metadata', 'lynbro_image_optimizer_auto_optimize_on_upload', 20 );
	}
	$meta = wp_generate_attachment_metadata( $attachment_id, $path );
	if ( $was_done ) {
		add_filter( 'wp_generate_attachment_metadata', 'lynbro_image_optimizer_auto_optimize_on_upload', 20, 2 );
	}
	if ( $meta ) {
		// Keep the link to WordPress's own full-size original ("-scaled" uploads).
		if ( is_array( $old_meta ) && ! empty( $old_meta['original_image'] ) && empty( $meta['original_image'] ) ) {
			$meta['original_image'] = $old_meta['original_image'];
		}
		wp_update_attachment_metadata( $attachment_id, $meta );
	}

	// Re-generate next-gen siblings for the new sizes if enabled.
	$options = lynbro_image_optimizer_get_options();
	foreach ( lynbro_image_optimizer_attachment_files( $attachment_id ) as $file ) {
		if ( ! empty( $options['generate_webp'] ) && $caps['webp'] ) {
			lynbro_image_optimizer_generate_nextgen( $file, 'webp', (int) lynbro_image_optimizer_get_option( 'quality_webp', 78 ) );
		}
		if ( ! empty( $options['generate_avif'] ) && $caps['avif'] ) {
			lynbro_image_optimizer_generate_nextgen( $file, 'avif', (int) lynbro_image_optimizer_get_option( 'quality_avif', 52 ) );
		}
	}

	clearstatcache();
	$after = (int) lynbro_image_optimizer_attachment_bytes( $attachment_id );
	$delta = max( 0, $before - $after );

	if ( function_exists( 'lynbro_image_optimizer_stats_flush' ) ) {
		lynbro_image_optimizer_stats_flush();
	}

	return array(
		'status'  => 'rightsized',
		'saved'   => $delta,
		'message' => sprintf(
			/* translators: 1: new width in px, 2: bytes saved (formatted). */
			__( 'Right-sized to %1$dpx — saved %2$s.', 'lynbro-image-optimizer' ),
			$target_w,
			size_format( $delta )
		),
	);
}
