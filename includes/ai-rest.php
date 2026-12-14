<?php
/**
 * REST API for the AI module: context-grounded metadata, the "matches reality"
 * check, image generate/edit, cost preview and a connection test.
 *
 * Every route is protected by both a capability check AND the standard wp_rest
 * nonce (verified in the permission callback):
 *  - metadata generate / apply  → edit_posts.
 *  - image generate / edit       → upload_files.
 *  - cost preview                → edit_posts.
 *  - connection test             → manage_options.
 *
 * The plugin holds no API key: all work happens server-side through the
 * WordPress AI Client (Lynbro_Image_Optimizer_AI) and the provider connected
 * under Settings → Connectors.
 *
 * @package LynbroImageOptimizer
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'LYNBRO_IMAGE_OPTIMIZER_REST_NS' ) ) {
	define( 'LYNBRO_IMAGE_OPTIMIZER_REST_NS', 'lynbro-image-optimizer/v1' );
}

/**
 * Register the AI REST routes.
 *
 * @return void
 */
function lynbro_image_optimizer_ai_register_rest() {
	$ns = LYNBRO_IMAGE_OPTIMIZER_REST_NS;

	register_rest_route(
		$ns,
		'/ai/metadata',
		array(
			'methods'             => 'POST',
			'callback'            => 'lynbro_image_optimizer_ai_rest_metadata',
			'permission_callback' => 'lynbro_image_optimizer_ai_can_edit_posts',
			'args'                => array(
				'attachment_id' => array(
					'type'     => 'integer',
					'required' => true,
				),
			),
		)
	);

	register_rest_route(
		$ns,
		'/ai/metadata/apply',
		array(
			'methods'             => 'POST',
			'callback'            => 'lynbro_image_optimizer_ai_rest_metadata_apply',
			'permission_callback' => 'lynbro_image_optimizer_ai_can_edit_posts',
			'args'                => array(
				'attachment_id' => array(
					'type'     => 'integer',
					'required' => true,
				),
			),
		)
	);

	register_rest_route(
		$ns,
		'/ai/image',
		array(
			'methods'             => 'POST',
			'callback'            => 'lynbro_image_optimizer_ai_rest_image',
			'permission_callback' => 'lynbro_image_optimizer_ai_can_upload',
			'args'                => array(
				'prompt' => array(
					'type'     => 'string',
					'required' => true,
				),
				'mode'          => array( 'type' => 'string' ), // generate|edit|variant.
				'attachment_id' => array( 'type' => 'integer' ),
				'set_featured'  => array( 'type' => 'boolean' ),
				'post_id'       => array( 'type' => 'integer' ),
			),
		)
	);

	register_rest_route(
		$ns,
		'/ai/estimate',
		array(
			'methods'             => 'POST',
			'callback'            => 'lynbro_image_optimizer_ai_rest_estimate',
			'permission_callback' => 'lynbro_image_optimizer_ai_can_edit_posts',
			'args'                => array(
				'kind'  => array( 'type' => 'string' ),  // metadata|image.
				'count' => array( 'type' => 'integer' ),
			),
		)
	);

	register_rest_route(
		$ns,
		'/ai/test',
		array(
			'methods'             => 'POST',
			'callback'            => 'lynbro_image_optimizer_ai_rest_test',
			'permission_callback' => 'lynbro_image_optimizer_ai_can_manage',
		)
	);
}
add_action( 'rest_api_init', 'lynbro_image_optimizer_ai_register_rest' );

/* ------------------------------------------------------------------------
 * Permission callbacks
 * ---------------------------------------------------------------------- */

/**
 * Verify the wp_rest nonce on a REST request.
 *
 * @param WP_REST_Request $request Request.
 * @return bool
 */
function lynbro_image_optimizer_ai_verify_nonce( $request ) {
	$nonce = $request->get_header( 'X-WP-Nonce' );
	return $nonce && wp_verify_nonce( $nonce, 'wp_rest' );
}

/**
 * Permission: edit_posts + valid nonce.
 *
 * @param WP_REST_Request $request Request.
 * @return bool|WP_Error
 */
function lynbro_image_optimizer_ai_can_edit_posts( $request ) {
	if ( ! current_user_can( 'edit_posts' ) ) {
		return lynbro_image_optimizer_ai_forbidden();
	}
	if ( ! lynbro_image_optimizer_ai_verify_nonce( $request ) ) {
		return lynbro_image_optimizer_ai_bad_nonce();
	}
	return true;
}

