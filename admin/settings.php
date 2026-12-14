<?php
/**
 * Admin shell — top-level "Image Optimizer" menu (the TOOL pattern).
 *
 * This is an actively-used tool, so it lives on its own top-level menu with a
 * work-first Dashboard as the landing page and the configuration moved to a
 * separate Settings sub-page. Each section is now a normal admin page instead of
 * a hidden JS hash-tab:
 *
 *   Dashboard  → the workspace: status hero, primary actions, "needs attention"
 *                cards and the optional AI card.
 *   Images     → the work table (device sizes + where-used merged) with filters
 *                and per-row right-size / AI actions.
 *   AI         → the AI tools (empty-state when no key, panel when configured).
 *   Settings   → configuration, each option annotated with a hint + Default badge.
 *   Tools      → import/export, restore, regenerate, clear, diagnostics.
 *   About      → author info, version, feedback form.
 *   Our Modules→ the Lynbro suite cross-promo.
 *
 * Output is escaped, the management capability is enforced on every page, the
 * Settings API powers the Settings/AI forms and all new strings are i18n-wrapped.
 *
 * @package LynbroImageOptimizer
 */

defined( 'ABSPATH' ) || exit;

require_once LYNBRO_IMAGE_OPTIMIZER_DIR . 'admin/feedback-tab.php';
require_once LYNBRO_IMAGE_OPTIMIZER_DIR . 'admin/about-tab.php';
require_once LYNBRO_IMAGE_OPTIMIZER_DIR . 'admin/dashboard.php';

/**
 * Top-level menu slug (the Dashboard).
 */
if ( ! defined( 'LYNBRO_IMAGE_OPTIMIZER_MENU' ) ) {
	define( 'LYNBRO_IMAGE_OPTIMIZER_MENU', 'lynbro-image-optimizer' );
}

/**
 * Admin page hook suffixes, stored so we can scope asset loading.
 *
 * @var array<string,string|null>
 */
$GLOBALS['lynbro_image_optimizer_hooks'] = array(
	'dashboard' => null,
	'images'    => null,
	'ai'        => null,
	'settings'  => null,
	'tools'     => null,
	'about'     => null,
);

/**
 * Admin URL for one of our pages.
 *
 * @param string $sub Sub-page suffix ('' for the Dashboard, e.g. 'images', 'ai').
 * @param array  $args Extra query args.
 * @return string
 */
function lynbro_image_optimizer_page_url( $sub = '', $args = array() ) {
	$page = '' === $sub ? LYNBRO_IMAGE_OPTIMIZER_MENU : LYNBRO_IMAGE_OPTIMIZER_MENU . '-' . $sub;
	return add_query_arg( array_merge( array( 'page' => $page ), $args ), admin_url( 'admin.php' ) );
}

/**
 * Register settings.
 *
 * @return void
 */
function lynbro_image_optimizer_register_settings() {
	register_setting(
		'lynbro_image_optimizer_group',
		LYNBRO_IMAGE_OPTIMIZER_OPTION,
		array(
			'type'              => 'array',
			'sanitize_callback' => 'lynbro_image_optimizer_sanitize_options',
			'default'           => lynbro_image_optimizer_default_options(),
			'show_in_rest'      => false,
		)
	);
}
add_action( 'admin_init', 'lynbro_image_optimizer_register_settings' );

/**
 * Register our pages under the shared "Lynbro" menu.
 *
 * Image Optimizer is a tool, not a settings panel — someone opens it to do
 * work — so it keeps a real Dashboard as its landing page and sits first in the
 * suite menu. What it no longer keeps is a top-level menu of its own: a site
 * running a dozen Lynbro plugins would otherwise carry a dozen menus.
 *
 * Only the Dashboard is listed. The inner screens are registered as hidden
 * pages: routable, linked from the Dashboard, and out of a shared menu that
 * cannot afford seven entries from one plugin.
 *
 * @return void
 */
function lynbro_image_optimizer_add_menu() {
	$cap = lynbro_image_optimizer_manage_cap();

	$dashboard = Lynbro_Admin_Menu::add(
		array(
			'slug'       => LYNBRO_IMAGE_OPTIMIZER_MENU,
			'page_title' => __( 'Image Optimizer', 'lynbro-image-optimizer' ),
			'menu_title' => __( 'Image Optimizer', 'lynbro-image-optimizer' ),
			'capability' => $cap,
			'callback'   => 'lynbro_image_optimizer_render_dashboard_page',
		)
	);

	$inner = array(
		'images'   => array( __( 'Images', 'lynbro-image-optimizer' ), 'lynbro_image_optimizer_render_images_page' ),
		'ai'       => array( __( 'AI', 'lynbro-image-optimizer' ), 'lynbro_image_optimizer_render_ai_page' ),
		'settings' => array( __( 'Settings', 'lynbro-image-optimizer' ), 'lynbro_image_optimizer_render_settings_page' ),
		'tools'    => array( __( 'Tools', 'lynbro-image-optimizer' ), 'lynbro_image_optimizer_render_tools_page' ),
		'about'    => array( __( 'About', 'lynbro-image-optimizer' ), 'lynbro_image_optimizer_render_about_page' ),
	);

	$hooks = array( 'dashboard' => $dashboard );
	foreach ( $inner as $key => $page ) {
		$hooks[ $key ] = Lynbro_Admin_Menu::add(
			array(
				'slug'       => LYNBRO_IMAGE_OPTIMIZER_MENU . '-' . $key,
				'page_title' => $page[0],
				'menu_title' => $page[0],
				'capability' => $cap,
				'callback'   => $page[1],
				'hidden'     => true,
			)
		);
	}

	$GLOBALS['lynbro_image_optimizer_hooks'] = $hooks;
}
add_action( 'admin_menu', 'lynbro_image_optimizer_add_menu' );

