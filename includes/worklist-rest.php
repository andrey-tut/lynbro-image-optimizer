<?php
/**
 * REST API for the Images worklist — the batch hub on the Images page.
 *
 * The worklist drives every action ONE IMAGE AT A TIME from the browser, calling
 * these per-image endpoints in turn. Each returns a compact, escaped before/after
 * payload the UI shows inline (size, dimensions or alt text), and every action is
 * reversible:
 *   - /worklist/optimize    → recompress + resize + next-gen for one attachment.
 *   - /worklist/rightsize   → shrink one oversized attachment to its optimal width.
 *   - /worklist/restore     → roll the original file back from the backup.
 *   - /worklist/revert-alt  → restore the alt text captured before an AI apply.
 *
 * Every route is protected by the plugin management capability AND the standard
 * wp_rest nonce (verified in the permission callback). All output is escaped; all
 * IDs are validated; nothing trusts the client beyond an attachment ID.
 *
 * @package LynbroImageOptimizer
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'LYNBRO_IMAGE_OPTIMIZER_REST_NS' ) ) {
	define( 'LYNBRO_IMAGE_OPTIMIZER_REST_NS', 'lynbro-image-optimizer/v1' );
}

/**
 * Postmeta key holding the alt text as it was BEFORE an AI metadata apply, so the
 * worklist can offer a one-click "Revert alt".
 */
if ( ! defined( 'LYNBRO_IMAGE_OPTIMIZER_PREV_ALT_META' ) ) {
	define( 'LYNBRO_IMAGE_OPTIMIZER_PREV_ALT_META', '_lynbro_io_prev_alt' );
}

/**
 * Register the worklist REST routes.
 *
 * @return void
 */
function lynbro_image_optimizer_worklist_register_rest() {
	$ns   = LYNBRO_IMAGE_OPTIMIZER_REST_NS;
	$args = array(
		'attachment_id' => array(
			'type'     => 'integer',
			'required' => true,
		),
	);

	register_rest_route(
		$ns,
		'/worklist/optimize',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'lynbro_image_optimizer_worklist_rest_optimize',
			'permission_callback' => 'lynbro_image_optimizer_worklist_can_manage',
			'args'                => $args,
		)
	);

	register_rest_route(
		$ns,
		'/worklist/rightsize',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'lynbro_image_optimizer_worklist_rest_rightsize',
			'permission_callback' => 'lynbro_image_optimizer_worklist_can_manage',
			'args'                => $args,
		)
	);

	register_rest_route(
		$ns,
		'/worklist/restore',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'lynbro_image_optimizer_worklist_rest_restore',
			'permission_callback' => 'lynbro_image_optimizer_worklist_can_manage',
			'args'                => $args,
		)
	);

	register_rest_route(
		$ns,
		'/worklist/revert-alt',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'lynbro_image_optimizer_worklist_rest_revert_alt',
			'permission_callback' => 'lynbro_image_optimizer_worklist_can_manage',
			'args'                => $args,
		)
	);
}
add_action( 'rest_api_init', 'lynbro_image_optimizer_worklist_register_rest' );

/**
 * Permission callback: plugin management capability + valid wp_rest nonce.
 *
 * @param WP_REST_Request $request Request.
 * @return bool|WP_Error
 */
function lynbro_image_optimizer_worklist_can_manage( $request ) {
	if ( ! lynbro_image_optimizer_user_can_manage() ) {
		return new WP_Error( 'lynbro_io_forbidden', __( 'You are not allowed to do this.', 'lynbro-image-optimizer' ), array( 'status' => 403 ) );
	}
	$nonce = $request->get_header( 'X-WP-Nonce' );
	if ( ! $nonce || ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
		return new WP_Error( 'lynbro_io_bad_nonce', __( 'Invalid security token. Please reload and try again.', 'lynbro-image-optimizer' ), array( 'status' => 403 ) );
	}
	return true;
}

/**
 * Validate the attachment ID param and return it, or a WP_Error.
 *
 * @param WP_REST_Request $request Request.
 * @return int|WP_Error
 */
