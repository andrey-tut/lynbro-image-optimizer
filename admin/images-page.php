<?php
/**
 * Admin — Images page (the work table).
 *
 * The single place to act on images: a filter row (All / Oversized / Missing alt
 * / Possibly unused), then a unified WORKLIST — every image as a row you can
 * select (one / several / all) and act on IN TURN (one at a time) with live
 * progress, before → after of each change, and one-click rollback. Below the
 * worklist live the device-scan controls and the static where-used report.
 *
 * Output is escaped; the management capability is enforced; every action runs
 * through nonce-protected REST endpoints that re-check the capability.
 *
 * @package LynbroImageOptimizer
 */

defined( 'ABSPATH' ) || exit;

require_once LYNBRO_IMAGE_OPTIMIZER_DIR . 'admin/report.php';

/**
 * Render the Images page.
 *
 * @return void
 */
function lynbro_image_optimizer_render_images_page() {
	if ( ! lynbro_image_optimizer_user_can_manage() ) {
		wp_die( esc_html__( 'You do not have permission to access this page.', 'lynbro-image-optimizer' ) );
	}

	// Active filter view. phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view selector.
	$view = isset( $_GET['lio_view'] ) ? sanitize_key( wp_unslash( $_GET['lio_view'] ) ) : 'all'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	if ( ! in_array( $view, array( 'all', 'oversized', 'noalt', 'orphan' ), true ) ) {
		$view = 'all';
	}

	// Keep the where-used report filter in sync with the chosen view.
	if ( 'oversized' === $view || 'orphan' === $view ) {
		$_GET['lio_filter'] = $view;
	} elseif ( 'all' === $view ) {
		$_GET['lio_filter'] = 'all';
	}

	$base = lynbro_image_optimizer_page_url( 'images' );
	$ai_active = lynbro_image_optimizer_ai_enabled() && Lynbro_Image_Optimizer_AI::provider_ready();
	?>
	<div class="wrap lynbro-io-settings lynbro-io-images">
		<?php
		lynbro_image_optimizer_page_header(
			__( 'Images', 'lynbro-image-optimizer' ),
			__( 'Your image worklist: pick one, several or all, then process them in turn — see what you work on, before → after of every change, and roll back any time.', 'lynbro-image-optimizer' )
		);
		?>
		<p>
			<a href="<?php echo esc_url( lynbro_image_optimizer_page_url() ); ?>" class="lynbro-io-backlink">&larr; <?php esc_html_e( 'Back to Dashboard', 'lynbro-image-optimizer' ); ?></a>
		</p>

		<?php /* Shared bulk progress (device right-size all). */ ?>
		<div class="lynbro-io-actions lynbro-io-images-bulk" data-status="idle" hidden>
			<div class="lio-progress-wrap">
				<div class="lio-progress-bar"><span id="lio-progress-fill" style="width:0%"></span></div>
				<p id="lio-progress-text" class="description">&nbsp;</p>
			</div>
		</div>

		<?php /* Filter tabs. */ ?>
		<ul class="subsubsub lynbro-io-views">
			<?php
			$views = array(
				'all'       => __( 'All', 'lynbro-image-optimizer' ),
				'oversized' => __( 'Oversized', 'lynbro-image-optimizer' ),
				'noalt'     => __( 'Missing alt', 'lynbro-image-optimizer' ),
				'orphan'    => __( 'Possibly unused', 'lynbro-image-optimizer' ),
			);
			$last = array_key_last( $views );
			foreach ( $views as $key => $label ) {
				$url = ( 'all' === $key ) ? $base : add_query_arg( 'lio_view', $key, $base );
				printf(
					'<li><a href="%1$s" class="%2$s">%3$s</a>%4$s</li>',
					esc_url( $url ),
					$view === $key ? 'current' : '',
					esc_html( $label ),
					$key === $last ? '' : ' | '
				);
			}
			?>
		</ul>
		<div class="clear"></div>

		<?php lynbro_image_optimizer_render_worklist( $view, $ai_active ); ?>

		<hr class="lynbro-io-device-sep">
		<?php lynbro_image_optimizer_render_device_section(); ?>
		<hr class="lynbro-io-device-sep">
		<?php lynbro_image_optimizer_render_report_tab(); ?>
	</div>
	<?php
}

