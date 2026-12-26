<?php
/**
 * Fired when the plugin is uninstalled. Clean up all plugin-owned data.
 *
 * Removes options, the per-attachment optimization postmeta, the where-used
 * cache table, scheduled events and the backup/originals directory. User media
 * (the images themselves) is never deleted.
 *
 * @package LynbroImageOptimizer
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

// Options.
// Read before the options go: the owner may have chosen to keep the saved originals.
$lynbro_image_optimizer_opts       = get_option( 'lynbro_image_optimizer_options', array() );
$lynbro_image_optimizer_keep_files = is_array( $lynbro_image_optimizer_opts ) && ! empty( $lynbro_image_optimizer_opts['keep_originals_on_uninstall'] );

delete_option( 'lynbro_image_optimizer_version' );
delete_option( 'lynbro_image_optimizer_fix_cursor' );
delete_option( 'lynbro_image_optimizer_options' );
delete_option( 'lynbro_image_optimizer_db_version' );
delete_option( 'lynbro_image_optimizer_job' );
delete_option( 'lynbro_image_optimizer_activated_at' );
delete_option( 'lynbro_image_optimizer_scan_token' );

// Cached statistics aggregate.
delete_transient( 'lynbro_image_optimizer_stats' );
delete_transient( 'lynbro_io_ai_ready' );

// Per-user "review notice dismissed" meta.
delete_metadata( 'user', 0, 'lynbro_image_optimizer_review_dismissed', '', true );

// Per-attachment optimization state postmeta.
delete_post_meta_by_key( '_lynbro_io_state' );

// Captured "previous alt" postmeta used by the worklist's Revert-alt rollback.
delete_post_meta_by_key( '_lynbro_io_prev_alt' );
delete_post_meta_by_key( '_lynbro_io_failed' );

// Drop the where-used cache table and the device-measurement table.
$lynbro_image_optimizer_table = $wpdb->prefix . 'lynbro_io_usage';
$wpdb->query( "DROP TABLE IF EXISTS {$lynbro_image_optimizer_table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- one-time uninstall cleanup; table name from $wpdb->prefix.
$lynbro_image_optimizer_device_table = $wpdb->prefix . 'lynbro_io_device';
$wpdb->query( "DROP TABLE IF EXISTS {$lynbro_image_optimizer_device_table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- one-time uninstall cleanup; table name from $wpdb->prefix.

// Clear scheduled events.
foreach ( array( 'lynbro_image_optimizer_bulk_event', 'lynbro_image_optimizer_scan_event', 'lynbro_image_optimizer_fix_metadata_event' ) as $lynbro_image_optimizer_event ) {
	$lynbro_image_optimizer_timestamp = wp_next_scheduled( $lynbro_image_optimizer_event );
	if ( $lynbro_image_optimizer_timestamp ) {
		wp_unschedule_event( $lynbro_image_optimizer_timestamp, $lynbro_image_optimizer_event );
	}
}

// Remove the originals/backup directory from uploads.
$lynbro_image_optimizer_uploads = wp_upload_dir();
if ( ! $lynbro_image_optimizer_keep_files && empty( $lynbro_image_optimizer_uploads['error'] ) && ! empty( $lynbro_image_optimizer_uploads['basedir'] ) ) {
	$lynbro_image_optimizer_dir = trailingslashit( $lynbro_image_optimizer_uploads['basedir'] ) . 'lynbro-io-originals';
	if ( is_dir( $lynbro_image_optimizer_dir ) ) {
		// Direct: the files were written by PHP, so PHP can delete them. WP_Filesystem() asks for
		// FTP access where PHP is not the owner of the WordPress files, and the call then ends in a fatal error.
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		$lynbro_image_optimizer_fs = new WP_Filesystem_Direct( null );
		$lynbro_image_optimizer_fs->delete( $lynbro_image_optimizer_dir, true );
	}
}

// Note: generated .webp/.avif siblings are left next to their originals; they are
// harmless static files and removing them all here would require a full media
// crawl on uninstall. They are cleaned per-attachment on delete_attachment.
