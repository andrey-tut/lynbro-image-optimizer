<?php
/**
 * Onboarding & engagement (deliberately gentle — no admin spam).
 *
 * Small, polite touches:
 *  1. A "Settings" link in the plugin row on the Plugins screen.
 *  2. A first-run checklist on our own Dashboard page (dismissible).
 *  3. No review notice of its own: the one review request comes from the
 *     shared Lynbro core, so there is a single prompt and a single
 *     "don't ask again" answer.
 *
 * Nothing is printed through admin notices and activation does not navigate
 * anywhere: the dashboard belongs to the site owner, so everything this plugin
 * has to say is said on its own pages.
 *
 * @package LynbroImageOptimizer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Add a "Settings" action link to the plugin row.
 *
 * @param array<int,string> $links Existing action links.
 * @return array<int,string>
 */
function lynbro_image_optimizer_action_links( $links ) {
	$settings = sprintf(
		'<a href="%s">%s</a>',
		esc_url( admin_url( 'admin.php?page=lynbro-image-optimizer' ) ),
		esc_html__( 'Settings', 'lynbro-image-optimizer' )
	);
	array_unshift( $links, $settings );
	return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( LYNBRO_IMAGE_OPTIMIZER_FILE ), 'lynbro_image_optimizer_action_links' );

/**
 * Record when the plugin was first activated (used to delay the review panel).
 * Called from the activation hook in the main plugin file.
 *
 * @param bool $network_wide Whether activation is network-wide (unused).
 * @return void
 */
function lynbro_image_optimizer_onboarding_activate( $network_wide = false ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- kept for the activation hook signature.
	if ( ! get_option( 'lynbro_image_optimizer_activated_at' ) ) {
		add_option( 'lynbro_image_optimizer_activated_at', time(), '', false );
	}
}

/**
 * Whether the first-run onboarding checklist should be shown on the Dashboard.
 *
 * Hidden once the user dismisses it OR once both required steps are complete
 * (at least one image optimized AND device measurements exist). The optional AI
 * step never blocks hiding.
 *
 * @param int  $optimized Count of optimized images.
 * @param int  $measured  Count of device-measured images.
 * @return bool
 */
function lynbro_image_optimizer_show_onboarding( $optimized, $measured ) {
	if ( get_user_meta( get_current_user_id(), 'lynbro_image_optimizer_onboard_dismissed', true ) ) {
		return false;
	}
	// Required steps complete → auto-hide.
	if ( $optimized > 0 && $measured > 0 ) {
		return false;
	}
	return true;
}

/**
 * Persist the per-user dismissal of the onboarding checklist.
 *
 * @return void
 */
function lynbro_image_optimizer_dismiss_onboard() {
	if ( empty( $_GET['lynbro_io_dismiss_onboard'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce checked below.
		return;
	}
	if ( ! current_user_can( lynbro_image_optimizer_manage_cap() ) ) {
		return;
	}
	check_admin_referer( 'lynbro_image_optimizer_dismiss_onboard' );

	update_user_meta( get_current_user_id(), 'lynbro_image_optimizer_onboard_dismissed', 1 );

	wp_safe_redirect( remove_query_arg( array( 'lynbro_io_dismiss_onboard', '_wpnonce' ) ) );
	exit;
}
add_action( 'admin_init', 'lynbro_image_optimizer_dismiss_onboard' );

/**
 * Carry an old "don't ask again" answer over to the shared review prompt.
 *
 * Earlier builds drew their own review notice and stored the answer in
 * lynbro_image_optimizer_review_dismissed. The review request now comes only
 * from the shared Lynbro core, so a user who said "no" there before is
 * recorded as "never" in the core's per-user state and is not asked again.
 *
 * @return void
 */
function lynbro_image_optimizer_migrate_review_dismissal() {
	$user_id = get_current_user_id();
	if ( ! $user_id || ! class_exists( 'Lynbro_Core_Feedback' ) ) {
		return;
	}
	if ( ! get_user_meta( $user_id, 'lynbro_image_optimizer_review_dismissed', true ) ) {
		return;
	}
	$state = get_user_meta( $user_id, Lynbro_Core_Feedback::USER_META, true );
	$state = Lynbro_Core_Feedback::apply_answer( $state, 'lynbro-image-optimizer', 'never', time() );
	update_user_meta( $user_id, Lynbro_Core_Feedback::USER_META, $state );
	delete_user_meta( $user_id, 'lynbro_image_optimizer_review_dismissed' );
}
add_action( 'admin_init', 'lynbro_image_optimizer_migrate_review_dismissal' );
