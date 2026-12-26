<?php
/**
 * Where-used + display-size report — rendered as the "Reports" tab.
 *
 * Reads the cached usage table and shows, per location, which image is used
 * where and how oversized it is. All queries are prepared; all output escaped.
 * Filters (all / oversized / orphan) and pagination are driven by read-only GET
 * params (the active tab is restored from the URL hash by admin.js).
 *
 * @package LynbroImageOptimizer
 */

defined( 'ABSPATH' ) || exit;

require_once LYNBRO_IMAGE_OPTIMIZER_DIR . 'admin/device-tab.php';

/**
 * Render the Reports tab content.
 *
 * @return void
 */
function lynbro_image_optimizer_render_report_tab() {
	global $wpdb;
	$table = lynbro_image_optimizer_usage_table();

	// Filter: all | oversized | orphan.
	$filter = isset( $_GET['lio_filter'] ) ? sanitize_key( wp_unslash( $_GET['lio_filter'] ) ) : 'oversized'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter.
	if ( ! in_array( $filter, array( 'all', 'oversized', 'orphan' ), true ) ) {
		$filter = 'oversized';
	}

	// Pagination.
	$per_page = 50;
	$paged    = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$offset   = ( $paged - 1 ) * $per_page;

	$threshold = (int) round( (float) lynbro_image_optimizer_get_option( 'oversize_ratio', 2.0 ) * 10 );

	// Build the WHERE clause with prepared values.
	if ( 'orphan' === $filter ) {
		$where      = 'location_type = %s';
		$where_args = array( 'orphan' );
	} elseif ( 'oversized' === $filter ) {
		$where      = 'oversize_ratio >= %d AND location_type <> %s';
		$where_args = array( $threshold, 'orphan' );
	} else {
		$where      = '%d = %d'; // Always-true placeholder for "all".
		$where_args = array( 1, 1 );
	}

	// Total rows (prepared).
	$total = (int) $wpdb->get_var( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom plugin table; direct query is intentional and the table name comes from $wpdb->prefix.
		$wpdb->prepare(
			"SELECT COUNT(*) FROM {$table} WHERE {$where}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $where holds the %d/%s placeholders bound from $where_args; $table from $wpdb->prefix.
			$where_args
		)
	);

	// Page of rows (prepared, including LIMIT/OFFSET).
	$query_args = array_merge( $where_args, array( $per_page, $offset ) );
	$rows       = $wpdb->get_results( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom plugin table; direct query is intentional and the table name comes from $wpdb->prefix.
		$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- custom plugin table; direct query is intentional and the table name comes from $wpdb->prefix.
			"SELECT * FROM {$table} WHERE {$where} ORDER BY oversize_ratio DESC, attachment_id DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $where contributes its own placeholders bound from $query_args; $table from $wpdb->prefix.
			$query_args
		)
	);

	$base_url = lynbro_image_optimizer_page_url( 'images' );
	?>
	<div class="lynbro-io-report">
		<h2 class="title">
			<?php esc_html_e( 'Where used (static analysis)', 'lynbro-image-optimizer' ); ?>
			<?php lynbro_image_optimizer_help_tip( __( 'Where-used: lists every place an image appears — content, featured image, page builders (Elementor, Divi, WPBakery) and custom fields — so you can spot images that are not used anywhere.', 'lynbro-image-optimizer' ) ); ?>
		</h2>
		<p class="description"><?php esc_html_e( 'See where each image is used and which images are far larger than the space they display in. Page-builder and custom-field usage is included, so “possibly unused” stays accurate.', 'lynbro-image-optimizer' ); ?></p>

		<ul class="subsubsub">
			<?php
			$report_tabs = array(
				'oversized' => __( 'Oversized', 'lynbro-image-optimizer' ),
				'orphan'    => __( 'Possibly unused', 'lynbro-image-optimizer' ),
				'all'       => __( 'All', 'lynbro-image-optimizer' ),
			);
			$last = array_key_last( $report_tabs );
			foreach ( $report_tabs as $key => $label ) {
				$url = add_query_arg( 'lio_filter', $key, $base_url );
				printf(
					'<li><a href="%1$s" class="%2$s">%3$s</a>%4$s</li>',
					esc_url( $url ),
					$filter === $key ? 'current' : '',
					esc_html( $label ),
					$key === $last ? '' : ' | '
				);
			}
			?>
		</ul>

		<?php if ( empty( $rows ) ) : ?>
			<p>
				<?php esc_html_e( 'No results yet. Run a usage scan first.', 'lynbro-image-optimizer' ); ?>
				<button type="button" class="button button-small" id="lio-start-scan" data-kind="scan"><?php esc_html_e( 'Scan now', 'lynbro-image-optimizer' ); ?></button>
			</p>
		<?php else : ?>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Image', 'lynbro-image-optimizer' ); ?></th>
						<th><?php esc_html_e( 'Used in', 'lynbro-image-optimizer' ); ?></th>
						<th><?php esc_html_e( 'Where', 'lynbro-image-optimizer' ); ?></th>
						<th><?php esc_html_e( 'File size (px)', 'lynbro-image-optimizer' ); ?></th>
						<th><?php esc_html_e( 'Display size (px)', 'lynbro-image-optimizer' ); ?></th>
						<th><?php esc_html_e( 'Oversize', 'lynbro-image-optimizer' ); ?></th>
						<?php if ( lynbro_image_optimizer_ai_enabled() ) : ?>
							<th><?php esc_html_e( 'AI', 'lynbro-image-optimizer' ); ?></th>
						<?php endif; ?>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $rows as $row ) : ?>
						<?php
						$att_id   = (int) $row->attachment_id;
						$edit_att = get_edit_post_link( $att_id );
						$thumb    = wp_get_attachment_image( $att_id, array( 50, 50 ) );
						$ratio    = (int) $row->oversize_ratio;
						?>
						<tr>
							<td>
								<?php echo wp_kses_post( $thumb ); ?>
								<?php if ( $edit_att ) : ?>
									<a href="<?php echo esc_url( $edit_att ); ?>">#<?php echo esc_html( $att_id ); ?></a>
								<?php else : ?>
									#<?php echo esc_html( $att_id ); ?>
								<?php endif; ?>
							</td>
							<td>
								<?php
								if ( $row->object_id ) {
									$edit = get_edit_post_link( (int) $row->object_id );
									$ttl  = '' !== $row->context ? $row->context : get_the_title( (int) $row->object_id );
									if ( $edit ) {
										printf( '<a href="%1$s">%2$s</a>', esc_url( $edit ), esc_html( $ttl ) );
									} else {
										echo esc_html( $ttl );
									}
								} else {
									echo esc_html( $row->context );
								}
								?>
							</td>
							<td><?php echo esc_html( lynbro_image_optimizer_location_label( $row->location_type ) ); ?></td>
							<td><?php echo esc_html( $row->file_w . '×' . $row->file_h ); ?></td>
							<td>
								<?php
								if ( $row->displayed_w || $row->displayed_h ) {
									echo esc_html( $row->displayed_w . '×' . $row->displayed_h );
								} else {
									echo '<span class="description">' . esc_html__( 'unknown', 'lynbro-image-optimizer' ) . '</span>';
								}
								?>
							</td>
							<td>
								<?php if ( $ratio > 0 ) : ?>
									<strong class="<?php echo $ratio >= $threshold ? 'lio-flag' : ''; ?>"><?php echo esc_html( number_format_i18n( $ratio / 10, 1 ) . '×' ); ?></strong>
								<?php else : ?>
									—
								<?php endif; ?>
							</td>
							<?php if ( lynbro_image_optimizer_ai_enabled() ) : ?>
								<td>
									<?php
									$ai_url = lynbro_image_optimizer_page_url( 'ai', array( 'lio_ai_att' => $att_id ) );
									?>
									<a href="<?php echo esc_url( $ai_url ); ?>"><?php esc_html_e( 'Generate alt/meta (AI)', 'lynbro-image-optimizer' ); ?></a>
									<br>
									<a href="<?php echo esc_url( $ai_url ); ?>"><?php esc_html_e( 'Edit/Generate image (AI)', 'lynbro-image-optimizer' ); ?></a>
								</td>
							<?php endif; ?>
						</tr>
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
							'base'      => esc_url_raw( add_query_arg( array( 'lio_filter' => $filter, 'paged' => '%#%' ), $base_url ) ),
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
 * Human label for a location_type value.
 *
 * @param string $type Location type.
 * @return string
 */
function lynbro_image_optimizer_location_label( $type ) {
	$labels = array(
		'featured'   => __( 'Featured image', 'lynbro-image-optimizer' ),
		'block'      => __( 'Block editor', 'lynbro-image-optimizer' ),
		'content'    => __( 'Post content', 'lynbro-image-optimizer' ),
		'meta'       => __( 'Custom field', 'lynbro-image-optimizer' ),
		'acfmeta'    => __( 'Custom field (ACF/meta)', 'lynbro-image-optimizer' ),
		'elementor'  => __( 'Elementor', 'lynbro-image-optimizer' ),
		'divi'       => __( 'Divi Builder', 'lynbro-image-optimizer' ),
		'wpbakery'   => __( 'WPBakery', 'lynbro-image-optimizer' ),
		'widget'     => __( 'Widget', 'lynbro-image-optimizer' ),
		'orphan'     => __( 'Possibly unused', 'lynbro-image-optimizer' ),
	);
	return isset( $labels[ $type ] ) ? $labels[ $type ] : $type;
}