/**
 * Enqueue admin assets only on our pages, scoped per page.
 *
 * @param string $hook Current admin page hook suffix.
 * @return void
 */
function lynbro_image_optimizer_admin_assets( $hook ) {
	$hooks = $GLOBALS['lynbro_image_optimizer_hooks'];
	if ( ! in_array( $hook, $hooks, true ) ) {
		return;
	}

	wp_enqueue_style(
		'lynbro-image-optimizer-admin',
		LYNBRO_IMAGE_OPTIMIZER_URL . 'admin/admin.css',
		array(),
		lynbro_image_optimizer_asset_ver( 'admin/admin.css' )
	);

	// The bulk job runner (Optimize all / Scan usage / Right-size all) is used on
	// the Dashboard and the Images page.
	if ( $hook === $hooks['dashboard'] || $hook === $hooks['images'] ) {
		wp_enqueue_script(
			'lynbro-image-optimizer-bulk',
			LYNBRO_IMAGE_OPTIMIZER_URL . 'admin/bulk.js',
			array( 'jquery' ),
			lynbro_image_optimizer_asset_ver( 'admin/bulk.js' ),
			true
		);
		wp_localize_script(
			'lynbro-image-optimizer-bulk',
			'lynbroImageOptimizerBulk',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'lynbro_image_optimizer_bulk' ),
				'i18n'    => array(
					'starting' => __( 'Starting…', 'lynbro-image-optimizer' ),
					'running'  => __( 'Processing…', 'lynbro-image-optimizer' ),
					'done'     => __( 'Finished.', 'lynbro-image-optimizer' ),
					'error'    => __( 'Something went wrong. Please retry.', 'lynbro-image-optimizer' ),
				),
			)
		);
	}

	// The Images page carries the work table: per-row right-size + the device-scan
	// crawler.
	if ( $hook === $hooks['images'] ) {
		wp_enqueue_script(
			'lynbro-image-optimizer-admin',
			LYNBRO_IMAGE_OPTIMIZER_URL . 'admin/admin.js',
			array( 'jquery' ),
			lynbro_image_optimizer_asset_ver( 'admin/admin.js' ),
			true
		);
		wp_localize_script(
			'lynbro-image-optimizer-admin',
			'lynbroImageOptimizerRightsize',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'lynbro_image_optimizer_bulk' ),
				'i18n'    => array(
					'working' => __( 'Resizing…', 'lynbro-image-optimizer' ),
					'done'    => __( 'Done.', 'lynbro-image-optimizer' ),
					'error'   => __( 'Could not resize. Please retry.', 'lynbro-image-optimizer' ),
				),
			)
		);

		// The unified worklist: multi-select + in-turn processing of the existing
		// per-image REST endpoints (optimize / right-size / restore / revert-alt /
		// AI metadata) with live before → after and rollback.
		wp_enqueue_script(
			'lynbro-image-optimizer-worklist',
			LYNBRO_IMAGE_OPTIMIZER_URL . 'admin/worklist.js',
			array(),
			lynbro_image_optimizer_asset_ver( 'admin/worklist.js' ),
			true
		);
		$lio_rest_base = rest_url( LYNBRO_IMAGE_OPTIMIZER_REST_NS );
		wp_localize_script(
			'lynbro-image-optimizer-worklist',
			'lynbroImageOptimizerWorklist',
			array(
				'restNonce' => wp_create_nonce( 'wp_rest' ),
				'rest'      => array(
					'optimize'        => esc_url_raw( $lio_rest_base . '/worklist/optimize' ),
					'rightsize'       => esc_url_raw( $lio_rest_base . '/worklist/rightsize' ),
					'restore'         => esc_url_raw( $lio_rest_base . '/worklist/restore' ),
					'revertAlt'       => esc_url_raw( $lio_rest_base . '/worklist/revert-alt' ),
					'aiMetadata'      => esc_url_raw( $lio_rest_base . '/ai/metadata' ),
					'aiMetadataApply' => esc_url_raw( $lio_rest_base . '/ai/metadata/apply' ),
					'estimate'        => esc_url_raw( $lio_rest_base . '/ai/estimate' ),
				),
				'i18n'      => array(
					/* translators: 1: current image number, 2: total, 3: file name. */
					'processing'          => __( 'Processing %1$d / %2$d: %3$s…', 'lynbro-image-optimizer' ),
					/* translators: %d: total processed. */
					'done'                => __( 'Finished — %d image(s) processed.', 'lynbro-image-optimizer' ),
					'error'               => __( 'Something went wrong. Please retry.', 'lynbro-image-optimizer' ),
					'noneSelected'        => __( 'Select at least one image first.', 'lynbro-image-optimizer' ),
					'noOversized'         => __( 'None of the selected images are oversized. Run a device scan first.', 'lynbro-image-optimizer' ),
					'noBackups'           => __( 'None of the selected images have a backed-up original to restore.', 'lynbro-image-optimizer' ),
					'noAlt'               => __( '(no alt)', 'lynbro-image-optimizer' ),
					'noAltBadge'          => __( 'No alt', 'lynbro-image-optimizer' ),
					'hasAltBadge'         => __( 'Has alt', 'lynbro-image-optimizer' ),
					'appliedAlt'          => __( 'Alt/metadata applied.', 'lynbro-image-optimizer' ),
					'undo'                => __( 'Undo', 'lynbro-image-optimizer' ),
					'toastOptimized'      => __( 'Optimized', 'lynbro-image-optimizer' ),
					'toastResized'        => __( 'Resized', 'lynbro-image-optimizer' ),
					'toastAlt'            => __( 'Alt text applied', 'lynbro-image-optimizer' ),
					'toastRestored'       => __( 'Original restored', 'lynbro-image-optimizer' ),
					'toastReverted'       => __( 'Alt text reverted', 'lynbro-image-optimizer' ),
					/* translators: %d: number of images. */
					'confirmRestore'      => __( 'Restore the original file for %d selected image(s)? This rolls back optimization and resizing.', 'lynbro-image-optimizer' ),
					'confirmRestoreOne'   => __( 'Restore the original file for this image? This rolls back optimization and resizing.', 'lynbro-image-optimizer' ),
					'confirmRevertAlt'    => __( 'Revert this image’s alt text to what it was before the AI change?', 'lynbro-image-optimizer' ),
					/* translators: 1: number of operations, 2: estimated price in USD. */
					'costConfirm'         => __( 'This will run %1$d AI operation(s) through your AI provider for an estimated $%2$s. Each image is processed in turn. Continue?', 'lynbro-image-optimizer' ),
					/* translators: %d: number of operations. */
					'costConfirmFallback' => __( 'This will run %d AI operation(s) through your AI provider. Continue?', 'lynbro-image-optimizer' ),
				),
			)
		);

		wp_enqueue_script(
			'lynbro-image-optimizer-device',
			LYNBRO_IMAGE_OPTIMIZER_URL . 'admin/device-scan.js',
			array(),
			lynbro_image_optimizer_asset_ver( 'admin/device-scan.js' ),
			true
		);
		wp_localize_script(
			'lynbro-image-optimizer-device',
			'lynbroImageOptimizerDevice',
			array(
				'startUrl'    => esc_url_raw( rest_url( LYNBRO_IMAGE_OPTIMIZER_REST_NS . '/start' ) ),
				'resultsUrl'  => esc_url_raw( rest_url( LYNBRO_IMAGE_OPTIMIZER_REST_NS . '/results' ) ),
				'restNonce'   => wp_create_nonce( 'wp_rest' ),
				'throttle'    => 400,
				'cellTimeout' => 12000,
				'i18n'        => array(
					'starting'  => __( 'Starting device scan…', 'lynbro-image-optimizer' ),
					/* translators: 1: page title, 2: breakpoint key (desktop/tablet/mobile). */
					'measuring' => __( 'Measuring “%1$s” (%2$s)…', 'lynbro-image-optimizer' ),
					'done'      => __( 'Device scan finished.', 'lynbro-image-optimizer' ),
					/* translators: 1: images measured, 2: oversized count, 3: wasted bytes. */
					'summary'   => __( 'Measured %1$d images — %2$d oversized, ~%3$s wasted.', 'lynbro-image-optimizer' ),
					/* translators: %d: number of pages that could not be measured. */
					'skipped'   => __( '%d page(s) could not be measured (framing blocked).', 'lynbro-image-optimizer' ),
					'noPages'   => __( 'No pages to scan yet. Add some content or run the usage scan first.', 'lynbro-image-optimizer' ),
					'error'     => __( 'The device scan could not start. Please retry.', 'lynbro-image-optimizer' ),
				),
			)
		);
	}

	// AI module actions (metadata + context audit, generate/edit image).
	if ( $hook === $hooks['ai'] ) {
		wp_enqueue_script(
			'lynbro-image-optimizer-ai',
			LYNBRO_IMAGE_OPTIMIZER_URL . 'admin/ai.js',
			array( 'media-editor' ),
			lynbro_image_optimizer_asset_ver( 'admin/ai.js' ),
			true
		);
		// The WP media picker lets the user choose an image visually (with a preview).
		wp_enqueue_media();
		wp_localize_script(
			'lynbro-image-optimizer-ai',
			'lynbroImageOptimizerAI',
			array(
				'rest'      => array(
					'metadata'      => esc_url_raw( rest_url( LYNBRO_IMAGE_OPTIMIZER_REST_NS . '/ai/metadata' ) ),
					'metadataApply' => esc_url_raw( rest_url( LYNBRO_IMAGE_OPTIMIZER_REST_NS . '/ai/metadata/apply' ) ),
					'image'         => esc_url_raw( rest_url( LYNBRO_IMAGE_OPTIMIZER_REST_NS . '/ai/image' ) ),
					'estimate'      => esc_url_raw( rest_url( LYNBRO_IMAGE_OPTIMIZER_REST_NS . '/ai/estimate' ) ),
					'test'          => esc_url_raw( rest_url( LYNBRO_IMAGE_OPTIMIZER_REST_NS . '/ai/test' ) ),
				),
				'restNonce' => wp_create_nonce( 'wp_rest' ),
				'cost'      => array(
					'textPerMtok' => (float) lynbro_image_optimizer_ai_price_table()['text_per_mtok'],
					'imagePerOp'  => (float) lynbro_image_optimizer_ai_price_table()['image_per_op'],
					'metaTokens'  => (int) lynbro_image_optimizer_get_option( 'ai_meta_tokens_est', 1500 ),
				),
				'i18n'      => array(
					'noAttachment'    => __( 'Select an image first.', 'lynbro-image-optimizer' ),
					'selectImage'     => __( 'Select image…', 'lynbro-image-optimizer' ),
					'changeImage'     => __( 'Change image', 'lynbro-image-optimizer' ),
					'mediaTitle'      => __( 'Choose an image to work on', 'lynbro-image-optimizer' ),
					'mediaButton'     => __( 'Use this image', 'lynbro-image-optimizer' ),
					'noImageSelected' => __( 'No image selected yet — click “Select image”.', 'lynbro-image-optimizer' ),
					'analyzing'       => __( 'Analyzing this image with AI… this can take a few seconds.', 'lynbro-image-optimizer' ),
					'generating'      => __( 'Generating with AI… this can take a few seconds.', 'lynbro-image-optimizer' ),
					'workingOn'       => __( 'Working on this image:', 'lynbro-image-optimizer' ),
					'analyzed'        => __( 'AI analysis of:', 'lynbro-image-optimizer' ),
					'working'      => __( 'Working…', 'lynbro-image-optimizer' ),
					'testing'      => __( 'Checking…', 'lynbro-image-optimizer' ),
					'testOk'       => __( 'Connection OK.', 'lynbro-image-optimizer' ),
					'error'        => __( 'Something went wrong. Please retry.', 'lynbro-image-optimizer' ),
					'apply'        => __( 'Apply selected', 'lynbro-image-optimizer' ),
					'applied'      => __( 'Metadata applied.', 'lynbro-image-optimizer' ),
					'matchYes'     => __( 'The image fits its context.', 'lynbro-image-optimizer' ),
					'matchNo'      => __( 'Warning: the image may NOT fit its context.', 'lynbro-image-optimizer' ),
					'confidence'   => __( 'Confidence', 'lynbro-image-optimizer' ),
					'altLabel'     => __( 'Alt text', 'lynbro-image-optimizer' ),
					'titleLabel'   => __( 'Title', 'lynbro-image-optimizer' ),
					'captionLabel' => __( 'Caption', 'lynbro-image-optimizer' ),
					'descLabel'    => __( 'Description', 'lynbro-image-optimizer' ),
					'seoLabel'     => __( 'SEO meta', 'lynbro-image-optimizer' ),
					'newImage'     => __( 'New image added to the media library.', 'lynbro-image-optimizer' ),
					'openImage'    => __( 'Open in media library', 'lynbro-image-optimizer' ),
					/* translators: 1: total USD, 2: number of operations, 3: per-image USD. */
					'costConfirm'  => __( 'About $%1$s total for %2$d image(s) (~$%3$s each) through your AI provider. Continue?', 'lynbro-image-optimizer' ),
					/* translators: 1: per-image alt USD, 2: tokens per op, 3: per-image USD for generation. */
					'costTypical'  => __( 'Typical cost with your AI provider: alt text ≈ $%1$s per image (~%2$s tokens); image generation ≈ $%3$s per image. A preview is always shown before anything is spent.', 'lynbro-image-optimizer' ),
					/* translators: 1: USD for alt of N images, 2: USD for generating N images. */
					'calcResult'   => __( '≈ $%1$s for alt text · ≈ $%2$s if generating images', 'lynbro-image-optimizer' ),
				),
			)
		);
	}
}
add_action( 'admin_enqueue_scripts', 'lynbro_image_optimizer_admin_assets' );

