<?php
/**
 * Where-used cache table: schema, install, and CRUD helpers.
 *
 * The scanner records, for every image attachment, each location it is used in
 * and (where determinable) the displayed/intended size versus the real file
 * size, so the report can flag oversized images. The data is a derived cache —
 * it can always be rebuilt by re-running the scan — so it lives in its own
 * table rather than postmeta to keep queries fast on large media libraries.
 *
 * @package LynbroImageOptimizer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Bumped whenever the table schema changes.
 *
 * v2 adds the per-attachment device-measurement table (lynbro_io_device) that
 * stores the real rendered size of each image on desktop/tablet/mobile.
 */
if ( ! defined( 'LYNBRO_IMAGE_OPTIMIZER_DB_VERSION' ) ) {
	define( 'LYNBRO_IMAGE_OPTIMIZER_DB_VERSION', '2' );
}

/**
 * Fully-qualified usage table name.
 *
 * @return string
 */
function lynbro_image_optimizer_usage_table() {
	global $wpdb;
	return $wpdb->prefix . 'lynbro_io_usage';
}

/**
 * Fully-qualified device-measurement table name.
 *
 * One row per attachment holding the MAX measured rendered size per breakpoint.
 *
 * @return string
 */
function lynbro_image_optimizer_device_table() {
	global $wpdb;
	return $wpdb->prefix . 'lynbro_io_device';
}

/**
 * Create or upgrade the usage cache table via dbDelta.
 *
 * Columns:
 * - attachment_id  the image attachment.
 * - location_type  featured|content|block|meta|widget|customizer|orphan.
 * - object_id      post/term/option id the image is used in (0 for global).
 * - object_type    post|term|option|widget for context.
 * - displayed_w/h  intended display size (0 = unknown).
 * - file_w/h       real intrinsic size of the served file.
 * - oversize_ratio max(file/display) on either axis, ×10 as integer (e.g. 33 = 3.3×).
 * - context        short human label (post title / location).
 *
 * @return void
 */
function lynbro_image_optimizer_usage_install() {
	global $wpdb;

	$table           = lynbro_image_optimizer_usage_table();
	$charset_collate = $wpdb->get_charset_collate();

	$sql = "CREATE TABLE {$table} (
		id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
		attachment_id BIGINT UNSIGNED NOT NULL,
		location_type VARCHAR(20) NOT NULL DEFAULT 'content',
		object_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
		object_type VARCHAR(20) NOT NULL DEFAULT 'post',
		displayed_w INT UNSIGNED NOT NULL DEFAULT 0,
		displayed_h INT UNSIGNED NOT NULL DEFAULT 0,
		file_w INT UNSIGNED NOT NULL DEFAULT 0,
		file_h INT UNSIGNED NOT NULL DEFAULT 0,
		oversize_ratio INT UNSIGNED NOT NULL DEFAULT 0,
		context VARCHAR(255) NOT NULL DEFAULT '',
		updated_at DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
		PRIMARY KEY  (id),
		KEY attachment_id (attachment_id),
		KEY location_type (location_type),
		KEY object (object_type, object_id),
		KEY oversize_ratio (oversize_ratio)
	) {$charset_collate};";

	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	dbDelta( $sql );

	lynbro_image_optimizer_device_install();

	update_option( 'lynbro_image_optimizer_db_version', LYNBRO_IMAGE_OPTIMIZER_DB_VERSION );
}

/**
 * Create or upgrade the device-measurement table via dbDelta.
 *
 * One row per attachment. Stores the MAX measured rendered size across every
 * place the image was found, per breakpoint, in CSS px AND in device px
 * (CSS px × the device pixel ratio captured during the scan). This is the data
 * the recommendation engine uses to compute the optimal stored width.
 *
 * Columns:
 * - attachment_id  the image attachment (unique).
 * - desktop_css_w / desktop_dpr_w  rendered width on desktop (CSS px / device px).
 * - tablet_css_w  / tablet_dpr_w   rendered width on tablet.
 * - mobile_css_w  / mobile_dpr_w   rendered width on mobile.
 * - measured_places  how many distinct (page × breakpoint) hits contributed.
 * - measured_at      timestamp of the most recent measurement.
 *
 * Heights are intentionally not stored: stored-width is what drives the
 * intermediate-size / srcset decision, and width preserves aspect ratio.
 *
 * @return void
 */
