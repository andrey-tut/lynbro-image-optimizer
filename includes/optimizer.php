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
		$made        = lynbro_image_optimizer_process_file( $file, $mime, $quality, $options, $caps );
		$webp_count += $made['webp'];
		$avif_count += $made['avif'];
	}
	lynbro_image_optimizer_save_real_metadata( $attachment_id );

	clearstatcache();
	$size_after = lynbro_image_optimizer_attachment_bytes( $attachment_id );
	$saved      = max( 0, $size_before - $size_after );

	// Disk the WebP/AVIF copies take, shown in the statistics next to the saving.
	$nextgen_bytes = lynbro_image_optimizer_nextgen_on_disk( $files )['bytes'];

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
 * Compress one file and make its WebP/AVIF copies, as the settings say.
 *
 * "Lossless" means a JPEG keeps every byte: the image libraries cannot re-encode a
 * JPEG without loss, so it is not re-encoded at all. PNG is lossless at every level.
 *
 * @param string              $file    Absolute path.
 * @param string              $mime    image/jpeg or image/png.
 * @param int                 $quality Effective JPEG quality.
 * @param array<string,mixed> $options Plugin options.
 * @param array<string,mixed> $caps    Server capabilities.
 * @return array{webp:int,avif:int} Copies made.
 */
function lynbro_image_optimizer_process_file( $file, $mime, $quality, $options, $caps ) {
	if ( 'image/jpeg' !== $mime || 'lossless' !== $options['compression_level'] ) {
		lynbro_image_optimizer_recompress( $file, $mime, $quality );
	}
	$made = array(
		'webp' => 0,
		'avif' => 0,
	);
	foreach ( array_keys( $made ) as $format ) {
		if ( ! empty( $options[ 'generate_' . $format ] ) && $caps[ $format ]
			&& lynbro_image_optimizer_generate_nextgen( $file, $format, (int) $options[ $format . '_quality' ] ) ) {
			$made[ $format ] = 1;
		}
	}
	return $made;
}

/**
 * The WebP/AVIF copies that exist next to the given files.
 *
 * @param string[] $files Absolute paths.
 * @return array{webp:int,avif:int,bytes:int}
 */
function lynbro_image_optimizer_nextgen_on_disk( $files ) {
	$out = array(
		'webp'  => 0,
		'avif'  => 0,
		'bytes' => 0,
	);
	foreach ( array_unique( $files ) as $file ) {
		foreach ( array( 'webp', 'avif' ) as $format ) {
			if ( file_exists( $file . '.' . $format ) ) {
				++$out[ $format ];
				$out['bytes'] += (int) filesize( $file . '.' . $format );
			}
		}
	}
	return $out;
}

/**
 * Attachment metadata with the width, height and byte sizes the files really have.
 *
 * srcset is built from these numbers: after a resize a 2560 px file announced as
 * "4000w" makes the browser pick the wrong one.
 *
 * @param int                      $attachment_id Attachment ID.
 * @param array<string,mixed>|null $meta          Metadata; null reads the stored one.
 * @return array<string,mixed>|false
 */