/**
 * Shared page header (icon + title + the persistent secondary nav row is the
 * native submenu, so here we only print a back-link where useful).
 *
 * @param string $title  Page title.
 * @param string $intro  One-line description.
 * @return void
 */
function lynbro_image_optimizer_page_header( $title, $intro = '' ) {
	echo '<h1 class="lynbro-io-h1">' . esc_html( $title ) . '</h1>';

	/**
	 * Messages that belong to our pages only (import, maintenance and feedback
	 * results). Printed inside our own screen instead of through admin notices.
	 */
	do_action( 'lynbro_image_optimizer_page_notices' );
	if ( '' !== $intro ) {
		echo '<p class="description lynbro-io-intro">' . esc_html( $intro ) . '</p>';
	}
}

/**
 * Render a small inline "?" help tooltip with a plain-language explanation.
 *
 * The text is shown via the native title tooltip and exposed to assistive tech
 * through aria-label. Used next to jargon (Device scan, Where-used, Right-size…).
 *
 * @param string $text One short plain-language sentence.
 * @return void
 */
function lynbro_image_optimizer_help_tip( $text ) {
	printf(
		'<span class="lio-help" tabindex="0" role="img" title="%1$s" aria-label="%1$s">?</span>',
		esc_attr( $text )
	);
}

