<?php
/**
 * AI module options: defaults, whitelists and cost estimation.
 *
 * The AI module is an opt-in extension of the (always-local) optimizer. It runs
 * on the WordPress AI Client (WP 7.0+): the site owner connects an AI provider
 * under Settings → Connectors, so this plugin stores no API key at all.
 *
 * The AI option keys live in the SAME options array as the rest of the plugin
 * (`lynbro_image_optimizer_options`). Because the core sanitizer rebuilds the
 * clean array from scratch, this file hooks the shared
 * `lynbro_image_optimizer_sanitize_options` filter to merge in the AI fields and
 * the `lynbro_image_optimizer_default_options` filter to seed their defaults.
 *
 * @package LynbroImageOptimizer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Allowed AI image shapes (whitelist): square, landscape, portrait, or let the
 * provider decide. Stored as sizes for compatibility with earlier versions.
 *
 * @return array<int,string>
 */
function lynbro_image_optimizer_ai_allowed_sizes() {
	return array( '1024x1024', '1024x1536', '1536x1024', 'auto' );
}

/**
 * Allowed metadata-write targets (whitelist) for the apply step.
 *
 * @return array<int,string>
 */
function lynbro_image_optimizer_ai_allowed_fields() {
	return array( 'alt', 'title', 'caption', 'description' );
}

/**
 * Allowed batch scopes (whitelist).
 *
 * @return array<int,string>
 */
function lynbro_image_optimizer_ai_allowed_scopes() {
	return array( 'single', 'block', 'page', 'all' );
}

/**
 * Whether the AI module is enabled by the site owner.
 *
 * @return bool
 */
function lynbro_image_optimizer_ai_enabled() {
	return (bool) lynbro_image_optimizer_get_option( 'ai_enabled', 0 );
}

/**
 * AI default options, merged into the plugin defaults via the filter.
 *
 * @param array $defaults Existing defaults.
 * @return array
 */
function lynbro_image_optimizer_ai_default_options( $defaults ) {
	$defaults['ai_enabled']    = 0;            // Opt-in module.
	$defaults['ai_image_size'] = '1024x1024';
	// Per-op token estimate used only to PREVIEW cost before spending money.
	$defaults['ai_meta_tokens_est'] = 1500;         // input+output tokens per metadata op.
	return $defaults;
}
add_filter( 'lynbro_image_optimizer_default_options', 'lynbro_image_optimizer_ai_default_options' );

/**
 * Sanitize and merge the AI fields into the clean options array.
 *
 * Keys of earlier versions (ai_api_key, models, quality) are not carried over,
 * so the next save removes a stored key from the database.
 *
 * @param array $clean Sanitized core options.
 * @param array $input Raw submitted input.
 * @return array
 */
function lynbro_image_optimizer_ai_sanitize_options( $clean, $input ) {
	$current = lynbro_image_optimizer_get_options();

	// Only touch AI fields when the AI form was submitted; otherwise preserve the
	// current AI values so saving the main Settings tab never disables the module.
	$section = isset( $input['_lio_section'] ) ? sanitize_key( $input['_lio_section'] ) : 'settings';
	if ( 'ai' !== $section ) {
		$defaults = lynbro_image_optimizer_ai_default_options( array() );
		foreach ( array( 'ai_enabled', 'ai_image_size', 'ai_meta_tokens_est' ) as $k ) {
			$clean[ $k ] = isset( $current[ $k ] ) ? $current[ $k ] : $defaults[ $k ];
		}
		return $clean;
	}

	$clean['ai_enabled'] = empty( $input['ai_enabled'] ) ? 0 : 1;

	// Image shape (whitelist).
	$size                   = isset( $input['ai_image_size'] ) ? sanitize_text_field( $input['ai_image_size'] ) : '1024x1024';
	$clean['ai_image_size'] = in_array( $size, lynbro_image_optimizer_ai_allowed_sizes(), true ) ? $size : '1024x1024';

	// Per-op token estimate (200 - 8000), used only for the cost preview.
	$clean['ai_meta_tokens_est'] = isset( $input['ai_meta_tokens_est'] ) ? min( 8000, max( 200, absint( $input['ai_meta_tokens_est'] ) ) ) : 1500;

	return $clean;
}
add_filter( 'lynbro_image_optimizer_sanitize_options', 'lynbro_image_optimizer_ai_sanitize_options', 10, 2 );

/* ------------------------------------------------------------------------
 * Cost estimation (PREVIEW only — shown and confirmed before spending money)
 * ---------------------------------------------------------------------- */

/**
 * Rough USD price table per 1M tokens / per image, used ONLY to preview an
 * estimated cost so the user can confirm before any billable call. These are
 * deliberately conservative round numbers; the real charge is on the user's
 * own AI provider account. Filterable so prices can be tuned without a release.
 *
 * @return array<string,float>
 */
function lynbro_image_optimizer_ai_price_table() {
	$table = array(
		// USD per 1,000,000 combined tokens (blended in+out, conservative).
		'text_per_mtok'  => 2.0,
		// USD per generated/edited image at the default 1024² medium quality.
		'image_per_op'   => 0.04,
	);
	/**
	 * Filter the AI cost-preview price table.
	 *
	 * @param array $table Price table.
	 */
	return apply_filters( 'lynbro_image_optimizer_ai_price_table', $table );
}

/**
 * Estimate the cost of a job of N operations of a given kind.
 *
 * @param string $kind  'metadata'|'image'.
 * @param int    $count Number of operations.
 * @return array{count:int,kind:string,usd:float,note:string}
 */
function lynbro_image_optimizer_ai_estimate_cost( $kind, $count ) {
	$count = max( 0, (int) $count );
	$table = lynbro_image_optimizer_ai_price_table();

	if ( 'image' === $kind ) {
		$tokens_per_op = 0;
		$usd_per_op    = (float) $table['image_per_op'];
	} else {
		$kind          = 'metadata';
		$tokens_per_op = (int) lynbro_image_optimizer_get_option( 'ai_meta_tokens_est', 1500 );
		$usd_per_op    = ( $tokens_per_op / 1000000 ) * (float) $table['text_per_mtok'];
	}
	$usd = $count * $usd_per_op;

	return array(
		'count'         => $count,
		'kind'          => $kind,
		'tokens_per_op' => $tokens_per_op,
		'tokens_total'  => $tokens_per_op * $count,
		'usd_per_op'    => round( $usd_per_op, 5 ),
		'usd'           => round( $usd, 4 ),
		'note'          => __( 'Estimate only. The actual charge is billed by the AI provider you connected and may differ.', 'lynbro-image-optimizer' ),
	);
}

/**
 * Remove the API key that versions before 0.8.0 stored in the plugin options.
 * The AI module now uses the provider connected under Settings → Connectors.
 *
 * @return void
 */
function lynbro_image_optimizer_ai_drop_legacy_key() {
	$stored = get_option( LYNBRO_IMAGE_OPTIMIZER_OPTION );
	if ( ! is_array( $stored ) ) {
		return;
	}
	$legacy = array( 'ai_api_key', 'ai_use_core_connector', 'ai_text_model', 'ai_image_model', 'ai_image_quality' );
	if ( ! array_intersect( $legacy, array_keys( $stored ) ) ) {
		return;
	}
	foreach ( $legacy as $k ) {
		unset( $stored[ $k ] );
	}
	update_option( LYNBRO_IMAGE_OPTIMIZER_OPTION, $stored );
}
// Priority 1: before register_setting() adds the sanitize callback, which would
// rebuild the whole array.
add_action( 'admin_init', 'lynbro_image_optimizer_ai_drop_legacy_key', 1 );