function lynbro_image_optimizer_worklist_att_id( $request ) {
	$att_id = absint( $request->get_param( 'attachment_id' ) );
	if ( ! $att_id || ! wp_attachment_is_image( $att_id ) ) {
		return new WP_Error( 'lynbro_io_no_image', __( 'The image could not be found.', 'lynbro-image-optimizer' ), array( 'status' => 404 ) );
	}
	if ( ! current_user_can( 'edit_post', $att_id ) ) {
		return new WP_Error( 'lynbro_io_forbidden', __( 'You are not allowed to edit this image.', 'lynbro-image-optimizer' ), array( 'status' => 403 ) );
	}
	return $att_id;
}

/**
 * REST: optimize one attachment in turn. Forces a re-run so the worklist can
 * always act on the selection, and returns a before/after byte payload.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function lynbro_image_optimizer_worklist_rest_optimize( $request ) {
	$att_id = lynbro_image_optimizer_worklist_att_id( $request );
	if ( is_wp_error( $att_id ) ) {
		return $att_id;
	}

	$before = (int) lynbro_image_optimizer_attachment_bytes( $att_id );
	$result = lynbro_image_optimizer_optimize_attachment( $att_id, true );
	clearstatcache();
	$after  = (int) lynbro_image_optimizer_attachment_bytes( $att_id );

	if ( 'error' === ( $result['status'] ?? '' ) ) {
		return new WP_Error( 'lynbro_io_optimize_failed', $result['message'], array( 'status' => 400 ) );
	}

	$pct = ( $before > 0 ) ? (int) round( ( $before - $after ) / $before * 100 ) : 0;

	return new WP_REST_Response(
		array(
			'ok'        => true,
			'status'    => $result['status'],
			'kind'      => 'optimize',
			'before'    => size_format( $before, 1 ),
			'after'     => size_format( $after, 1 ),
			'percent'   => $pct,
			'message'   => $result['message'],
			/* translators: 1: size before, 2: size after, 3: percent saved. */
			'beforeAfter' => sprintf( __( '%1$s → %2$s (−%3$d%%)', 'lynbro-image-optimizer' ), size_format( $before, 1 ), size_format( $after, 1 ), max( 0, $pct ) ),
			/* translators: %s: amount of space saved (formatted size). */
			'toast'       => $after < $before ? sprintf( __( '−%s saved', 'lynbro-image-optimizer' ), size_format( $before - $after, 1 ) ) : __( 'Already optimal', 'lynbro-image-optimizer' ),
			'reversible'  => lynbro_image_optimizer_worklist_has_backup( $att_id ),
		),
		200
	);
}

/**
 * REST: right-size one oversized attachment in turn, returning before/after dims.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function lynbro_image_optimizer_worklist_rest_rightsize( $request ) {
	$att_id = lynbro_image_optimizer_worklist_att_id( $request );
	if ( is_wp_error( $att_id ) ) {
		return $att_id;
	}

	list( $before_w ) = lynbro_image_optimizer_file_dimensions( $att_id );
	$result = lynbro_image_optimizer_rightsize_attachment( $att_id );
	if ( 'error' === ( $result['status'] ?? '' ) ) {
		return new WP_Error( 'lynbro_io_rightsize_failed', $result['message'], array( 'status' => 400 ) );
	}
	list( $after_w ) = lynbro_image_optimizer_file_dimensions( $att_id );

	$ba = '';
	if ( (int) $before_w > 0 && (int) $after_w > 0 ) {
		/* translators: 1: width before in px, 2: width after in px. */
		$ba = sprintf( __( '%1$dpx → %2$dpx', 'lynbro-image-optimizer' ), (int) $before_w, (int) $after_w );
	}

	return new WP_REST_Response(
		array(
			'ok'          => true,
			'status'      => $result['status'],
			'kind'        => 'rightsize',
			'message'     => $result['message'],
			'beforeAfter' => $ba,
			/* translators: %d: new width in pixels. */
			'toast'       => (int) $after_w > 0 ? sprintf( __( 'Resized to %dpx', 'lynbro-image-optimizer' ), (int) $after_w ) : __( 'Resized', 'lynbro-image-optimizer' ),
			'reversible'  => lynbro_image_optimizer_worklist_has_backup( $att_id ),
		),
		200
	);
}

