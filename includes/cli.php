<?php
/**
 * WP-CLI commands for big libraries and scripted work.
 *
 *     wp lynbro-image-optimizer status
 *     wp lynbro-image-optimizer optimize --all [--force]
 *     wp lynbro-image-optimizer optimize 12 34 56
 *     wp lynbro-image-optimizer restore 12 34
 *     wp lynbro-image-optimizer restore --all --yes
 *
 * The same functions as the admin buttons: the optimizer, its backups and its
 * per-image state. Images are processed one by one in this process, so there is
 * no web request time limit; memory is freed between images.
 *
 * @package LynbroImageOptimizer
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

/**
 * Optimize, restore and report on images from the command line.
 */
class Lynbro_Image_Optimizer_CLI {

	/**
	 * Show the engine, the library and how much was saved.
	 *
	 * ## EXAMPLES
	 *
	 *     wp lynbro-image-optimizer status
	 *
	 * @param array $args       Positional arguments (unused).
	 * @param array $assoc_args Named arguments (unused).
	 */
	public function status( $args, $assoc_args ) {
		$ids   = lynbro_image_optimizer_collect_ids( 'optimize' );
		$done  = 0;
		$saved = 0;
		foreach ( $ids as $id ) {
			$state = lynbro_image_optimizer_get_state( $id );
			if ( ! empty( $state['optimized'] ) ) {
				++$done;
				$saved += max( 0, (int) ( $state['size_before'] ?? 0 ) - (int) ( $state['size_after'] ?? 0 ) );
			}
		}
		WP_CLI::line( lynbro_image_optimizer_engine_summary() );
		/* translators: 1: optimized images, 2: JPEG and PNG images in the library. */
		WP_CLI::line( sprintf( __( 'Optimized: %1$d of %2$d JPEG/PNG images', 'lynbro-image-optimizer' ), $done, count( $ids ) ) );
		/* translators: %s: saved size, e.g. 12 MB. */
		WP_CLI::line( sprintf( __( 'Saved: %s', 'lynbro-image-optimizer' ), size_format( $saved, 1 ) ) );
		$job = lynbro_image_optimizer_get_job();
		if ( 'running' === ( $job['status'] ?? '' ) ) {
			WP_CLI::warning( __( 'A background job from the admin is running; the commands here work beside it on the same images.', 'lynbro-image-optimizer' ) );
		}
	}

	/**
	 * Optimize images: compress, make WebP/AVIF copies, keep the original.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : Attachment IDs.
	 *
	 * [--all]
	 * : Every JPEG and PNG in the media library.
	 *
	 * [--force]
	 * : Optimize again images that are already optimized (from the saved original).
	 *
	 * ## EXAMPLES
	 *
	 *     wp lynbro-image-optimizer optimize --all
	 *     wp lynbro-image-optimizer optimize 12 34 --force
	 *
	 * @param array $args       Attachment IDs.
	 * @param array $assoc_args Named arguments.
	 */
	public function optimize( $args, $assoc_args ) {
		$ids   = $this->ids( $args, $assoc_args, 'optimize' );
		$force = ! empty( $assoc_args['force'] );
		$count = array(
			'optimized' => 0,
			'skipped'   => 0,
			'error'     => 0,
		);
		$saved = 0;
		$bar   = \WP_CLI\Utils\make_progress_bar( __( 'Optimizing', 'lynbro-image-optimizer' ), count( $ids ) );
		foreach ( $ids as $id ) {
			$r      = lynbro_image_optimizer_optimize_attachment( $id, $force );
			$status = isset( $count[ $r['status'] ] ) ? $r['status'] : 'error';
			++$count[ $status ];
			$saved += (int) ( $r['saved'] ?? 0 );
			if ( 'error' === $status ) {
				/* translators: 1: attachment ID, 2: reason. */
				WP_CLI::warning( sprintf( __( 'Image %1$d: %2$s', 'lynbro-image-optimizer' ), $id, wp_strip_all_tags( (string) ( $r['message'] ?? '' ) ) ) );
			}
			$bar->tick();
			$this->free_memory();
		}
		$bar->finish();
		if ( function_exists( 'lynbro_image_optimizer_stats_flush' ) ) {
			lynbro_image_optimizer_stats_flush();
		}
		/* translators: 1: optimized, 2: skipped, 3: errors, 4: saved size. */
		$msg = sprintf( __( '%1$d optimized, %2$d skipped, %3$d errors, %4$s saved.', 'lynbro-image-optimizer' ), $count['optimized'], $count['skipped'], $count['error'], size_format( $saved, 1 ) );
		$count['error'] ? WP_CLI::warning( $msg ) : WP_CLI::success( $msg );
	}

