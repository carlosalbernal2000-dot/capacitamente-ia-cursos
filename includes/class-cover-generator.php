<?php
/**
 * AI Course Cover Generator & WordPress Media Library Sideloader.
 * Generates 16:9 course cover images relevant to the course topic using OpenAI DALL-E 3
 * (or Google Gemini Imagen when configured), saves them natively into WordPress Media Library,
 * and supports generating multiple visual alternatives for human selection.
 */

defined( 'ABSPATH' ) || exit;

class Cap_IA_Cover_Generator {

	/**
	 * Register AJAX endpoints.
	 */
	public static function init() {
		add_action( 'wp_ajax_cap_ia_generate_course_cover', array( __CLASS__, 'handle_generate_cover' ) );
		add_action( 'wp_ajax_cap_ia_generate_lesson_image', array( __CLASS__, 'handle_generate_lesson_image' ) );
	}

	/**
	 * Supported visual cover styles.
	 *
	 * @return array<string, array{label: string, directive: string}>
	 */
	public static function get_styles() {
		return array(
			'modern_illustration' => array(
				'label'     => 'Ilustración moderna',
				'directive' => 'modern flat vector editorial illustration, vibrant harmonious colors, crisp lighting, clean e-learning platform aesthetic like Coursera and Duolingo',
			),
			'3d_render'           => array(
				'label'     => 'Arte 3D educativo',
				'directive' => 'polished 3D isometric educational scene, soft studio lighting, smooth clay and glass materials, lively inviting colors, high-end digital course cover art',
			),
			'realistic_photo'     => array(
				'label'     => 'Fotografía editorial',
				'directive' => 'authentic high-resolution editorial photography, warm natural classroom or workspace lighting, shallow depth of field, inspiring learning atmosphere, clean composition',
			),
			'minimal_corporate'   => array(
				'label'     => 'Minimalista institucional',
				'directive' => 'minimalist executive academic graphic design, subtle geometric shapes in deep navy blue, cyan, and warm gold accents, ultra-clean modern cover',
			),
		);
	}

	/**
	 * AJAX: Generate a course cover image and save it directly to WordPress Media Library.
	 */
	public static function handle_generate_cover() {
		if ( ! cap_ia_user_can_access() ) {
			wp_send_json_error( array( 'message' => 'No tienes permisos para generar portadas.' ), 403 );
		}

		check_ajax_referer( 'cap_ia_ajax_nonce', 'nonce' );

		$tema         = isset( $_POST['tema'] ) ? sanitize_text_field( wp_unslash( $_POST['tema'] ) ) : '';
		$nombre_curso = isset( $_POST['nombre_curso'] ) ? sanitize_text_field( wp_unslash( $_POST['nombre_curso'] ) ) : $tema;
		$publico      = isset( $_POST['publico'] ) ? sanitize_text_field( wp_unslash( $_POST['publico'] ) ) : '';
		$style_key    = isset( $_POST['estilo'] ) ? sanitize_key( wp_unslash( $_POST['estilo'] ) ) : 'modern_illustration';
		$custom_hint  = isset( $_POST['indicacion'] ) ? sanitize_text_field( wp_unslash( $_POST['indicacion'] ) ) : '';
		$variation    = isset( $_POST['variation'] ) ? absint( $_POST['variation'] ) : 1;

		if ( '' === trim( $nombre_curso ) && '' === trim( $tema ) ) {
			wp_send_json_error( array( 'message' => 'Indica primero el tema o nombre del curso.' ), 400 );
		}

		$saved = self::generate_and_save_image(
			'' !== trim( $nombre_curso ) ? $nombre_curso : $tema,
			$style_key,
			$custom_hint,
			$publico,
			$variation,
			'cover'
		);

		if ( is_wp_error( $saved ) ) {
			wp_send_json_error( array( 'message' => $saved->get_error_message() ), 400 );
		}

		$styles = self::get_styles();
		if ( ! array_key_exists( $style_key, $styles ) ) {
			$style_key = 'modern_illustration';
		}

		wp_send_json_success(
			array(
				'attachment_id' => $saved['attachment_id'],
				'url'           => $saved['url'],
				'style'         => $style_key,
				'style_label'   => $styles[ $style_key ]['label'],
			)
		);
	}

