<?php
/**
 * Front-end delivery of next-gen formats via <picture> rewriting.
 *
 * We deliberately use content-side <picture> wrapping rather than .htaccess
 * rewrites: it is server-agnostic (works on Nginx/Apache/LiteSpeed), avoids
 * conflicts with caching layers, and degrades gracefully — browsers that don't
 * support AVIF/WebP fall back to the original <img>.
 *
 * For each <img> whose source has a generated .webp/.avif sibling on disk, we
 * wrap it in a <picture> offering AVIF then WebP then the original.
 *
 * @package LynbroImageOptimizer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Whether next-gen delivery is enabled and the engine produced anything.
 *
 * @return bool
 */
function lynbro_image_optimizer_delivery_enabled() {
	if ( is_admin() || is_feed() ) {
		return false;
	}
	return ! empty( lynbro_image_optimizer_get_option( 'serve_nextgen', 1 ) );
}

/**
 * Rewrite the post content, wrapping eligible <img> tags in <picture>.
 *
 * @param string $content Post/HTML content.
 * @return string
 */
function lynbro_image_optimizer_rewrite_content( $content ) {
	if ( ! lynbro_image_optimizer_delivery_enabled() || '' === trim( (string) $content ) ) {
		return $content;
	}
	if ( false === stripos( $content, '<img' ) ) {
		return $content;
	}

	// A <picture> the theme or another plugin already printed is matched as a whole
	// and left alone: a <picture> inside a <picture> is invalid and hides the image's
	// own sources.
	$out = preg_replace_callback(
		'/<picture\b.*?<\/picture\s*>|<img\b[^>]*>/is',
		'lynbro_image_optimizer_wrap_img',
		$content
	);
	// null = the regex engine gave up (backtrack limit on a huge page): show the page as it is.
	return null === $out ? $content : $out;
}
add_filter( 'the_content', 'lynbro_image_optimizer_rewrite_content', 20 );
add_filter( 'post_thumbnail_html', 'lynbro_image_optimizer_rewrite_content', 20 );
add_filter( 'wp_get_attachment_image', 'lynbro_image_optimizer_rewrite_attachment_image', 20, 2 );

/**
 * Images a theme, widget or block prints with wp_get_attachment_image() (archive
 * cards, sliders, image widgets) get the same <picture> as images in the content.
 *
 * Only while a front-end page is rendered (after template_redirect): the same
 * function builds markup that code saves into post content (imports, WP-CLI,
 * cron, REST, AJAX), and a stored <picture> would outlive its WebP/AVIF files.
 * Skipped too: the custom logo, which themes often style with a child selector
 * (".custom-logo-link > img") that a <picture> wrapper would break. An image
 * already wrapped is never wrapped again (data-lynbro-io), so a featured image
 * that also passes through post_thumbnail_html stays one <picture>.
 *
 * @param string $html          The <img> tag.
 * @param int    $attachment_id Attachment ID.
 * @return string
 */
function lynbro_image_optimizer_rewrite_attachment_image( $html, $attachment_id = 0 ) {
	if ( ! did_action( 'template_redirect' ) || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
		return $html;
	}
	if ( false !== strpos( (string) $html, 'custom-logo' ) ) {
		return $html;
	}
	/**
	 * Whether an image printed by wp_get_attachment_image() is wrapped in <picture>.
	 *
	 * @param bool   $wrap          Default true.
	 * @param int    $attachment_id Attachment ID.
	 * @param string $html          The <img> tag.
	 */
	if ( ! apply_filters( 'lynbro_image_optimizer_wrap_attachment_image', true, (int) $attachment_id, $html ) ) {
		return $html;
	}
	return lynbro_image_optimizer_rewrite_content( $html );
}

/**
 * Wrap a single <img> match in a <picture> with AVIF/WebP sources if available.
 *
 * @param array $match Regex match; $match[0] is the full <img> tag.
 * @return string
 */
