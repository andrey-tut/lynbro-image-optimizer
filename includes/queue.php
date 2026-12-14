<?php
/**
 * Batched job queue for bulk optimization and the where-used scan.
 *
 * NEVER runs a synchronous per-image loop over the whole library. Work is split
 * into small batches driven by AJAX (admin keeps the page open) with a WP-Cron
 * fallback so a job survives the page being closed. State lives in an option so
 * progress is resumable and visible.
 *
 * Five job kinds share this runner: 'optimize', 'reoptimize', 'restore',
 * 'scan' and 'rightsize' (resize every oversized image to its measured optimal).
 *
 * @package LynbroImageOptimizer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Option name holding the live job state.
 */
if ( ! defined( 'LYNBRO_IMAGE_OPTIMIZER_JOB_OPTION' ) ) {
	define( 'LYNBRO_IMAGE_OPTIMIZER_JOB_OPTION', 'lynbro_image_optimizer_job' );
}

/**
 * How many attachments to process per batch.
 */
if ( ! defined( 'LYNBRO_IMAGE_OPTIMIZER_BATCH_SECONDS' ) ) {
	// Stop taking new images in a batch after this long, well inside common 30 s limits.
	define( 'LYNBRO_IMAGE_OPTIMIZER_BATCH_SECONDS', 15 );
}
if ( ! defined( 'LYNBRO_IMAGE_OPTIMIZER_FAILED_META' ) ) {
	define( 'LYNBRO_IMAGE_OPTIMIZER_FAILED_META', '_lynbro_io_failed' );
}
if ( ! defined( 'LYNBRO_IMAGE_OPTIMIZER_BATCH' ) ) {
	define( 'LYNBRO_IMAGE_OPTIMIZER_BATCH', 5 );
}

/**
 * Default empty job state.
 *
 * @return array<string,mixed>
 */
function lynbro_image_optimizer_job_default() {
	return array(
		'kind'      => '',   // optimize|reoptimize|restore|scan.
		'status'    => 'idle', // idle|running|done.
		'queue'     => array(), // Remaining attachment IDs.
		'total'     => 0,
		'processed' => 0,
		'saved'     => 0,
		'errors'    => 0,
		'no_original' => array(), // Re-run skipped: no saved original to start from.
		'inflight'  => 0,       // The image being worked on; still set if the request died on it.
		'attempts'  => array(), // Attachment ID => times a request died on it.
		'failed'    => array(), // Skipped after the server stopped twice on them.
		'started'   => 0,
		'updated'   => 0,
	);
}

/**
 * Read the current job state.
 *
 * @return array<string,mixed>
 */
function lynbro_image_optimizer_get_job() {
	$job = get_option( LYNBRO_IMAGE_OPTIMIZER_JOB_OPTION, array() );
	if ( ! is_array( $job ) ) {
		$job = array();
	}
	return wp_parse_args( $job, lynbro_image_optimizer_job_default() );
}

/**
 * Persist job state.
 *
 * @param array<string,mixed> $job Job state.
 * @return void
 */
function lynbro_image_optimizer_save_job( array $job ) {
	$job['updated'] = time();
	update_option( LYNBRO_IMAGE_OPTIMIZER_JOB_OPTION, $job, false );
}

/**
 * Build the list of attachment IDs to process for a job kind.
 *
 * For 'optimize' we list all image attachments; the per-image handler skips
 * already-done ones, keeping the query simple and index-friendly on large sites.
 *
 * @param string $kind optimize|reoptimize|restore|scan.
 * @return int[] Attachment IDs.
 */
function lynbro_image_optimizer_collect_ids( $kind ) {
	// Right-size only the images the device scan actually flagged as oversized.
	if ( 'rightsize' === $kind && function_exists( 'lynbro_image_optimizer_oversized_attachment_ids' ) ) {
		return lynbro_image_optimizer_oversized_attachment_ids();
	}

	$args = array(
		'post_type'      => 'attachment',
		'post_status'    => 'inherit',
		'post_mime_type' => 'scan' === $kind ? 'image' : array( 'image/jpeg', 'image/png' ),
		'fields'         => 'ids',
		'posts_per_page' => -1,
		'no_found_rows'  => true,
		'orderby'        => 'ID',
		'order'          => 'ASC',
	);
	$ids = get_posts( $args );
	return array_map( 'absint', (array) $ids );
}

/**
 * Start (or restart) a job of the given kind.
 *
 * @param string $kind optimize|reoptimize|restore|scan.
 * @return array<string,mixed> The new job state.
 */