	/**
	 * AJAX: Generate a didactic illustration for a specific lesson and save to WordPress Media Library.
	 */
	public static function handle_generate_lesson_image() {
		if ( ! cap_ia_user_can_access() ) {
			wp_send_json_error( array( 'message' => 'No tienes permisos para generar imágenes didácticas.' ), 403 );
		}

		check_ajax_referer( 'cap_ia_ajax_nonce', 'nonce' );

		$lesson_title = isset( $_POST['lesson_title'] ) ? sanitize_text_field( wp_unslash( $_POST['lesson_title'] ) ) : '';
		$course_title = isset( $_POST['course_title'] ) ? sanitize_text_field( wp_unslash( $_POST['course_title'] ) ) : '';
		$visual_hint  = isset( $_POST['visual_hint'] ) ? sanitize_text_field( wp_unslash( $_POST['visual_hint'] ) ) : '';
		$style_key    = isset( $_POST['estilo'] ) ? sanitize_key( wp_unslash( $_POST['estilo'] ) ) : 'modern_illustration';

		$subject = '' !== trim( $lesson_title ) ? $lesson_title : $course_title;
		if ( '' === trim( $subject ) ) {
			wp_send_json_error( array( 'message' => 'Falta el título o tema de la lección.' ), 400 );
		}

		$combined_hint = trim(
			( '' !== $course_title ? 'Course context: ' . $course_title . '. ' : '' ) .
			( '' !== $visual_hint ? 'Scene: ' . $visual_hint : '' )
		);

		$saved = self::generate_and_save_image( $subject, $style_key, $combined_hint, '', 2, 'lesson' );
		if ( is_wp_error( $saved ) ) {
			wp_send_json_error( array( 'message' => $saved->get_error_message() ), 400 );
		}

		wp_send_json_success(
			array(
				'attachment_id' => $saved['attachment_id'],
				'url'           => $saved['url'],
			)
		);
	}

	/**
	 * Reusable server-side helper: generate an AI educational image and save it into WordPress Media Library.
	 *
	 * @param string $subject     Course or lesson title.
	 * @param string $style_key   Style key from get_styles().
	 * @param string $custom_hint Additional visual guidance.
	 * @param string $publico     Optional target audience.
	 * @param int    $variation   Composition variation (1-3).
	 * @param string $context     'cover' or 'lesson'.
	 * @return array{attachment_id: int, url: string}|WP_Error
	 */
	public static function generate_and_save_image( $subject, $style_key = 'modern_illustration', $custom_hint = '', $publico = '', $variation = 1, $context = 'cover' ) {
		$styles = self::get_styles();
		if ( ! array_key_exists( $style_key, $styles ) ) {
			$style_key = 'modern_illustration';
		}

		$settings = Cap_IA_Settings::get_all();
		$provider = (string) $settings['provider'];
		$api_key  = trim( (string) $settings['api_key'] );

		if ( '' === $api_key ) {
			return new WP_Error( 'cap_ia_no_key', 'No hay API Key configurada. Configura tu clave en Configuración IA.' );
		}

		$angles = array(
			1 => 'centered hero composition with balanced negative space',
			2 => 'dynamic diagonal perspective showing hands-on practical action',
			3 => 'close-up storytelling scene focusing on iconic tools and creativity',
		);
		$angle  = isset( $angles[ $variation ] ) ? $angles[ $variation ] : $angles[1];

		if ( 'lesson' === $context ) {
			$prompt = sprintf(
				'Create a clear, engaging 16:9 educational lesson illustration representing "%s". Style: %s. Composition: %s.%s CRITICAL RULES: Absolutely NO text, NO letters, NO numbers, NO words, NO labels, NO logos, and NO watermarks anywhere in the image. Purely visual, friendly, high-clarity educational artwork.',
				$subject,
				$styles[ $style_key ]['directive'],
				$angle,
				'' !== trim( $custom_hint ) ? ' Visual detail: ' . $custom_hint . '.' : ''
			);
		} else {
			$prompt = sprintf(
				'Create a wide 16:9 online course cover artwork for the course "%s"%s. Style: %s. Composition: %s.%s CRITICAL RULES: Absolutely NO text, NO letters, NO numbers, NO words, NO logos, and NO watermarks anywhere in the image. Purely visual, professional, appealing educational cover art.',
				$subject,
				'' !== trim( $publico ) ? ' tailored for audience: ' . $publico : '',
				$styles[ $style_key ]['directive'],
				$angle,
				'' !== trim( $custom_hint ) ? ' Extra visual direction: ' . $custom_hint . '.' : ''
			);
		}

		if ( 'gemini' === $provider ) {
			$img_bytes = self::generate_with_gemini( $api_key, $prompt );
		} else {
			$img_bytes = self::generate_with_openai( $api_key, $prompt );
		}

		if ( is_wp_error( $img_bytes ) ) {
			return $img_bytes;
		}

		return self::save_image_to_media_library( $img_bytes, $subject );
	}

