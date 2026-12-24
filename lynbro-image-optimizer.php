<?php
/**
 * Plugin Name:       Lynbro Image Optimizer
 * Plugin URI:        https://plugins.lynbro.dk/lynbro-image-optimizer
 * Description:       Local, credit-free image optimization with WebP/AVIF, smart resize, lazy-load and a unique where-used + display-size report. Images are optimized on your own server.
 * Version:           0.8.3
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Lynbro
 * Author URI:        https://lynbro.dk
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       lynbro-image-optimizer
 * Domain Path:       /languages
 *
 * @package LynbroImageOptimizer
 */

defined( 'ABSPATH' ) || exit;

define( 'LYNBRO_IMAGE_OPTIMIZER_VERSION', '0.8.3' );
define( 'LYNBRO_IMAGE_OPTIMIZER_FILE', __FILE__ );
define( 'LYNBRO_IMAGE_OPTIMIZER_DIR', plugin_dir_path( __FILE__ ) );
define( 'LYNBRO_IMAGE_OPTIMIZER_URL', plugin_dir_url( __FILE__ ) );
define( 'LYNBRO_IMAGE_OPTIMIZER_SLUG', 'lynbro-image-optimizer' );

// The shared Lynbro admin shell. Required at file scope, not inside the
// bootstrap below: every vendored copy has to announce itself before
// plugins_loaded priority 1, which is where the newest one is chosen.
require_once LYNBRO_IMAGE_OPTIMIZER_DIR . 'includes/lynbro-core/lynbro-shell.php';

/**
 * Cache-busting version for an asset: the plugin version plus the file's
 * modification time, so updated CSS/JS is never served stale from a browser
 * cache after a change or update.
 *
 * @param string $relative_path Path relative to the plugin root, e.g. 'admin/admin.js'.
 * @return string Version string for wp_enqueue_*.
 */
function lynbro_image_optimizer_asset_ver( $relative_path ) {
	$file  = LYNBRO_IMAGE_OPTIMIZER_DIR . ltrim( $relative_path, '/' );
	$mtime = is_readable( $file ) ? (int) filemtime( $file ) : 0;
	return $mtime ? LYNBRO_IMAGE_OPTIMIZER_VERSION . '.' . $mtime : LYNBRO_IMAGE_OPTIMIZER_VERSION;
}

/*
 * Translations are loaded automatically. Since WordPress 4.6 the bundled .mo
 * files in /languages are loaded just-in-time for plugins hosted on
 * WordPress.org, so no explicit load_plugin_textdomain() call is required
 * (and that function is discouraged by Plugin Check).
 */

/**
 * Activation: seed default options and create the where-used cache table.
 *
 * Settings live in a single option array. Per-attachment optimization state is
 * stored in postmeta. The where-used / display-size report is cached in a
 * dedicated table created here via dbDelta.
 *
 * @param bool $network_wide Whether the plugin is being activated network-wide.
 * @return void
 */
function lynbro_image_optimizer_activate( $network_wide = false ) {
	require_once LYNBRO_IMAGE_OPTIMIZER_DIR . 'includes/options.php';
	require_once LYNBRO_IMAGE_OPTIMIZER_DIR . 'includes/capabilities.php';
	require_once LYNBRO_IMAGE_OPTIMIZER_DIR . 'includes/usage-db.php';
	require_once LYNBRO_IMAGE_OPTIMIZER_DIR . 'includes/onboarding.php';

	// Network activation: every site has its own settings, usage table and
	// media library, so each one is set up — not only the main site.
	if ( $network_wide && is_multisite() ) {
		foreach ( get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		) as $blog_id ) {
			switch_to_blog( $blog_id );
			lynbro_image_optimizer_activate_site( $network_wide );
			restore_current_blog();
		}
		return;
	}
	lynbro_image_optimizer_activate_site( $network_wide );
}
register_activation_hook( __FILE__, 'lynbro_image_optimizer_activate' );

/**
 * Per-site activation: settings row and the where-used table.
 *
 * @param bool $network_wide Whether this runs as part of a network activation.
 * @return void
 */
function lynbro_image_optimizer_activate_site( $network_wide = false ) {
	add_option( 'lynbro_image_optimizer_version', LYNBRO_IMAGE_OPTIMIZER_VERSION );

	if ( false === get_option( LYNBRO_IMAGE_OPTIMIZER_OPTION, false ) ) {
		add_option( LYNBRO_IMAGE_OPTIMIZER_OPTION, lynbro_image_optimizer_default_options() );
	}

	lynbro_image_optimizer_usage_install();

	// Remember the first activation time (delays the review request).
	lynbro_image_optimizer_onboarding_activate( $network_wide );
}

/**
 * A new site on a network where the plugin is network-active gets the same setup.
 *
 * @param WP_Site|int $site New site.
 * @return void
 */
