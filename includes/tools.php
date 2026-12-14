<?php
/**
 * Tools: settings import/export (JSON) and maintenance actions.
 *
 * Every action requires the management capability and a valid nonce, sanitizes
 * its input and escapes its output. The bulk-style actions (restore originals,
 * regenerate next-gen) are dispatched to the existing batched queue so they
 * never run as one blocking request.
 *
 * @package LynbroImageOptimizer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Handle the JSON settings export (admin-post action).
 *
 * @return void
 */
function lynbro_image_optimizer_export_settings() {
	if ( ! current_user_can( lynbro_image_optimizer_manage_cap() ) ) {
		wp_die( esc_html__( 'You do not have permission to access this page.', 'lynbro-image-optimizer' ) );
	}
	check_admin_referer( 'lynbro_image_optimizer_export_settings' );

	$payload = array(
		'plugin'   => 'lynbro-image-optimizer',
		'version'  => LYNBRO_IMAGE_OPTIMIZER_VERSION,
		'exported' => gmdate( 'c' ),
		'settings' => lynbro_image_optimizer_get_options(),
	);

	$json = wp_json_encode( $payload, JSON_PRETTY_PRINT );

	nocache_headers();
	header( 'Content-Type: application/json; charset=utf-8' );
	header( 'Content-Disposition: attachment; filename="lynbro-image-optimizer-settings-' . gmdate( 'Y-m-d' ) . '.json"' );
	echo $json; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON download payload.
	exit;
}
add_action( 'admin_post_lynbro_image_optimizer_export_settings', 'lynbro_image_optimizer_export_settings' );

/**
 * Handle the JSON settings import (admin-post action).
 *
 * @return void
 */