function lynbro_image_optimizer_real_metadata( $attachment_id, $meta = null ) {
	$meta = is_array( $meta ) ? $meta : wp_get_attachment_metadata( $attachment_id, true );
	$file = get_attached_file( $attachment_id );
	if ( ! is_array( $meta ) || ! $file || ! file_exists( $file ) ) {
		return $meta;
	}
	clearstatcache();
	$size = @getimagesize( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- unreadable files keep their stored numbers.
	if ( is_array( $size ) && ! empty( $size[0] ) && ! empty( $size[1] ) ) {
		$meta['width']  = (int) $size[0];
		$meta['height'] = (int) $size[1];
	}
	if ( isset( $meta['filesize'] ) ) {
		$meta['filesize'] = (int) filesize( $file );
	}
	if ( ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
		$dir = trailingslashit( dirname( $file ) );
		foreach ( $meta['sizes'] as $name => $info ) {
			if ( isset( $info['filesize'], $info['file'] ) && file_exists( $dir . $info['file'] ) ) {
				$meta['sizes'][ $name ]['filesize'] = (int) filesize( $dir . $info['file'] );
			}
		}
	}
	return $meta;
}

/**
 * Store the real numbers when they differ from what is stored.
 *
 * @param int $attachment_id Attachment ID.
 * @return bool Whether the metadata was corrected.
 */
function lynbro_image_optimizer_save_real_metadata( $attachment_id ) {
	$old = wp_get_attachment_metadata( $attachment_id, true );
	$new = lynbro_image_optimizer_real_metadata( $attachment_id, $old );
	if ( ! is_array( $new ) || $new === $old ) {
		return false;
	}
	wp_update_attachment_metadata( $attachment_id, $new );
	return true;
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
	lynbro_image_optimizer_apply_rotation( $editor );
	$editor->resize( $max_width, $max_height, false ); // No crop; keep aspect ratio.
	if ( 'image/jpeg' === $mime ) {
		// The compression step that follows sets the final quality; a low one here would count twice.
		$editor->set_quality( 95 );
	}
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
	if ( ! wp_attachment_is_image( $attachment_id ) ) {
		return $metadata;
	}
	if ( lynbro_image_optimizer_is_done( $attachment_id ) ) {
		lynbro_image_optimizer_optimize_rebuilt_files( $attachment_id, $metadata );
	} else {
		lynbro_image_optimizer_optimize_attachment( $attachment_id, false );
	}
	// WordPress saves what this filter returns, so it must carry the new numbers.
	return lynbro_image_optimizer_real_metadata( $attachment_id, $metadata );
}
add_filter( 'wp_generate_attachment_metadata', 'lynbro_image_optimizer_auto_optimize_on_upload', 20, 2 );

/**
 * Thumbnails were rebuilt for an image that is already optimized (a new theme with
 * its own sizes, "Regenerate Thumbnails", `wp media regenerate`): treat the new files.
 *
 * Only files written during this request count. A file date alone proves nothing
 * (moving a site renews all of them), and compressing an old file again costs quality.
 *
 * @param int                 $attachment_id Attachment ID.
 * @param array<string,mixed> $metadata      Metadata just generated, maybe not stored yet.
 * @return int Files treated.
 */
function lynbro_image_optimizer_optimize_rebuilt_files( $attachment_id, $metadata ) {
	$mime = get_post_mime_type( $attachment_id );
	$caps = lynbro_image_optimizer_capabilities();
	$full = get_attached_file( $attachment_id );
	if ( ! in_array( $mime, lynbro_image_optimizer_supported_mimes(), true ) || 'none' === $caps['library'] || ! $full ) {
		return 0;
	}
	$files = lynbro_image_optimizer_attachment_files( $attachment_id );
	foreach ( (array) ( $metadata['sizes'] ?? array() ) as $size ) {
		if ( ! empty( $size['file'] ) ) {
			$files[] = trailingslashit( dirname( $full ) ) . $size['file'];
		}
	}
	$state   = lynbro_image_optimizer_get_state( $attachment_id );
	$started = isset( $_SERVER['REQUEST_TIME'] ) ? (int) $_SERVER['REQUEST_TIME'] : time();
	$since   = max( $started, (int) ( $state['time'] ?? 0 ) + 1 );
	$options = lynbro_image_optimizer_get_options();
	$quality = lynbro_image_optimizer_effective_jpeg_quality( $options['compression_level'], (int) $options['jpeg_quality'] );
	$n       = 0;
	clearstatcache();
	foreach ( array_unique( $files ) as $file ) {
		if ( file_exists( $file ) && (int) filemtime( $file ) >= $since ) {
			lynbro_image_optimizer_process_file( $file, $mime, $quality, $options, $caps );
			++$n;
		}
	}
	if ( $n > 0 ) {
		// The statistics follow the files on disk; the saving counted earlier stays.
		clearstatcache();
		$files                = array_filter( array_unique( $files ), 'file_exists' );
		$copies               = lynbro_image_optimizer_nextgen_on_disk( $files );
		$state['webp']        = $copies['webp'];
		$state['avif']        = $copies['avif'];
		$state['nextgen']     = $copies['bytes'];
		$state['size_after']  = array_sum( array_map( 'filesize', $files ) );
		$state['size_before'] = $state['size_after'] + (int) ( $state['saved'] ?? 0 );
		$state['time']        = time();
		update_post_meta( $attachment_id, LYNBRO_IMAGE_OPTIMIZER_META, $state );
	}
	return $n;
}

/**
 * After an update from a version before 0.8.3: correct the stored width and height
 * of images those versions had resized. Runs once, in the background.
 *
 * @return void
 */
function lynbro_image_optimizer_maybe_upgrade() {
	$from = (string) get_option( 'lynbro_image_optimizer_version', '' );
	if ( LYNBRO_IMAGE_OPTIMIZER_VERSION === $from ) {
		return;
	}
	update_option( 'lynbro_image_optimizer_version', LYNBRO_IMAGE_OPTIMIZER_VERSION );
	if ( version_compare( '' === $from ? '0' : $from, '0.8.3', '<' ) && ! wp_next_scheduled( 'lynbro_image_optimizer_fix_metadata_event' ) ) {
		wp_schedule_single_event( time() + 30, 'lynbro_image_optimizer_fix_metadata_event' );
	}
}
add_action( 'init', 'lynbro_image_optimizer_maybe_upgrade' );

/**
 * One background batch of the correction: at most 200 images or 15 seconds, then
 * the next batch is scheduled from where this one stopped. No image file is touched.
 *
 * @return void
 */
function lynbro_image_optimizer_fix_metadata_batch() {
	global $wpdb;
	$cursor = (int) get_option( 'lynbro_image_optimizer_fix_cursor', 0 );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time background pass over our own post meta.
	$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id > %d ORDER BY post_id ASC LIMIT 200", LYNBRO_IMAGE_OPTIMIZER_META, $cursor ) ) );
	$end = time() + 15;
	foreach ( $ids as $id ) {
		lynbro_image_optimizer_save_real_metadata( $id );
		$cursor = $id;
		if ( time() >= $end ) {
			break;
		}
	}
	if ( ! $ids || ( count( $ids ) < 200 && end( $ids ) === $cursor ) ) {
		delete_option( 'lynbro_image_optimizer_fix_cursor' );
		return;
	}
	update_option( 'lynbro_image_optimizer_fix_cursor', $cursor, false );
	wp_schedule_single_event( time() + 30, 'lynbro_image_optimizer_fix_metadata_event' );
}
add_action( 'lynbro_image_optimizer_fix_metadata_event', 'lynbro_image_optimizer_fix_metadata_batch' );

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
