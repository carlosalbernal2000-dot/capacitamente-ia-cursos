<?php
/**
 * Centralized Generative AI HTTP client (OpenAI + Gemini) using WordPress HTTP API.
 */

defined( 'ABSPATH' ) || exit;

class Cap_IA_Client {

	/**
	 * Send a chat completion request using saved settings (or custom overrides).
	 *
	 * @param string               $system_prompt System instruction.
	 * @param string               $user_prompt   User prompt.
	 * @param array<string, mixed> $overrides     Optional overrides (provider, api_key, model, temperature, max_tokens, json_mode, timeout).
	 * @return array<string, mixed>|WP_Error
	 */
	public static function generate( $system_prompt, $user_prompt, $overrides = array() ) {
		$settings = wp_parse_args( $overrides, Cap_IA_Settings::get_all() );

		$provider    = (string) $settings['provider'];
		$api_key     = trim( (string) $settings['api_key'] );
		$model       = (string) $settings['model'];
		$temperature = (float) $settings['temperature'];
		$max_tokens  = (int) $settings['max_tokens'];
		$json_mode   = ! empty( $overrides['json_mode'] );
		$timeout     = isset( $overrides['timeout'] ) ? absint( $overrides['timeout'] ) : 90;

		if ( '' === $api_key ) {
			return new WP_Error(
				'cap_ia_missing_key',
				'No hay una API Key configurada. Ingresa tu clave en la pestaña Configuración IA y guarda los cambios.'
			);
		}

		$started = microtime( true );

		if ( 'gemini' === $provider ) {
			$result = self::call_gemini( $api_key, $model, $system_prompt, $user_prompt, $temperature, $max_tokens, $json_mode, $timeout );
		} else {
			$result = self::call_openai( $api_key, $model, $system_prompt, $user_prompt, $temperature, $max_tokens, $json_mode, $timeout );
		}

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$result['elapsed_ms'] = (int) round( ( microtime( true ) - $started ) * 1000 );
		$result['provider']   = $provider;

		return $result;
	}

