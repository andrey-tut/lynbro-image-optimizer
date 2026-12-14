<?php
/**
 * Options: defaults, getters and sanitization.
 *
 * Single source of truth for the plugin settings array stored under the option
 * name `lynbro_image_optimizer_options`.
 *
 * @package LynbroImageOptimizer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Option name where all settings live (single array).
 */
if ( ! defined( 'LYNBRO_IMAGE_OPTIMIZER_OPTION' ) ) {
	define( 'LYNBRO_IMAGE_OPTIMIZER_OPTION', 'lynbro_image_optimizer_options' );
}

/**
 * Postmeta key holding the per-attachment optimization state (array).
 */
if ( ! defined( 'LYNBRO_IMAGE_OPTIMIZER_META' ) ) {
	define( 'LYNBRO_IMAGE_OPTIMIZER_META', '_lynbro_io_state' );
}

/**
 * Default settings array.
 *
 * @return array<string,mixed>
 */
function lynbro_image_optimizer_default_options() {
	$defaults = array(
		// Compression.
		'compression_level' => 'glossy', // lossless|glossy|lossy.
		'jpeg_quality'      => 82,        // 0-100, used for glossy/lossy JPEG re-encode.
		'keep_original'     => 1,         // Keep a backup of the untouched original.
		'keep_originals_on_uninstall' => 0, // Leave lynbro-io-originals in uploads when the plugin is deleted.

		// Next-gen formats (local only; AVIF requires server support).
		'generate_webp'     => 1,
		'generate_avif'     => 0,         // Off by default — many hosts lack AVIF encoders.
		'webp_quality'      => 80,
		'avif_quality'      => 60,

		// Smart resize on upload.
		'resize_enabled'    => 1,
		'resize_max_width'  => 2560,
		'resize_max_height' => 2560,

		// Delivery of next-gen formats via <picture> rewriting of front-end content.
		'serve_nextgen'     => 1,

		// Lazy-load.
		'lazyload_enabled'  => 1,
		'lazyload_lqip'     => 0,         // Low-quality placeholder (opt-in).

		// Auto-optimize newly uploaded images.
		'auto_optimize'     => 1,

		// Where-used / display-size scanner.
		'scan_enabled'      => 1,
		// Opt-in, non-blocking front-end display-size sampler (admins only).
		'frontend_sampler'  => 0,
		// Flag images whose file is at least this many times larger than the slot.
		'oversize_ratio'    => 2.0,

		// --- Responsive device-size analysis (admin-crawl measurement) ---
		// Viewport widths the hidden-iframe crawl simulates, in CSS px.
		'device_desktop_w'  => 1440,
		'device_tablet_w'   => 768,
		'device_mobile_w'   => 390,
		// Cap on how many front-end pages the device scan loads.
		'device_max_pages'  => 20,

		// "Web-sufficient" quality floors used when right-sizing per format.
		'quality_jpeg'      => 82,
		'quality_webp'      => 78,
		'quality_avif'      => 52,
	);

	/**
	 * Filter default options.
	 *
	 * @param array $defaults Default settings.
	 */
	return apply_filters( 'lynbro_image_optimizer_default_options', $defaults );
}

/**
 * Get all options merged with defaults.
 *
 * @return array<string,mixed>
 */
function lynbro_image_optimizer_get_options() {
	$stored = get_option( LYNBRO_IMAGE_OPTIMIZER_OPTION, array() );
	if ( ! is_array( $stored ) ) {
		$stored = array();
	}
	return wp_parse_args( $stored, lynbro_image_optimizer_default_options() );
}

/**
 * Get a single option value with default fallback.
 *
 * @param string $key     Option key.
 * @param mixed  $default Fallback value.
 * @return mixed
 */
function lynbro_image_optimizer_get_option( $key, $default = '' ) {
	$options = lynbro_image_optimizer_get_options();
	return isset( $options[ $key ] ) ? $options[ $key ] : $default;
}

/**
 * Sanitize the full options array. Used as the Settings API sanitize callback.
 *
 * @param mixed $input Raw input from the settings form.
 * @return array<string,mixed> Clean settings.
 */