/**
 * Permission: upload_files + valid nonce.
 *
 * @param WP_REST_Request $request Request.
 * @return bool|WP_Error
 */
function lynbro_image_optimizer_ai_can_upload( $request ) {
	if ( ! current_user_can( 'upload_files' ) ) {
		return lynbro_image_optimizer_ai_forbidden();
	}
	if ( ! lynbro_image_optimizer_ai_verify_nonce( $request ) ) {
		return lynbro_image_optimizer_ai_bad_nonce();
	}
	return true;
}

/**
 * Permission: manage_options + valid nonce.
 *
 * @param WP_REST_Request $request Request.
 * @return bool|WP_Error
 */
function lynbro_image_optimizer_ai_can_manage( $request ) {
	if ( ! current_user_can( 'manage_options' ) ) {
		return lynbro_image_optimizer_ai_forbidden();
	}
	if ( ! lynbro_image_optimizer_ai_verify_nonce( $request ) ) {
		return lynbro_image_optimizer_ai_bad_nonce();
	}
	return true;
}

/**
 * Standard forbidden error.
 *
 * @return WP_Error
 */
function lynbro_image_optimizer_ai_forbidden() {
	return new WP_Error( 'lynbro_io_ai_forbidden', __( 'You are not allowed to do this.', 'lynbro-image-optimizer' ), array( 'status' => 403 ) );
}

/**
 * Standard bad-nonce error.
 *
 * @return WP_Error
 */
function lynbro_image_optimizer_ai_bad_nonce() {
	return new WP_Error( 'lynbro_io_ai_bad_nonce', __( 'Invalid security token. Please reload and try again.', 'lynbro-image-optimizer' ), array( 'status' => 403 ) );
}

/**
 * Guard: AI module must be enabled.
 *
 * @return WP_Error|null
 */
function lynbro_image_optimizer_ai_module_guard() {
	if ( ! lynbro_image_optimizer_ai_enabled() ) {
		return new WP_Error( 'lynbro_io_ai_off', __( 'The AI module is disabled. Enable it in the AI settings tab.', 'lynbro-image-optimizer' ), array( 'status' => 403 ) );
	}
	return null;
}

/* ------------------------------------------------------------------------
 * Metadata + context audit
 * ---------------------------------------------------------------------- */

/**
 * Generate context-grounded metadata + a "matches reality" verdict.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function lynbro_image_optimizer_ai_rest_metadata( $request ) {
	$guard = lynbro_image_optimizer_ai_module_guard();
	if ( $guard ) {
		return $guard;
	}

	$att_id = absint( $request->get_param( 'attachment_id' ) );
	$source = get_attached_file( $att_id );
	if ( ! $att_id || ! $source || ! is_readable( $source ) || ! wp_attachment_is_image( $att_id ) ) {
		return new WP_Error( 'lynbro_io_ai_no_source', __( 'The image could not be found.', 'lynbro-image-optimizer' ), array( 'status' => 404 ) );
	}
	// The result is metadata for this attachment, so the user must be able to edit it.
	if ( ! current_user_can( 'edit_post', $att_id ) ) {
		return lynbro_image_optimizer_ai_forbidden();
	}

	$context     = lynbro_image_optimizer_ai_build_context( $att_id );
	$context_txt = lynbro_image_optimizer_ai_format_context( $context );

	$prompt = lynbro_image_optimizer_ai_metadata_prompt( $context_txt, $context['locale'] );

	$client = new Lynbro_Image_Optimizer_AI();
	$raw    = $client->vision_analyze( $source, $prompt );
	if ( is_wp_error( $raw ) ) {
		return lynbro_image_optimizer_ai_error_response( $raw );
	}

	$parsed = lynbro_image_optimizer_ai_parse_metadata_json( $raw );
	if ( is_wp_error( $parsed ) ) {
		return lynbro_image_optimizer_ai_error_response( $parsed );
	}

	return new WP_REST_Response( $parsed, 200 );
}

/**
 * Compose the metadata-generation instruction.
 *
 * @param string $context_txt Formatted context.
 * @param string $locale      Target locale.
 * @return string
 */