/**
 * REST: restore one attachment's original from backup (rollback).
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function lynbro_image_optimizer_worklist_rest_restore( $request ) {
	$att_id = lynbro_image_optimizer_worklist_att_id( $request );
	if ( is_wp_error( $att_id ) ) {
		return $att_id;
	}

	if ( ! lynbro_image_optimizer_worklist_has_backup( $att_id ) ) {
		return new WP_Error( 'lynbro_io_no_backup', __( 'No backed-up original to restore for this image.', 'lynbro-image-optimizer' ), array( 'status' => 404 ) );
	}

	list( $before_w ) = lynbro_image_optimizer_file_dimensions( $att_id );
	$ok = lynbro_image_optimizer_restore_attachment( $att_id );
	if ( ! $ok ) {
		return new WP_Error( 'lynbro_io_restore_failed', __( 'The original could not be restored.', 'lynbro-image-optimizer' ), array( 'status' => 400 ) );
	}
	clearstatcache();
	list( $after_w ) = lynbro_image_optimizer_file_dimensions( $att_id );

	$ba = '';
	if ( (int) $before_w > 0 && (int) $after_w > 0 && (int) $before_w !== (int) $after_w ) {
		/* translators: 1: width before in px, 2: width after in px. */
		$ba = sprintf( __( '%1$dpx → %2$dpx', 'lynbro-image-optimizer' ), (int) $before_w, (int) $after_w );
	}

	return new WP_REST_Response(
		array(
			'ok'          => true,
			'status'      => 'restored',
			'kind'        => 'restore',
			'message'     => __( 'Original restored.', 'lynbro-image-optimizer' ),
			'beforeAfter' => $ba,
			'reversible'  => false,
		),
		200
	);
}

/**
 * REST: revert the alt text to the value captured before the last AI apply.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function lynbro_image_optimizer_worklist_rest_revert_alt( $request ) {
	$att_id = lynbro_image_optimizer_worklist_att_id( $request );
	if ( is_wp_error( $att_id ) ) {
		return $att_id;
	}

	if ( ! metadata_exists( 'post', $att_id, LYNBRO_IMAGE_OPTIMIZER_PREV_ALT_META ) ) {
		return new WP_Error( 'lynbro_io_no_prev_alt', __( 'There is no previous alt text to revert to.', 'lynbro-image-optimizer' ), array( 'status' => 404 ) );
	}

	$prev    = get_post_meta( $att_id, LYNBRO_IMAGE_OPTIMIZER_PREV_ALT_META, true );
	$current = (string) get_post_meta( $att_id, '_wp_attachment_image_alt', true );
	$prev    = sanitize_text_field( (string) $prev );
	update_post_meta( $att_id, '_wp_attachment_image_alt', $prev );
	delete_post_meta( $att_id, LYNBRO_IMAGE_OPTIMIZER_PREV_ALT_META );

	$shown_prev = '' === $prev ? __( '(no alt)', 'lynbro-image-optimizer' ) : $prev;

	return new WP_REST_Response(
		array(
			'ok'          => true,
			'status'      => 'reverted',
			'kind'        => 'revert-alt',
			'alt'         => $prev,
			'message'     => __( 'Alt text reverted.', 'lynbro-image-optimizer' ),
			/* translators: 1: alt that was applied, 2: alt restored. */
			'beforeAfter' => sprintf( __( '%1$s → %2$s', 'lynbro-image-optimizer' ), '' === $current ? __( '(no alt)', 'lynbro-image-optimizer' ) : $current, $shown_prev ),
			'reversible'  => false,
		),
		200
	);
}

/**
 * Whether a backed-up pristine original exists for an attachment.
 *
 * @param int $attachment_id Attachment ID.
 * @return bool
 */
function lynbro_image_optimizer_worklist_has_backup( $attachment_id ) {
	$dir  = lynbro_image_optimizer_backup_dir();
	$path = get_attached_file( $attachment_id );
	if ( '' === $dir || ! $path ) {
		return false;
	}
	return file_exists( $dir . $attachment_id . '-' . basename( $path ) );
}
