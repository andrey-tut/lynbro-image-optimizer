<?php
/**
 * Per-attachment optimization orchestration.
 *
 * Ties the low-level engine to a single attachment: optional backup, smart
 * resize, recompression of the original and every generated size, and next-gen
 * (WebP/AVIF) sibling generation. The result is recorded in postmeta so the UI
 * and bulk queue can tell what is already done.
 *
 * @package LynbroImageOptimizer
 */

defined( 'ABSPATH' ) || exit;

/**
 * MIME types we optimize.
 *
 * @return string[]
 */
function lynbro_image_optimizer_supported_mimes() {
	return array( 'image/jpeg', 'image/png' );
}

/**
 * Read the stored optimization state for an attachment.
 *
 * @param int $attachment_id Attachment ID.
 * @return array<string,mixed>
 */
function lynbro_image_optimizer_get_state( $attachment_id ) {
	$state = get_post_meta( $attachment_id, LYNBRO_IMAGE_OPTIMIZER_META, true );
	return is_array( $state ) ? $state : array();
}

/**
 * Whether an attachment has already been optimized at the current settings.
 *
 * @param int $attachment_id Attachment ID.
 * @return bool
 */
function lynbro_image_optimizer_is_done( $attachment_id ) {
	$state = lynbro_image_optimizer_get_state( $attachment_id );
	return ! empty( $state['optimized'] );
}

/**
 * The directory backup originals are stored in (inside uploads).
 *
 * @return string Absolute path with trailing slash, or '' on failure.
 */
function lynbro_image_optimizer_backup_dir() {
	$uploads = wp_upload_dir();
	if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
		return '';
	}
	$dir = trailingslashit( $uploads['basedir'] ) . 'lynbro-io-originals';
	if ( ! is_dir( $dir ) ) {
		wp_mkdir_p( $dir );
	}
	return trailingslashit( $dir );
}

/**
 * Back up the untouched original file once (before first optimization).
 *
 * @param int    $attachment_id Attachment ID.
 * @param string $path          Absolute path to the original file.
 * @return void
 */
function lynbro_image_optimizer_backup_original( $attachment_id, $path ) {
	$dir = lynbro_image_optimizer_backup_dir();
	if ( '' === $dir || ! file_exists( $path ) ) {
		return;
	}
	$target = $dir . $attachment_id . '-' . basename( $path );
	if ( ! file_exists( $target ) ) {
		@copy( $path, $target );
	}
}

/**
 * Optimize a single attachment: resize, recompress, generate next-gen.
 *
 * Safe to call repeatedly; it short-circuits if already optimized unless
 * $force is true.
 *
 * @param int  $attachment_id Attachment ID.
 * @param bool $force         Re-run even if already optimized.
 * @return array{status:string,saved:int,message:string}
 */
