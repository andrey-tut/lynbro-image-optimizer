<?php
/**
 * Admin — Feedback tab renderer.
 *
 * A small opt-in form: the owner picks a category, types a message and (only if
 * they want) leaves an email, then clicks Send. The submission is handled by the
 * admin-post action in includes/feedback.php (capability + nonce checked there)
 * and posted to the Lynbro portal. Nothing is sent automatically.
 *
 * @package LynbroImageOptimizer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Render the Feedback tab content.
 *
 * @return void
 */
function lynbro_image_optimizer_render_feedback_tab() {
	$categories = function_exists( 'lynbro_image_optimizer_feedback_categories' )
		? lynbro_image_optimizer_feedback_categories()
		: array();
	?>
	<div class="lynbro-io-feedback">
		<h2 class="title"><?php esc_html_e( 'Send feedback', 'lynbro-image-optimizer' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Have an idea, a problem or a request? Send it straight to the developers. This is entirely optional and only sent when you click Send.', 'lynbro-image-optimizer' ); ?>
		</p>

		<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" class="lynbro-io-feedback-form">
			<input type="hidden" name="action" value="lynbro_image_optimizer_feedback" />
			<?php wp_nonce_field( 'lynbro_image_optimizer_feedback' ); ?>

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="lynbro-io-feedback-category"><?php esc_html_e( 'Category', 'lynbro-image-optimizer' ); ?></label></th>
					<td>
						<select id="lynbro-io-feedback-category" name="lynbro_io_feedback_category">
							<?php foreach ( $categories as $key => $label ) : ?>
								<option value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="lynbro-io-feedback-message"><?php esc_html_e( 'Message', 'lynbro-image-optimizer' ); ?></label></th>
					<td>
						<textarea id="lynbro-io-feedback-message" name="lynbro_io_feedback_message"
							class="large-text" rows="6" required
							placeholder="<?php echo esc_attr__( 'Tell us what you think, what is missing, or what went wrong…', 'lynbro-image-optimizer' ); ?>"></textarea>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="lynbro-io-feedback-email"><?php esc_html_e( 'Your email (optional)', 'lynbro-image-optimizer' ); ?></label></th>
					<td>
						<input type="email" id="lynbro-io-feedback-email" name="lynbro_io_feedback_email"
							class="regular-text" value="" placeholder="you@example.com" />
						<p class="description"><?php esc_html_e( 'Only if you would like a reply. Leave empty to send anonymously.', 'lynbro-image-optimizer' ); ?></p>
					</td>
				</tr>
			</table>

			<p class="description">
				<?php
				printf(
					/* translators: %s: link to the portal privacy/terms page. */
					esc_html__( 'Your message, the plugin version and your site domain are sent to the Lynbro portal. See our %s.', 'lynbro-image-optimizer' ),
					'<a href="https://plugins.lynbro.dk/privacy" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Privacy Policy & Terms', 'lynbro-image-optimizer' ) . '</a>'
				);
				?>
			</p>

			<?php submit_button( __( 'Send feedback', 'lynbro-image-optimizer' ) ); ?>
		</form>
	</div>
	<?php
}
