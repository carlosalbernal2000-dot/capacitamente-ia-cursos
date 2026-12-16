<?php
/**
 * Secure settings storage for Capacitamente - Asistente IA para Cursos.
 */

defined( 'ABSPATH' ) || exit;

class Cap_IA_Settings {

	const OPTION_KEY = 'cap_ia_cursos_settings';

	/**
	 * Default configuration values.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_defaults() {
		return array(
			'provider'          => 'openai',
			'api_key'           => '',
			'model'             => 'gpt-4o-mini',
			'temperature'       => 0.4,
			'max_tokens'        => 4000,
			'institutional_ctx' => "Eres un diseñador instruccional experto de la Fundación Capacitamente (Ecuador) especializado en cursos 100% en línea y autodirigidos (asíncronos, sin clases en vivo ni tareas externas). Redactas en español claro, ameno, didáctico y bien estructurado, enfocándote en lecturas explicativas ricas con ejemplos reales, síntesis clave y evaluaciones en línea con retroalimentación pedagógica constructiva.",
			'allow_instructors' => 1,
		);
	}

	/**
	 * Supported providers and their recommended models.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function get_providers() {
		return array(
			'openai' => array(
				'label'  => 'OpenAI (ChatGPT API)',
				'models' => array(
					'gpt-4o-mini' => 'gpt-4o-mini (Rápido y económico · Recomendado para pruebas y análisis)',
					'gpt-4o'      => 'gpt-4o (Mayor profundidad · Recomendado para generación de cursos)',
					'gpt-4.1-mini'=> 'gpt-4.1-mini (Equilibrado · Nueva generación)',
					'gpt-4.1'     => 'gpt-4.1 (Máxima calidad · Nueva generación)',
				),
			),
			'gemini' => array(
				'label'  => 'Google Gemini API (Opcional)',
				'models' => array(
					'gemini-2.5-flash' => 'gemini-2.5-flash (Rápido y económico)',
					'gemini-2.5-pro'   => 'gemini-2.5-pro (Alta calidad)',
				),
			),
		);
	}

	/**
	 * Retrieve saved settings merged with defaults.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_all() {
		$saved = get_option( self::OPTION_KEY, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}

		return wp_parse_args( $saved, self::get_defaults() );
	}

	/**
	 * Get a single setting value.
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::get_all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * Return masked API key preview for UI display.
	 *
	 * @param string $key Raw API key.
	 * @return string
	 */
	public static function mask_api_key( $key ) {
		$key = trim( (string) $key );
		if ( '' === $key ) {
			return '';
		}
		$len = strlen( $key );
		if ( $len <= 10 ) {
			return str_repeat( '•', $len );
		}
		return substr( $key, 0, 7 ) . '••••••••••••' . substr( $key, -4 );
	}

	/**
	 * Handle saving settings from admin-post.php.
	 */
	public static function handle_save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Solo un administrador puede modificar la configuración de IA.', 'capacitamente-ia-cursos' ) );
		}

		check_admin_referer( 'cap_ia_save_settings', 'cap_ia_nonce' );

		$existing  = self::get_all();
		$providers = self::get_providers();

		$provider = isset( $_POST['provider'] ) ? sanitize_key( wp_unslash( $_POST['provider'] ) ) : 'openai';
		if ( ! array_key_exists( $provider, $providers ) ) {
			$provider = 'openai';
		}

		$model = isset( $_POST['model'] ) ? sanitize_text_field( wp_unslash( $_POST['model'] ) ) : '';
		if ( ! array_key_exists( $model, $providers[ $provider ]['models'] ) ) {
			$model_keys = array_keys( $providers[ $provider ]['models'] );
			$model      = $model_keys[0];
		}

		$new_api_key = isset( $_POST['api_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) ) : '';
		$clear_key   = ! empty( $_POST['clear_api_key'] );

		if ( $clear_key ) {
			$api_key = '';
		} elseif ( '' !== $new_api_key ) {
			$api_key = $new_api_key;
		} else {
			// Keep existing key when field is left empty.
			$api_key = (string) $existing['api_key'];
		}

		$temperature = isset( $_POST['temperature'] ) ? (float) $_POST['temperature'] : 0.4;
		$temperature = max( 0.0, min( 1.0, round( $temperature, 2 ) ) );

		$max_tokens = isset( $_POST['max_tokens'] ) ? absint( $_POST['max_tokens'] ) : 4000;
		$max_tokens = max( 500, min( 16000, $max_tokens ) );

		$institutional_ctx = isset( $_POST['institutional_ctx'] )
			? sanitize_textarea_field( wp_unslash( $_POST['institutional_ctx'] ) )
			: self::get_defaults()['institutional_ctx'];

		$allow_instructors = ! empty( $_POST['allow_instructors'] ) ? 1 : 0;

		$updated = array(
			'provider'          => $provider,
			'api_key'           => $api_key,
			'model'             => $model,
			'temperature'       => $temperature,
			'max_tokens'        => $max_tokens,
			'institutional_ctx' => $institutional_ctx,
			'allow_instructors' => $allow_instructors,
		);

		update_option( self::OPTION_KEY, $updated, false );

		$redirect_url = add_query_arg(
			array(
				'page'    => CAP_IA_MENU_SLUG,
				'tab'     => 'configuracion',
				'updated' => '1',
			),
			admin_url( 'admin.php' )
		);

		wp_safe_redirect( $redirect_url );
		exit;
	}
}
