<?php
/**
 * Admin — Dashboard page (the workspace / landing screen).
 *
 * This is the work-first home of the tool: a friendly header, the "it works out
 * of the box" status hero, big primary actions (Optimize all / Run device scan),
 * "needs attention" cards that only appear when there is something to do, and a
 * card for the optional AI tools. Every number is read from the local database; the
 * primary actions reuse the existing nonce-protected bulk AJAX runner.
 *
 * Output is escaped; the management capability is enforced before rendering.
 *
 * @package LynbroImageOptimizer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Render a compact status pill: "Label: value".
 *
 * @param string $label Label.
 * @param string $value Value text.
 * @return void
 */
function lynbro_image_optimizer_dash_pill( $label, $value ) {
	printf(
		'<span class="lynbro-io-pill"><span class="lynbro-io-pill__k">%s</span> <span class="lynbro-io-pill__v">%s</span></span>',
		esc_html( $label ),
		esc_html( $value )
	);
}

/**
 * Render the Dashboard page.
 *
 * @return void
 */
function lynbro_image_optimizer_render_dashboard_page() {
	if ( ! lynbro_image_optimizer_user_can_manage() ) {
		wp_die( esc_html__( 'You do not have permission to access this page.', 'lynbro-image-optimizer' ) );
	}

	$o    = lynbro_image_optimizer_get_options();
	$caps = lynbro_image_optimizer_capabilities();
	$agg  = lynbro_image_optimizer_stats_aggregate();

	$engine = 'none';
	if ( 'imagick' === $caps['library'] ) {
		$engine = 'Imagick';
	} elseif ( 'gd' === $caps['library'] ) {
		$engine = 'GD';
	}

	$optimized   = (int) $agg['optimized'];
	$saved       = (int) $agg['saved'];
	$before      = (int) $agg['size_before'];
	$saved_pct   = $before > 0 ? round( ( $saved / $before ) * 100 ) : 0;
	$oversized   = (int) $agg['oversized'];

	// Device summary (responsive oversized count) — independent of where-used.
	$device = function_exists( 'lynbro_image_optimizer_device_summary' )
		? lynbro_image_optimizer_device_summary()
		: array( 'measured' => 0, 'oversized' => 0, 'waste_bytes' => 0 );
	$device_oversized = (int) $device['oversized'];

	// Missing-alt count (images with no alt text in the library).
	$missing_alt = lynbro_image_optimizer_dash_missing_alt_count();

	$ai_on   = lynbro_image_optimizer_ai_enabled();
	$ai_active = $ai_on && Lynbro_Image_Optimizer_AI::provider_ready();
	?>
	<div class="wrap lynbro-io-dashboard">
		<h1 class="lynbro-io-h1">
			<span class="dashicons dashicons-images-alt2" aria-hidden="true"></span>
			<?php esc_html_e( 'Image Optimizer', 'lynbro-image-optimizer' ); ?>
		</h1>

		<?php
		/** This action is documented in admin/settings.php */
		do_action( 'lynbro_image_optimizer_page_notices' );
		?>
		<p class="description lynbro-io-intro">
			<?php esc_html_e( 'Make every image small, fast and correctly sized — entirely on your own server.', 'lynbro-image-optimizer' ); ?>
		</p>

		<?php lynbro_image_optimizer_render_status_block( $o, $caps ); ?>

		<?php
		/* ---------------- First-run onboarding checklist ---------------- */
		$measured_count = (int) $device['measured'];
		if ( function_exists( 'lynbro_image_optimizer_show_onboarding' )
			&& lynbro_image_optimizer_show_onboarding( $optimized, $measured_count ) ) :
			$step_opt    = $optimized > 0;
			$step_device = $measured_count > 0;
			$step_ai     = $ai_active;
			$dismiss_url = wp_nonce_url(
				add_query_arg( 'lynbro_io_dismiss_onboard', '1', lynbro_image_optimizer_page_url() ),
				'lynbro_image_optimizer_dismiss_onboard'
			);
			?>
			<div class="lynbro-io-onboard-card">
				<a class="lynbro-io-onboard-dismiss" href="<?php echo esc_url( $dismiss_url ); ?>" aria-label="<?php esc_attr_e( 'Dismiss the getting-started checklist', 'lynbro-image-optimizer' ); ?>" title="<?php esc_attr_e( 'Dismiss', 'lynbro-image-optimizer' ); ?>">&times;</a>
				<h2><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span> <?php esc_html_e( 'Get started in 3 steps', 'lynbro-image-optimizer' ); ?></h2>
				<p class="lio-onboard-intro"><?php esc_html_e( 'This quick checklist disappears once the first two steps are done.', 'lynbro-image-optimizer' ); ?></p>
				<ul class="lynbro-io-onboard-steps">
					<li class="<?php echo $step_opt ? 'is-done' : ''; ?>">
						<span class="lio-step-box" aria-hidden="true">&#10003;</span>
						<span class="lio-step-text"><?php esc_html_e( 'Optimize all images', 'lynbro-image-optimizer' ); ?></span>
					</li>
					<li class="<?php echo $step_device ? 'is-done' : ''; ?>">
						<span class="lio-step-box" aria-hidden="true">&#10003;</span>
						<span class="lio-step-text">
							<?php esc_html_e( 'Run a device scan', 'lynbro-image-optimizer' ); ?>
							<a href="<?php echo esc_url( lynbro_image_optimizer_page_url( 'images', array( 'lio_run' => 'device' ) ) ); ?>"><?php esc_html_e( 'Open', 'lynbro-image-optimizer' ); ?></a>
						</span>
					</li>
					<li class="<?php echo $step_ai ? 'is-done' : ''; ?>">
						<span class="lio-step-box" aria-hidden="true">&#10003;</span>
						<span class="lio-step-text">
							<?php esc_html_e( 'Turn on AI alt text', 'lynbro-image-optimizer' ); ?>
							<span class="lio-step-opt"><?php esc_html_e( '(optional)', 'lynbro-image-optimizer' ); ?></span>
							<a href="<?php echo esc_url( lynbro_image_optimizer_page_url( 'ai' ) ); ?>"><?php esc_html_e( 'Open', 'lynbro-image-optimizer' ); ?></a>
						</span>
					</li>
				</ul>
			</div>
		<?php endif; ?>

		<?php /* ---------------- Status hero cards ---------------- */ ?>
		<div class="lynbro-io-hero">
			<div class="lynbro-io-hero-card">
				<span class="lynbro-io-hero-card__value"><?php echo esc_html( number_format_i18n( $optimized ) ); ?></span>
				<span class="lynbro-io-hero-card__label"><?php esc_html_e( 'Images optimized', 'lynbro-image-optimizer' ); ?></span>
			</div>
			<div class="lynbro-io-hero-card">
				<span class="lynbro-io-hero-card__value"><?php echo esc_html( size_format( $saved, 1 ) ); ?></span>
				<span class="lynbro-io-hero-card__label">
					<?php
					/* translators: %s: percentage of space saved. */
					printf( esc_html__( 'Space saved (%s)', 'lynbro-image-optimizer' ), esc_html( $saved_pct . '%' ) );
					?>
				</span>
			</div>
			<div class="lynbro-io-hero-card">
				<span class="lynbro-io-hero-card__value"><?php echo esc_html( number_format_i18n( $device_oversized ) ); ?></span>
				<span class="lynbro-io-hero-card__label"><?php esc_html_e( 'Oversized for device', 'lynbro-image-optimizer' ); ?></span>
			</div>
			<div class="lynbro-io-hero-card lynbro-io-hero-card--<?php echo $ai_active ? 'on' : 'off'; ?>">
				<span class="lynbro-io-hero-card__value"><?php echo $ai_active ? esc_html__( 'Active', 'lynbro-image-optimizer' ) : esc_html__( 'Off', 'lynbro-image-optimizer' ); ?></span>
				<span class="lynbro-io-hero-card__label"><?php esc_html_e( 'AI status', 'lynbro-image-optimizer' ); ?></span>
			</div>
		</div>

		<p class="lynbro-io-pills">
			<?php
			lynbro_image_optimizer_dash_pill( __( 'Engine', 'lynbro-image-optimizer' ), 'none' === $engine ? __( 'None', 'lynbro-image-optimizer' ) : $engine );
			lynbro_image_optimizer_dash_pill( __( 'WebP', 'lynbro-image-optimizer' ), $caps['webp'] ? __( 'Yes', 'lynbro-image-optimizer' ) : __( 'No', 'lynbro-image-optimizer' ) );
			lynbro_image_optimizer_dash_pill( __( 'AVIF', 'lynbro-image-optimizer' ), $caps['avif'] ? __( 'Yes', 'lynbro-image-optimizer' ) : __( 'No', 'lynbro-image-optimizer' ) );
			lynbro_image_optimizer_dash_pill( __( 'Auto-optimize', 'lynbro-image-optimizer' ), ! empty( $o['auto_optimize'] ) ? __( 'On', 'lynbro-image-optimizer' ) : __( 'Off', 'lynbro-image-optimizer' ) );
			if ( $agg['backups'] > 0 ) {
				lynbro_image_optimizer_dash_pill( __( 'Saved originals', 'lynbro-image-optimizer' ), size_format( (int) $agg['backups'], 1 ) );
			}
			if ( $agg['nextgen'] > 0 ) {
				lynbro_image_optimizer_dash_pill( __( 'WebP/AVIF copies', 'lynbro-image-optimizer' ), size_format( (int) $agg['nextgen'], 1 ) );
			}
			?>
		</p>

		<?php /* ---------------- Primary actions ---------------- */ ?>
		<div class="lynbro-io-actions" data-status="idle">
			<h2 class="lynbro-io-section-title"><?php esc_html_e( 'Get to work', 'lynbro-image-optimizer' ); ?></h2>
			<p>
				<button type="button" class="button button-primary button-hero" id="lio-start-optimize" data-kind="optimize"><?php esc_html_e( 'Optimize all images', 'lynbro-image-optimizer' ); ?></button>
				<a class="button button-hero" href="<?php echo esc_url( lynbro_image_optimizer_page_url( 'images', array( 'lio_run' => 'device' ) ) ); ?>"><?php esc_html_e( 'Run device scan', 'lynbro-image-optimizer' ); ?></a>
				<?php lynbro_image_optimizer_help_tip( __( 'Device scan: loads your own pages at phone, tablet and desktop widths to measure how large each image really renders, so you can ship exactly the right size.', 'lynbro-image-optimizer' ) ); ?>
			</p>
			<span class="lynbro-io-sublabel"><?php esc_html_e( 'Run device scan: see how big your images really are on phones, tablets and desktops.', 'lynbro-image-optimizer' ); ?></span>
			<div class="lio-progress-wrap">
				<div class="lio-progress-bar"><span id="lio-progress-fill" style="width:0%"></span></div>
				<p id="lio-progress-text" class="description">&nbsp;</p>
			</div>
		</div>

		<?php /* ---------------- Needs attention ---------------- */ ?>
		<?php if ( $device_oversized > 0 || ( $missing_alt > 0 && $ai_active ) ) : ?>
			<h2 class="lynbro-io-section-title"><?php esc_html_e( 'Needs attention', 'lynbro-image-optimizer' ); ?></h2>
			<div class="lynbro-io-cards">
				<?php if ( $device_oversized > 0 ) : ?>
					<div class="lynbro-io-card lynbro-io-card--warn">
						<h3>
							<?php
							printf(
								esc_html(
									/* translators: %d: number of oversized images. */
									_n( '%d image is larger than its display size', '%d images are larger than their display size', $device_oversized, 'lynbro-image-optimizer' )
								),
								(int) $device_oversized
							);
							?>
						</h3>
						<p><?php esc_html_e( 'They ship more pixels than any device shows. Right-size them to cut page weight.', 'lynbro-image-optimizer' ); ?></p>
						<a class="button button-primary" href="<?php echo esc_url( lynbro_image_optimizer_page_url( 'images', array( 'lio_view' => 'oversized' ) ) ); ?>"><?php esc_html_e( 'Review & right-size', 'lynbro-image-optimizer' ); ?></a>
					</div>
				<?php endif; ?>

				<?php if ( $missing_alt > 0 && $ai_active ) : ?>
					<div class="lynbro-io-card lynbro-io-card--warn">
						<h3>
							<?php
							printf(
								esc_html(
									/* translators: %d: number of images with no alt text. */
									_n( '%d image has no alt text', '%d images have no alt text', $missing_alt, 'lynbro-image-optimizer' )
								),
								(int) $missing_alt
							);
							?>
						</h3>
						<p><?php esc_html_e( 'Alt text helps SEO and accessibility. Let AI write accurate, context-aware descriptions. (Counts the media-library alt text.)', 'lynbro-image-optimizer' ); ?></p>
						<a class="button button-primary" href="<?php echo esc_url( lynbro_image_optimizer_page_url( 'images', array( 'lio_view' => 'noalt' ) ) ); ?>"><?php esc_html_e( 'Generate with AI', 'lynbro-image-optimizer' ); ?></a>
					</div>
				<?php endif; ?>
			</div>
		<?php endif; ?>

		<?php /* ---------------- Optional AI card ---------------- */ ?>
		<?php if ( ! $ai_active ) : ?>
			<div class="lynbro-io-aicta">
				<div class="lynbro-io-aicta__body">
					<h2><?php esc_html_e( 'AI tools (optional)', 'lynbro-image-optimizer' ); ?></h2>
					<p><?php esc_html_e( 'Use the AI provider you connected in WordPress (Settings → Connectors) to write alt text & descriptions and to generate or edit images. You pay only your provider, nothing goes through Lynbro.', 'lynbro-image-optimizer' ); ?></p>
					<span class="lynbro-io-sublabel"><?php esc_html_e( 'Generate alt/meta (AI): accurate alt text for SEO and accessibility.', 'lynbro-image-optimizer' ); ?></span>
				</div>
				<a class="button" href="<?php echo esc_url( lynbro_image_optimizer_page_url( 'ai' ) ); ?>"><?php esc_html_e( 'Set up AI tools', 'lynbro-image-optimizer' ); ?></a>
			</div>
		<?php else : ?>
			<div class="lynbro-io-aicta lynbro-io-aicta--on">
				<div class="lynbro-io-aicta__body">
					<h2>✓ <?php esc_html_e( 'AI is active', 'lynbro-image-optimizer' ); ?></h2>
					<p>
						<a href="<?php echo esc_url( lynbro_image_optimizer_page_url( 'ai' ) ); ?>"><?php esc_html_e( 'Open AI tools', 'lynbro-image-optimizer' ); ?></a> ·
						<a href="<?php echo esc_url( lynbro_image_optimizer_page_url( 'images', array( 'lio_view' => 'noalt' ) ) ); ?>"><?php esc_html_e( 'Images missing alt text', 'lynbro-image-optimizer' ); ?></a>
					</p>
				</div>
			</div>
		<?php endif; ?>

		<?php /* ---------------- Defaults reassurance ---------------- */ ?>
		<p class="lynbro-io-reassure">
			<span aria-hidden="true">✓</span>
			<?php esc_html_e( 'Sensible defaults are active — it already works out of the box.', 'lynbro-image-optimizer' ); ?>
			<a href="<?php echo esc_url( lynbro_image_optimizer_page_url( 'settings' ) ); ?>"><?php esc_html_e( 'Fine-tune in Settings', 'lynbro-image-optimizer' ); ?></a>
		</p>
	</div>
	<?php
}

/**
 * Count image attachments that have no alt text.
 *
 * @return int
 */
function lynbro_image_optimizer_dash_missing_alt_count() {
	global $wpdb;
	// Images in the library that have no _wp_attachment_image_alt meta (or it is empty).
	$like  = $wpdb->esc_like( 'image/' ) . '%';
	$count = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off dashboard count; no suitable core API.
		$wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->posts} p
			 WHERE p.post_type = 'attachment'
			   AND p.post_mime_type LIKE %s
			   AND NOT EXISTS (
			       SELECT 1 FROM {$wpdb->postmeta} m
			       WHERE m.post_id = p.ID
			         AND m.meta_key = '_wp_attachment_image_alt'
			         AND TRIM(m.meta_value) <> ''
			   )",
			$like
		)
	);
	return $count;
}
