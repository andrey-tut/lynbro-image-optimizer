<?php
/**
 * AI tab — settings (enable, provider status via Settings → Connectors, image
 * shape, cost note) and the interactive AI actions panel (metadata + context
 * audit; generate / edit).
 *
 * The settings part is a second form posting to the same option group as the
 * Settings tab, so the AI fields are saved through the shared, hardened
 * sanitizer.
 *
 * @package LynbroImageOptimizer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Render the AI tab content.
 *
 * @return void
 */
function lynbro_image_optimizer_render_ai_tab() {
	$o          = lynbro_image_optimizer_get_options();
	$name       = LYNBRO_IMAGE_OPTIMIZER_OPTION;
	$has_client = function_exists( 'wp_ai_client_prompt' );
	$shapes     = array(
		'1024x1024' => __( 'Square', 'lynbro-image-optimizer' ),
		'1536x1024' => __( 'Landscape', 'lynbro-image-optimizer' ),
		'1024x1536' => __( 'Portrait', 'lynbro-image-optimizer' ),
		'auto'      => __( 'Let the provider decide', 'lynbro-image-optimizer' ),
	);
	?>
	<div class="lynbro-io-ai">

		<h2 class="title"><?php esc_html_e( 'AI module (optional)', 'lynbro-image-optimizer' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'This optional module uses the AI provider you connect in WordPress itself (Settings → Connectors) — OpenAI, Google, Anthropic or any provider plugin. The plugin stores no API key and never routes anything through Lynbro. It runs only when you click an AI action, and your provider bills you for it. Two capabilities: accurate alt text and metadata grounded in the page context (with a "does the image match its context?" check), and generating or editing images from a reference.', 'lynbro-image-optimizer' ); ?>
		</p>

		<form method="post" action="options.php">
			<?php settings_fields( 'lynbro_image_optimizer_group' ); ?>
			<input type="hidden" name="<?php echo esc_attr( $name ); ?>[_lio_section]" value="ai">

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Enable AI module', 'lynbro-image-optimizer' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[ai_enabled]" value="1" <?php checked( $o['ai_enabled'], 1 ); ?>>
							<?php esc_html_e( 'Turn on AI metadata and image generation. Off by default.', 'lynbro-image-optimizer' ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'AI provider', 'lynbro-image-optimizer' ); ?></th>
					<td>
						<?php if ( ! $has_client ) : ?>
							<p class="description"><?php esc_html_e( 'The AI tools need WordPress 7.0 or newer, where you connect an AI provider once under Settings → Connectors. Everything else in this plugin works on your current WordPress.', 'lynbro-image-optimizer' ); ?></p>
						<?php else : ?>
							<p class="description"><?php esc_html_e( 'Connect a provider under Settings → Connectors and paste its API key there. For alt text it needs a model that can read images; for image generation, one that can create images (OpenAI and Google can do both).', 'lynbro-image-optimizer' ); ?></p>
							<?php if ( current_user_can( 'manage_options' ) ) : ?>
								<p><a class="button" href="<?php echo esc_url( admin_url( 'options-connectors.php' ) ); ?>"><?php esc_html_e( 'Open Settings → Connectors', 'lynbro-image-optimizer' ); ?></a></p>
							<?php endif; ?>
							<p>
								<button type="button" class="button" id="lio-ai-test"><?php esc_html_e( 'Check connection', 'lynbro-image-optimizer' ); ?></button>
								<span id="lio-ai-test-result" class="description" aria-live="polite"></span>
							</p>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="lio-ai-size"><?php esc_html_e( 'Image shape', 'lynbro-image-optimizer' ); ?></label></th>
					<td>
						<select id="lio-ai-size" name="<?php echo esc_attr( $name ); ?>[ai_image_size]">
							<?php foreach ( $shapes as $sz => $label ) : ?>
								<option value="<?php echo esc_attr( $sz ); ?>" <?php selected( $o['ai_image_size'], $sz ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'Used when generating or editing images.', 'lynbro-image-optimizer' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="lio-ai-est"><?php esc_html_e( 'Cost estimate per metadata op (tokens)', 'lynbro-image-optimizer' ); ?></label></th>
					<td>
						<input type="number" id="lio-ai-est" min="200" max="8000" step="100" class="small-text" name="<?php echo esc_attr( $name ); ?>[ai_meta_tokens_est]" value="<?php echo esc_attr( $o['ai_meta_tokens_est'] ); ?>">
						<p class="description"><?php esc_html_e( 'Used only to preview the estimated cost before a batch runs. The real charge is billed by your AI provider.', 'lynbro-image-optimizer' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Estimated cost', 'lynbro-image-optimizer' ); ?></th>
					<td>
						<p class="description" id="lio-ai-cost-typical"></p>
						<p>
							<label><?php esc_html_e( 'Estimate for', 'lynbro-image-optimizer' ); ?>
								<input type="number" id="lio-ai-calc-n" class="small-text" min="1" max="100000" value="10"> <?php esc_html_e( 'images', 'lynbro-image-optimizer' ); ?></label>
							→ <strong id="lio-ai-calc-out">—</strong>
						</p>
					</td>
				</tr>
			</table>

			<?php submit_button( __( 'Save AI settings', 'lynbro-image-optimizer' ) ); ?>
		</form>

		<hr>

		<h2 class="title"><?php esc_html_e( 'AI actions', 'lynbro-image-optimizer' ); ?></h2>

		<?php if ( ! lynbro_image_optimizer_ai_enabled() || ! Lynbro_Image_Optimizer_AI::provider_ready() ) : ?>
			<p class="description"><?php esc_html_e( 'Enable the module and connect an AI provider under Settings → Connectors to use AI actions. You can also start an action from the Images page or the Media library row actions.', 'lynbro-image-optimizer' ); ?></p>
		<?php endif; ?>

		<div class="lynbro-io-ai-panel">
			<p class="description"><?php esc_html_e( 'Pick one image, then run an AI action on it below. Each action works on this single image — to process many at once, use the Images page.', 'lynbro-image-optimizer' ); ?></p>
			<p>
				<button type="button" class="button" id="lio-ai-pick"><?php esc_html_e( 'Select image…', 'lynbro-image-optimizer' ); ?></button>
			</p>
			<div id="lio-ai-selected" class="lio-ai-selected">
				<p class="description"><?php esc_html_e( 'No image selected yet — click “Select image”.', 'lynbro-image-optimizer' ); ?></p>
			</div>

			<details class="lynbro-io-advanced">
				<summary><?php esc_html_e( 'Advanced', 'lynbro-image-optimizer' ); ?></summary>
				<p>
					<label for="lio-ai-att"><?php esc_html_e( 'Attachment ID', 'lynbro-image-optimizer' ); ?></label><br>
					<input type="number" id="lio-ai-att" class="small-text" min="0" step="1" value="<?php echo isset( $_GET['lio_ai_att'] ) ? absint( wp_unslash( $_GET['lio_ai_att'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only prefill. ?>">
					<span class="description"><?php esc_html_e( 'Power-user shortcut: type a media library ID instead of picking. The visual picker above is the easy way.', 'lynbro-image-optimizer' ); ?></span>
				</p>
			</details>

			<h3><?php esc_html_e( 'Metadata + context audit', 'lynbro-image-optimizer' ); ?></h3>
			<p class="description"><?php esc_html_e( 'Generates alt text, title, caption, description and an SEO meta description grounded in the image and where it is used — then tells you whether the image actually fits its context.', 'lynbro-image-optimizer' ); ?></p>
			<p><button type="button" class="button button-primary" id="lio-ai-gen-meta"><?php esc_html_e( 'Generate metadata (AI)', 'lynbro-image-optimizer' ); ?></button> <span class="spinner" id="lio-ai-meta-spin"></span></p>
			<div id="lio-ai-meta-out" class="lynbro-io-ai-out" hidden></div>

			<h3><?php esc_html_e( 'Generate / edit image', 'lynbro-image-optimizer' ); ?></h3>
			<p>
				<label><input type="radio" name="lio-ai-mode" value="generate" checked> <?php esc_html_e( 'Generate from scratch', 'lynbro-image-optimizer' ); ?></label>
				<label><input type="radio" name="lio-ai-mode" value="variant"> <?php esc_html_e( 'Variant from the image above', 'lynbro-image-optimizer' ); ?></label>
				<label><input type="radio" name="lio-ai-mode" value="edit"> <?php esc_html_e( 'Edit the image above', 'lynbro-image-optimizer' ); ?></label>
			</p>
			<p>
				<textarea id="lio-ai-img-prompt" rows="3" class="large-text" placeholder="<?php esc_attr_e( 'e.g. Make it brighter, replace the background with a Copenhagen harbour, or generate a hero about winter cycling.', 'lynbro-image-optimizer' ); ?>"></textarea>
			</p>
			<p><button type="button" class="button button-primary" id="lio-ai-gen-img"><?php esc_html_e( 'Generate / edit image (AI)', 'lynbro-image-optimizer' ); ?></button> <span class="spinner" id="lio-ai-img-spin"></span></p>
			<div id="lio-ai-img-out" class="lynbro-io-ai-out" hidden></div>

			<p class="description"><?php esc_html_e( 'The AI module runs on demand through your connected AI provider, with no per-action or per-day limits. Each action shows an estimated cost and asks you to confirm before anything is spent.', 'lynbro-image-optimizer' ); ?></p>
		</div>
	</div>
	<?php
}

/**
 * Add an "AI metadata" row action in the Media library list table, linking to
 * the AI tab pre-filled with the attachment ID.
 *
 * @param array   $actions Existing row actions.
 * @param WP_Post $post    Attachment post.
 * @return array
 */
function lynbro_image_optimizer_ai_media_row_action( $actions, $post ) {
	if ( ! lynbro_image_optimizer_ai_enabled() ) {
		return $actions;
	}
	if ( ! $post || 'attachment' !== $post->post_type || ! wp_attachment_is_image( $post->ID ) ) {
		return $actions;
	}
	if ( ! current_user_can( 'edit_post', $post->ID ) ) {
		return $actions;
	}

	$url = lynbro_image_optimizer_page_url( 'ai', array( 'lio_ai_att' => (int) $post->ID ) );

	$actions['lynbro_io_ai'] = sprintf(
		'<a href="%1$s">%2$s</a>',
		esc_url( $url ),
		esc_html__( 'AI alt/meta &amp; image', 'lynbro-image-optimizer' )
	);
	return $actions;
}
add_filter( 'media_row_actions', 'lynbro_image_optimizer_ai_media_row_action', 10, 2 );