function lynbro_image_optimizer_start_job( $kind ) {
	$kind = in_array( $kind, array( 'optimize', 'reoptimize', 'restore', 'scan', 'rightsize' ), true ) ? $kind : 'optimize';
	$ids  = lynbro_image_optimizer_collect_ids( $kind );

	if ( 'scan' === $kind ) {
		// Fresh full scan: clear the cache first.
		lynbro_image_optimizer_usage_truncate();
	}

	$job = lynbro_image_optimizer_job_default();
	$job['kind']    = $kind;
	$job['status']  = 'running';
	$job['queue']   = array_values( $ids );
	$job['total']   = count( $ids );
	$job['started'] = time();
	lynbro_image_optimizer_save_job( $job );

	// Schedule a cron fallback so the job finishes even if the admin closes the tab.
	if ( ! wp_next_scheduled( 'lynbro_image_optimizer_bulk_event' ) ) {
		wp_schedule_single_event( time() + 60, 'lynbro_image_optimizer_bulk_event' );
	}

	return $job;
}

/**
 * Process one batch of the current job. Shared by AJAX and cron.
 *
 * @return array<string,mixed> Updated job state.
 */
function lynbro_image_optimizer_process_batch() {
	$job = lynbro_image_optimizer_get_job();

	if ( 'running' !== $job['status'] || empty( $job['queue'] ) ) {
		if ( 'running' === $job['status'] ) {
			$job['status'] = 'done';
			lynbro_image_optimizer_save_job( $job );
		}
		return $job;
	}

	$job = lynbro_image_optimizer_recover_inflight( $job );
	if ( empty( $job['queue'] ) ) {
		$job['status'] = 'done';
		lynbro_image_optimizer_save_job( $job );
		return $job;
	}

	$started = microtime( true );
	$taken   = 0;

	while ( ! empty( $job['queue'] ) && $taken < LYNBRO_IMAGE_OPTIMIZER_BATCH ) {
		if ( $taken > 0 && ( microtime( true ) - $started ) > LYNBRO_IMAGE_OPTIMIZER_BATCH_SECONDS ) {
			break; // Leave the rest for the next request instead of running into the time limit.
		}
		$attachment_id = (int) array_shift( $job['queue'] );
		++$taken;

		// A plain 'optimize' run passes over images the server already died on twice;
		// 'reoptimize' (forced) tries them again.
		if ( 'optimize' === $job['kind'] && get_post_meta( $attachment_id, LYNBRO_IMAGE_OPTIMIZER_FAILED_META, true ) ) {
			$job['failed'][] = $attachment_id;
			$job['processed']++;
			continue;
		}

		// Saved before the work: if PHP dies on this image (memory, time limit), the
		// next request sees it here instead of retrying the same batch for ever.
		$job['inflight'] = $attachment_id;
		lynbro_image_optimizer_save_job( $job );

		switch ( $job['kind'] ) {
			case 'scan':
				$result = lynbro_image_optimizer_scan_attachment( $attachment_id );
				if ( 'error' === ( $result['status'] ?? '' ) ) {
					$job['errors']++;
				}
				break;

			case 'restore':
				if ( ! lynbro_image_optimizer_restore_attachment( $attachment_id ) ) {
					$job['errors']++;
				}
				break;

			case 'rightsize':
				$result        = lynbro_image_optimizer_rightsize_attachment( $attachment_id );
				$job['saved'] += (int) ( $result['saved'] ?? 0 );
				if ( 'error' === ( $result['status'] ?? '' ) ) {
					$job['errors']++;
				}
				break;

			case 'reoptimize':
				$result        = lynbro_image_optimizer_optimize_attachment( $attachment_id, true );
				$job['saved'] += (int) ( $result['saved'] ?? 0 );
				if ( 'no_original' === ( $result['reason'] ?? '' ) ) {
					$job['no_original']   = isset( $job['no_original'] ) ? (array) $job['no_original'] : array();
					$job['no_original'][] = (int) $attachment_id;
				}
				if ( 'error' === ( $result['status'] ?? '' ) ) {
					$job['errors']++;
				}
				break;

			case 'optimize':
			default:
				$result        = lynbro_image_optimizer_optimize_attachment( $attachment_id, false );
				$job['saved'] += (int) ( $result['saved'] ?? 0 );
				if ( 'error' === ( $result['status'] ?? '' ) ) {
					$job['errors']++;
				}
				break;
		}
		if ( in_array( $job['kind'], array( 'optimize', 'reoptimize' ), true ) && 'optimized' === ( $result['status'] ?? '' ) ) {
			delete_post_meta( $attachment_id, LYNBRO_IMAGE_OPTIMIZER_FAILED_META );
		}
		$job['inflight'] = 0;
		$job['processed']++;
	}

	// Optimization changed stored sizes — drop the cached stats aggregate.
	if ( in_array( $job['kind'], array( 'optimize', 'reoptimize', 'restore', 'rightsize' ), true )
		&& function_exists( 'lynbro_image_optimizer_stats_flush' ) ) {
		lynbro_image_optimizer_stats_flush();
	}

	if ( empty( $job['queue'] ) ) {
		$job['status'] = 'done';
	}

	lynbro_image_optimizer_save_job( $job );
	return $job;
}

