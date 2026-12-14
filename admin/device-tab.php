<?php
/**
 * Device sizes — responsive measurement report (rendered inside the Reports tab).
 *
 * Shows, per measured image, the stored size versus what each device actually
 * needs (desktop / tablet / mobile, in device px), a plain-language "you ship X,
 * need Y → save Z" line, and the right-size action. Includes the controls that
 * launch the admin-crawl device scan and a bulk "right-size all oversized".
 *
 * All output is escaped; the scan + actions run through nonce-protected REST /
 * AJAX endpoints that enforce the management capability.
 *
 * @package LynbroImageOptimizer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Render the Device sizes section.
 *
 * @return void
 */
function lynbro_image_optimizer_render_device_section() {
	global $wpdb;
	$table = lynbro_image_optimizer_device_table();

	// Pull every measured attachment, then compute recommendations in PHP.
	$ids = $wpdb->get_col( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom plugin table; direct query is intentional and the table name comes from $wpdb->prefix.
		"SELECT attachment_id FROM {$table} ORDER BY measured_at DESC LIMIT 500" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- table from $wpdb->prefix.
	);
	$ids = array_map( 'absint', (array) $ids );

	$rows = array();
	foreach ( $ids as $id ) {
		$rec = lynbro_image_optimizer_recommendation( $id );
		if ( null !== $rec ) {
			$rec['attachment_id'] = $id;
			$rows[]               = $rec;
		}
	}

	// Oversized first, then by largest estimated saving.
	usort(
		$rows,
		static function ( $a, $b ) {
			if ( $a['oversized'] !== $b['oversized'] ) {
				return $a['oversized'] ? -1 : 1;
			}
			return $b['est_saving'] <=> $a['est_saving'];
		}
	);

	$has_oversized = false;
	foreach ( $rows as $r ) {
		if ( $r['oversized'] ) {
			$has_oversized = true;
			break;
		}
	}
	?>
	<div class="lynbro-io-device">
		<h2 class="title">
			<?php esc_html_e( 'Device sizes (responsive analysis)', 'lynbro-image-optimizer' ); ?>
			<?php lynbro_image_optimizer_help_tip( __( 'Device scan: loads your own pages at phone, tablet and desktop widths to measure how large each image really renders, so you can ship exactly the right size.', 'lynbro-image-optimizer' ) ); ?>
			<?php lynbro_image_optimizer_help_tip( __( 'Right-size: shrink an image to the size visitors actually see, so pages load faster without any visible quality loss.', 'lynbro-image-optimizer' ) ); ?>
		</h2>
		<p class="description">
			<?php esc_html_e( 'Measure how large each image really renders on desktop, tablet and mobile (accounting for screen pixel density), then ship exactly the size each device needs — no more, no less. The scan loads your own pages locally; nothing is sent anywhere.', 'lynbro-image-optimizer' ); ?>
		</p>

		<div class="lynbro-io-device-controls">
			<button type="button" class="button button-primary" id="lio-device-start"><?php esc_html_e( 'Run device scan', 'lynbro-image-optimizer' ); ?></button>
			<?php if ( $has_oversized ) : ?>
				<button type="button" class="button" id="lio-start-rightsize" data-kind="rightsize"><?php esc_html_e( 'Right-size all oversized', 'lynbro-image-optimizer' ); ?></button>
			<?php endif; ?>
			<a href="" id="lio-device-reload" class="button" style="display:none"
				onclick="window.location.reload();return false;"><?php esc_html_e( 'Refresh results', 'lynbro-image-optimizer' ); ?></a>
		</div>

		<div class="lynbro-io-device-progress">
			<div class="lio-progress-bar"><span id="lio-device-fill" style="width:0%"></span></div>
			<p id="lio-device-progress" class="description">&nbsp;</p>
			<p id="lio-device-status" class="description" aria-live="polite">
				<?php esc_html_e( 'Click "Run device scan" to measure how your images render on each device. It can take a minute or two on large sites.', 'lynbro-image-optimizer' ); ?>
			</p>
		</div>

		<?php if ( empty( $rows ) ) : ?>
			<p class="lynbro-io-positive"><span aria-hidden="true">📏</span> <?php esc_html_e( 'Run a device scan to see how big your images really are on each device.', 'lynbro-image-optimizer' ); ?></p>
		<?php else : ?>
			<?php if ( ! $has_oversized ) : ?>
				<p class="lynbro-io-positive"><span aria-hidden="true">👍</span> <?php esc_html_e( 'All your images are already the right size for every device.', 'lynbro-image-optimizer' ); ?></p>
			<?php endif; ?>
			<table class="widefat striped lynbro-io-device-table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Image', 'lynbro-image-optimizer' ); ?></th>
						<th><?php esc_html_e( 'You ship', 'lynbro-image-optimizer' ); ?></th>
						<th><?php esc_html_e( 'Desktop needs', 'lynbro-image-optimizer' ); ?></th>
						<th><?php esc_html_e( 'Tablet needs', 'lynbro-image-optimizer' ); ?></th>
						<th><?php esc_html_e( 'Mobile needs', 'lynbro-image-optimizer' ); ?></th>
						<th><?php esc_html_e( 'Recommendation', 'lynbro-image-optimizer' ); ?></th>
						<th><?php esc_html_e( 'Action', 'lynbro-image-optimizer' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $rows as $r ) : ?>
						<?php
						$att_id   = (int) $r['attachment_id'];
						$edit_att = get_edit_post_link( $att_id );
						$thumb    = wp_get_attachment_image( $att_id, array( 50, 50 ) );
						?>
						<tr data-attachment="<?php echo esc_attr( $att_id ); ?>">
							<td>
								<?php echo wp_kses_post( $thumb ); ?>
								<?php if ( $edit_att ) : ?>
									<a href="<?php echo esc_url( $edit_att ); ?>">#<?php echo esc_html( (string) $att_id ); ?></a>
								<?php else : ?>
									#<?php echo esc_html( (string) $att_id ); ?>
								<?php endif; ?>
							</td>
							<td><?php echo esc_html( $r['stored_w'] . 'px' ); ?></td>
							<td><?php echo esc_html( $r['desktop_dpr_w'] ? $r['desktop_dpr_w'] . 'px' : '—' ); ?></td>
							<td><?php echo esc_html( $r['tablet_dpr_w'] ? $r['tablet_dpr_w'] . 'px' : '—' ); ?></td>
							<td><?php echo esc_html( $r['mobile_dpr_w'] ? $r['mobile_dpr_w'] . 'px' : '—' ); ?></td>
							<td>
								<?php if ( $r['oversized'] && $r['est_saving'] > 0 ) : ?>
									<strong class="lio-flag">
										<?php
										printf(
											/* translators: 1: optimal width px, 2: bytes saved (formatted). */
											esc_html__( 'Resize to %1$dpx → save ~%2$s', 'lynbro-image-optimizer' ),
											(int) $r['optimal_w'],
											esc_html( size_format( (int) $r['est_saving'], 1 ) )
										);
										?>
									</strong>
								<?php elseif ( $r['oversized'] ) : ?>
									<span class="lio-flag"><?php echo esc_html( sprintf( /* translators: %dpx optimal width. */ __( 'Resize to %dpx', 'lynbro-image-optimizer' ), (int) $r['optimal_w'] ) ); ?></span>
								<?php else : ?>
									<span class="lynbro-io-badge lynbro-io-badge--ok"><?php esc_html_e( 'Well sized', 'lynbro-image-optimizer' ); ?></span>
								<?php endif; ?>
							</td>
							<td>
								<?php if ( $r['oversized'] ) : ?>
									<button type="button" class="button button-small lio-rightsize" data-attachment="<?php echo esc_attr( $att_id ); ?>"><?php esc_html_e( 'Resize to optimal', 'lynbro-image-optimizer' ); ?></button>
									<span class="lio-rightsize-result"></span>
								<?php else : ?>
									—
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
	</div>
	<?php
}
