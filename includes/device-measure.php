<?php
/**
 * Front-end measurement bootstrap for the device-size scan.
 *
 * When a front-end page is loaded *inside the admin crawl* — identified by the
 * scan flag + a valid per-scan token in the query string, AND only for a
 * logged-in user who can manage the plugin — this enqueues a tiny script that
 * measures how large every image renders and posts the result back to the REST
 * endpoint. For ordinary visitors nothing is enqueued and the page is untouched.
 *
 * The script never activates for real traffic: it requires the secret token,
 * which only the admin crawl knows, plus an authenticated, capable user.
 *
 * @package LynbroImageOptimizer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Whether the current front-end request is a legitimate device-scan crawl.
 *
 * @return bool
 */
function lynbro_image_optimizer_is_scan_request() {
	if ( is_admin() ) {
		return false;
	}
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- token + capability are the auth here; the token IS the secret.
	if ( empty( $_GET[ LYNBRO_IMAGE_OPTIMIZER_SCAN_FLAG ] ) ) {
		return false;
	}
	$token = isset( $_GET['lio_token'] ) ? sanitize_text_field( wp_unslash( $_GET['lio_token'] ) ) : '';
	$bp    = isset( $_GET['lio_bp'] ) ? sanitize_key( wp_unslash( $_GET['lio_bp'] ) ) : '';
	// phpcs:enable WordPress.Security.NonceVerification.Recommended

	if ( ! in_array( $bp, array( 'desktop', 'tablet', 'mobile' ), true ) ) {
		return false;
	}
	// Must be an authenticated user who can manage the plugin.
	if ( ! is_user_logged_in() || ! lynbro_image_optimizer_user_can_manage() ) {
		return false;
	}
	return lynbro_image_optimizer_valid_scan_token( $token );
}

/**
 * Enqueue the measurement script on a valid scan request.
 *
 * @return void
 */
function lynbro_image_optimizer_enqueue_measure() {
	if ( ! lynbro_image_optimizer_is_scan_request() ) {
		return;
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- validated in lynbro_image_optimizer_is_scan_request().
	$bp    = sanitize_key( wp_unslash( $_GET['lio_bp'] ?? '' ) );
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- validated above.
	$token = sanitize_text_field( wp_unslash( $_GET['lio_token'] ?? '' ) );

	wp_enqueue_script(
		'lynbro-image-optimizer-measure',
		LYNBRO_IMAGE_OPTIMIZER_URL . 'public/measure.js',
		array(),
		lynbro_image_optimizer_asset_ver( 'public/measure.js' ),
		true
	);

	wp_localize_script(
		'lynbro-image-optimizer-measure',
		'lynbroImageOptimizerMeasure',
		array(
			'restUrl'    => esc_url_raw( rest_url( LYNBRO_IMAGE_OPTIMIZER_REST_NS . '/measure' ) ),
			'restNonce'  => wp_create_nonce( 'wp_rest' ),
			'token'      => $token,
			'breakpoint' => $bp,
			'uploadsUrl' => wp_get_upload_dir()['baseurl'],
		)
	);
}
add_action( 'wp_enqueue_scripts', 'lynbro_image_optimizer_enqueue_measure', 99 );

/**
 * Prevent search engines and full-page caches from treating a scan request as a
 * normal page view: send a noindex header and a private cache directive.
 *
 * @return void
 */
function lynbro_image_optimizer_scan_headers() {
	if ( ! lynbro_image_optimizer_is_scan_request() ) {
		return;
	}
	if ( ! headers_sent() ) {
		header( 'X-Robots-Tag: noindex, nofollow', true );
		nocache_headers();
	}
}
add_action( 'template_redirect', 'lynbro_image_optimizer_scan_headers', 1 );
