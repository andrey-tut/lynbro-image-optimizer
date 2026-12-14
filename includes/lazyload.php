<?php
/**
 * Lazy-load with zero CLS.
 *
 * WordPress core already adds loading="lazy" since 5.5. This module makes sure
 * width/height are always present (so the browser reserves space and avoids
 * Cumulative Layout Shift), marks the likely LCP image as fetchpriority="high",
 * and optionally enables a lightweight low-quality placeholder.
 *
 * @package LynbroImageOptimizer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Whether lazy-load enhancements are active on the front end.
 *
 * @return bool
 */
function lynbro_image_optimizer_lazyload_enabled() {
	if ( is_admin() || is_feed() ) {
		return false;
	}
	return ! empty( lynbro_image_optimizer_get_option( 'lazyload_enabled', 1 ) );
}

/**
 * Ensure content images always carry loading="lazy".
 *
 * @param string $value The current default value for the loading attribute.
 * @return string
 */
function lynbro_image_optimizer_force_lazy( $value ) {
	if ( ! lynbro_image_optimizer_lazyload_enabled() ) {
		return $value;
	}
	return $value ? $value : 'lazy';
}
add_filter( 'wp_lazy_loading_enabled', '__return_true' );

/**
 * Guarantee width/height attributes on attachment images (CLS protection).
 *
 * @param array        $attr       Image attributes.
 * @param WP_Post      $attachment Attachment post object.
 * @param string|array $size       Requested size.
 * @return array
 */
function lynbro_image_optimizer_ensure_dimensions( $attr, $attachment, $size ) {
	if ( ! lynbro_image_optimizer_lazyload_enabled() ) {
		return $attr;
	}
	if ( ( empty( $attr['width'] ) || empty( $attr['height'] ) ) && $attachment instanceof WP_Post ) {
		$src = wp_get_attachment_image_src( $attachment->ID, $size );
		if ( $src && ! empty( $src[1] ) && ! empty( $src[2] ) ) {
			$attr['width']  = (int) $src[1];
			$attr['height'] = (int) $src[2];
		}
	}
	// Not on the image WordPress itself picked as the main one (fetchpriority
	// high, no loading attribute): "fetch it first, but lazily" contradicts itself.
	if ( empty( $attr['loading'] ) && 'high' !== ( $attr['fetchpriority'] ?? '' ) ) {
		$attr['loading'] = 'lazy';
	}
	return $attr;
}
add_filter( 'wp_get_attachment_image_attributes', 'lynbro_image_optimizer_ensure_dimensions', 10, 3 );

/**
 * Mark the first/featured content image as the LCP candidate.
 *
 * fetchpriority="high" on the LCP image (and removing lazy from it) improves the
 * Largest Contentful Paint metric; we apply it to the post thumbnail.
 *
 * @param array        $attr       Image attributes.
 * @param WP_Post      $attachment Attachment post object.
 * @param string|array $size       Requested size.
 * @return array
 */
function lynbro_image_optimizer_prioritize_lcp( $attr, $attachment, $size ) {
	if ( ! lynbro_image_optimizer_lazyload_enabled() ) {
		return $attr;
	}
	// Only the featured image of the page being viewed. "The first image asked
	// for" was the old rule, and on a page whose hero is text that first image
	// sat far below the fold: it was fetched first and eagerly, and the real LCP
	// (the hero) came 0.3-0.7 s later on slow 4G (best-choice.dk, 01.12.2026).
	// Every other image is left to WordPress' own loading heuristics.
	static $done = false;
	if ( $done || ! is_singular() ) {
		return $attr;
	}
	$attachment_id = $attachment instanceof WP_Post ? (int) $attachment->ID : (int) $attachment;
	$is_featured   = $attachment_id && (int) get_post_thumbnail_id( get_queried_object_id() ) === $attachment_id;

	/**
	 * Whether this image is the page's main image, fetched first and not lazily.
	 *
	 * @param bool         $prioritize Default: the featured image of the viewed page.
	 * @param int          $attachment Attachment ID.
	 * @param string|array $size       Requested size.
	 */
	if ( ! apply_filters( 'lynbro_image_optimizer_prioritize_lcp', $is_featured, $attachment_id, $size ) ) {
		return $attr;
	}
	$done                  = true;
	$attr['fetchpriority'] = 'high';
	$attr['loading']       = 'eager';
	return $attr;
}
add_filter( 'wp_get_attachment_image_attributes', 'lynbro_image_optimizer_prioritize_lcp', 20, 3 );