function lynbro_image_optimizer_ai_metadata_prompt( $context_txt, $locale ) {
	$instruction = __(
		'Look at the image AND the on-page context below. Produce metadata that is accurate to what the image actually shows and appropriate to its context. Then judge whether the image genuinely fits the context it is used in.',
		'lynbro-image-optimizer'
	);

	$schema = 'Return ONLY a JSON object with exactly these keys: '
		. '"alt" (concise, descriptive alt text, no "image of"), '
		. '"title" (short title), '
		. '"caption" (one short sentence), '
		. '"description" (2-3 sentences), '
		. '"seo_meta" (an SEO meta description under 160 characters), '
		. '"matches_context" (true or false: does the image genuinely fit the surrounding text/topic?), '
		. '"confidence" (a number 0-100), '
		. '"mismatch_reason" (if matches_context is false, a short explanation in the target locale; otherwise an empty string). '
		. 'Write all text fields in the locale "' . $locale . '".';

	return $instruction . "\n\n" . $schema . "\n\n--- CONTEXT ---\n" . $context_txt;
}

/**
 * Parse and sanitise the model's JSON metadata answer.
 *
 * @param string $raw Raw model text (expected JSON, possibly fenced).
 * @return array|WP_Error
 */
function lynbro_image_optimizer_ai_parse_metadata_json( $raw ) {
	$raw = trim( (string) $raw );
	// Strip code fences if the model wrapped the JSON.
	if ( false !== strpos( $raw, '```' ) ) {
		$raw = preg_replace( '/```(?:json)?/i', '', $raw );
		$raw = trim( str_replace( '```', '', $raw ) );
	}
	// Extract the first {...} object.
	$start = strpos( $raw, '{' );
	$end   = strrpos( $raw, '}' );
	if ( false === $start || false === $end || $end <= $start ) {
		return new WP_Error( 'lynbro_io_ai_bad_json', __( 'The AI response could not be parsed.', 'lynbro-image-optimizer' ), array( 'status' => 502 ) );
	}
	$json = substr( $raw, $start, $end - $start + 1 );
	$data = json_decode( $json, true );
	if ( ! is_array( $data ) ) {
		return new WP_Error( 'lynbro_io_ai_bad_json', __( 'The AI response could not be parsed.', 'lynbro-image-optimizer' ), array( 'status' => 502 ) );
	}

	return array(
		'alt'             => sanitize_text_field( (string) ( $data['alt'] ?? '' ) ),
		'title'           => sanitize_text_field( (string) ( $data['title'] ?? '' ) ),
		'caption'         => sanitize_text_field( (string) ( $data['caption'] ?? '' ) ),
		'description'     => sanitize_textarea_field( (string) ( $data['description'] ?? '' ) ),
		'seo_meta'        => sanitize_text_field( mb_substr( (string) ( $data['seo_meta'] ?? '' ), 0, 200 ) ),
		'matches_context' => ! empty( $data['matches_context'] ) && 'false' !== $data['matches_context'],
		'confidence'      => max( 0, min( 100, (int) ( $data['confidence'] ?? 0 ) ) ),
		'mismatch_reason' => sanitize_text_field( (string) ( $data['mismatch_reason'] ?? '' ) ),
	);
}

/**
 * Apply reviewed metadata to the attachment (only the fields the admin chose).
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function lynbro_image_optimizer_ai_rest_metadata_apply( $request ) {
	$guard = lynbro_image_optimizer_ai_module_guard();
	if ( $guard ) {
		return $guard;
	}

	$att_id = absint( $request->get_param( 'attachment_id' ) );
	if ( ! $att_id || ! wp_attachment_is_image( $att_id ) ) {
		return new WP_Error( 'lynbro_io_ai_no_source', __( 'The image could not be found.', 'lynbro-image-optimizer' ), array( 'status' => 404 ) );
	}
	if ( ! current_user_can( 'edit_post', $att_id ) ) {
		return lynbro_image_optimizer_ai_forbidden();
	}

	$applied  = array();
	$post_arr = array( 'ID' => $att_id );

	$alt = $request->get_param( 'alt' );
	if ( null !== $alt ) {
		$clean = sanitize_text_field( (string) $alt );
		// Capture the alt as it was BEFORE this apply, so the worklist can offer a
		// one-click "Revert alt". Only store it when the value actually changes.
		$old_alt = (string) get_post_meta( $att_id, '_wp_attachment_image_alt', true );
		if ( $old_alt !== $clean ) {
			update_post_meta( $att_id, '_lynbro_io_prev_alt', $old_alt );
		}
		update_post_meta( $att_id, '_wp_attachment_image_alt', $clean );
		$applied[] = 'alt';
	}

	$title = $request->get_param( 'title' );
	if ( null !== $title ) {
		$post_arr['post_title'] = sanitize_text_field( (string) $title );
		$applied[]              = 'title';
	}

	$caption = $request->get_param( 'caption' );
	if ( null !== $caption ) {
		$post_arr['post_excerpt'] = sanitize_text_field( (string) $caption );
		$applied[]                = 'caption';
	}

	$description = $request->get_param( 'description' );
	if ( null !== $description ) {
		$post_arr['post_content'] = sanitize_textarea_field( (string) $description );
		$applied[]                = 'description';
	}

	if ( count( $post_arr ) > 1 ) {
		wp_update_post( $post_arr );
	}

	if ( empty( $applied ) ) {
		return new WP_Error( 'lynbro_io_ai_nothing', __( 'No fields were selected to apply.', 'lynbro-image-optimizer' ), array( 'status' => 400 ) );
	}

	return new WP_REST_Response(
		array(
			'ok'      => true,
			'applied' => $applied,
			'message' => __( 'Metadata updated.', 'lynbro-image-optimizer' ),
		),
		200
	);
}

/* ------------------------------------------------------------------------
 * Image generate / edit / variant
 * ---------------------------------------------------------------------- */