	/**
	 * Call OpenAI Chat Completions API.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	private static function call_openai( $api_key, $model, $system_prompt, $user_prompt, $temperature, $max_tokens, $json_mode, $timeout ) {
		$payload = array(
			'model'       => $model,
			'messages'    => array(
				array(
					'role'    => 'system',
					'content' => $system_prompt,
				),
				array(
					'role'    => 'user',
					'content' => $user_prompt,
				),
			),
			'temperature' => $temperature,
			'max_tokens'  => $max_tokens,
		);

		if ( $json_mode ) {
			$payload['response_format'] = array( 'type' => 'json_object' );
		}

		$response = wp_remote_post(
			'https://api.openai.com/v1/chat/completions',
			array(
				'timeout' => $timeout,
				'headers' => array(
					'Content-Type'  => 'application/json',
					'Authorization' => 'Bearer ' . $api_key,
				),
				'body'    => wp_json_encode( $payload ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'cap_ia_http_error',
				'No se pudo conectar con OpenAI: ' . $response->get_error_message()
			);
		}

		$http_code = (int) wp_remote_retrieve_response_code( $response );
		$raw_body  = wp_remote_retrieve_body( $response );
		$decoded   = json_decode( $raw_body, true );

		if ( 200 !== $http_code ) {
			$api_msg = isset( $decoded['error']['message'] ) ? $decoded['error']['message'] : 'Error HTTP ' . $http_code;
			return new WP_Error(
				'cap_ia_openai_error',
				sprintf( 'OpenAI respondió HTTP %d: %s', $http_code, $api_msg )
			);
		}

		if ( empty( $decoded['choices'][0]['message']['content'] ) ) {
			return new WP_Error(
				'cap_ia_empty_response',
				'OpenAI devolvió una respuesta vacía o inesperada.'
			);
		}

		return array(
			'content'           => trim( (string) $decoded['choices'][0]['message']['content'] ),
			'model'             => isset( $decoded['model'] ) ? (string) $decoded['model'] : $model,
			'prompt_tokens'     => isset( $decoded['usage']['prompt_tokens'] ) ? (int) $decoded['usage']['prompt_tokens'] : 0,
			'completion_tokens' => isset( $decoded['usage']['completion_tokens'] ) ? (int) $decoded['usage']['completion_tokens'] : 0,
			'total_tokens'      => isset( $decoded['usage']['total_tokens'] ) ? (int) $decoded['usage']['total_tokens'] : 0,
		);
	}

	/**
	 * Call Google Gemini generateContent API.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	private static function call_gemini( $api_key, $model, $system_prompt, $user_prompt, $temperature, $max_tokens, $json_mode, $timeout ) {
		$endpoint = sprintf(
			'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent?key=%s',
			rawurlencode( $model ),
			rawurlencode( $api_key )
		);

		$gen_config = array(
			'temperature'     => $temperature,
			'maxOutputTokens' => $max_tokens,
		);

		if ( $json_mode ) {
			$gen_config['responseMimeType'] = 'application/json';
		}

		$payload = array(
			'systemInstruction' => array(
				'parts' => array(
					array( 'text' => $system_prompt ),
				),
			),
			'contents'          => array(
				array(
					'role'  => 'user',
					'parts' => array(
						array( 'text' => $user_prompt ),
					),
				),
			),
			'generationConfig'  => $gen_config,
		);

		$response = wp_remote_post(
			$endpoint,
			array(
				'timeout' => $timeout,
				'headers' => array(
					'Content-Type' => 'application/json',
				),
				'body'    => wp_json_encode( $payload ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'cap_ia_http_error',
				'No se pudo conectar con Google Gemini: ' . $response->get_error_message()
			);
		}

		$http_code = (int) wp_remote_retrieve_response_code( $response );
		$raw_body  = wp_remote_retrieve_body( $response );
		$decoded   = json_decode( $raw_body, true );

		if ( 200 !== $http_code ) {
			$api_msg = isset( $decoded['error']['message'] ) ? $decoded['error']['message'] : 'Error HTTP ' . $http_code;
			return new WP_Error(
				'cap_ia_gemini_error',
				sprintf( 'Gemini respondió HTTP %d: %s', $http_code, $api_msg )
			);
		}

		$text = '';
		if ( isset( $decoded['candidates'][0]['content']['parts'][0]['text'] ) ) {
			$text = trim( (string) $decoded['candidates'][0]['content']['parts'][0]['text'] );
		}

		if ( '' === $text ) {
			return new WP_Error(
				'cap_ia_empty_response',
				'Gemini devolvió una respuesta vacía o bloqueada.'
			);
		}

		return array(
			'content'           => $text,
			'model'             => $model,
			'prompt_tokens'     => isset( $decoded['usageMetadata']['promptTokenCount'] ) ? (int) $decoded['usageMetadata']['promptTokenCount'] : 0,
			'completion_tokens' => isset( $decoded['usageMetadata']['candidatesTokenCount'] ) ? (int) $decoded['usageMetadata']['candidatesTokenCount'] : 0,
			'total_tokens'      => isset( $decoded['usageMetadata']['totalTokenCount'] ) ? (int) $decoded['usageMetadata']['totalTokenCount'] : 0,
		);
	}

	/**
	 * AJAX handler: test API connection without modifying courses.
	 */
	public static function handle_ajax_test_connection() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error(
				array( 'message' => 'No tienes permisos para probar la conexión.' ),
				403
			);
		}

		check_ajax_referer( 'cap_ia_ajax_nonce', 'nonce' );

		$providers = Cap_IA_Settings::get_providers();
		$provider  = isset( $_POST['provider'] ) ? sanitize_key( wp_unslash( $_POST['provider'] ) ) : Cap_IA_Settings::get( 'provider' );
		if ( ! array_key_exists( $provider, $providers ) ) {
			$provider = 'openai';
		}

		$model = isset( $_POST['model'] ) ? sanitize_text_field( wp_unslash( $_POST['model'] ) ) : Cap_IA_Settings::get( 'model' );
		if ( ! array_key_exists( $model, $providers[ $provider ]['models'] ) ) {
			$model_keys = array_keys( $providers[ $provider ]['models'] );
			$model      = $model_keys[0];
		}

		$typed_key = isset( $_POST['api_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) ) : '';
		$api_key   = '' !== $typed_key ? $typed_key : (string) Cap_IA_Settings::get( 'api_key' );

		$result = self::generate(
			'Eres un asistente de verificación de conexión. Responde de forma muy breve.',
			'Responde exactamente: Conexión exitosa con Capacitamente IA.',
			array(
				'provider'    => $provider,
				'api_key'     => $api_key,
				'model'       => $model,
				'temperature' => 0.0,
				'max_tokens'  => 40,
				'timeout'     => 30,
			)
		);

		if ( is_wp_error( $result ) ) {
			wp_send_json_error(
				array( 'message' => $result->get_error_message() ),
				400
			);
		}

		wp_send_json_success(
			array(
				'message'      => 'Conexión verificada correctamente.',
				'reply'        => $result['content'],
				'model'        => $result['model'],
				'elapsed_ms'   => $result['elapsed_ms'],
				'total_tokens' => $result['total_tokens'],
			)
		);
	}
}
