<?php
/**
 * Admin — Tools tab renderer.
 *
 * Settings import/export (JSON), maintenance actions (restore originals,
 * regenerate WebP/AVIF, clear optimization data) and a read-only diagnostics
 * block. The action handlers live in includes/tools.php and each verify the
 * capability and a nonce; the forms here only carry the nonce fields.
 *
 * @package LynbroImageOptimizer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Render the Tools tab content.
 *
 * @param array $caps Detected server capabilities (passed through for context).
 * @return void
 */
function lynbro_image_optimizer_render_tools_tab( $caps ) {
	unset( $caps ); // Diagnostics recompute internally; kept for signature clarity.
	$post_url = admin_url( 'admin-post.php' );
	?>
	<div class="lynbro-io-tools">

		<h2 class="title"><?php esc_html_e( 'Import / export settings', 'lynbro-image-optimizer' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Move your configuration between sites. Export downloads a JSON file; import overwrites the current settings.', 'lynbro-image-optimizer' ); ?></p>
		<p>
			<a class="button" href="<?php echo esc_url( wp_nonce_url( $post_url . '?action=lynbro_image_optimizer_export_settings', 'lynbro_image_optimizer_export_settings' ) ); ?>">
				<?php esc_html_e( 'Export settings (JSON)', 'lynbro-image-optimizer' ); ?>
			</a>
		</p>
		<form action="<?php echo esc_url( $post_url ); ?>" method="post" enctype="multipart/form-data" class="lynbro-io-tool-form">
			<input type="hidden" name="action" value="lynbro_image_optimizer_import_settings" />
			<?php wp_nonce_field( 'lynbro_image_optimizer_import_settings' ); ?>
			<p>
				<input type="file" name="lynbro_io_import_file" accept="application/json,.json" required />
			</p>
			<?php submit_button( __( 'Import settings', 'lynbro-image-optimizer' ), 'secondary', 'submit', false ); ?>
		</form>

		<hr />

		<h2 class="title"><?php esc_html_e( 'Maintenance', 'lynbro-image-optimizer' ); ?></h2>
		<p class="description"><?php esc_html_e( 'These actions run in the background, in small batches. Your original images are never deleted.', 'lynbro-image-optimizer' ); ?></p>

		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Restore all originals', 'lynbro-image-optimizer' ); ?></th>
				<td>
					<form action="<?php echo esc_url( $post_url ); ?>" method="post" class="lynbro-io-tool-form">
						<input type="hidden" name="action" value="lynbro_image_optimizer_tool" />
						<input type="hidden" name="lynbro_io_tool" value="restore_all" />
						<?php wp_nonce_field( 'lynbro_image_optimizer_tool' ); ?>
						<?php submit_button( __( 'Restore originals', 'lynbro-image-optimizer' ), 'secondary', 'submit', false ); ?>
					</form>
					<p class="description"><?php esc_html_e( 'Replaces optimized files with the backed-up originals (only available when “Keep originals” was on).', 'lynbro-image-optimizer' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Regenerate WebP / AVIF', 'lynbro-image-optimizer' ); ?></th>
				<td>
					<form action="<?php echo esc_url( $post_url ); ?>" method="post" class="lynbro-io-tool-form">
						<input type="hidden" name="action" value="lynbro_image_optimizer_tool" />
						<input type="hidden" name="lynbro_io_tool" value="regen_nextgen" />
						<?php wp_nonce_field( 'lynbro_image_optimizer_tool' ); ?>
						<?php submit_button( __( 'Regenerate next-gen', 'lynbro-image-optimizer' ), 'secondary', 'submit', false ); ?>
					</form>
					<p class="description"><?php esc_html_e( 'Re-runs optimization on every image with the current settings, rebuilding WebP/AVIF siblings.', 'lynbro-image-optimizer' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Clear optimization data', 'lynbro-image-optimizer' ); ?></th>
				<td>
					<form action="<?php echo esc_url( $post_url ); ?>" method="post" class="lynbro-io-tool-form"
						onsubmit="return confirm( '<?php echo esc_js( __( 'Clear all optimization records and the usage report cache? Your images and settings will not be changed.', 'lynbro-image-optimizer' ) ); ?>' );">
						<input type="hidden" name="action" value="lynbro_image_optimizer_tool" />
						<input type="hidden" name="lynbro_io_tool" value="clear_data" />
						<?php wp_nonce_field( 'lynbro_image_optimizer_tool' ); ?>
						<?php submit_button( __( 'Clear data', 'lynbro-image-optimizer' ), 'delete', 'submit', false ); ?>
					</form>
					<p class="description"><?php esc_html_e( 'Forgets per-image optimization state and empties the where-used cache. Files on disk are left in place.', 'lynbro-image-optimizer' ); ?></p>
				</td>
			</tr>
		</table>

		<hr />

		<h2 class="title"><?php esc_html_e( 'Diagnostics', 'lynbro-image-optimizer' ); ?></h2>
		<table class="widefat striped lynbro-io-diagnostics">
			<tbody>
				<?php foreach ( lynbro_image_optimizer_diagnostics() as $row ) : ?>
					<tr>
						<th scope="row"><?php echo esc_html( $row[0] ); ?></th>
						<td><?php echo esc_html( $row[1] ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	</div>
	<?php
}