/**
 * Generate, edit (inpaint) or create a reference variant of an image.
 *
 * The result is always written as a NEW attachment; the original is never
 * silently overwritten.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function lynbro_image_optimizer_ai_rest_image( $request ) {
	$guard = lynbro_image_optimizer_ai_module_guard();
	if ( $guard ) {
		return $guard;
	}

	$prompt = sanitize_textarea_field( (string) $request->get_param( 'prompt' ) );
	if ( '' === trim( $prompt ) ) {
		return new WP_Error( 'lynbro_io_ai_empty_prompt', __( 'Please describe what to generate or change.', 'lynbro-image-optimizer' ), array( 'status' => 400 ) );
	}

	$mode = sanitize_key( (string) $request->get_param( 'mode' ) );
	if ( ! in_array( $mode, array( 'generate', 'edit', 'variant' ), true ) ) {
		$mode = 'generate';
	}

	$args = array();

	$client   = new Lynbro_Image_Optimizer_AI();
	$parent_id = 0;

	if ( 'generate' === $mode ) {
		$binary = $client->generate_image( $prompt, $args );
	} else {
		$att_id = absint( $request->get_param( 'attachment_id' ) );
		$source = get_attached_file( $att_id );
		if ( ! $att_id || ! $source || ! is_readable( $source ) || ! wp_attachment_is_image( $att_id ) ) {
			return new WP_Error( 'lynbro_io_ai_no_source', __( 'The source image could not be found.', 'lynbro-image-optimizer' ), array( 'status' => 404 ) );
		}
		// Only an image this user may edit is sent to the AI provider.
		if ( ! current_user_can( 'edit_post', $att_id ) ) {
			return lynbro_image_optimizer_ai_forbidden();
		}
		$parent_id = $att_id;

		$binary = $client->edit_image( $source, $prompt, $args );
	}

	if ( is_wp_error( $binary ) ) {
		return lynbro_image_optimizer_ai_error_response( $binary );
	}

	$new_id = lynbro_image_optimizer_ai_store_image( $binary, $prompt, $parent_id );
	if ( is_wp_error( $new_id ) ) {
		return lynbro_image_optimizer_ai_error_response( $new_id );
	}

	// Optionally set the new image as a post's featured image.
	if ( $request->get_param( 'set_featured' ) ) {
		$post_id = absint( $request->get_param( 'post_id' ) );
		if ( $post_id && current_user_can( 'edit_post', $post_id ) ) {
			set_post_thumbnail( $post_id, $new_id );
		}
	}

	return new WP_REST_Response( lynbro_image_optimizer_ai_attachment_payload( $new_id ), 200 );
}

/* ------------------------------------------------------------------------
 * Cost preview + connection test
 * ---------------------------------------------------------------------- */

/**
 * Cost-preview endpoint: estimate the spend for a batch before running it.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response
 */
function lynbro_image_optimizer_ai_rest_estimate( $request ) {
	$kind  = sanitize_key( (string) $request->get_param( 'kind' ) );
	$kind  = in_array( $kind, array( 'metadata', 'image' ), true ) ? $kind : 'metadata';
	$count = absint( $request->get_param( 'count' ) );
	$est   = lynbro_image_optimizer_ai_estimate_cost( $kind, $count );
	return new WP_REST_Response( $est, 200 );
}

