<?php
/**
 * Optimization engine — low-level, fully local image processing.
 *
 * Detects the available image library (Imagick preferred, GD fallback) and its
 * capabilities (WebP / AVIF support), then re-encodes / converts images. There
 * is NO external API, NO cloud, NO credits, and NO bundled binaries — only the
 * native GD/Imagick extensions already present on the server are used.
 *
 * @package LynbroImageOptimizer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Detect server image-processing capabilities, cached for the request.
 *
 * @return array{
 *   imagick:bool, gd:bool,
 *   webp:bool, avif:bool,
 *   library:string
 * }
 */
function lynbro_image_optimizer_capabilities() {
	static $caps = null;
	if ( null !== $caps ) {
		return $caps;
	}

	$has_imagick = class_exists( 'Imagick' );
	$has_gd      = function_exists( 'imagecreatetruecolor' );

	$webp = false;
	$avif = false;

	if ( $has_imagick ) {
		try {
			$formats = array_map( 'strtoupper', (array) Imagick::queryFormats() );
			$webp    = in_array( 'WEBP', $formats, true );
			$avif    = in_array( 'AVIF', $formats, true );
		} catch ( Exception $e ) {
			$webp = false;
			$avif = false;
		}
	}

	// GD can also encode WebP (and AVIF on PHP 8.1+ with libavif).
	if ( $has_gd ) {
		if ( function_exists( 'imagewebp' ) ) {
			$webp = true;
		}
		if ( function_exists( 'imageavif' ) ) {
			// imageavif exists on PHP 8.1+, but only works if libavif is compiled in.
			$avif = $avif || lynbro_image_optimizer_gd_supports_avif();
		}
	}

	$caps = array(
		'imagick' => $has_imagick,
		'gd'      => $has_gd,
		'webp'    => $webp,
		'avif'    => $avif,
		'library' => $has_imagick ? 'imagick' : ( $has_gd ? 'gd' : 'none' ),
	);

	/**
	 * Filter the detected capabilities (e.g. to force-disable AVIF on a host).
	 *
	 * @param array $caps Capability map.
	 */
	return $caps = apply_filters( 'lynbro_image_optimizer_capabilities', $caps );
}

/**
 * Probe whether GD's imageavif() actually works (libavif present).
 *
 * imageavif() can exist as a symbol yet throw if libavif was not compiled in,
 * so we attempt a tiny encode into a memory buffer once.
 *
 * @return bool
 */
function lynbro_image_optimizer_gd_supports_avif() {
	static $ok = null;
	if ( null !== $ok ) {
		return $ok;
	}
	if ( ! function_exists( 'imageavif' ) || ! function_exists( 'imagecreatetruecolor' ) ) {
		return $ok = false;
	}
	$img = @imagecreatetruecolor( 2, 2 );
	if ( ! $img ) {
		return $ok = false;
	}
	ob_start();
	$result = @imageavif( $img, null, 50 );
	ob_end_clean();
	imagedestroy( $img );
	return $ok = (bool) $result;
}

/**
 * Map our compression level + quality option to an effective JPEG quality.
 *
 * @param string $level   lossless|glossy|lossy.
 * @param int    $quality Base quality option (1-100).
 * @return int Effective quality.
 */
function lynbro_image_optimizer_effective_jpeg_quality( $level, $quality ) {
	switch ( $level ) {
		case 'lossless':
			return 95;
		case 'lossy':
			return max( 1, min( 100, (int) $quality - 10 ) );
		case 'glossy':
		default:
			return max( 1, min( 100, (int) $quality ) );
	}
}

/**
 * Re-encode a JPEG/PNG in place at the given quality, stripping metadata.
 *
 * Uses WordPress's own image editor (which wraps Imagick/GD) so it respects the
 * site's preferred library and handles orientation/colour profiles correctly.
 *
 * @param string $path    Absolute path to the image file.
 * @param string $mime    Image MIME type.
 * @param int    $quality JPEG quality (1-100). Ignored for PNG.
 * @return bool True on success.
 */
function lynbro_image_optimizer_recompress( $path, $mime, $quality ) {
	// Direct check is intentional: this is a local uploads file we re-encode in
	// place with WP's image editor; WP_Filesystem adds no value for a writability
	// pre-flight here and the path never comes from user input.
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
	if ( ! file_exists( $path ) || ! is_writable( $path ) ) {
		return false;
	}
	if ( ! in_array( $mime, array( 'image/jpeg', 'image/png' ), true ) ) {
		return false;
	}

	$editor = wp_get_image_editor( $path );
	if ( is_wp_error( $editor ) ) {
		return false;
	}

	lynbro_image_optimizer_apply_rotation( $editor );
	if ( 'image/jpeg' === $mime ) {
		$editor->set_quality( max( 1, min( 100, (int) $quality ) ) );
	}

	// Write the re-encoded copy next to the original and keep it only when it is
	// really smaller. Re-encoding an already well-compressed PNG through GD or
	// Imagick can make it bigger (a 2.46 MB PNG became 3.51 MB on nailshub.dk).
	$tmp   = $path . '.lynbro-tmp.' . ( 'image/png' === $mime ? 'png' : 'jpg' );
	$saved = $editor->save( $tmp, $mime );
	if ( is_wp_error( $saved ) || empty( $saved['path'] ) || ! file_exists( $saved['path'] ) ) {
		if ( file_exists( $tmp ) ) {
			wp_delete_file( $tmp );
		}
		return false;
	}

	return lynbro_image_optimizer_keep_if_smaller( $saved['path'], $path );
}

