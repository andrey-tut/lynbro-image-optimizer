<?php
/**
 * Capability helpers.
 *
 * Centralizes the capability required to manage the plugin so every admin
 * screen, AJAX handler and REST route checks the same thing.
 *
 * @package LynbroImageOptimizer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Capability required to manage optimization settings and bulk jobs.
 *
 * @return string
 */
function lynbro_image_optimizer_manage_cap() {
	/**
	 * Filter the management capability.
	 *
	 * @param string $cap Capability name.
	 */
	return apply_filters( 'lynbro_image_optimizer_manage_cap', 'manage_options' );
}

/**
 * Whether the current user may manage the plugin.
 *
 * @return bool
 */
function lynbro_image_optimizer_user_can_manage() {
	return current_user_can( lynbro_image_optimizer_manage_cap() );
}
