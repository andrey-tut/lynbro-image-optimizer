<?php
/**
 * AI client for the Lynbro Image Optimizer AI module.
 *
 * Runs on the WordPress AI Client (WordPress 7.0+): the site owner connects an
 * AI provider once under Settings → Connectors (OpenAI, Google, Anthropic or
 * any provider plugin), and this plugin asks core to run the prompt through it.
 * The plugin stores no API key, never talks to a provider directly and never
 * routes anything through Lynbro.
 *
 * Capabilities used by this plugin:
 * - Vision + text: the image is sent with the on-page context to produce
 *   grounded alt/title/caption/description/SEO metadata AND the "does the image
 *   match its context?" verdict.
 * - Image generation, and image-to-image ("edit this image", "create a variant
 *   based on this image") with the source image as input.
 *
 * Every method returns WP_Error on failure, so callers keep one error path.
 *
 * @package LynbroImageOptimizer
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'Lynbro_Image_Optimizer_AI' ) ) :

	/**
	 * Thin adapter over wp_ai_client_prompt().
	 */
	class Lynbro_Image_Optimizer_AI {

		const TEXT_TIMEOUT  = 90;
		const IMAGE_TIMEOUT = 180;

		/**
		 * Whether this WordPress has the AI Client and AI is allowed on it.
		 *
		 * @return bool
		 */
		public static function core_available() {
			if ( ! function_exists( 'wp_ai_client_prompt' ) ) {
				return false;
			}
			return function_exists( 'wp_supports_ai' ) ? (bool) wp_supports_ai() : true;
		}

		/**
		 * Whether a connected provider can do at least one of our tasks.
		 *
		 * Asking core can list the provider's models over HTTP, so the answer is
		 * kept for an hour (ten minutes while nothing is connected) and refreshed
		 * by "Check connection".
		 *
		 * @param bool $refresh Ignore the stored answer.
		 * @return bool
		 */
		public static function provider_ready( $refresh = false ) {
			if ( ! self::core_available() ) {
				return false;
			}
			$stored = $refresh ? false : get_transient( 'lynbro_io_ai_ready' );
			if ( 'yes' === $stored || 'no' === $stored ) {
				return 'yes' === $stored;
			}
			$ready = true === wp_ai_client_prompt( 'ping' )->is_supported_for_text_generation()
				|| true === wp_ai_client_prompt( 'ping' )->is_supported_for_image_generation();
			set_transient( 'lynbro_io_ai_ready', $ready ? 'yes' : 'no', $ready ? HOUR_IN_SECONDS : 10 * MINUTE_IN_SECONDS );
			return $ready;
		}

		/**
		 * Whether AI calls can be made at all (AI Client present and allowed).
		 *
		 * Whether a connected provider supports a given task is checked per call.
		 *
		 * @return bool
		 */
		public function has_key() {
			return self::core_available();
		}

		/* --------------------------------------------------------------------
		 * Vision + text
		 * ------------------------------------------------------------------ */

		/**
		 * Analyse an image together with text context and return the model's
		 * answer as plain text (expected to be JSON, parsed by the caller).
		 *
		 * @param string $image_path Absolute path to a readable local image file.
		 * @param string $prompt     The instruction / context text.
		 * @param array  $args       Optional: system, max_tokens.
		 * @return string|WP_Error    Model text or error.
		 */
		public function vision_analyze( $image_path, $prompt, $args = array() ) {
			if ( ! $this->has_key() ) {
				return $this->no_key_error();
			}
			$file = $this->image_file( $image_path );
			if ( is_wp_error( $file ) ) {
				return $file;
			}
			$prompt = trim( (string) $prompt );
			if ( '' === $prompt ) {
				return new WP_Error( 'lynbro_io_ai_empty_prompt', __( 'The prompt is empty.', 'lynbro-image-optimizer' ) );
			}

			$defaults = array(
				'system'     => __( 'You are an accessibility and SEO assistant for a WordPress site. Analyse the image and its on-page context, then answer strictly as the requested JSON object, with no extra prose.', 'lynbro-image-optimizer' ),
				'max_tokens' => 900,
			);
			$args = wp_parse_args( $args, $defaults );

			$builder = wp_ai_client_prompt()
				->with_text( $prompt )
				->with_file( $file['path'], $file['mime'] )
				->using_system_instruction( (string) $args['system'] )
				->using_max_tokens( (int) $args['max_tokens'] );

			if ( true !== $builder->is_supported_for_text_generation() ) {
				return new WP_Error(
					'lynbro_io_ai_unsupported',
					__( 'None of the AI providers connected under Settings → Connectors can read images. Connect a provider with a vision model (for example OpenAI or Google) and try again.', 'lynbro-image-optimizer' ),
					array( 'status' => 400 )
				);
			}

			$text = $this->with_timeout( self::TEXT_TIMEOUT, array( $builder, 'generate_text' ) );
			if ( is_wp_error( $text ) ) {
				return $this->normalise_error( $text );
			}
			$text = trim( (string) $text );
			if ( '' === $text ) {
				return new WP_Error( 'lynbro_io_ai_empty_response', __( 'The model returned an empty response.', 'lynbro-image-optimizer' ) );
			}
			return $text;
		}

		/* --------------------------------------------------------------------
		 * Images
		 * ------------------------------------------------------------------ */

		/**
		 * Generate an image from a text prompt.
		 *
		 * @param string $prompt Prompt.
		 * @param array  $args   Optional: size (1024x1024 | 1536x1024 | 1024x1536 | auto).
		 * @return string|WP_Error Raw binary image data or error.
		 */
		public function generate_image( $prompt, $args = array() ) {
			if ( ! $this->has_key() ) {
				return $this->no_key_error();
			}
			$prompt = trim( (string) $prompt );
			if ( '' === $prompt ) {
				return new WP_Error( 'lynbro_io_ai_empty_prompt', __( 'The prompt is empty.', 'lynbro-image-optimizer' ) );
			}

			$builder = $this->with_orientation( wp_ai_client_prompt( $prompt ), $args );
			return $this->run_image( $builder );
		}

		/**
		 * Edit an existing image or create a variant of it: the source image goes
		 * in as a reference together with the instruction.
		 *
		 * @param string $image_path Absolute path to the source image.
		 * @param string $prompt     Instruction describing the change.
		 * @param array  $args       Optional: size.
		 * @return string|WP_Error   Raw binary image data or error.
		 */
		public function edit_image( $image_path, $prompt, $args = array() ) {
			if ( ! $this->has_key() ) {
				return $this->no_key_error();
			}
			$file = $this->image_file( $image_path );
			if ( is_wp_error( $file ) ) {
				return $file;
			}
			$prompt = trim( (string) $prompt );
			if ( '' === $prompt ) {
				return new WP_Error( 'lynbro_io_ai_empty_prompt', __( 'The prompt is empty.', 'lynbro-image-optimizer' ) );
			}

			$builder = wp_ai_client_prompt()
				->with_text( $prompt )
				->with_file( $file['path'], $file['mime'] );
			$builder = $this->with_orientation( $builder, $args );
			return $this->run_image( $builder );
		}

		/**
		 * Apply the configured image shape to a builder.
		 *
		 * @param WP_AI_Client_Prompt_Builder $builder Builder.
		 * @param array                       $args    Args with optional size.
		 * @return WP_AI_Client_Prompt_Builder
		 */
		protected function with_orientation( $builder, $args ) {
			$size = isset( $args['size'] ) ? (string) $args['size'] : (string) lynbro_image_optimizer_get_option( 'ai_image_size', '1024x1024' );
			$enum = '\WordPress\AiClient\Files\Enums\MediaOrientationEnum';
			if ( 'auto' === $size || ! class_exists( $enum ) ) {
				return $builder;
			}
			if ( '1536x1024' === $size ) {
				return $builder->as_output_media_orientation( $enum::landscape() );
			}
			if ( '1024x1536' === $size ) {
				return $builder->as_output_media_orientation( $enum::portrait() );
			}
			return $builder->as_output_media_orientation( $enum::square() );
		}

		/**
		 * Run an image generation and return the raw bytes.
		 *
		 * @param WP_AI_Client_Prompt_Builder $builder Builder.
		 * @return string|WP_Error
		 */
		protected function run_image( $builder ) {
			if ( true !== $builder->is_supported_for_image_generation() ) {
				return new WP_Error(
					'lynbro_io_ai_unsupported',
					__( 'None of the AI providers connected under Settings → Connectors can generate images. Connect a provider with an image model (for example OpenAI or Google) and try again.', 'lynbro-image-optimizer' ),
					array( 'status' => 400 )
				);
			}

			$file = $this->with_timeout( self::IMAGE_TIMEOUT, array( $builder, 'generate_image' ) );
			if ( is_wp_error( $file ) ) {
				return $this->normalise_error( $file );
			}
			return $this->file_binary( $file );
		}

		/**
		 * Raw bytes of an AI Client File (inline base64 or a remote URL).
		 *
		 * @param object $file WordPress\AiClient\Files\DTO\File.
		 * @return string|WP_Error
		 */
		protected function file_binary( $file ) {
			if ( ! is_object( $file ) || ! method_exists( $file, 'getBase64Data' ) ) {
				return new WP_Error( 'lynbro_io_ai_no_image', __( 'No image was returned by the AI provider.', 'lynbro-image-optimizer' ) );
			}

			$b64 = $file->getBase64Data();
			if ( is_string( $b64 ) && '' !== $b64 ) {
				$bin = base64_decode( $b64, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decoding the provider's image payload.
				if ( false === $bin || '' === $bin ) {
					return new WP_Error( 'lynbro_io_ai_bad_image', __( 'The image data could not be decoded.', 'lynbro-image-optimizer' ) );
				}
				return $bin;
			}

			$url = method_exists( $file, 'getUrl' ) ? (string) $file->getUrl() : '';
			if ( '' === $url || 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) ) {
				return new WP_Error( 'lynbro_io_ai_no_image', __( 'No image was returned by the AI provider.', 'lynbro-image-optimizer' ) );
			}
			// wp_safe_remote_get() refuses private and local addresses (SSRF guard).
			$resp = wp_safe_remote_get( $url, array( 'timeout' => self::IMAGE_TIMEOUT ) );
			if ( is_wp_error( $resp ) ) {
				return $resp;
			}
			$bin = wp_remote_retrieve_body( $resp );
			if ( 200 !== (int) wp_remote_retrieve_response_code( $resp ) || '' === $bin ) {
				return new WP_Error( 'lynbro_io_ai_bad_image', __( 'The generated image was empty.', 'lynbro-image-optimizer' ) );
			}
			return $bin;
		}

		/* --------------------------------------------------------------------
		 * Connection test
		 * ------------------------------------------------------------------ */

		/**
		 * Which tasks the connected providers can do. Makes no billable call.
		 *
		 * @return array{text:bool,image:bool}|WP_Error
		 */
		public function test_connection() {
			if ( ! $this->has_key() ) {
				return $this->no_key_error();
			}
			$text  = true === wp_ai_client_prompt( 'ping' )->is_supported_for_text_generation();
			$image = true === wp_ai_client_prompt( 'ping' )->is_supported_for_image_generation();
			set_transient( 'lynbro_io_ai_ready', ( $text || $image ) ? 'yes' : 'no', ( $text || $image ) ? HOUR_IN_SECONDS : 10 * MINUTE_IN_SECONDS );
			if ( ! $text && ! $image ) {
				return new WP_Error(
					'lynbro_io_ai_no_provider',
					__( 'No AI provider is connected yet. Open Settings → Connectors, connect a provider (for example OpenAI or Google) and try again.', 'lynbro-image-optimizer' ),
					array( 'status' => 400 )
				);
			}
			return array(
				'text'  => $text,
				'image' => $image,
			);
		}

		/* --------------------------------------------------------------------
		 * Helpers
		 * ------------------------------------------------------------------ */

		/**
		 * Validate a local image and work out its MIME type.
		 *
		 * @param string $image_path Absolute path.
		 * @return array{path:string,mime:string}|WP_Error
		 */
		protected function image_file( $image_path ) {
			if ( ! is_string( $image_path ) || '' === $image_path || ! is_readable( $image_path ) ) {
				return new WP_Error( 'lynbro_io_ai_no_source', __( 'The image could not be read.', 'lynbro-image-optimizer' ) );
			}
			$size = (int) @filesize( $image_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( $size <= 0 ) {
				return new WP_Error( 'lynbro_io_ai_no_source', __( 'The image could not be read.', 'lynbro-image-optimizer' ) );
			}
			if ( $size > 20 * MB_IN_BYTES ) {
				return new WP_Error( 'lynbro_io_ai_too_large', __( 'The image is too large to analyse (over 20 MB).', 'lynbro-image-optimizer' ) );
			}
			$type = wp_check_filetype( $image_path );
			return array(
				'path' => $image_path,
				'mime' => ! empty( $type['type'] ) ? $type['type'] : 'image/jpeg',
			);
		}

		/**
		 * Run a generating call with a longer HTTP timeout than core's default.
		 *
		 * @param int      $seconds  Timeout.
		 * @param callable $callback Generating method.
		 * @return mixed
		 */
		protected function with_timeout( $seconds, $callback ) {
			$filter = static function () use ( $seconds ) {
				return (float) $seconds;
			};
			add_filter( 'wp_ai_client_default_request_timeout', $filter );
			try {
				return call_user_func( $callback );
			} finally {
				remove_filter( 'wp_ai_client_default_request_timeout', $filter );
			}
		}

		/**
		 * Map AI Client errors to a status the REST layer can return.
		 *
		 * @param WP_Error $error Error from the AI Client.
		 * @return WP_Error
		 */
		protected function normalise_error( $error ) {
			$data   = $error->get_error_data();
			$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 502;
			if ( 'prompt_client_error' === $error->get_error_code() && 429 === $status ) {
				return new WP_Error( 'lynbro_io_ai_rate_limited', __( 'The AI provider is rate-limiting requests. Wait a minute and try again.', 'lynbro-image-optimizer' ), array( 'status' => 429 ) );
			}
			if ( 'prompt_prevented' === $error->get_error_code() ) {
				return new WP_Error( 'lynbro_io_ai_prevented', __( 'AI is switched off on this site.', 'lynbro-image-optimizer' ), array( 'status' => 403 ) );
			}
			return new WP_Error( $error->get_error_code(), $error->get_error_message(), array( 'status' => $status >= 400 ? $status : 502 ) );
		}

		/**
		 * Error when this WordPress has no AI Client (older than 7.0) or AI is off.
		 *
		 * @return WP_Error
		 */
		protected function no_key_error() {
			if ( ! function_exists( 'wp_ai_client_prompt' ) ) {
				return new WP_Error(
					'lynbro_io_ai_no_core',
					__( 'The AI tools need WordPress 7.0 or newer, which lets you connect an AI provider under Settings → Connectors. Image optimization works without it.', 'lynbro-image-optimizer' ),
					array( 'status' => 400 )
				);
			}
			return new WP_Error( 'lynbro_io_ai_prevented', __( 'AI is switched off on this site.', 'lynbro-image-optimizer' ), array( 'status' => 403 ) );
		}
	}

endif;