/**
 * Build a page of worklist rows for the active filter.
 *
 * Returns attachment IDs plus the total count for pagination. Each filter maps
 * to a prepared query against core tables (no user input is interpolated).
 *
 * @param string $view     Active view (all|oversized|noalt|orphan).
 * @param int    $per_page Rows per page.
 * @param int    $paged    Current page (1-based).
 * @return array{ids:int[],total:int}
 */
function lynbro_image_optimizer_worklist_query( $view, $per_page, $paged ) {
	global $wpdb;
	$offset = ( max( 1, $paged ) - 1 ) * $per_page;

	if ( 'noalt' === $view ) {
		$like  = $wpdb->esc_like( 'image/' ) . '%';
		$total = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off worklist count.
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} p
				 WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE %s
				   AND NOT EXISTS (
				       SELECT 1 FROM {$wpdb->postmeta} m
				       WHERE m.post_id = p.ID AND m.meta_key = '_wp_attachment_image_alt' AND TRIM(m.meta_value) <> ''
				   )",
				$like
			)
		);
		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off worklist.
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				 WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE %s
				   AND NOT EXISTS (
				       SELECT 1 FROM {$wpdb->postmeta} m
				       WHERE m.post_id = p.ID AND m.meta_key = '_wp_attachment_image_alt' AND TRIM(m.meta_value) <> ''
				   )
				 ORDER BY p.ID DESC LIMIT %d OFFSET %d",
				$like,
				$per_page,
				$offset
			)
		);
		return array(
			'ids'   => array_map( 'absint', (array) $ids ),
			'total' => $total,
		);
	}

	if ( 'oversized' === $view ) {
		// Oversized = flagged by the device scan. Compute in PHP, then page.
		$all = lynbro_image_optimizer_oversized_attachment_ids();
		return array(
			'ids'   => array_slice( $all, $offset, $per_page ),
			'total' => count( $all ),
		);
	}

	if ( 'orphan' === $view ) {
		$table = lynbro_image_optimizer_usage_table();
		$all   = $wpdb->get_col( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table from $wpdb->prefix; bound value below.
			$wpdb->prepare(
				"SELECT DISTINCT attachment_id FROM {$table} WHERE location_type = %s ORDER BY attachment_id DESC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table from $wpdb->prefix.
				'orphan'
			)
		);
		$all = array_map( 'absint', (array) $all );
		return array(
			'ids'   => array_slice( $all, $offset, $per_page ),
			'total' => count( $all ),
		);
	}

	// Default "all": every image attachment, newest first.
	$like  = $wpdb->esc_like( 'image/' ) . '%';
	$total = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off worklist count.
		$wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type LIKE %s",
			$like
		)
	);
	$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off worklist.
		$wpdb->prepare(
			"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type LIKE %s ORDER BY ID DESC LIMIT %d OFFSET %d",
			$like,
			$per_page,
			$offset
		)
	);
	return array(
		'ids'   => array_map( 'absint', (array) $ids ),
		'total' => $total,
	);
}

/**
 * Count how many places an attachment is used (from the where-used cache).
 *
 * @param int $attachment_id Attachment ID.
 * @return int
 */
function lynbro_image_optimizer_worklist_usage_count( $attachment_id ) {
	global $wpdb;
	$table = lynbro_image_optimizer_usage_table();
	return (int) $wpdb->get_var( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table from $wpdb->prefix; value bound.
		$wpdb->prepare(
			"SELECT COUNT(*) FROM {$table} WHERE attachment_id = %d AND location_type <> %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table from $wpdb->prefix.
			$attachment_id,
			'orphan'
		)
	);
}

