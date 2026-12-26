<?php
/**
 * Admin — About tab renderer.
 *
 * A modest "about the author" panel: who makes the plugin, a few useful links
 * (all target=_blank rel="noopener noreferrer") and a version / updates note.
 * No tracking, no upsell spam — just author info and support links.
 *
 * @package LynbroImageOptimizer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Render the About tab content.
 *
 * @return void
 */
function lynbro_image_optimizer_render_about_tab() {
	$plugin_url    = 'https://plugins.lynbro.dk/lynbro-image-optimizer';
	$company_url   = 'https://lynbro.dk';
	$support_url   = 'https://wordpress.org/support/plugin/lynbro-image-optimizer/';
	$reviews_url   = 'https://wordpress.org/support/plugin/lynbro-image-optimizer/reviews/';
	$changelog_url = 'https://wordpress.org/plugins/lynbro-image-optimizer/#developers';
	?>
	<div class="lynbro-io-about-wrap">
		<div class="lynbro-io-about">
			<h2 class="title"><?php esc_html_e( 'About Lynbro Image Optimizer', 'lynbro-image-optimizer' ); ?></h2>
			<p>
				<?php esc_html_e( 'Lynbro Image Optimizer is a free, local image optimizer built by Lynbro. It compresses and converts your images entirely on your own server — no cloud, no external API, no credits and no monthly limits — and adds a unique where-used + display-size report so you can find the images that hurt your Core Web Vitals.', 'lynbro-image-optimizer' ); ?>
			</p>

			<p class="lynbro-io-about__links">
				<a class="button button-primary" href="<?php echo esc_url( $company_url ); ?>" target="_blank" rel="noopener noreferrer">
					<?php esc_html_e( 'Visit Lynbro', 'lynbro-image-optimizer' ); ?>
				</a>
				<a class="button" href="<?php echo esc_url( $plugin_url ); ?>" target="_blank" rel="noopener noreferrer">
					<?php esc_html_e( 'Plugin home page', 'lynbro-image-optimizer' ); ?>
				</a>
				<a class="button" href="<?php echo esc_url( $support_url ); ?>" target="_blank" rel="noopener noreferrer">
					<?php esc_html_e( 'Get support', 'lynbro-image-optimizer' ); ?>
				</a>
				<a class="button" href="<?php echo esc_url( $reviews_url ); ?>" target="_blank" rel="noopener noreferrer">
					<?php esc_html_e( 'Leave a review', 'lynbro-image-optimizer' ); ?>
				</a>
			</p>

			<h2 class="title"><?php esc_html_e( 'Version & updates', 'lynbro-image-optimizer' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Installed version', 'lynbro-image-optimizer' ); ?></th>
					<td>
						<code><?php echo esc_html( LYNBRO_IMAGE_OPTIMIZER_VERSION ); ?></code>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Updates', 'lynbro-image-optimizer' ); ?></th>
					<td>
						<p class="description" style="margin-top:0;">
							<?php esc_html_e( 'Updates are delivered automatically through WordPress.org — there is no custom updater and the free version never phones home.', 'lynbro-image-optimizer' ); ?>
							<a href="<?php echo esc_url( $changelog_url ); ?>" target="_blank" rel="noopener noreferrer">
								<?php esc_html_e( 'View changelog', 'lynbro-image-optimizer' ); ?>
							</a>
						</p>
					</td>
				</tr>
			</table>

			<p class="description">
				<?php esc_html_e( 'Thank you for using Lynbro. Every install and honest review helps a small studio keep building free, privacy-first plugins.', 'lynbro-image-optimizer' ); ?>
			</p>
		</div>
	</div>
	<?php
}
