<?php
/**
 * Bulk optimization page + AJAX batch handlers.
 *
 * The page shows progress and start/stop controls. The heavy lifting runs one
 * small batch per AJAX request (and a WP-Cron fallback in the queue) so the
 * library is never processed in a single blocking request.
 *
 * Every AJAX handler checks the capability and a nonce.
 *
 * @package LynbroImageOptimizer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Render the bulk page.
 *
 * @return void
 */
function lynbro_image_optimizer_render_bulk_page() {
	if ( ! lynbro_image_optimizer_user_can_manage() ) {
		wp_die( esc_html__( 'You do not have permission to access this page.', 'lynbro-image-optimizer' ) );
	}

	$progress = lynbro_image_optimizer_progress();
	?>
	<div class="wrap lynbro-io">
		<h1><?php esc_html_e( 'Bulk Optimization', 'lynbro-image-optimizer' ); ?></h1>
		<p class="description"><?php esc_html_e( 'Optimize your whole media library in the background, in small batches, with no per-image limits.', 'lynbro-image-optimizer' ); ?></p>

		<div class="lynbro-io-bulk" data-status="<?php echo esc_attr( $progress['status'] ); ?>">
			<p>
				<button type="button" class="button button-primary" id="lio-start-optimize" data-kind="optimize"><?php esc_html_e( 'Optimize all images', 'lynbro-image-optimizer' ); ?></button>
				<button type="button" class="button" id="lio-start-scan" data-kind="scan"><?php esc_html_e( 'Scan image usage', 'lynbro-image-optimizer' ); ?></button>
				<button type="button" class="button" id="lio-start-rightsize" data-kind="rightsize"><?php esc_html_e( 'Right-size all oversized', 'lynbro-image-optimizer' ); ?></button>
			</p>
			<p class="description"><?php esc_html_e( 'Right-sizing resizes every image flagged oversized by the device scan to its optimal width. Originals are backed up first, so it is reversible.', 'lynbro-image-optimizer' ); ?></p>

			<div class="lio-progress-wrap">
				<div class="lio-progress-bar"><span id="lio-progress-fill" style="width:<?php echo esc_attr( $progress['percent'] ); ?>%"></span></div>
				<p id="lio-progress-text">
					<?php
					printf(
						/* translators: 1: processed count, 2: total count. */
						esc_html__( '%1$d of %2$d processed.', 'lynbro-image-optimizer' ),
						(int) $progress['processed'],
						(int) $progress['total']
					);
					?>
				</p>
			</div>
		</div>
	</div>
	<?php
}

/**
 * Verify capability + nonce for AJAX, dying with a JSON error otherwise.
 *
 * @return void
 */
function lynbro_image_optimizer_ajax_guard() {
	if ( ! lynbro_image_optimizer_user_can_manage() ) {
		wp_send_json_error( array( 'message' => __( 'Permission denied.', 'lynbro-image-optimizer' ) ), 403 );
	}
	if ( ! check_ajax_referer( 'lynbro_image_optimizer_bulk', 'nonce', false ) ) {
		wp_send_json_error( array( 'message' => __( 'Invalid request. Please reload the page.', 'lynbro-image-optimizer' ) ), 400 );
	}
}

/**
 * AJAX: start a bulk job.
 *
 * @return void
 */
function lynbro_image_optimizer_ajax_start() {
	lynbro_image_optimizer_ajax_guard();

	// Nonce + capability are verified above in lynbro_image_optimizer_ajax_guard().
	// phpcs:ignore WordPress.Security.NonceVerification.Missing
	$kind = isset( $_POST['kind'] ) ? sanitize_key( wp_unslash( $_POST['kind'] ) ) : 'optimize';
	lynbro_image_optimizer_start_job( $kind );
	wp_send_json_success( lynbro_image_optimizer_progress() );
}
add_action( 'wp_ajax_lynbro_image_optimizer_start', 'lynbro_image_optimizer_ajax_start' );

/**
 * AJAX: process one batch and return progress.
 *
 * @return void
 */
function lynbro_image_optimizer_ajax_step() {
	lynbro_image_optimizer_ajax_guard();

	lynbro_image_optimizer_process_batch();
	wp_send_json_success( lynbro_image_optimizer_progress() );
}
add_action( 'wp_ajax_lynbro_image_optimizer_step', 'lynbro_image_optimizer_ajax_step' );

/**
 * AJAX: progress snapshot (polling without doing work).
 *
 * @return void
 */
function lynbro_image_optimizer_ajax_progress() {
	lynbro_image_optimizer_ajax_guard();
	wp_send_json_success( lynbro_image_optimizer_progress() );
}
add_action( 'wp_ajax_lynbro_image_optimizer_progress', 'lynbro_image_optimizer_ajax_progress' );

/**
 * AJAX: right-size a single image to its measured optimal width.
 *
 * Used by the per-row "Resize to optimal" button on the Device sizes report.
 * Capability + nonce are enforced via the shared guard; the attachment ID is
 * validated inside the right-size routine.
 *
 * @return void
 */
function lynbro_image_optimizer_ajax_rightsize_one() {
	lynbro_image_optimizer_ajax_guard();

	// Nonce + capability are verified above in lynbro_image_optimizer_ajax_guard().
	// phpcs:ignore WordPress.Security.NonceVerification.Missing
	$attachment_id = isset( $_POST['attachment_id'] ) ? absint( wp_unslash( $_POST['attachment_id'] ) ) : 0;
	if ( ! $attachment_id ) {
		wp_send_json_error( array( 'message' => __( 'Missing image.', 'lynbro-image-optimizer' ) ), 400 );
	}

	$result = lynbro_image_optimizer_rightsize_attachment( $attachment_id );
	if ( 'error' === ( $result['status'] ?? '' ) ) {
		wp_send_json_error( array( 'message' => $result['message'] ), 400 );
	}
	wp_send_json_success( $result );
}
add_action( 'wp_ajax_lynbro_image_optimizer_rightsize', 'lynbro_image_optimizer_ajax_rightsize_one' );