/**
 * Render the unified worklist table for the active view.
 *
 * @param string $view      Active view.
 * @param bool   $ai_active Whether AI actions are available.
 * @return void
 */
function lynbro_image_optimizer_render_worklist( $view, $ai_active ) {
	$per_page = 40;
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only pagination.
	$paged  = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$result = lynbro_image_optimizer_worklist_query( $view, $per_page, $paged );
	$ids    = $result['ids'];
	$total  = (int) $result['total'];
	?>
	<div class="lynbro-io-worklist" data-ai="<?php echo $ai_active ? '1' : '0'; ?>">
		<h2 class="title"><?php esc_html_e( 'Worklist', 'lynbro-image-optimizer' ); ?></h2>
			<?php if ( 'noalt' === $view ) : ?>
				<p class="description lynbro-io-note">
					<?php esc_html_e( 'Counts the canonical media-library alt text (the "Alternative Text" field on each image). The same definition is used on the Dashboard, this filter and the "No alt" badge.', 'lynbro-image-optimizer' ); ?>
				</p>
			<?php endif; ?>
		<p class="description">
			<?php esc_html_e( 'Tick the images you want to work on, then choose a bulk action. Each runs one image at a time, in turn, so you can watch the before → after of every change. Every action can be rolled back.', 'lynbro-image-optimizer' ); ?>
		</p>

		<?php /* Sticky bulk action bar — shown by JS when ≥1 row is selected. */ ?>
		<div class="lynbro-io-worklist-bulk" hidden aria-live="polite">
			<span class="lio-wl-count"><strong id="lio-wl-selected">0</strong> <?php esc_html_e( 'selected', 'lynbro-image-optimizer' ); ?></span>
			<button type="button" class="button button-primary" data-action="optimize"><?php esc_html_e( 'Optimize selected', 'lynbro-image-optimizer' ); ?></button>
			<button type="button" class="button" data-action="rightsize"><?php esc_html_e( 'Right-size oversized', 'lynbro-image-optimizer' ); ?></button>
			<?php if ( $ai_active ) : ?>
				<button type="button" class="button" data-action="ai-meta"><?php esc_html_e( 'Generate alt/meta (AI)', 'lynbro-image-optimizer' ); ?></button>
			<?php endif; ?>
			<button type="button" class="button lio-wl-danger" data-action="restore"><?php esc_html_e( 'Restore originals', 'lynbro-image-optimizer' ); ?></button>
			<span class="description lio-wl-inturn"><?php esc_html_e( 'Processed one image at a time, in turn.', 'lynbro-image-optimizer' ); ?></span>
		</div>

		<?php /* Live progress for an in-turn run. */ ?>
		<div class="lynbro-io-worklist-progress" hidden aria-live="polite">
			<div class="lio-progress-bar"><span class="lio-wl-fill" style="width:0%"></span></div>
			<p class="lio-wl-progress-text description">&nbsp;</p>
		</div>

			<?php if ( empty( $ids ) ) : ?>
				<?php if ( 'noalt' === $view ) : ?>
					<p class="lynbro-io-positive"><span aria-hidden="true">👍</span> <?php esc_html_e( 'All images have alt text.', 'lynbro-image-optimizer' ); ?></p>
				<?php elseif ( 'oversized' === $view ) : ?>
					<p class="lynbro-io-positive"><span aria-hidden="true">👍</span> <?php esc_html_e( 'All your images are already the right size. Run a device scan below to keep this accurate as you add content.', 'lynbro-image-optimizer' ); ?></p>
				<?php elseif ( 'orphan' === $view ) : ?>
					<p class="lynbro-io-positive"><span aria-hidden="true">👍</span> <?php esc_html_e( 'No possibly-unused images found - every image is used somewhere. Run a usage scan below to refresh this.', 'lynbro-image-optimizer' ); ?></p>
				<?php else : ?>
					<p><?php esc_html_e( 'No images in the media library yet.', 'lynbro-image-optimizer' ); ?></p>
				<?php endif; ?>
		<?php else : ?>
			<?php if ( ! $ai_active ) : ?>
				<p class="description">
					<?php esc_html_e( 'Tip: turn on the AI module to generate accurate alt text and metadata in bulk.', 'lynbro-image-optimizer' ); ?>
					<a href="<?php echo esc_url( lynbro_image_optimizer_page_url( 'ai' ) ); ?>"><?php esc_html_e( 'Open AI tools', 'lynbro-image-optimizer' ); ?></a>
				</p>
			<?php endif; ?>

			<table class="widefat striped lynbro-io-worklist-table">
				<thead>
					<tr>
						<td class="check-column">
							<input type="checkbox" class="lio-wl-all" aria-label="<?php esc_attr_e( 'Select all images in this view', 'lynbro-image-optimizer' ); ?>">
						</td>
						<th><?php esc_html_e( 'Image', 'lynbro-image-optimizer' ); ?></th>
						<th><?php esc_html_e( 'File', 'lynbro-image-optimizer' ); ?></th>
						<th><?php esc_html_e( 'Status', 'lynbro-image-optimizer' ); ?></th>
						<th><?php esc_html_e( 'Before → After', 'lynbro-image-optimizer' ); ?></th>
						<th><?php esc_html_e( 'Actions', 'lynbro-image-optimizer' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $ids as $att_id ) : ?>
						<?php lynbro_image_optimizer_render_worklist_row( $att_id, $ai_active ); ?>
					<?php endforeach; ?>
				</tbody>
			</table>

			<?php
			$total_pages = (int) ceil( $total / $per_page );
			if ( $total_pages > 1 ) {
				echo '<div class="tablenav"><div class="tablenav-pages">';
				echo wp_kses_post(
					paginate_links(
						array(
							'base'      => esc_url_raw( add_query_arg( array( 'lio_view' => $view, 'paged' => '%#%' ), lynbro_image_optimizer_page_url( 'images' ) ) ),
							'format'    => '',
							'current'   => $paged,
							'total'     => $total_pages,
							'prev_text' => '‹',
							'next_text' => '›',
						)
					)
				);
				echo '</div></div>';
			}
			?>
		<?php endif; ?>
	</div>
	<?php
}