	/**
	 * Call OpenAI Images API using current GPT Image models (landscape 1536x1024).
	 *
	 * @param string $api_key OpenAI API key.
	 * @param string $prompt  Image prompt.
	 * @return string|WP_Error Raw PNG binary bytes.
	 */
	private static function generate_with_openai( $api_key, $prompt ) {
		$models = array(
			'gpt-image-2.5-flare',
			'gpt-image-1.5',
			'gpt-image-1-mini',
			'gpt-image-2',
		);

		$last_error = 'No se pudo generar la imagen con OpenAI.';

		foreach ( $models as $model ) {
			$payload = array(
				'model'   => $model,
				'prompt'  => $prompt,
				'n'       => 1,
				'size'    => '1536x1024',
				'quality' => 'medium',
			);

			$response = wp_remote_post(
				'https://api.openai.com/v1/images/generations',
				array(
					'timeout' => 90,
					'headers' => array(
						'Content-Type'  => 'application/json',
						'Authorization' => 'Bearer ' . $api_key,
					),
					'body'    => wp_json_encode( $payload ),
				)
			);

			if ( is_wp_error( $response ) ) {
				$last_error = 'Error de conexión con OpenAI Imágenes: ' . $response->get_error_message();
				continue;
			}

			$code    = (int) wp_remote_retrieve_response_code( $response );
			$decoded = json_decode( wp_remote_retrieve_body( $response ), true );

			if ( 200 === $code && ! empty( $decoded['data'][0]['b64_json'] ) ) {
				$bin = base64_decode( (string) $decoded['data'][0]['b64_json'], true );
				if ( false !== $bin && strlen( $bin ) > 1000 ) {
					return $bin;
				}
			}

			if ( 200 === $code && ! empty( $decoded['data'][0]['url'] ) ) {
				$img_res = wp_remote_get( (string) $decoded['data'][0]['url'], array( 'timeout' => 45 ) );
				if ( ! is_wp_error( $img_res ) && 200 === (int) wp_remote_retrieve_response_code( $img_res ) ) {
					$bin = wp_remote_retrieve_body( $img_res );
					if ( strlen( $bin ) > 1000 ) {
						return $bin;
					}
				}
			}

			if ( isset( $decoded['error']['message'] ) ) {
				$last_error = sprintf( 'OpenAI (%s) HTTP %d: %s', $model, $code, $decoded['error']['message'] );
			} else {
				$last_error = sprintf( 'OpenAI (%s) respondió HTTP %d.', $model, $code );
			}

			// Stop retrying other models if auth/billing failed.
			if ( in_array( $code, array( 401, 402, 429 ), true ) ) {
				break;
			}
		}

		return new WP_Error( 'cap_ia_image_error', $last_error );
	}