function lynbro_image_optimizer_on_new_site( $site ) {
	if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	if ( ! is_plugin_active_for_network( plugin_basename( __FILE__ ) ) ) {
		return;
	}
	require_once LYNBRO_IMAGE_OPTIMIZER_DIR . 'includes/options.php';
	require_once LYNBRO_IMAGE_OPTIMIZER_DIR . 'includes/capabilities.php';
	require_once LYNBRO_IMAGE_OPTIMIZER_DIR . 'includes/usage-db.php';
	require_once LYNBRO_IMAGE_OPTIMIZER_DIR . 'includes/onboarding.php';
	switch_to_blog( is_object( $site ) ? (int) $site->blog_id : (int) $site );
	lynbro_image_optimizer_activate_site( true );
	restore_current_blog();
}
add_action( 'wp_initialize_site', 'lynbro_image_optimizer_on_new_site', 20 );

/**
 * Deactivation: clear our scheduled cron events; keep user data intact.
 *
 * @return void
 */
function lynbro_image_optimizer_deactivate() {
	foreach ( array( 'lynbro_image_optimizer_bulk_event', 'lynbro_image_optimizer_scan_event', 'lynbro_image_optimizer_fix_metadata_event' ) as $event ) {
		$timestamp = wp_next_scheduled( $event );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, $event );
		}
	}
	// Extension point: clear any additional scheduled cron events here.
}
register_deactivation_hook( __FILE__, 'lynbro_image_optimizer_deactivate' );

/**
 * Bootstrap the plugin: load modules.
 *
 * @return void
 */
function lynbro_image_optimizer_init() {
	// Shared logic.
	require_once LYNBRO_IMAGE_OPTIMIZER_DIR . 'includes/options.php';
	require_once LYNBRO_IMAGE_OPTIMIZER_DIR . 'includes/capabilities.php';
	require_once LYNBRO_IMAGE_OPTIMIZER_DIR . 'includes/usage-db.php';
	require_once LYNBRO_IMAGE_OPTIMIZER_DIR . 'includes/engine.php';
	require_once LYNBRO_IMAGE_OPTIMIZER_DIR . 'includes/optimizer.php';
	require_once LYNBRO_IMAGE_OPTIMIZER_DIR . 'includes/queue.php';
	require_once LYNBRO_IMAGE_OPTIMIZER_DIR . 'includes/scanner.php';
	require_once LYNBRO_IMAGE_OPTIMIZER_DIR . 'includes/delivery.php';
	require_once LYNBRO_IMAGE_OPTIMIZER_DIR . 'includes/lazyload.php';
	require_once LYNBRO_IMAGE_OPTIMIZER_DIR . 'includes/stats.php';
	require_once LYNBRO_IMAGE_OPTIMIZER_DIR . 'includes/cli.php';

	// Responsive device-size analysis: REST endpoints + recommendation engine
	// (needed in both REST and admin contexts) and the front-end measurement
	// bootstrap (gated by a per-scan token, so it is inert for real visitors).
	require_once LYNBRO_IMAGE_OPTIMIZER_DIR . 'includes/device-scan.php';
	require_once LYNBRO_IMAGE_OPTIMIZER_DIR . 'includes/device-measure.php';

	// Opt-in AI module on the WordPress AI Client (WP 7.0+, Settings → Connectors):
	// context-grounded metadata, the "matches reality" check and image
	// generate/edit. It only ever acts on explicit action.
	require_once LYNBRO_IMAGE_OPTIMIZER_DIR . 'includes/ai-options.php';
	require_once LYNBRO_IMAGE_OPTIMIZER_DIR . 'includes/class-lynbro-ai.php';
	require_once LYNBRO_IMAGE_OPTIMIZER_DIR . 'includes/ai-context.php';
	require_once LYNBRO_IMAGE_OPTIMIZER_DIR . 'includes/ai-rest.php';

	// Images worklist: per-image optimize / right-size / restore / revert-alt the
	// browser drives one at a time. Loaded outside is_admin() so the REST routes
	// register on REST requests too.
	require_once LYNBRO_IMAGE_OPTIMIZER_DIR . 'includes/worklist-rest.php';

	// Admin UI + admin-only services.
	if ( is_admin() ) {
		require_once LYNBRO_IMAGE_OPTIMIZER_DIR . 'includes/onboarding.php';
		require_once LYNBRO_IMAGE_OPTIMIZER_DIR . 'includes/feedback.php';
		require_once LYNBRO_IMAGE_OPTIMIZER_DIR . 'includes/tools.php';

		require_once LYNBRO_IMAGE_OPTIMIZER_DIR . 'admin/settings.php';
		require_once LYNBRO_IMAGE_OPTIMIZER_DIR . 'admin/images-page.php';
		require_once LYNBRO_IMAGE_OPTIMIZER_DIR . 'admin/report.php';
		require_once LYNBRO_IMAGE_OPTIMIZER_DIR . 'admin/ai-tab.php';
		require_once LYNBRO_IMAGE_OPTIMIZER_DIR . 'admin/tools-tab.php';
		require_once LYNBRO_IMAGE_OPTIMIZER_DIR . 'admin/bulk.php';
	}

	/**
	 * Extension point: third-party add-ons can hook here to load additional
	 * modules. Core image optimization is fully functional without any of them.
	 */
	do_action( 'lynbro_image_optimizer_loaded' );
}
add_action( 'plugins_loaded', 'lynbro_image_optimizer_init' );