/**
 * Render one worklist row.
 *
 * @param int  $att_id    Attachment ID.
 * @param bool $ai_active Whether AI actions are available.
 * @return void
 */
function lynbro_image_optimizer_render_worklist_row( $att_id, $ai_active ) {
	$att_id   = (int) $att_id;
	$thumb    = wp_get_attachment_image( $att_id, array( 60, 60 ) );
	$edit_att = get_edit_post_link( $att_id );
	$file     = wp_basename( (string) get_attached_file( $att_id ) );

	$optimized  = lynbro_image_optimizer_is_done( $att_id );
	$alt        = (string) get_post_meta( $att_id, '_wp_attachment_image_alt', true );
	$has_alt    = '' !== trim( $alt );
	$prev_alt   = metadata_exists( 'post', $att_id, '_lynbro_io_prev_alt' );
	$has_backup = lynbro_image_optimizer_worklist_has_backup( $att_id );
	$rec        = lynbro_image_optimizer_recommendation( $att_id );
	$oversized  = is_array( $rec ) && ! empty( $rec['oversized'] );
	$used       = lynbro_image_optimizer_worklist_usage_count( $att_id );
	?>
	<tr data-attachment="<?php echo esc_attr( $att_id ); ?>"
		data-oversized="<?php echo $oversized ? '1' : '0'; ?>"
		data-backup="<?php echo $has_backup ? '1' : '0'; ?>"
		data-prevalt="<?php echo $prev_alt ? '1' : '0'; ?>">
		<th scope="row" class="check-column">
			<input type="checkbox" class="lio-wl-cb" value="<?php echo esc_attr( $att_id ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: file name. */ __( 'Select %s', 'lynbro-image-optimizer' ), $file ) ); ?>">
		</th>
		<td class="lio-wl-thumb">
			<?php echo wp_kses_post( $thumb ); ?>
		</td>
		<td class="lio-wl-file">
			<?php if ( $edit_att ) : ?>
				<a href="<?php echo esc_url( $edit_att ); ?>"><?php echo esc_html( $file ); ?></a>
			<?php else : ?>
				<?php echo esc_html( $file ); ?>
			<?php endif; ?>
			<br>
			<span class="description">
				<?php
				if ( $used > 0 ) {
					echo esc_html(
						sprintf(
							/* translators: %d: number of places the image is used. */
							_n( 'Used in %d place', 'Used in %d places', $used, 'lynbro-image-optimizer' ),
							$used
						)
					);
				} else {
					esc_html_e( 'Not found in content', 'lynbro-image-optimizer' );
				}
				?>
			</span>
		</td>
		<td class="lio-wl-status">
			<?php if ( $optimized ) : ?>
				<span class="lynbro-io-badge lynbro-io-badge--ok"><?php esc_html_e( 'Optimized', 'lynbro-image-optimizer' ); ?> &#10003;</span>
			<?php else : ?>
				<span class="lynbro-io-badge"><?php esc_html_e( 'Not optimized', 'lynbro-image-optimizer' ); ?></span>
			<?php endif; ?>
			<?php if ( $oversized ) : ?>
				<span class="lynbro-io-badge lynbro-io-badge--warn">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %d: optimal width in px. */
							__( 'Oversized → %dpx', 'lynbro-image-optimizer' ),
							(int) $rec['optimal_w']
						)
					);
					?>
				</span>
			<?php endif; ?>
			<?php if ( $has_alt ) : ?>
				<span class="lynbro-io-badge lynbro-io-badge--ok"><?php esc_html_e( 'Has alt', 'lynbro-image-optimizer' ); ?></span>
			<?php else : ?>
				<span class="lynbro-io-badge lynbro-io-badge--warn"><?php esc_html_e( 'No alt', 'lynbro-image-optimizer' ); ?></span>
			<?php endif; ?>
		</td>
		<td class="lio-wl-ba"><span class="lio-wl-ba-val">&mdash;</span></td>
		<td class="lio-wl-actions">
			<button type="button" class="button button-small lio-wl-row-act" data-action="optimize"><?php esc_html_e( 'Optimize', 'lynbro-image-optimizer' ); ?></button>
			<?php if ( $oversized ) : ?>
				<button type="button" class="button button-small lio-wl-row-act" data-action="rightsize"><?php esc_html_e( 'Right-size', 'lynbro-image-optimizer' ); ?></button>
			<?php endif; ?>
			<?php if ( $ai_active ) : ?>
				<button type="button" class="button button-small lio-wl-row-act" data-action="ai-meta"><?php esc_html_e( 'AI alt/meta', 'lynbro-image-optimizer' ); ?></button>
			<?php endif; ?>
			<button type="button" class="button button-small lio-wl-row-act lio-wl-restore" data-action="restore" <?php echo $has_backup ? '' : 'style="display:none"'; ?>><?php esc_html_e( 'Restore', 'lynbro-image-optimizer' ); ?></button>
			<button type="button" class="button button-small lio-wl-row-act lio-wl-revertalt" data-action="revert-alt" <?php echo $prev_alt ? '' : 'style="display:none"'; ?>><?php esc_html_e( 'Revert alt', 'lynbro-image-optimizer' ); ?></button>
			<span class="spinner lio-wl-spin"></span>
			<span class="lio-wl-msg description"></span>
		</td>
	</tr>
	<?php
}