function lynbro_image_optimizer_optimize_attachment( $attachment_id, $force = false ) {
	$attachment_id = absint( $attachment_id );

	if ( ! $attachment_id || ! wp_attachment_is_image( $attachment_id ) ) {
		return array(
			'status'  => 'skipped',
			'saved'   => 0,
			'message' => __( 'Not an image.', 'lynbro-image-optimizer' ),
		);
	}

	$mime = get_post_mime_type( $attachment_id );
	if ( ! in_array( $mime, lynbro_image_optimizer_supported_mimes(), true ) ) {
		return array(
			'status'  => 'skipped',
			'saved'   => 0,
			'message' => __( 'Unsupported format.', 'lynbro-image-optimizer' ),
		);
	}

	if ( ! $force && lynbro_image_optimizer_is_done( $attachment_id ) ) {
		return array(
			'status'  => 'skipped',
			'saved'   => 0,
			'message' => __( 'Already optimized.', 'lynbro-image-optimizer' ),
		);
	}

	$caps = lynbro_image_optimizer_capabilities();
	if ( 'none' === $caps['library'] ) {
		return array(
			'status'  => 'error',
			'saved'   => 0,
			'message' => __( 'No image library available on this server.', 'lynbro-image-optimizer' ),
		);
	}

	$original_path = get_attached_file( $attachment_id );
	if ( ! $original_path || ! file_exists( $original_path ) ) {
		return array(
			'status'  => 'error',
			'saved'   => 0,
			'message' => __( 'Source file missing.', 'lynbro-image-optimizer' ),
		);
	}

	// Decompression-bomb guard: skip images whose intrinsic pixel count exceeds
	// a sane megapixel cap before handing them to GD/Imagick, which would
	// otherwise allocate memory proportional to width*height and could exhaust
	// the worker. The cap is filterable for sites that genuinely need larger.
	$dimensions = @getimagesize( $original_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- corrupt/oversized files must not warn; null is handled below.
	if ( is_array( $dimensions ) && isset( $dimensions[0], $dimensions[1] ) ) {
		$megapixels     = ( (int) $dimensions[0] * (int) $dimensions[1] ) / 1000000;
		/**
		 * Filter the maximum megapixels an image may have before it is skipped
		 * as a potential decompression bomb.
		 *
		 * @param int $max_megapixels Default 100 megapixels.
		 * @param int $attachment_id  Attachment being processed.
		 */
		$max_megapixels = (int) apply_filters( 'lynbro_image_optimizer_max_megapixels', 100, $attachment_id );
		if ( $max_megapixels > 0 && $megapixels > $max_megapixels ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- debug-only diagnostic for skipped oversized images.
				error_log(
					sprintf(
						'Lynbro Image Optimizer: skipped attachment %1$d (%2$.1f MP exceeds the %3$d MP safety cap).',
						$attachment_id,
						$megapixels,
						$max_megapixels
					)
				);
			}
			return array(
				'status'  => 'skipped',
				'saved'   => 0,
				'message' => __( 'Image too large to process safely.', 'lynbro-image-optimizer' ),
			);
		}
	}

	// A file the image functions cannot read (damaged upload, HTML saved as .png)
	// is not optimized: it gets the failed mark, so "Optimize all" passes over it
	// and the worklist shows it, instead of a green "optimized" with nothing done.
	if ( ! is_array( $dimensions ) || empty( $dimensions[0] ) || empty( $dimensions[1] ) ) {
		update_post_meta( $attachment_id, defined( 'LYNBRO_IMAGE_OPTIMIZER_FAILED_META' ) ? LYNBRO_IMAGE_OPTIMIZER_FAILED_META : '_lynbro_io_failed', time() );
		return array(
			'status'  => 'error',
			'reason'  => 'unreadable',
			'saved'   => 0,
			'message' => __( 'The file is damaged or not a real image, so it was left as it is.', 'lynbro-image-optimizer' ),
		);
	}

	// A re-run starts from the saved original. Compressing an already compressed
	// JPEG again loses quality every time, so without a saved original the image
	// is left exactly as it is.
	if ( $force && lynbro_image_optimizer_is_done( $attachment_id ) ) {
		if ( ! lynbro_image_optimizer_reset_to_original( $attachment_id ) ) {
			$state                = lynbro_image_optimizer_get_state( $attachment_id );
			$state['no_original'] = time();
			update_post_meta( $attachment_id, LYNBRO_IMAGE_OPTIMIZER_META, $state );
			return array(
				'status'  => 'skipped',
				'reason'  => 'no_original',
				'saved'   => 0,
				'message' => __( 'No saved original, so it was not compressed again.', 'lynbro-image-optimizer' ),
			);
		}
		$original_path = get_attached_file( $attachment_id );
	}

	$options    = lynbro_image_optimizer_get_options();
	$size_before = lynbro_image_optimizer_attachment_bytes( $attachment_id );

	// Optional backup of the pristine original.
	if ( ! empty( $options['keep_original'] ) ) {
		lynbro_image_optimizer_backup_original( $attachment_id, $original_path );
	}

	// Smart resize the original if it exceeds the configured cap.
	if ( ! empty( $options['resize_enabled'] ) ) {
		lynbro_image_optimizer_maybe_resize( $original_path, $mime, (int) $options['resize_max_width'], (int) $options['resize_max_height'] );
	}

	// Build the list of files to process: original + every generated size.
	$files   = lynbro_image_optimizer_attachment_files( $attachment_id );
	$quality = lynbro_image_optimizer_effective_jpeg_quality( $options['compression_level'], (int) $options['jpeg_quality'] );

	$webp_count = 0;
	$avif_count = 0;

	foreach ( $files as $file ) {
		// Recompress (JPEG quality applies; PNG is re-saved/optimized by the editor).
		lynbro_image_optimizer_recompress( $file, $mime, $quality );

		if ( ! empty( $options['generate_webp'] ) && $caps['webp'] ) {
			if ( lynbro_image_optimizer_generate_nextgen( $file, 'webp', (int) $options['webp_quality'] ) ) {
				$webp_count++;
			}
		}
		if ( ! empty( $options['generate_avif'] ) && $caps['avif'] ) {
			if ( lynbro_image_optimizer_generate_nextgen( $file, 'avif', (int) $options['avif_quality'] ) ) {
				$avif_count++;
			}
		}
	}

	clearstatcache();
	$size_after = lynbro_image_optimizer_attachment_bytes( $attachment_id );
	$saved      = max( 0, $size_before - $size_after );

	// Disk the WebP/AVIF copies take, shown in the statistics next to the saving.
	$nextgen_bytes = 0;
	foreach ( $files as $file ) {
		foreach ( array( '.webp', '.avif' ) as $ext ) {
			if ( file_exists( $file . $ext ) ) {
				$nextgen_bytes += (int) filesize( $file . $ext );
			}
		}
	}

	$state = array(
		'optimized'   => 1,
		'level'       => $options['compression_level'],
		'webp'        => $webp_count,
		'avif'        => $avif_count,
		'size_before' => $size_before,
		'size_after'  => $size_after,
		'saved'       => $saved,
		'nextgen'     => $nextgen_bytes,
		'time'        => time(),
		'version'     => LYNBRO_IMAGE_OPTIMIZER_VERSION,
	);
	update_post_meta( $attachment_id, LYNBRO_IMAGE_OPTIMIZER_META, $state );

	return array(
		'status'  => 'optimized',
		'saved'   => $saved,
		'message' => sprintf(
			/* translators: 1: bytes saved (formatted), 2: WebP count, 3: AVIF count. */
			__( 'Optimized — saved %1$s (WebP: %2$d, AVIF: %3$d).', 'lynbro-image-optimizer' ),
			size_format( $saved ),
			$webp_count,
			$avif_count
		),
	);
}