function lynbro_image_optimizer_wrap_img( $match ) {
	$img = $match[0];

	// Don't double-wrap, and leave an existing <picture> as it is.
	if ( 0 === stripos( $img, '<picture' ) || false !== stripos( $img, 'data-lynbro-io' ) ) {
		return $img;
	}

	// Extract the src URL.
	if ( ! preg_match( '/\ssrc=("|\')(.*?)\1/i', $img, $m ) ) {
		return $img;
	}
	$src = $m[2];

	// A <source> with width descriptors needs the img's sizes: without it the
	// browser assumes 100vw and fetches the largest candidate.
	$sizes = preg_match( '/\ssizes=("|\')(.*?)\1/i', $img, $sm ) ? $sm[2] : '';

	$sources = '';
	foreach ( array( 'avif' => 'image/avif', 'webp' => 'image/webp' ) as $ext => $type ) {
		$nextgen_url = lynbro_image_optimizer_nextgen_url( $src, $ext );
		if ( $nextgen_url ) {
			$srcset   = lynbro_image_optimizer_rewrite_srcset( $img, $ext );
			$attr     = '' !== $srcset ? $srcset : esc_url( $nextgen_url );
			$sources .= '<source type="' . esc_attr( $type ) . '" srcset="' . esc_attr( $attr ) . '"'
				. ( '' !== $srcset && '' !== $sizes ? ' sizes="' . esc_attr( $sizes ) . '"' : '' ) . '>';
		}
	}

	if ( '' === $sources ) {
		return $img;
	}

	// Mark the img so we never re-process it.
	$img = preg_replace( '/<img\b/i', '<img data-lynbro-io="1"', $img, 1 );

	// display:contents takes the wrapper out of the layout. As a box of its own it broke
	// rules written for "figure > img": a cropped gallery (img height 100%) showed
	// photos of different heights.
	return '<picture style="display:contents">' . $sources . $img . '</picture>';
}

/**
 * Resolve the on-disk next-gen sibling URL for a given image URL, if it exists.
 *
 * @param string $url Original image URL.
 * @param string $ext webp|avif.
 * @return string|false Next-gen URL or false.
 */
function lynbro_image_optimizer_nextgen_url( $url, $ext ) {
	$path = lynbro_image_optimizer_url_to_path( $url );
	if ( ! $path ) {
		return false;
	}
	$sibling = $path . '.' . $ext;
	if ( ! file_exists( $sibling ) ) {
		return false;
	}
	return $url . '.' . $ext;
}

/**
 * Rebuild the srcset of an <img> pointing each candidate at its next-gen sibling.
 *
 * Only URLs that actually have a sibling on disk are kept, preserving the width
 * descriptors so the browser still picks the right resolution.
 *
 * @param string $img <img> tag HTML.
 * @param string $ext webp|avif.
 * @return string New srcset value, or '' if none.
 */
function lynbro_image_optimizer_rewrite_srcset( $img, $ext ) {
	if ( ! preg_match( '/\ssrcset=("|\')(.*?)\1/i', $img, $m ) ) {
		return '';
	}
	$candidates = array_map( 'trim', explode( ',', $m[2] ) );
	$out        = array();

	foreach ( $candidates as $candidate ) {
		$parts = preg_split( '/\s+/', $candidate, 2 );
		$url   = $parts[0] ?? '';
		$desc  = $parts[1] ?? '';
		if ( '' === $url ) {
			continue;
		}
		$nextgen = lynbro_image_optimizer_nextgen_url( $url, $ext );
		if ( $nextgen ) {
			$out[] = trim( $nextgen . ' ' . $desc );
		}
	}

	return implode( ', ', $out );
}

/**
 * Convert a same-site URL into an absolute filesystem path within uploads.
 *
 * Returns false for external URLs or anything outside the uploads dir, so we
 * never touch files we don't own.
 *
 * @param string $url Image URL.
 * @return string|false Absolute path or false.
 */
function lynbro_image_optimizer_url_to_path( $url ) {
	$uploads = wp_upload_dir();
	if ( ! empty( $uploads['error'] ) ) {
		return false;
	}
	$baseurl = $uploads['baseurl'];
	$basedir = $uploads['basedir'];

	// Normalize protocol-relative and scheme differences.
	$url     = set_url_scheme( $url );
	$baseurl = set_url_scheme( $baseurl );

	if ( 0 !== strpos( $url, $baseurl ) ) {
		return false;
	}
	$relative = ltrim( substr( $url, strlen( $baseurl ) ), '/' );
	// Strip any query string.
	$relative = preg_replace( '/\?.*$/', '', $relative );
	if ( false !== strpos( $relative, '..' ) ) {
		return false;
	}
	$path = trailingslashit( $basedir ) . $relative;
	// Non-ASCII file names (blåbær.jpg) are often percent-encoded in the URL.
	if ( false !== strpos( $relative, '%' ) && ! file_exists( $path ) ) {
		$decoded = rawurldecode( $relative );
		if ( false !== strpos( $decoded, '..' ) || false !== strpos( $decoded, "\0" ) ) {
			return false;
		}
		$path = trailingslashit( $basedir ) . $decoded;
	}
	return $path;
}