	/**
	 * Put the saved originals back and remove the WebP/AVIF copies.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : Attachment IDs.
	 *
	 * [--all]
	 * : Every optimized image.
	 *
	 * [--yes]
	 * : Do not ask before restoring every image.
	 *
	 * ## EXAMPLES
	 *
	 *     wp lynbro-image-optimizer restore 12 34
	 *     wp lynbro-image-optimizer restore --all --yes
	 *
	 * @param array $args       Attachment IDs.
	 * @param array $assoc_args Named arguments.
	 */
	public function restore( $args, $assoc_args ) {
		$ids = $this->ids( $args, $assoc_args, 'restore' );
		if ( ! empty( $assoc_args['all'] ) ) {
			/* translators: %d: number of images. */
			WP_CLI::confirm( sprintf( __( 'Restore the original of %d images?', 'lynbro-image-optimizer' ), count( $ids ) ), $assoc_args );
		}
		$ok  = 0;
		$bad = 0;
		$bar = \WP_CLI\Utils\make_progress_bar( __( 'Restoring', 'lynbro-image-optimizer' ), count( $ids ) );
		foreach ( $ids as $id ) {
			if ( lynbro_image_optimizer_restore_attachment( $id ) ) {
				++$ok;
			} else {
				++$bad;
			}
			$bar->tick();
		}
		$bar->finish();
		if ( function_exists( 'lynbro_image_optimizer_stats_flush' ) ) {
			lynbro_image_optimizer_stats_flush();
		}
		/* translators: 1: restored images, 2: images without a saved original. */
		$msg = sprintf( __( '%1$d restored, %2$d without a saved original.', 'lynbro-image-optimizer' ), $ok, $bad );
		$bad ? WP_CLI::warning( $msg ) : WP_CLI::success( $msg );
	}

	/**
	 * The IDs to work on: the positional ones, or the library with --all.
	 *
	 * @param array  $args       Positional arguments.
	 * @param array  $assoc_args Named arguments.
	 * @param string $kind       optimize|restore.
	 * @return int[]
	 */
	private function ids( $args, $assoc_args, $kind ) {
		if ( ! empty( $assoc_args['all'] ) ) {
			$ids = lynbro_image_optimizer_collect_ids( 'optimize' );
			if ( 'restore' === $kind ) {
				$ids = array_values(
					array_filter(
						$ids,
						static function ( $id ) {
							return ! empty( lynbro_image_optimizer_get_state( $id ) );
						}
					)
				);
			}
			return $ids;
		}
		$ids = array_values( array_filter( array_map( 'absint', (array) $args ) ) );
		if ( ! $ids ) {
			WP_CLI::error( __( 'Give one or more attachment IDs, or --all.', 'lynbro-image-optimizer' ) );
		}
		return $ids;
	}

	/**
	 * Drop the object cache WordPress fills per image, so a long run keeps a flat memory line.
	 */
	private function free_memory() {
		if ( function_exists( 'wp_cache_flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
	}
}

WP_CLI::add_command( 'lynbro-image-optimizer', 'Lynbro_Image_Optimizer_CLI' );