/**
 * Resize an image file in place if it exceeds the max dimensions.
 *
 * Respects the spirit of big_image_size_threshold: we never upscale, and only
 * touch the file if it is genuinely larger than the cap.
 *
 * @param string $path       Absolute file path.
 * @param string $mime       MIME type.
 * @param int    $max_width  Max width in px.
 * @param int    $max_height Max height in px.
 * @return bool True if a resize happened.
 */
function lynbro_image_optimizer_maybe_resize( $path, $mime, $max_width, $max_height ) {
	if ( $max_width < 1 || $max_height < 1 || ! file_exists( $path ) ) {
		return false;
	}
	$size = @getimagesize( $path );
	if ( ! $size ) {
		return false;
	}
	list( $w, $h ) = $size;
	if ( $w <= $max_width && $h <= $max_height ) {
		return false;
	}

	$editor = wp_get_image_editor( $path );
	if ( is_wp_error( $editor ) ) {
		return false;
	}
	$editor->resize( $max_width, $max_height, false ); // No crop; keep aspect ratio.
	$saved = $editor->save( $path, $mime );
	return ! is_wp_error( $saved );
}

/**
 * Collect the original file plus every generated thumbnail file path.
 *
 * @param int $attachment_id Attachment ID.
 * @return string[] Absolute paths (deduplicated, existing).
 */
function lynbro_image_optimizer_attachment_files( $attachment_id ) {
	$paths   = array();
	$original = get_attached_file( $attachment_id );
	if ( $original && file_exists( $original ) ) {
		$paths[] = $original;
	}

	$meta = wp_get_attachment_metadata( $attachment_id );
	if ( is_array( $meta ) && ! empty( $meta['sizes'] ) && $original ) {
		$base = trailingslashit( dirname( $original ) );
		foreach ( $meta['sizes'] as $size ) {
			if ( empty( $size['file'] ) ) {
				continue;
			}
			$candidate = $base . $size['file'];
			if ( file_exists( $candidate ) ) {
				$paths[] = $candidate;
			}
		}
	}

	return array_values( array_unique( $paths ) );
}

/**
 * Total bytes occupied by an attachment's original + all generated sizes.
 *
 * @param int $attachment_id Attachment ID.
 * @return int Bytes.
 */
function lynbro_image_optimizer_attachment_bytes( $attachment_id ) {
	$total = 0;
	foreach ( lynbro_image_optimizer_attachment_files( $attachment_id ) as $file ) {
		$total += (int) @filesize( $file );
	}
	return $total;
}

/**
 * Auto-optimize newly uploaded images after WordPress generates their sizes.
 *
 * Hooked on wp_generate_attachment_metadata so all thumbnails already exist.
 * The work is light for a single image; bulk work always goes through the queue.
 *
 * @param array $metadata      Attachment metadata.
 * @param int   $attachment_id Attachment ID.
 * @return array Unmodified metadata.
 */