/**
 * Connection-test endpoint.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function lynbro_image_optimizer_ai_rest_test( $request ) {
	$client = new Lynbro_Image_Optimizer_AI();
	$result = $client->test_connection();
	if ( is_wp_error( $result ) ) {
		return lynbro_image_optimizer_ai_error_response( $result );
	}
	if ( $result['text'] && $result['image'] ) {
		$message = __( 'Connected. Your AI provider can write alt text and generate images.', 'lynbro-image-optimizer' );
	} elseif ( $result['text'] ) {
		$message = __( 'Connected. Your AI provider can write alt text, but cannot generate images.', 'lynbro-image-optimizer' );
	} else {
		$message = __( 'Connected. Your AI provider can generate images, but cannot write alt text.', 'lynbro-image-optimizer' );
	}
	return new WP_REST_Response(
		array(
			'ok'      => true,
			'text'    => $result['text'],
			'image'   => $result['image'],
			'message' => $message,
		),
		200
	);
}

/* ------------------------------------------------------------------------
 * Media helpers
 * ---------------------------------------------------------------------- */

/**
 * Store raw image binary into the Media Library as a NEW attachment.
 *
 * @param string $binary    Raw image bytes (PNG).
 * @param string $prompt    Prompt, used to derive a title/alt.
 * @param int    $parent_id Optional parent attachment (for edits/variants).
 * @return int|WP_Error Attachment ID or error.
 */
function lynbro_image_optimizer_ai_store_image( $binary, $prompt, $parent_id = 0 ) {

	$filename = 'ai-' . gmdate( 'Ymd-His' ) . '-' . wp_generate_password( 6, false, false ) . '.png';

	$upload = wp_upload_bits( $filename, null, $binary );
	if ( ! empty( $upload['error'] ) ) {
		return new WP_Error( 'lynbro_io_ai_upload', $upload['error'] );
	}

	$filetype = wp_check_filetype( $upload['file'], null );
	$title    = mb_substr( sanitize_text_field( $prompt ), 0, 80 );
	if ( '' === $title ) {
		$title = __( 'AI generated image', 'lynbro-image-optimizer' );
	}

	$attachment = array(
		'post_mime_type' => $filetype['type'] ? $filetype['type'] : 'image/png',
		'post_title'     => $title,
		'post_content'   => '',
		'post_status'    => 'inherit',
	);

	$att_id = wp_insert_attachment( $attachment, $upload['file'], 0, true );
	if ( is_wp_error( $att_id ) ) {
		return $att_id;
	}

	// wp_generate_attachment_metadata() lives in wp-admin/includes/image.php, which REST requests do not load.
	if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
		require_once ABSPATH . 'wp-admin/includes/image.php';
	}
	$meta = wp_generate_attachment_metadata( $att_id, $upload['file'] );
	wp_update_attachment_metadata( $att_id, $meta );

	update_post_meta( $att_id, '_wp_attachment_image_alt', $title );
	if ( $parent_id ) {
		update_post_meta( $att_id, '_lynbro_io_ai_source', absint( $parent_id ) );
	}

	return $att_id;
}

/**
 * Build a safe attachment payload for REST responses (no key, no internals).
 *
 * @param int $att_id Attachment ID.
 * @return array<string,mixed>
 */
function lynbro_image_optimizer_ai_attachment_payload( $att_id ) {
	$full = wp_get_attachment_image_src( $att_id, 'full' );
	return array(
		'id'     => (int) $att_id,
		'url'    => $full ? esc_url_raw( $full[0] ) : '',
		'width'  => $full ? (int) $full[1] : 0,
		'height' => $full ? (int) $full[2] : 0,
		'alt'    => get_post_meta( $att_id, '_wp_attachment_image_alt', true ),
		'edit'   => esc_url_raw( (string) get_edit_post_link( $att_id, 'raw' ) ),
	);
}

/**
 * Convert a WP_Error into a REST response with the proper status code.
 *
 * @param WP_Error $error Error.
 * @return WP_Error
 */
function lynbro_image_optimizer_ai_error_response( $error ) {
	$status = (int) ( $error->get_error_data()['status'] ?? 500 );
	if ( $status < 400 ) {
		$status = 500;
	}
	return new WP_Error( $error->get_error_code(), $error->get_error_message(), array( 'status' => $status ) );
}