function lynbro_image_optimizer_device_install() {
	global $wpdb;

	$table           = lynbro_image_optimizer_device_table();
	$charset_collate = $wpdb->get_charset_collate();

	$sql = "CREATE TABLE {$table} (
		attachment_id BIGINT UNSIGNED NOT NULL,
		desktop_css_w INT UNSIGNED NOT NULL DEFAULT 0,
		desktop_dpr_w INT UNSIGNED NOT NULL DEFAULT 0,
		tablet_css_w INT UNSIGNED NOT NULL DEFAULT 0,
		tablet_dpr_w INT UNSIGNED NOT NULL DEFAULT 0,
		mobile_css_w INT UNSIGNED NOT NULL DEFAULT 0,
		mobile_dpr_w INT UNSIGNED NOT NULL DEFAULT 0,
		measured_places INT UNSIGNED NOT NULL DEFAULT 0,
		measured_at DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
		PRIMARY KEY  (attachment_id)
	) {$charset_collate};";

	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	dbDelta( $sql );
}

/**
 * Ensure the table exists / is current (cheap guard for upgrades).
 *
 * @return void
 */
function lynbro_image_optimizer_maybe_upgrade_db() {
	if ( get_option( 'lynbro_image_optimizer_db_version' ) !== LYNBRO_IMAGE_OPTIMIZER_DB_VERSION ) {
		lynbro_image_optimizer_usage_install();
	}
}
add_action( 'admin_init', 'lynbro_image_optimizer_maybe_upgrade_db' );

/**
 * Delete all cached usage rows for one attachment.
 *
 * @param int $attachment_id Attachment ID.
 * @return void
 */
function lynbro_image_optimizer_usage_clear_attachment( $attachment_id ) {
	global $wpdb;
	$attachment_id = absint( $attachment_id );
	if ( ! $attachment_id ) {
		return;
	}
	$table = lynbro_image_optimizer_usage_table();
	$wpdb->delete( $table, array( 'attachment_id' => $attachment_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}

/**
 * Delete all cached usage rows for one object (post/term/option).
 *
 * @param string $object_type Object type.
 * @param int    $object_id   Object ID.
 * @return void
 */
function lynbro_image_optimizer_usage_clear_object( $object_type, $object_id ) {
	global $wpdb;
	$table = lynbro_image_optimizer_usage_table();
	$wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$table,
		array(
			'object_type' => sanitize_key( $object_type ),
			'object_id'   => absint( $object_id ),
		),
		array( '%s', '%d' )
	);
}

/**
 * Insert a usage record. All values are bound via $wpdb->insert (prepared).
 *
 * @param array<string,mixed> $row Row data.
 * @return void
 */
function lynbro_image_optimizer_usage_insert( array $row ) {
	global $wpdb;

	$data = array(
		'attachment_id'  => absint( $row['attachment_id'] ?? 0 ),
		'location_type'  => sanitize_key( $row['location_type'] ?? 'content' ),
		'object_id'      => absint( $row['object_id'] ?? 0 ),
		'object_type'    => sanitize_key( $row['object_type'] ?? 'post' ),
		'displayed_w'    => absint( $row['displayed_w'] ?? 0 ),
		'displayed_h'    => absint( $row['displayed_h'] ?? 0 ),
		'file_w'         => absint( $row['file_w'] ?? 0 ),
		'file_h'         => absint( $row['file_h'] ?? 0 ),
		'oversize_ratio' => absint( $row['oversize_ratio'] ?? 0 ),
		'context'        => sanitize_text_field( (string) ( $row['context'] ?? '' ) ),
		'updated_at'     => current_time( 'mysql' ),
	);

	if ( ! $data['attachment_id'] ) {
		return;
	}

	$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		lynbro_image_optimizer_usage_table(),
		$data,
		array( '%d', '%s', '%d', '%s', '%d', '%d', '%d', '%d', '%d', '%s', '%s' )
	);
}