/**
 * Turn the pixels the way the EXIF orientation says before a file is re-encoded.
 *
 * WordPress does this for new uploads since 5.3; older photos still rely on the
 * EXIF tag, which GD drops when it saves, so they would end up lying on their side.
 *
 * @param WP_Image_Editor $editor Editor with the image loaded.
 * @return void
 */
function lynbro_image_optimizer_apply_rotation( $editor ) {
	if ( method_exists( $editor, 'maybe_exif_rotate' ) ) {
		$editor->maybe_exif_rotate();
	}
}

/**
 * Replace $target with $candidate only when the candidate is smaller.
 *
 * The candidate is always removed afterwards; the target is never left
 * half-written because the swap is a rename within one directory.
 *
 * @param string $candidate Freshly written file.
 * @param string $target    File to replace.
 * @return bool True when the target was replaced.
 */
function lynbro_image_optimizer_keep_if_smaller( $candidate, $target ) {
	clearstatcache();
	$new = (int) @filesize( $candidate ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a vanished temp file reads as 0 and is discarded.
	$old = (int) @filesize( $target ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- same.

	if ( $new > 0 && $old > 0 && $new < $old ) {
		// Same-directory rename keeps the swap atomic; WP_Filesystem::move() is not atomic.
		if ( @rename( $candidate, $target ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged
			return true;
		}
	}
	if ( file_exists( $candidate ) ) {
		wp_delete_file( $candidate );
	}
	return false;
}

/**
 * Generate a next-gen (WebP/AVIF) sibling for a source image.
 *
 * Writes `<file>.webp` / `<file>.avif` next to the original, so existing URLs
 * are untouched and delivery can offer them via <picture>.
 *
 * @param string $source  Absolute path to the source JPEG/PNG.
 * @param string $format  'webp' or 'avif'.
 * @param int    $quality Quality (1-100).
 * @return string|false Path to the generated file, or false on failure.
 */
function lynbro_image_optimizer_generate_nextgen( $source, $format, $quality ) {
	$caps = lynbro_image_optimizer_capabilities();
	if ( 'webp' === $format && empty( $caps['webp'] ) ) {
		return false;
	}
	if ( 'avif' === $format && empty( $caps['avif'] ) ) {
		return false;
	}
	if ( ! file_exists( $source ) ) {
		return false;
	}

	$target  = $source . '.' . $format;
	$quality = max( 1, min( 100, (int) $quality ) );

	$editor = wp_get_image_editor( $source );
	if ( is_wp_error( $editor ) ) {
		return false;
	}
	lynbro_image_optimizer_apply_rotation( $editor );
	$editor->set_quality( $quality );

	$mime  = 'webp' === $format ? 'image/webp' : 'image/avif';
	$saved = $editor->save( $target, $mime );

	if ( is_wp_error( $saved ) || empty( $saved['path'] ) || ! file_exists( $saved['path'] ) ) {
		return false;
	}

	// A next-gen copy that is not smaller than its source only costs bandwidth:
	// delivery would serve it instead of the original. Drop it.
	clearstatcache();
	if ( (int) @filesize( $saved['path'] ) >= (int) @filesize( $source ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- unreadable sizes read as 0.
		wp_delete_file( $saved['path'] );
		return false;
	}
	return $saved['path'];
}

/**
 * Human-readable summary of the engine status for the admin UI.
 *
 * @return string
 */
function lynbro_image_optimizer_engine_summary() {
	$caps = lynbro_image_optimizer_capabilities();
	if ( 'none' === $caps['library'] ) {
		return __( 'No image library found (GD or Imagick required).', 'lynbro-image-optimizer' );
	}
	$lib   = 'imagick' === $caps['library'] ? 'Imagick' : 'GD';
	$webp  = $caps['webp'] ? __( 'yes', 'lynbro-image-optimizer' ) : __( 'no', 'lynbro-image-optimizer' );
	$avif  = $caps['avif'] ? __( 'yes', 'lynbro-image-optimizer' ) : __( 'no', 'lynbro-image-optimizer' );

	/* translators: 1: library name, 2: WebP support, 3: AVIF support. */
	return sprintf( __( 'Engine: %1$s · WebP: %2$s · AVIF: %3$s', 'lynbro-image-optimizer' ), $lib, $webp, $avif );
}