function lynbro_image_optimizer_auto_optimize_on_upload( $metadata, $attachment_id ) {
	if ( empty( lynbro_image_optimizer_get_option( 'auto_optimize', 1 ) ) ) {
		return $metadata;
	}
	if ( wp_attachment_is_image( $attachment_id ) ) {
		lynbro_image_optimizer_optimize_attachment( $attachment_id, false );
	}
	return $metadata;
}
add_filter( 'wp_generate_attachment_metadata', 'lynbro_image_optimizer_auto_optimize_on_upload', 20, 2 );

/**
 * Restore the backed-up original for an attachment and forget its state.
 *
 * @param int $attachment_id Attachment ID.
 * @return bool True on success.
 */
function lynbro_image_optimizer_restore_attachment( $attachment_id ) {
	$attachment_id = absint( $attachment_id );
	$before        = lynbro_image_optimizer_attachment_files( $attachment_id );
	if ( ! lynbro_image_optimizer_reset_to_original( $attachment_id ) ) {
		return false;
	}
	// The WebP/AVIF copies were made from the optimized files: left in place, the
	// front end would keep serving them, so visitors would not see the original.
	$files = array_unique( array_merge( $before, lynbro_image_optimizer_attachment_files( $attachment_id ) ) );
	foreach ( $files as $file ) {
		foreach ( array( '.webp', '.avif' ) as $ext ) {
			if ( file_exists( $file . $ext ) ) {
				wp_delete_file( $file . $ext );
			}
		}
	}
	delete_post_meta( $attachment_id, LYNBRO_IMAGE_OPTIMIZER_META );
	return true;
}

/**
 * Put the saved original back and rebuild every size from it.
 *
 * Used by restore and by a forced re-run, so a re-run always encodes from the
 * pristine file. The upload hook is held off while the sizes are rebuilt (it
 * would optimize them half-way), and the link to WordPress's own full-size
 * original ("-scaled" uploads) is kept.
 *
 * @param int $attachment_id Attachment ID.
 * @return bool False when there is no saved original or it cannot be copied.
 */
function lynbro_image_optimizer_reset_to_original( $attachment_id ) {
	$attachment_id = absint( $attachment_id );
	$dir           = lynbro_image_optimizer_backup_dir();
	$original_path = get_attached_file( $attachment_id );
	if ( '' === $dir || ! $original_path ) {
		return false;
	}
	$backup = $dir . $attachment_id . '-' . basename( $original_path );
	if ( ! file_exists( $backup ) ) {
		return false;
	}
	if ( ! @copy( $backup, $original_path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a failed copy is reported by the return value.
		return false;
	}
	clearstatcache();

	$old_meta = wp_get_attachment_metadata( $attachment_id );
	remove_filter( 'wp_generate_attachment_metadata', 'lynbro_image_optimizer_auto_optimize_on_upload', 20 );
	require_once ABSPATH . 'wp-admin/includes/image.php';
	$meta = wp_generate_attachment_metadata( $attachment_id, $original_path );
	add_filter( 'wp_generate_attachment_metadata', 'lynbro_image_optimizer_auto_optimize_on_upload', 20, 2 );
	if ( $meta ) {
		if ( is_array( $old_meta ) && ! empty( $old_meta['original_image'] ) && empty( $meta['original_image'] ) ) {
			$meta['original_image'] = $old_meta['original_image'];
		}
		wp_update_attachment_metadata( $attachment_id, $meta );
	}
	clearstatcache();
	return true;
}

/**
 * Remove generated next-gen siblings + backup when an attachment is deleted.
 *
 * @param int $attachment_id Attachment ID being deleted.
 * @return void
 */
function lynbro_image_optimizer_cleanup_on_delete( $attachment_id ) {
	foreach ( lynbro_image_optimizer_attachment_files( $attachment_id ) as $file ) {
		foreach ( array( '.webp', '.avif' ) as $ext ) {
			$sibling = $file . $ext;
			if ( file_exists( $sibling ) ) {
				wp_delete_file( $sibling );
			}
		}
	}
	$dir           = lynbro_image_optimizer_backup_dir();
	$original_path = get_attached_file( $attachment_id );
	if ( '' !== $dir && $original_path ) {
		$backup = $dir . $attachment_id . '-' . basename( $original_path );
		if ( file_exists( $backup ) ) {
			wp_delete_file( $backup );
		}
	}
}
add_action( 'delete_attachment', 'lynbro_image_optimizer_cleanup_on_delete' );