/**
 * Render the Settings page (configuration only).
 *
 * @return void
 */
function lynbro_image_optimizer_render_settings_page() {
	if ( ! lynbro_image_optimizer_user_can_manage() ) {
		wp_die( esc_html__( 'You do not have permission to access this page.', 'lynbro-image-optimizer' ) );
	}

	$o    = lynbro_image_optimizer_get_options();
	$d    = lynbro_image_optimizer_default_options();
	$caps = lynbro_image_optimizer_capabilities();
	$name = LYNBRO_IMAGE_OPTIMIZER_OPTION;

	/**
	 * Print a small "Default: X" badge for a setting.
	 *
	 * @param string $text Default value text.
	 * @return void
	 */
	$badge = static function ( $text ) {
		printf(
			'<span class="lynbro-io-default-badge">%s</span>',
			esc_html(
				sprintf(
					/* translators: %s: the default value of a setting. */
					__( 'Default: %s', 'lynbro-image-optimizer' ),
					$text
				)
			)
		);
	};
	$on_off = static function ( $v ) {
		return $v ? __( 'On', 'lynbro-image-optimizer' ) : __( 'Off', 'lynbro-image-optimizer' );
	};
	?>
	<div class="wrap lynbro-io-settings">
		<?php
		lynbro_image_optimizer_page_header(
			__( 'Settings', 'lynbro-image-optimizer' ),
			__( 'Fine-tune how images are optimized. Sensible defaults are already active — you only need to change things if you want to.', 'lynbro-image-optimizer' )
		);
		?>

		<p>
			<a href="<?php echo esc_url( lynbro_image_optimizer_page_url() ); ?>" class="lynbro-io-backlink">&larr; <?php esc_html_e( 'Back to Dashboard', 'lynbro-image-optimizer' ); ?></a>
		</p>

		<form method="post" action="options.php">
			<?php settings_fields( 'lynbro_image_optimizer_group' ); ?>
			<input type="hidden" name="<?php echo esc_attr( $name ); ?>[_lio_section]" value="settings">

			<?php if ( 'none' === $caps['library'] ) : ?>
				<div class="notice notice-error inline"><p>
					<?php esc_html_e( 'Neither the GD nor the Imagick PHP extension is available. Image processing is disabled until one is installed.', 'lynbro-image-optimizer' ); ?>
				</p></div>
			<?php endif; ?>

			<h2 class="title"><?php esc_html_e( 'Compression', 'lynbro-image-optimizer' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="lio-level"><?php esc_html_e( 'Compression level', 'lynbro-image-optimizer' ); ?></label></th>
					<td>
						<select id="lio-level" name="<?php echo esc_attr( $name ); ?>[compression_level]">
							<?php
							$levels = array(
								'lossless' => __( 'Lossless (largest, no quality loss)', 'lynbro-image-optimizer' ),
								'glossy'   => __( 'Glossy (recommended balance)', 'lynbro-image-optimizer' ),
								'lossy'    => __( 'Lossy (smallest files)', 'lynbro-image-optimizer' ),
							);
							foreach ( $levels as $val => $label ) {
								printf(
									'<option value="%1$s" %2$s>%3$s</option>',
									esc_attr( $val ),
									selected( $o['compression_level'], $val, false ),
									esc_html( $label )
								);
							}
							?>
						</select>
						<p class="description"><?php esc_html_e( 'How hard to compress. “Glossy” keeps images looking sharp while saving a lot of weight.', 'lynbro-image-optimizer' ); ?> <?php $badge( __( 'Glossy', 'lynbro-image-optimizer' ) ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="lio-jpeg"><?php esc_html_e( 'JPEG quality', 'lynbro-image-optimizer' ); ?></label></th>
					<td><input type="number" id="lio-jpeg" min="1" max="100" name="<?php echo esc_attr( $name ); ?>[jpeg_quality]" value="<?php echo esc_attr( $o['jpeg_quality'] ); ?>" class="small-text">
						<p class="description"><?php esc_html_e( 'JPEG re-encode quality (1–100). Around 80 is visually lossless for the web.', 'lynbro-image-optimizer' ); ?> <?php $badge( (string) $d['jpeg_quality'] ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Keep originals', 'lynbro-image-optimizer' ); ?></th>
					<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[keep_original]" value="1" <?php checked( $o['keep_original'], 1 ); ?>>
						<?php esc_html_e( 'Back up untouched originals so you can restore them later.', 'lynbro-image-optimizer' ); ?></label>
						<p class="description"><?php esc_html_e( 'Needed for the “Restore originals” tool. Uses a little extra disk space.', 'lynbro-image-optimizer' ); ?> <?php $badge( $on_off( $d['keep_original'] ) ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'When the plugin is deleted', 'lynbro-image-optimizer' ); ?></th>
					<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[keep_originals_on_uninstall]" value="1" <?php checked( ! empty( $o['keep_originals_on_uninstall'] ) ); ?>>
						<?php esc_html_e( 'Keep the saved originals', 'lynbro-image-optimizer' ); ?></label>
						<p class="description"><?php esc_html_e( 'Off: deleting the plugin also deletes the folder uploads/lynbro-io-originals, and your site keeps the optimized images. On: that folder stays, so you can still copy an original back by hand. To get every original back first, use Tools → Restore all originals.', 'lynbro-image-optimizer' ); ?> <?php $badge( $on_off( $d['keep_originals_on_uninstall'] ) ); ?></p></td>
				</tr>
			</table>

			<h2 class="title"><?php esc_html_e( 'Next-gen formats (WebP / AVIF)', 'lynbro-image-optimizer' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Generate WebP', 'lynbro-image-optimizer' ); ?></th>
					<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[generate_webp]" value="1" <?php checked( $o['generate_webp'], 1 ); ?> <?php disabled( $caps['webp'], false ); ?>>
						<?php esc_html_e( 'Create WebP versions alongside originals (free, no paywall).', 'lynbro-image-optimizer' ); ?></label>
						<p class="description"><?php esc_html_e( 'WebP is 25–35% smaller than JPEG and supported by every modern browser.', 'lynbro-image-optimizer' ); ?> <?php $badge( $on_off( $d['generate_webp'] ) ); ?></p>
						<?php if ( ! $caps['webp'] ) : ?><p class="description"><?php esc_html_e( 'Your server cannot encode WebP.', 'lynbro-image-optimizer' ); ?></p><?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Generate AVIF', 'lynbro-image-optimizer' ); ?></th>
					<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[generate_avif]" value="1" <?php checked( $o['generate_avif'], 1 ); ?> <?php disabled( $caps['avif'], false ); ?>>
						<?php esc_html_e( 'Create AVIF versions (only if your server supports it).', 'lynbro-image-optimizer' ); ?></label>
						<p class="description"><?php esc_html_e( 'AVIF is even smaller than WebP but not every host can encode it.', 'lynbro-image-optimizer' ); ?> <?php $badge( $on_off( $d['generate_avif'] ) ); ?></p>
						<?php if ( ! $caps['avif'] ) : ?><p class="description"><?php esc_html_e( 'Your server cannot encode AVIF yet. WebP still works.', 'lynbro-image-optimizer' ); ?></p><?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="lio-webpq"><?php esc_html_e( 'WebP quality', 'lynbro-image-optimizer' ); ?></label></th>
					<td><input type="number" id="lio-webpq" min="1" max="100" name="<?php echo esc_attr( $name ); ?>[webp_quality]" value="<?php echo esc_attr( $o['webp_quality'] ); ?>" class="small-text">
						<p class="description"><?php esc_html_e( 'WebP encode quality (1–100).', 'lynbro-image-optimizer' ); ?> <?php $badge( (string) $d['webp_quality'] ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><label for="lio-avifq"><?php esc_html_e( 'AVIF quality', 'lynbro-image-optimizer' ); ?></label></th>
					<td><input type="number" id="lio-avifq" min="1" max="100" name="<?php echo esc_attr( $name ); ?>[avif_quality]" value="<?php echo esc_attr( $o['avif_quality'] ); ?>" class="small-text">
						<p class="description"><?php esc_html_e( 'AVIF encode quality (1–100). AVIF stays crisp at lower numbers than JPEG.', 'lynbro-image-optimizer' ); ?> <?php $badge( (string) $d['avif_quality'] ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Serve next-gen', 'lynbro-image-optimizer' ); ?></th>
					<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[serve_nextgen]" value="1" <?php checked( $o['serve_nextgen'], 1 ); ?>>
						<?php esc_html_e( 'Deliver WebP/AVIF to supporting browsers via <picture> (safe, no .htaccess changes).', 'lynbro-image-optimizer' ); ?></label>
						<p class="description"><?php esc_html_e( 'Older browsers automatically keep the original — nothing breaks.', 'lynbro-image-optimizer' ); ?> <?php $badge( $on_off( $d['serve_nextgen'] ) ); ?></p></td>
				</tr>
			</table>

			<h2 class="title"><?php esc_html_e( 'Smart resize & upload', 'lynbro-image-optimizer' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Resize large uploads', 'lynbro-image-optimizer' ); ?></th>
					<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[resize_enabled]" value="1" <?php checked( $o['resize_enabled'], 1 ); ?>>
						<?php esc_html_e( 'Cap new uploads to the dimensions below.', 'lynbro-image-optimizer' ); ?></label>
						<p class="description"><?php esc_html_e( 'Stops 6000px phone photos from being stored at full size.', 'lynbro-image-optimizer' ); ?> <?php $badge( $on_off( $d['resize_enabled'] ) ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><label for="lio-maxw"><?php esc_html_e( 'Max width / height (px)', 'lynbro-image-optimizer' ); ?></label></th>
					<td>
						<input type="number" id="lio-maxw" min="320" max="10000" name="<?php echo esc_attr( $name ); ?>[resize_max_width]" value="<?php echo esc_attr( $o['resize_max_width'] ); ?>" class="small-text"> ×
						<input type="number" min="320" max="10000" name="<?php echo esc_attr( $name ); ?>[resize_max_height]" value="<?php echo esc_attr( $o['resize_max_height'] ); ?>" class="small-text">
						<p class="description"><?php esc_html_e( 'Upload cap in pixels.', 'lynbro-image-optimizer' ); ?> <?php $badge( $d['resize_max_width'] . ' × ' . $d['resize_max_height'] ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Auto-optimize on upload', 'lynbro-image-optimizer' ); ?></th>
					<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[auto_optimize]" value="1" <?php checked( $o['auto_optimize'], 1 ); ?>>
						<?php esc_html_e( 'Optimize new images automatically when they are uploaded.', 'lynbro-image-optimizer' ); ?></label>
						<p class="description"><?php esc_html_e( 'Set it and forget it — every new image is optimized on the way in.', 'lynbro-image-optimizer' ); ?> <?php $badge( $on_off( $d['auto_optimize'] ) ); ?></p></td>
				</tr>
			</table>

			<h2 class="title"><?php esc_html_e( 'Lazy-load', 'lynbro-image-optimizer' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Lazy-load images', 'lynbro-image-optimizer' ); ?></th>
					<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[lazyload_enabled]" value="1" <?php checked( $o['lazyload_enabled'], 1 ); ?>>
						<?php esc_html_e( 'Native lazy-load with guaranteed width/height (zero layout shift).', 'lynbro-image-optimizer' ); ?></label>
						<p class="description"><?php esc_html_e( 'Defers off-screen images so pages feel faster.', 'lynbro-image-optimizer' ); ?> <?php $badge( $on_off( $d['lazyload_enabled'] ) ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Placeholder', 'lynbro-image-optimizer' ); ?></th>
					<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[lazyload_lqip]" value="1" <?php checked( $o['lazyload_lqip'], 1 ); ?>>
						<?php esc_html_e( 'Show a low-quality placeholder while images load.', 'lynbro-image-optimizer' ); ?></label>
						<p class="description"><?php esc_html_e( 'A soft blur-up effect while the full image arrives.', 'lynbro-image-optimizer' ); ?> <?php $badge( $on_off( $d['lazyload_lqip'] ) ); ?></p></td>
				</tr>
			</table>

			<h2 class="title"><?php esc_html_e( 'Usage report', 'lynbro-image-optimizer' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Where-used scanner', 'lynbro-image-optimizer' ); ?></th>
					<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[scan_enabled]" value="1" <?php checked( $o['scan_enabled'], 1 ); ?>>
						<?php esc_html_e( 'Track where each image is used and flag oversized ones.', 'lynbro-image-optimizer' ); ?></label>
						<p class="description"><?php esc_html_e( 'Powers the Images work table and the “possibly unused” filter.', 'lynbro-image-optimizer' ); ?> <?php $badge( $on_off( $d['scan_enabled'] ) ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><label for="lio-ratio"><?php esc_html_e( 'Oversize threshold (×)', 'lynbro-image-optimizer' ); ?></label></th>
					<td><input type="number" id="lio-ratio" step="0.1" min="1.2" max="10" name="<?php echo esc_attr( $name ); ?>[oversize_ratio]" value="<?php echo esc_attr( $o['oversize_ratio'] ); ?>" class="small-text">
						<p class="description"><?php esc_html_e( 'Flag images whose file is at least this many times larger than the display slot (retina-aware).', 'lynbro-image-optimizer' ); ?> <?php $badge( number_format_i18n( (float) $d['oversize_ratio'], 1 ) . '×' ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Front-end sampler', 'lynbro-image-optimizer' ); ?></th>
					<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[frontend_sampler]" value="1" <?php checked( $o['frontend_sampler'], 1 ); ?>>
						<?php esc_html_e( 'Refine display sizes using a tiny, admin-only, non-blocking front-end measurement (opt-in).', 'lynbro-image-optimizer' ); ?></label>
						<p class="description"><?php esc_html_e( 'Only runs for logged-in admins; never affects real visitors.', 'lynbro-image-optimizer' ); ?> <?php $badge( $on_off( $d['frontend_sampler'] ) ); ?></p></td>
				</tr>
			</table>

			<h2 class="title"><?php esc_html_e( 'Device-size analysis', 'lynbro-image-optimizer' ); ?></h2>
			<p class="description"><?php esc_html_e( 'The device scan loads your own pages in hidden frames at these viewport widths to measure how large each image really renders. Run it from the Images page.', 'lynbro-image-optimizer' ); ?></p>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="lio-dw"><?php esc_html_e( 'Desktop width (px)', 'lynbro-image-optimizer' ); ?></label></th>
					<td><input type="number" id="lio-dw" min="1024" max="3840" name="<?php echo esc_attr( $name ); ?>[device_desktop_w]" value="<?php echo esc_attr( $o['device_desktop_w'] ); ?>" class="small-text"> <?php $badge( (string) $d['device_desktop_w'] ); ?></td>
				</tr>
				<tr>
					<th scope="row"><label for="lio-tw"><?php esc_html_e( 'Tablet width (px)', 'lynbro-image-optimizer' ); ?></label></th>
					<td><input type="number" id="lio-tw" min="600" max="1280" name="<?php echo esc_attr( $name ); ?>[device_tablet_w]" value="<?php echo esc_attr( $o['device_tablet_w'] ); ?>" class="small-text"> <?php $badge( (string) $d['device_tablet_w'] ); ?></td>
				</tr>
				<tr>
					<th scope="row"><label for="lio-mw"><?php esc_html_e( 'Mobile width (px)', 'lynbro-image-optimizer' ); ?></label></th>
					<td><input type="number" id="lio-mw" min="280" max="600" name="<?php echo esc_attr( $name ); ?>[device_mobile_w]" value="<?php echo esc_attr( $o['device_mobile_w'] ); ?>" class="small-text"> <?php $badge( (string) $d['device_mobile_w'] ); ?></td>
				</tr>
				<tr>
					<th scope="row"><label for="lio-maxp"><?php esc_html_e( 'Max pages to scan', 'lynbro-image-optimizer' ); ?></label></th>
					<td><input type="number" id="lio-maxp" min="1" max="200" name="<?php echo esc_attr( $name ); ?>[device_max_pages]" value="<?php echo esc_attr( $o['device_max_pages'] ); ?>" class="small-text">
						<p class="description"><?php esc_html_e( 'The scan visits your busiest pages first and stops at this cap, so it never hammers the site.', 'lynbro-image-optimizer' ); ?> <?php $badge( (string) $d['device_max_pages'] ); ?></p></td>
				</tr>
			</table>

			<h2 class="title"><?php esc_html_e( 'Web-sufficient quality (right-sizing)', 'lynbro-image-optimizer' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Quality used when an image is right-sized to its optimal width. Sensible web defaults — lower means smaller files.', 'lynbro-image-optimizer' ); ?></p>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="lio-qj"><?php esc_html_e( 'JPEG quality', 'lynbro-image-optimizer' ); ?></label></th>
					<td><input type="number" id="lio-qj" min="1" max="100" name="<?php echo esc_attr( $name ); ?>[quality_jpeg]" value="<?php echo esc_attr( $o['quality_jpeg'] ); ?>" class="small-text"> <?php $badge( (string) $d['quality_jpeg'] ); ?></td>
				</tr>
				<tr>
					<th scope="row"><label for="lio-qw"><?php esc_html_e( 'WebP quality', 'lynbro-image-optimizer' ); ?></label></th>
					<td><input type="number" id="lio-qw" min="1" max="100" name="<?php echo esc_attr( $name ); ?>[quality_webp]" value="<?php echo esc_attr( $o['quality_webp'] ); ?>" class="small-text"> <?php $badge( (string) $d['quality_webp'] ); ?></td>
				</tr>
				<tr>
					<th scope="row"><label for="lio-qa"><?php esc_html_e( 'AVIF quality', 'lynbro-image-optimizer' ); ?></label></th>
					<td><input type="number" id="lio-qa" min="1" max="100" name="<?php echo esc_attr( $name ); ?>[quality_avif]" value="<?php echo esc_attr( $o['quality_avif'] ); ?>" class="small-text"> <?php $badge( (string) $d['quality_avif'] ); ?></td>
				</tr>
			</table>

			<?php submit_button(); ?>
		</form>
	</div>
	<?php
}

/**
 * Render the "it works out of the box" status block (used on the Dashboard).
 *
 * @param array $options Current settings.
 * @param array $caps    Detected server capabilities.
 * @return void
 */
function lynbro_image_optimizer_render_status_block( $options, $caps ) {
	$engine = 'none';
	if ( 'imagick' === $caps['library'] ) {
		$engine = 'Imagick';
	} elseif ( 'gd' === $caps['library'] ) {
		$engine = 'GD';
	}
	$on  = __( 'On', 'lynbro-image-optimizer' );
	$off = __( 'Off', 'lynbro-image-optimizer' );
	$yes = __( 'Yes', 'lynbro-image-optimizer' );
	$no  = __( 'No', 'lynbro-image-optimizer' );
	?>
	<div class="lynbro-io-status">
		<p class="lynbro-io-status__headline">
			<span class="lynbro-io-status__dot" aria-hidden="true">&#9989;</span>
			<strong><?php esc_html_e( 'Image optimization is active', 'lynbro-image-optimizer' ); ?></strong>
			<?php esc_html_e( 'It works out of the box — entirely on your own server, with no cloud, no API and no credits.', 'lynbro-image-optimizer' ); ?>
		</p>
		<ul class="lynbro-io-status__items">
			<li>
				<span class="lynbro-io-status__label"><?php esc_html_e( 'Engine', 'lynbro-image-optimizer' ); ?>:</span>
				<?php echo esc_html( 'none' === $engine ? $no : $engine ); ?>
			</li>
			<li>
				<span class="lynbro-io-status__label"><?php esc_html_e( 'WebP', 'lynbro-image-optimizer' ); ?>:</span>
				<?php echo esc_html( $caps['webp'] ? $yes : $no ); ?>
			</li>
			<li>
				<span class="lynbro-io-status__label"><?php esc_html_e( 'AVIF', 'lynbro-image-optimizer' ); ?>:</span>
				<?php echo esc_html( $caps['avif'] ? $yes : $no ); ?>
			</li>
			<li>
				<span class="lynbro-io-status__label"><?php esc_html_e( 'Auto-optimize', 'lynbro-image-optimizer' ); ?>:</span>
				<?php echo esc_html( ! empty( $options['auto_optimize'] ) ? $on : $off ); ?>
			</li>
		</ul>
	</div>
	<?php
}

/**
 * Render the Tools page (wraps the existing Tools renderer).
 *
 * @return void
 */
function lynbro_image_optimizer_render_tools_page() {
	if ( ! lynbro_image_optimizer_user_can_manage() ) {
		wp_die( esc_html__( 'You do not have permission to access this page.', 'lynbro-image-optimizer' ) );
	}
	$caps = lynbro_image_optimizer_capabilities();
	echo '<div class="wrap lynbro-io-settings">';
	lynbro_image_optimizer_page_header( __( 'Tools', 'lynbro-image-optimizer' ), __( 'Import/export your settings, run maintenance and check diagnostics.', 'lynbro-image-optimizer' ) );
	echo '<p><a href="' . esc_url( lynbro_image_optimizer_page_url() ) . '" class="lynbro-io-backlink">&larr; ' . esc_html__( 'Back to Dashboard', 'lynbro-image-optimizer' ) . '</a></p>';
	lynbro_image_optimizer_render_tools_tab( $caps );
	echo '</div>';
}

/**
 * Render the AI page (wraps the existing AI renderer).
 *
 * @return void
 */
function lynbro_image_optimizer_render_ai_page() {
	if ( ! lynbro_image_optimizer_user_can_manage() ) {
		wp_die( esc_html__( 'You do not have permission to access this page.', 'lynbro-image-optimizer' ) );
	}
	echo '<div class="wrap lynbro-io-settings">';
	lynbro_image_optimizer_page_header( __( 'AI tools', 'lynbro-image-optimizer' ), __( 'Optional AI through the provider you connected in WordPress. Write accurate alt text and metadata, and generate or edit images.', 'lynbro-image-optimizer' ) );
	echo '<p><a href="' . esc_url( lynbro_image_optimizer_page_url() ) . '" class="lynbro-io-backlink">&larr; ' . esc_html__( 'Back to Dashboard', 'lynbro-image-optimizer' ) . '</a></p>';
	lynbro_image_optimizer_render_ai_tab();
	echo '</div>';
}

/**
 * Render the About page (about + feedback).
 *
 * @return void
 */
function lynbro_image_optimizer_render_about_page() {
	if ( ! lynbro_image_optimizer_user_can_manage() ) {
		wp_die( esc_html__( 'You do not have permission to access this page.', 'lynbro-image-optimizer' ) );
	}
	echo '<div class="wrap lynbro-io-settings">';
	lynbro_image_optimizer_page_header( __( 'About', 'lynbro-image-optimizer' ) );
	echo '<p><a href="' . esc_url( lynbro_image_optimizer_page_url() ) . '" class="lynbro-io-backlink">&larr; ' . esc_html__( 'Back to Dashboard', 'lynbro-image-optimizer' ) . '</a></p>';
	lynbro_image_optimizer_render_about_tab();
	echo '<hr>';
	lynbro_image_optimizer_render_feedback_tab();
	echo '</div>';
}