	/**
	 * Call Google Gemini Imagen 3 API when Gemini provider is active.
	 *
	 * @param string $api_key Gemini API key.
	 * @param string $prompt  Image prompt.
	 * @return string|WP_Error Raw PNG binary bytes.
	 */
	private static function generate_with_gemini( $api_key, $prompt ) {
		$endpoint = sprintf(
			'https://generativelanguage.googleapis.com/v1beta/models/imagen-3.0-generate-002:predict?key=%s',
			rawurlencode( $api_key )
		);

		$payload = array(
			'instances'  => array(
				array( 'prompt' => $prompt ),
			),
			'parameters' => array(
				'sampleCount' => 1,
				'aspectRatio' => '16:9',
			),
		);

		$response = wp_remote_post(
			$endpoint,
			array(
				'timeout' => 90,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( $payload ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'cap_ia_gemini_img_http', 'Error al conectar con Gemini Imágenes: ' . $response->get_error_message() );
		}

		$code    = (int) wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 200 === $code && ! empty( $decoded['predictions'][0]['bytesBase64Encoded'] ) ) {
			$bin = base64_decode( (string) $decoded['predictions'][0]['bytesBase64Encoded'], true );
			if ( false !== $bin && strlen( $bin ) > 1000 ) {
				return $bin;
			}
		}

		$msg = isset( $decoded['error']['message'] ) ? $decoded['error']['message'] : 'HTTP ' . $code;
		return new WP_Error(
			'cap_ia_gemini_img_error',
			'Gemini Imágenes no disponible (' . $msg . '). Puedes usar el botón "Subir / Elegir imagen manual" o cambiar el proveedor a OpenAI.'
		);
	}

	/**
	 * Save raw PNG bytes cleanly into the WordPress Media Library.
	 *
	 * @param string $png_bytes Binary image bytes.
	 * @param string $title     Course title for filename & alt text.
	 * @return array{attachment_id: int, url: string}|WP_Error
	 */
	private static function save_image_to_media_library( $png_bytes, $title ) {
		$slug     = sanitize_title( $title );
		$slug     = '' !== $slug ? substr( $slug, 0, 50 ) : 'portada-curso';
		$filename = 'cap-ia-' . $slug . '-' . wp_generate_password( 6, false, false ) . '.png';

		$upload = wp_upload_bits( $filename, null, $png_bytes );
		if ( ! empty( $upload['error'] ) ) {
			return new WP_Error( 'cap_ia_upload_error', 'No se pudo guardar la portada: ' . $upload['error'] );
		}

		$file_path = $upload['file'];
		$file_url  = $upload['url'];
		$file_type = wp_check_filetype( basename( $file_path ), null );

		$attachment_id = wp_insert_attachment(
			array(
				'guid'           => $file_url,
				'post_mime_type' => ! empty( $file_type['type'] ) ? $file_type['type'] : 'image/png',
				'post_title'     => 'Portada IA — ' . sanitize_text_field( $title ),
				'post_content'   => '',
				'post_status'    => 'inherit',
				'post_author'    => get_current_user_id(),
			),
			$file_path
		);

		if ( is_wp_error( $attachment_id ) || ! $attachment_id ) {
			return new WP_Error( 'cap_ia_attach_error', 'No se pudo registrar la portada en Medios de WordPress.' );
		}

		require_once ABSPATH . 'wp-admin/includes/image.php';
		$attach_meta = wp_generate_attachment_metadata( $attachment_id, $file_path );
		if ( is_array( $attach_meta ) ) {
			wp_update_attachment_metadata( $attachment_id, $attach_meta );
		}
		update_post_meta( $attachment_id, '_wp_attachment_image_alt', sanitize_text_field( $title ) );

		return array(
			'attachment_id' => (int) $attachment_id,
			'url'           => (string) wp_get_attachment_url( $attachment_id ),
		);
	}
}