/**
 * Empty the whole usage cache (e.g. before a full rescan).
 *
 * @return void
 */
function lynbro_image_optimizer_usage_truncate() {
	global $wpdb;
	$table = lynbro_image_optimizer_usage_table();
	// Table name is built from $wpdb->prefix; safe to interpolate.
	$wpdb->query( "TRUNCATE TABLE {$table}" ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom plugin table; direct query is intentional and the table name comes from $wpdb->prefix.
}

/**
 * Empty the whole device-measurement table (before a fresh device scan).
 *
 * @return void
 */
function lynbro_image_optimizer_device_truncate() {
	global $wpdb;
	$table = lynbro_image_optimizer_device_table();
	$wpdb->query( "TRUNCATE TABLE {$table}" ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom plugin table; direct query is intentional and the table name comes from $wpdb->prefix.
}

/**
 * Merge a single breakpoint measurement into the device table, keeping the MAX.
 *
 * Called once per (attachment × breakpoint) reported by the front-end sampler.
 * The first time an attachment is touched the row is inserted; afterwards the
 * stored width for that breakpoint only ever grows (we keep the largest place an
 * image is rendered, because that is the size we must ship). All values are
 * bounded by the caller; this function uses a prepared upsert.
 *
 * @param int    $attachment_id Attachment ID (already validated).
 * @param string $breakpoint    desktop|tablet|mobile.
 * @param int    $css_w         Rendered width in CSS px.
 * @param int    $dpr_w         Rendered width in device px (CSS px × DPR).
 * @return void
 */
function lynbro_image_optimizer_device_merge( $attachment_id, $breakpoint, $css_w, $dpr_w ) {
	global $wpdb;

	$attachment_id = absint( $attachment_id );
	$css_w         = absint( $css_w );
	$dpr_w         = absint( $dpr_w );

	$allowed = array( 'desktop', 'tablet', 'mobile' );
	if ( ! $attachment_id || ! in_array( $breakpoint, $allowed, true ) ) {
		return;
	}

	$css_col = $breakpoint . '_css_w';
	$dpr_col = $breakpoint . '_dpr_w';
	$table   = lynbro_image_optimizer_device_table();
	$now     = current_time( 'mysql' );

	// Upsert: insert a fresh row, or on duplicate key keep the per-breakpoint MAX,
	// bump the contributing-places counter and refresh the timestamp. Column names
	// come from a strict whitelist above; all values are bound.
	// $table and the $css_col/$dpr_col column names come from a strict internal
	// whitelist (never user input); all data values below are bound via %d/%s.
	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$sql = $wpdb->prepare(
		"INSERT INTO {$table} (attachment_id, {$css_col}, {$dpr_col}, measured_places, measured_at)
		 VALUES (%d, %d, %d, 1, %s)
		 ON DUPLICATE KEY UPDATE
			{$css_col} = GREATEST({$css_col}, VALUES({$css_col})),
			{$dpr_col} = GREATEST({$dpr_col}, VALUES({$dpr_col})),
			measured_places = measured_places + 1,
			measured_at = VALUES(measured_at)",
		$attachment_id,
		$css_w,
		$dpr_w,
		$now
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	$wpdb->query( $sql ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- custom plugin table; direct query is intentional and the table name comes from $wpdb->prefix.
}

/**
 * Fetch the device-measurement row for one attachment.
 *
 * @param int $attachment_id Attachment ID.
 * @return array<string,int>|null Associative row, or null if never measured.
 */
function lynbro_image_optimizer_device_get( $attachment_id ) {
	global $wpdb;
	$attachment_id = absint( $attachment_id );
	if ( ! $attachment_id ) {
		return null;
	}
	$table = lynbro_image_optimizer_device_table();
	$row   = $wpdb->get_row( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom plugin table; direct query is intentional and the table name comes from $wpdb->prefix.
		$wpdb->prepare(
			"SELECT * FROM {$table} WHERE attachment_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table from $wpdb->prefix.
			$attachment_id
		),
		ARRAY_A
	);
	return is_array( $row ) ? array_map( 'intval', $row ) : null;
}