/**
 * A request died while working on an image (PHP memory or time limit): try it
 * once more at the end of the queue, and after a second death skip it, mark the
 * image and go on with the rest.
 *
 * @param array<string,mixed> $job Job state.
 * @return array<string,mixed>
 */
function lynbro_image_optimizer_recover_inflight( array $job ) {
	$id = (int) ( $job['inflight'] ?? 0 );
	if ( ! $id ) {
		return $job;
	}
	$job['inflight']        = 0;
	$job['attempts']        = (array) ( $job['attempts'] ?? array() );
	$job['attempts'][ $id ] = (int) ( $job['attempts'][ $id ] ?? 0 ) + 1;
	if ( $job['attempts'][ $id ] >= 2 ) {
		$job['failed']   = (array) ( $job['failed'] ?? array() );
		$job['failed'][] = $id;
		$job['errors']++;
		$job['processed']++;
		update_post_meta( $id, LYNBRO_IMAGE_OPTIMIZER_FAILED_META, time() );
	} else {
		$job['queue'][] = $id;
	}
	return $job;
}

/**
 * Cron callback: drain the queue one batch at a time, re-scheduling itself.
 *
 * @return void
 */
function lynbro_image_optimizer_cron_run() {
	$job = lynbro_image_optimizer_process_batch();
	if ( 'running' === $job['status'] && ! empty( $job['queue'] ) ) {
		wp_schedule_single_event( time() + 30, 'lynbro_image_optimizer_bulk_event' );
	}
}
add_action( 'lynbro_image_optimizer_bulk_event', 'lynbro_image_optimizer_cron_run' );

/**
 * Public progress snapshot for the UI.
 *
 * @return array<string,mixed>
 */
function lynbro_image_optimizer_progress() {
	$job = lynbro_image_optimizer_get_job();
	// Self-heal a job nobody is driving any more (tab closed and the cron event
	// lost): put the cron fallback back so it finishes.
	if ( 'running' === $job['status'] && ! empty( $job['queue'] ) && (int) $job['updated'] < time() - 5 * MINUTE_IN_SECONDS
		&& ! wp_next_scheduled( 'lynbro_image_optimizer_bulk_event' ) ) {
		wp_schedule_single_event( time() + 5, 'lynbro_image_optimizer_bulk_event' );
	}
	$failed = isset( $job['failed'] ) ? count( array_unique( (array) $job['failed'] ) ) : 0;
	$pct         = $job['total'] > 0 ? min( 100, (int) round( ( $job['processed'] / $job['total'] ) * 100 ) ) : 0;
	$no_original = isset( $job['no_original'] ) ? count( (array) $job['no_original'] ) : 0;
	return array(
		'kind'      => $job['kind'],
		'status'    => $job['status'],
		'total'     => (int) $job['total'],
		'processed' => (int) $job['processed'],
		'errors'    => (int) $job['errors'],
		'saved'     => size_format( (int) $job['saved'] ),
		'percent'   => $pct,
		'failed'    => $failed,
		'note'      => trim( lynbro_image_optimizer_failed_note( $failed ) . ' ' . ( $no_original > 0
			? sprintf(
				/* translators: %d: number of images. */
				_n(
					'%d image has no saved original, so it was left as it is (compressing it again would lose quality).',
					'%d images have no saved original, so they were left as they are (compressing them again would lose quality).',
					$no_original,
					'lynbro-image-optimizer'
				),
				$no_original
			)
			: '' ) ),
	);
}

/**
 * Progress note for images skipped after the server stopped on them.
 *
 * @param int $failed Number of skipped images.
 * @return string
 */
function lynbro_image_optimizer_failed_note( $failed ) {
	if ( $failed < 1 ) {
		return '';
	}
	return sprintf(
		/* translators: %d: number of images. */
		_n(
			'%d image was skipped because the server stopped twice while working on it (usually its memory limit). The rest went on; "Re-optimize all" tries it again.',
			'%d images were skipped because the server stopped twice while working on them (usually its memory limit). The rest went on; "Re-optimize all" tries them again.',
			$failed,
			'lynbro-image-optimizer'
		),
		$failed
	);
}