function lynbro_image_optimizer_sanitize_options( $input ) {
	$defaults = lynbro_image_optimizer_default_options();
	$clean    = array();

	if ( ! is_array( $input ) ) {
		$input = array();
	}

	// The settings screen has more than one form posting to this option group
	// (the main Settings tab and the AI tab). A hidden `_lio_section` marker tells
	// us which form was submitted so the other section's values are preserved
	// instead of being reset to defaults by absent (unchecked) fields.
	$section = isset( $input['_lio_section'] ) ? sanitize_key( $input['_lio_section'] ) : 'settings';
	if ( 'settings' !== $section ) {
		// Not the core form: keep all current core values untouched and let the
		// section-specific filter (e.g. AI) merge in its own fields.
		$current = lynbro_image_optimizer_get_options();
		/**
		 * Filter the sanitized options before they are saved (section form).
		 *
		 * @param array $clean Current options (to be partly overridden by a section).
		 * @param array $input Raw input.
		 */
		return apply_filters( 'lynbro_image_optimizer_sanitize_options', $current, $input );
	}

	// Compression level (whitelist).
	$allowed_levels            = array( 'lossless', 'glossy', 'lossy' );
	$level                     = isset( $input['compression_level'] ) ? sanitize_key( $input['compression_level'] ) : $defaults['compression_level'];
	$clean['compression_level'] = in_array( $level, $allowed_levels, true ) ? $level : $defaults['compression_level'];

	// Qualities (1-100).
	$clean['jpeg_quality'] = isset( $input['jpeg_quality'] ) ? min( 100, max( 1, absint( $input['jpeg_quality'] ) ) ) : $defaults['jpeg_quality'];
	$clean['webp_quality'] = isset( $input['webp_quality'] ) ? min( 100, max( 1, absint( $input['webp_quality'] ) ) ) : $defaults['webp_quality'];
	$clean['avif_quality'] = isset( $input['avif_quality'] ) ? min( 100, max( 1, absint( $input['avif_quality'] ) ) ) : $defaults['avif_quality'];

	// Booleans.
	$clean['keep_original']    = empty( $input['keep_original'] ) ? 0 : 1;
	$clean['keep_originals_on_uninstall'] = empty( $input['keep_originals_on_uninstall'] ) ? 0 : 1;
	$clean['generate_webp']    = empty( $input['generate_webp'] ) ? 0 : 1;
	$clean['generate_avif']    = empty( $input['generate_avif'] ) ? 0 : 1;
	$clean['resize_enabled']   = empty( $input['resize_enabled'] ) ? 0 : 1;
	$clean['serve_nextgen']    = empty( $input['serve_nextgen'] ) ? 0 : 1;
	$clean['lazyload_enabled'] = empty( $input['lazyload_enabled'] ) ? 0 : 1;
	$clean['lazyload_lqip']    = empty( $input['lazyload_lqip'] ) ? 0 : 1;
	$clean['auto_optimize']    = empty( $input['auto_optimize'] ) ? 0 : 1;
	$clean['scan_enabled']     = empty( $input['scan_enabled'] ) ? 0 : 1;
	$clean['frontend_sampler'] = empty( $input['frontend_sampler'] ) ? 0 : 1;

	// Resize dimensions (px, clamped to a sane range).
	$clean['resize_max_width']  = isset( $input['resize_max_width'] ) ? min( 10000, max( 320, absint( $input['resize_max_width'] ) ) ) : $defaults['resize_max_width'];
	$clean['resize_max_height'] = isset( $input['resize_max_height'] ) ? min( 10000, max( 320, absint( $input['resize_max_height'] ) ) ) : $defaults['resize_max_height'];

	// Oversize ratio (1.2 - 10.0).
	$ratio                   = isset( $input['oversize_ratio'] ) ? (float) $input['oversize_ratio'] : (float) $defaults['oversize_ratio'];
	$clean['oversize_ratio'] = round( min( 10.0, max( 1.2, $ratio ) ), 1 );

	// Device-scan viewport widths (CSS px, clamped to sane ranges).
	$clean['device_desktop_w'] = isset( $input['device_desktop_w'] ) ? min( 3840, max( 1024, absint( $input['device_desktop_w'] ) ) ) : $defaults['device_desktop_w'];
	$clean['device_tablet_w']  = isset( $input['device_tablet_w'] ) ? min( 1280, max( 600, absint( $input['device_tablet_w'] ) ) ) : $defaults['device_tablet_w'];
	$clean['device_mobile_w']  = isset( $input['device_mobile_w'] ) ? min( 600, max( 280, absint( $input['device_mobile_w'] ) ) ) : $defaults['device_mobile_w'];

	// Device-scan page cap (1 - 200).
	$clean['device_max_pages'] = isset( $input['device_max_pages'] ) ? min( 200, max( 1, absint( $input['device_max_pages'] ) ) ) : $defaults['device_max_pages'];

	// Web-sufficient quality floors per format (1-100).
	$clean['quality_jpeg'] = isset( $input['quality_jpeg'] ) ? min( 100, max( 1, absint( $input['quality_jpeg'] ) ) ) : $defaults['quality_jpeg'];
	$clean['quality_webp'] = isset( $input['quality_webp'] ) ? min( 100, max( 1, absint( $input['quality_webp'] ) ) ) : $defaults['quality_webp'];
	$clean['quality_avif'] = isset( $input['quality_avif'] ) ? min( 100, max( 1, absint( $input['quality_avif'] ) ) ) : $defaults['quality_avif'];

	/**
	 * Filter the sanitized options before they are saved.
	 *
	 * @param array $clean Sanitized settings.
	 * @param array $input Raw input.
	 */
	return apply_filters( 'lynbro_image_optimizer_sanitize_options', $clean, $input );
}
