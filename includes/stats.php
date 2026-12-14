<?php
/**
 * Local optimization statistics (privacy-first, no external calls).
 *
 * Aggregates the per-attachment optimization state stored in postmeta
 * (`_lynbro_io_state`) and the where-used cache table into a small dashboard:
 * how many images were optimized, original vs optimized size, space saved,
 * WebP/AVIF counts and how many oversized images were found.
 *
 * Everything is read straight from the local database — nothing is sent
 * anywhere. The aggregate is cached briefly in a transient so the Statistics
 * tab stays fast on large media libraries.
 *
 * @package LynbroImageOptimizer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Transient key for the cached aggregate.
 */
if ( ! defined( 'LYNBRO_IMAGE_OPTIMIZER_STATS_CACHE' ) ) {
	define( 'LYNBRO_IMAGE_OPTIMIZER_STATS_CACHE', 'lynbro_image_optimizer_stats' );
}

/**
 * Build (and cache) the local optimization aggregate.
 *
 * @param bool $force Bypass the cache and recompute.
 * @return array<string,int> {
 *     @type int $optimized      Number of attachments optimized.
 *     @type int $size_before    Total original bytes (sum of size_before).
 *     @type int $size_after     Total optimized bytes (sum of size_after).
 *     @type int $saved          Total bytes saved.
 *     @type int $webp           Number of WebP files generated.
 *     @type int $avif           Number of AVIF files generated.
 *     @type int $images_total   Total image attachments in the library.
 *     @type int $oversized      Distinct oversized images found by the scanner.
 *     @type int $orphan         Distinct possibly-unused images found.
 * }
 */
function lynbro_image_optimizer_stats_aggregate( $force = false ) {
	if ( ! $force ) {
		$cached = get_transient( LYNBRO_IMAGE_OPTIMIZER_STATS_CACHE );
		if ( is_array( $cached ) ) {
			return $cached;
		}
	}

	global $wpdb;

	$agg = array(
		'optimized'    => 0,
		'size_before'  => 0,
		'size_after'   => 0,
		'saved'        => 0,
		'webp'         => 0,
		'avif'         => 0,
		'images_total' => 0,
		'oversized'    => 0,
		'orphan'       => 0,
		'nextgen'      => 0,
		'backups'      => 0,
	);

	// Per-attachment optimization state lives in serialized postmeta. We pull the
	// rows in pages and unserialize in PHP (the values we need are nested in an
	// array, so a SQL SUM is not possible).
	$meta_key = LYNBRO_IMAGE_OPTIMIZER_META;
	$batch    = 2000;
	$offset   = 0;
	do {
		$rows = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom plugin table; direct query is intentional and the table name comes from $wpdb->prefix.
			$wpdb->prepare(
				"SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s LIMIT %d OFFSET %d",
				$meta_key,
				$batch,
				$offset
			)
		);
		foreach ( (array) $rows as $raw ) {
			$state = maybe_unserialize( $raw );
			if ( ! is_array( $state ) || empty( $state['optimized'] ) ) {
				continue;
			}
			$agg['optimized']   += 1;
			$agg['size_before'] += isset( $state['size_before'] ) ? (int) $state['size_before'] : 0;
			$agg['size_after']  += isset( $state['size_after'] ) ? (int) $state['size_after'] : 0;
			$agg['saved']       += isset( $state['saved'] ) ? (int) $state['saved'] : 0;
			$agg['webp']        += isset( $state['webp'] ) ? (int) $state['webp'] : 0;
			$agg['avif']        += isset( $state['avif'] ) ? (int) $state['avif'] : 0;
			$agg['nextgen']     += isset( $state['nextgen'] ) ? (int) $state['nextgen'] : 0;
		}
		$count   = count( (array) $rows );
		$offset += $batch;
	} while ( $count === $batch );

	// Disk taken by the saved originals (one flat folder).
	$backup_dir = lynbro_image_optimizer_backup_dir();
	if ( '' !== $backup_dir && is_dir( $backup_dir ) ) {
		foreach ( (array) glob( $backup_dir . '*' ) as $backup_file ) {
			if ( is_file( $backup_file ) && 'index.php' !== basename( $backup_file ) && '.htaccess' !== basename( $backup_file ) ) {
				$agg['backups'] += (int) filesize( $backup_file );
			}
		}
	}

	// Total image attachments in the library.
	$agg['images_total'] = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom plugin table; direct query is intentional and the table name comes from $wpdb->prefix.
		"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type LIKE 'image/%'"
	);

	// Oversized / orphan counts from the where-used cache (distinct attachments).
	$table     = lynbro_image_optimizer_usage_table();
	$threshold = (int) round( (float) lynbro_image_optimizer_get_option( 'oversize_ratio', 2.0 ) * 10 );

	$agg['oversized'] = (int) $wpdb->get_var( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom plugin table; direct query is intentional and the table name comes from $wpdb->prefix.
		$wpdb->prepare(
			"SELECT COUNT(DISTINCT attachment_id) FROM {$table} WHERE oversize_ratio >= %d AND location_type <> %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table from $wpdb->prefix.
			$threshold,
			'orphan'
		)
	);
	$agg['orphan'] = (int) $wpdb->get_var( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom plugin table; direct query is intentional and the table name comes from $wpdb->prefix.
		$wpdb->prepare(
			"SELECT COUNT(DISTINCT attachment_id) FROM {$table} WHERE location_type = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table from $wpdb->prefix.
			'orphan'
		)
	);

	set_transient( LYNBRO_IMAGE_OPTIMIZER_STATS_CACHE, $agg, 5 * MINUTE_IN_SECONDS );

	return $agg;
}

/**
 * Invalidate the cached statistics aggregate.
 *
 * @return void
 */
function lynbro_image_optimizer_stats_flush() {
	delete_transient( LYNBRO_IMAGE_OPTIMIZER_STATS_CACHE );
}