function lynbro_image_optimizer_import_settings() {
	if ( ! current_user_can( lynbro_image_optimizer_manage_cap() ) ) {
		wp_die( esc_html__( 'You do not have permission to access this page.', 'lynbro-image-optimizer' ) );
	}
	check_admin_referer( 'lynbro_image_optimizer_import_settings' );

	$redirect = lynbro_image_optimizer_tools_redirect();

	if ( empty( $_FILES['lynbro_io_import_file']['tmp_name'] ) || ! is_uploaded_file( sanitize_text_field( wp_unslash( $_FILES['lynbro_io_import_file']['tmp_name'] ) ) ) ) {
		wp_safe_redirect( add_query_arg( 'lynbro_io_import', 'nofile', $redirect ) );
		exit;
	}

	$file  = $_FILES['lynbro_io_import_file']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- individual members sanitized below.
	// Extension only: wp_check_filetype() knows no .json (it is not an allowed upload
	// type), so it refused every export file. The content is validated below.
	$name = sanitize_file_name( wp_unslash( $file['name'] ) );
	if ( 'json' !== strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) ) ) {
		wp_safe_redirect( add_query_arg( 'lynbro_io_import', 'badtype', $redirect ) );
		exit;
	}

	$contents = file_get_contents( sanitize_text_field( wp_unslash( $file['tmp_name'] ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a freshly uploaded local temp file.
	$data     = json_decode( (string) $contents, true );

	if ( ! is_array( $data ) || empty( $data['settings'] ) || ! is_array( $data['settings'] ) ) {
		wp_safe_redirect( add_query_arg( 'lynbro_io_import', 'invalid', $redirect ) );
		exit;
	}

	// Run the import through the same sanitize routine as the settings form.
	$clean = lynbro_image_optimizer_sanitize_options( $data['settings'] );
	update_option( LYNBRO_IMAGE_OPTIMIZER_OPTION, $clean );

	wp_safe_redirect( add_query_arg( 'lynbro_io_import', 'ok', $redirect ) );
	exit;
}
add_action( 'admin_post_lynbro_image_optimizer_import_settings', 'lynbro_image_optimizer_import_settings' );

/**
 * Handle the maintenance actions (admin-post action).
 *
 * Supported actions (read from `lynbro_io_tool`):
 *  - restore_all     : queue a restore-originals job.
 *  - regen_nextgen   : queue a re-optimization (force) job that regenerates WebP/AVIF.
 *  - clear_data      : wipe optimization state + usage cache (does not touch files).
 *
 * @return void
 */
function lynbro_image_optimizer_run_tool() {
	if ( ! current_user_can( lynbro_image_optimizer_manage_cap() ) ) {
		wp_die( esc_html__( 'You do not have permission to access this page.', 'lynbro-image-optimizer' ) );
	}
	check_admin_referer( 'lynbro_image_optimizer_tool' );

	$redirect = lynbro_image_optimizer_tools_redirect();
	$tool     = isset( $_POST['lynbro_io_tool'] ) ? sanitize_key( wp_unslash( $_POST['lynbro_io_tool'] ) ) : '';

	switch ( $tool ) {
		case 'restore_all':
			lynbro_image_optimizer_start_job( 'restore' );
			$status = 'restore_started';
			break;

		case 'regen_nextgen':
			lynbro_image_optimizer_start_job( 'reoptimize' );
			$status = 'regen_started';
			break;

		case 'clear_data':
			lynbro_image_optimizer_clear_all_data();
			$status = 'cleared';
			break;

		default:
			$status = 'unknown';
			break;
	}

	wp_safe_redirect( add_query_arg( 'lynbro_io_tool_done', $status, $redirect ) );
	exit;
}
add_action( 'admin_post_lynbro_image_optimizer_tool', 'lynbro_image_optimizer_run_tool' );

/**
 * Wipe all optimization state + the where-used cache. Files are left in place.
 *
 * @return void
 */
function lynbro_image_optimizer_clear_all_data() {
	delete_post_meta_by_key( LYNBRO_IMAGE_OPTIMIZER_META );
	lynbro_image_optimizer_usage_truncate();
	if ( function_exists( 'lynbro_image_optimizer_stats_flush' ) ) {
		lynbro_image_optimizer_stats_flush();
	}
}

/**
 * The Tools-tab redirect URL (the single settings page).
 *
 * @return string
 */
function lynbro_image_optimizer_tools_redirect() {
	return add_query_arg(
		array( 'page' => 'lynbro-image-optimizer-tools' ),
		admin_url( 'admin.php' )
	);
}

/**
 * Show a message on our Tools page after an import / tool action.
 *
 * @return void
 */
function lynbro_image_optimizer_tools_notice() {
	$messages = array();

	if ( ! empty( $_GET['lynbro_io_import'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only status flag.
		$status   = sanitize_key( wp_unslash( $_GET['lynbro_io_import'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$map      = array(
			'ok'      => array( 'success', __( 'Settings imported successfully.', 'lynbro-image-optimizer' ) ),
			'nofile'  => array( 'error', __( 'No file was uploaded.', 'lynbro-image-optimizer' ) ),
			'badtype' => array( 'error', __( 'Please upload a .json settings file.', 'lynbro-image-optimizer' ) ),
			'invalid' => array( 'error', __( 'The file does not contain valid Lynbro Image Optimizer settings.', 'lynbro-image-optimizer' ) ),
		);
		if ( isset( $map[ $status ] ) ) {
			$messages[] = $map[ $status ];
		}
	}

	if ( ! empty( $_GET['lynbro_io_tool_done'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only status flag.
		$status = sanitize_key( wp_unslash( $_GET['lynbro_io_tool_done'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$map    = array(
			'restore_started' => array( 'success', __( 'Restoring originals in the background. Open Bulk to watch progress.', 'lynbro-image-optimizer' ) ),
			'regen_started'   => array( 'success', __( 'Regenerating WebP/AVIF in the background. Open Bulk to watch progress.', 'lynbro-image-optimizer' ) ),
			'cleared'         => array( 'success', __( 'Optimization data cleared. Your images and settings were not changed.', 'lynbro-image-optimizer' ) ),
		);
		if ( isset( $map[ $status ] ) ) {
			$messages[] = $map[ $status ];
		}
	}

	foreach ( $messages as $msg ) {
		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $msg[0] ),
			esc_html( $msg[1] )
		);
	}
}
add_action( 'lynbro_image_optimizer_page_notices', 'lynbro_image_optimizer_tools_notice' );

/**
 * Collect server diagnostics for the Tools tab (read-only).
 *
 * @return array<int,array{0:string,1:string}> Ordered label => value pairs.
 */
function lynbro_image_optimizer_diagnostics() {
	$caps = lynbro_image_optimizer_capabilities();

	$engine = 'none';
	if ( 'imagick' === $caps['library'] ) {
		$engine = 'Imagick';
	} elseif ( 'gd' === $caps['library'] ) {
		$engine = 'GD';
	}

	$yes = __( 'Yes', 'lynbro-image-optimizer' );
	$no  = __( 'No', 'lynbro-image-optimizer' );

	return array(
		array( __( 'PHP version', 'lynbro-image-optimizer' ), PHP_VERSION ),
		array( __( 'Image engine', 'lynbro-image-optimizer' ), 'none' === $engine ? __( 'None (GD/Imagick missing)', 'lynbro-image-optimizer' ) : $engine ),
		array( __( 'WebP encoding', 'lynbro-image-optimizer' ), $caps['webp'] ? $yes : $no ),
		array( __( 'AVIF encoding', 'lynbro-image-optimizer' ), $caps['avif'] ? $yes : $no ),
		array( __( 'Max upload size', 'lynbro-image-optimizer' ), size_format( wp_max_upload_size() ) ),
		array( __( 'PHP memory limit', 'lynbro-image-optimizer' ), (string) ini_get( 'memory_limit' ) ),
		array( __( 'Media offload plugin', 'lynbro-image-optimizer' ), '' !== lynbro_image_optimizer_offload_plugin() ? lynbro_image_optimizer_offload_plugin() : __( 'None', 'lynbro-image-optimizer' ) ),
	);
}

/**
 * The active media-offload plugin, if any (files moved to S3, Google Cloud, …).
 *
 * The optimizer writes WebP/AVIF copies next to the local file and the front end
 * serves them only when they exist on local disk, so an offload plugin that
 * moves or deletes the local files leaves next-gen delivery without files.
 *
 * @return string Plugin name, or '' when none of the known ones is active.
 */
function lynbro_image_optimizer_offload_plugin() {
	$known  = array(
		'amazon-s3-and-cloudfront'     => 'WP Offload Media',
		'amazon-s3-and-cloudfront-pro' => 'WP Offload Media',
		'ilab-media-tools'             => 'Media Cloud',
		'ilab-media-tools-premium'     => 'Media Cloud',
		'wp-stateless'                 => 'WP-Stateless',
		'advanced-media-offloader'     => 'Advanced Media Offloader',
	);
	$active = (array) get_option( 'active_plugins', array() );
	if ( is_multisite() ) {
		$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
	}
	foreach ( $active as $basename ) {
		$folder = strtok( (string) $basename, '/' );
		if ( isset( $known[ $folder ] ) ) {
			return $known[ $folder ];
		}
	}
	return '';
}

/**
 * On our own screens: say what an offload plugin means for WebP/AVIF delivery.
 *
 * @return void
 */
function lynbro_image_optimizer_offload_notice() {
	$name = lynbro_image_optimizer_offload_plugin();
	if ( '' === $name ) {
		return;
	}
	echo '<div class="notice notice-warning inline"><p>';
	printf(
		/* translators: %s: name of a media offload plugin, e.g. WP Offload Media. */
		esc_html__( '%1$s is active. Compression works as usual, but the WebP and AVIF copies are written next to the files on this server and served only while those local files exist. If %1$s removes local copies after upload, keep that option off or switch off "Serve next-gen" under Settings, so no page points at a missing file.', 'lynbro-image-optimizer' ),
		esc_html( $name )
	);
	echo '</p></div>';
}
add_action( 'lynbro_image_optimizer_page_notices', 'lynbro_image_optimizer_offload_notice' );
