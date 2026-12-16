<?php
/**
 * AI Course Generator & Unit Regenerator AJAX handlers (Paso 2).
 */

defined( 'ABSPATH' ) || exit;

class Cap_IA_Course_Generator {

	/**
	 * Register AJAX actions.
	 */
	public static function init() {
		add_action( 'wp_ajax_cap_ia_generate_course', array( __CLASS__, 'handle_generate_course' ) );
		add_action( 'wp_ajax_cap_ia_regenerate_block', array( __CLASS__, 'handle_regenerate_block' ) );
	}

	/**
	 * AJAX: Generate a full structured course proposal in JSON.
	 */
	public static function handle_generate_course() {
		if ( ! cap_ia_user_can_access() ) {
			wp_send_json_error( array( 'message' => 'No tienes permisos para generar cursos.' ), 403 );
		}

		check_ajax_referer( 'cap_ia_ajax_nonce', 'nonce' );

		$tema          = isset( $_POST['tema'] ) ? sanitize_text_field( wp_unslash( $_POST['tema'] ) ) : '';
		$duracion_num  = isset( $_POST['duracion_num'] ) ? max( 1, absint( $_POST['duracion_num'] ) ) : 10;
		$duracion_unit = isset( $_POST['duracion_unit'] ) ? sanitize_key( wp_unslash( $_POST['duracion_unit'] ) ) : 'hour';
		$publico       = isset( $_POST['publico'] ) ? sanitize_text_field( wp_unslash( $_POST['publico'] ) ) : 'Público general';
		$nivel         = isset( $_POST['nivel'] ) ? sanitize_key( wp_unslash( $_POST['nivel'] ) ) : 'beginner';
		$num_unidades  = isset( $_POST['num_unidades'] ) ? max( 1, min( 8, absint( $_POST['num_unidades'] ) ) ) : 3;
		$lecciones_u   = isset( $_POST['lecciones_por_unidad'] ) ? max( 1, min( 5, absint( $_POST['lecciones_por_unidad'] ) ) ) : 2;
		$con_quiz      = ! empty( $_POST['incluir_evaluacion'] );
		$notas_extra   = isset( $_POST['notas_extra'] ) ? sanitize_textarea_field( wp_unslash( $_POST['notas_extra'] ) ) : '';

		if ( '' === trim( $tema ) ) {
			wp_send_json_error( array( 'message' => 'Debes ingresar el tema del curso.' ), 400 );
		}

		$allowed_units = array(
			'minute' => 'minutos',
			'hour'   => 'horas',
			'day'    => 'días',
			'week'   => 'semanas',
		);
		if ( ! array_key_exists( $duracion_unit, $allowed_units ) ) {
			$duracion_unit = 'hour';
		}

		$nivel_labels = array(
			'all'          => 'Todos los niveles',
			'beginner'     => 'Principiante / Básico',
			'intermediate' => 'Intermedio',
			'expert'       => 'Avanzado',
		);
		$nivel_texto  = isset( $nivel_labels[ $nivel ] ) ? $nivel_labels[ $nivel ] : 'Principiante / Básico';

		$inst_ctx = (string) Cap_IA_Settings::get( 'institutional_ctx' );

		$system_prompt = $inst_ctx . "\n\n" .
			"INSTRUCCIÓN CRÍTICA DE FORMATO: Debes responder EXCLUSIVAMENTE con un objeto JSON válido (sin texto adicional ni bloques markdown ```). " .
			"Todo el contenido debe estar redactado en español claro, educativo, estructurado y listo para revisión por un especialista antes de publicar en LearnPress.";

		$quiz_spec = $con_quiz
			? '"evaluacion": { "titulo": "Evaluación de la Unidad X", "instrucciones": "Instrucciones breves", "preguntas": [ { "enunciado": "Pregunta clara", "opciones": ["Opción A", "Opción B", "Opción C", "Opción D"], "indice_correcta": 0, "retroalimentacion": "Explicación pedagógica clara de por qué es la respuesta correcta" } ] }'
			: '"evaluacion": null';

		$quiz_rule = $con_quiz
			? "Cada unidad DEBE incluir una evaluación (cuestionario) con exactamente 3 preguntas de opción múltiple (4 opciones cada una, indice_correcta entre 0 y 3, y retroalimentacion pedagógica detallada)."
			: "Establece evaluacion en null en todas las unidades.";

		$user_prompt = "Genera una propuesta completa de curso e-learning con los siguientes parámetros:\n" .
			"- Tema: {$tema}\n" .
			"- Duración estimada: {$duracion_num} {$allowed_units[ $duracion_unit ]}\n" .
			"- Público objetivo: {$publico}\n" .
			"- Nivel: {$nivel_texto}\n" .
			"- Número exacto de unidades (secciones): {$num_unidades}\n" .
			"- Número exacto de lecciones por unidad: {$lecciones_u}\n" .
			( '' !== $notas_extra ? "- Instrucciones adicionales del especialista: {$notas_extra}\n" : '' ) .
			"\nREGLAS:\n" .
			"1. Genera exactamente {$num_unidades} unidades, cada una con exactamente {$lecciones_u} lecciones educativas bien desarrolladas (mínimo 2 párrafos sustanciales y aplicables por lección) y una actividad práctica concreta por lección.\n" .
			"2. {$quiz_rule}\n" .
			"3. Devuelve EXACTAMENTE esta estructura JSON:\n" .
			"{\n" .
			"  \"general\": {\n" .
			"    \"nombre\": \"Título atractivo y claro del curso\",\n" .
			"    \"descripcion\": \"Descripción completa del curso en 2-3 párrafos\",\n" .
			"    \"objetivos\": [\"Objetivo 1\", \"Objetivo 2\", \"Objetivo 3\", \"Objetivo 4\"],\n" .
			"    \"competencias\": [\"Competencia 1\", \"Competencia 2\", \"Competencia 3\"],\n" .
			"    \"requisitos\": [\"Requisito 1\", \"Requisito 2\"],\n" .
			"    \"audiencia\": [\"Perfil 1\", \"Perfil 2\"],\n" .
			"    \"caracteristicas_clave\": [\"Característica 1\", \"Característica 2\", \"Característica 3\"],\n" .
			"    \"faqs\": [{\"pregunta\": \"Pregunta frecuente 1\", \"respuesta\": \"Respuesta clara\"}]\n" .
			"  },\n" .
			"  \"unidades\": [\n" .
			"    {\n" .
			"      \"titulo\": \"Unidad 1: ...\",\n" .
			"      \"descripcion\": \"Resumen breve de lo que aprenderá en la unidad\",\n" .
			"      \"lecciones\": [\n" .
			"        {\n" .
			"          \"titulo\": \"Lección 1.1: ...\",\n" .
			"          \"duracion_min\": 25,\n" .
			"          \"contenido\": \"Contenido educativo detallado en texto claro con subtítulos o viñetas si ayuda\",\n" .
			"          \"actividad\": \"Actividad práctica específica para aplicar lo aprendido\"\n" .
			"        }\n" .
			"      ],\n" .
			"      {$quiz_spec}\n" .
			"    }\n" .
			"  ]\n" .
			"}";

		$configured_tokens = (int) Cap_IA_Settings::get( 'max_tokens' );
		$max_tokens        = max( $configured_tokens, 6000 );

		$result = Cap_IA_Client::generate(
			$system_prompt,
			$user_prompt,
			array(
				'json_mode'  => true,
				'max_tokens' => $max_tokens,
				'timeout'    => 120,
			)
		);

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}

		$parsed = self::decode_ai_json( $result['content'] );
		if ( ! is_array( $parsed ) || empty( $parsed['general'] ) || empty( $parsed['unidades'] ) ) {
			wp_send_json_error(
				array(
					'message' => 'La IA devolvió un JSON incompleto. Intenta reducir el número de unidades o aumentar el límite de tokens en Configuración IA.',
				),
				500
			);
		}

		wp_send_json_success(
			array(
				'proposal'     => $parsed,
				'model'        => $result['model'],
				'elapsed_ms'   => $result['elapsed_ms'],
				'total_tokens' => $result['total_tokens'],
			)
		);
	}

	/**
	 * AJAX: Regenerate ONLY the general info OR a single unit based on human feedback.
	 */
	public static function handle_regenerate_block() {
		if ( ! cap_ia_user_can_access() ) {
			wp_send_json_error( array( 'message' => 'No tienes permisos para regenerar bloques.' ), 403 );
		}

		check_ajax_referer( 'cap_ia_ajax_nonce', 'nonce' );

		$block_type  = isset( $_POST['block_type'] ) ? sanitize_key( wp_unslash( $_POST['block_type'] ) ) : '';
		$tema        = isset( $_POST['tema'] ) ? sanitize_text_field( wp_unslash( $_POST['tema'] ) ) : '';
		$publico     = isset( $_POST['publico'] ) ? sanitize_text_field( wp_unslash( $_POST['publico'] ) ) : '';
		$nivel       = isset( $_POST['nivel'] ) ? sanitize_text_field( wp_unslash( $_POST['nivel'] ) ) : '';
		$instruccion = isset( $_POST['instruccion'] ) ? sanitize_textarea_field( wp_unslash( $_POST['instruccion'] ) ) : '';
		$current_raw = isset( $_POST['current_json'] ) ? wp_unslash( $_POST['current_json'] ) : '';

		if ( ! in_array( $block_type, array( 'general', 'unidad' ), true ) ) {
			wp_send_json_error( array( 'message' => 'Tipo de bloque no válido.' ), 400 );
		}

		$inst_ctx      = (string) Cap_IA_Settings::get( 'institutional_ctx' );
		$system_prompt = $inst_ctx . "\n\nResponde EXCLUSIVAMENTE con un objeto JSON válido en español (sin markdown).";

		if ( 'general' === $block_type ) {
			$user_prompt = "Regenera y mejora ÚNICAMENTE la información general del curso sobre '{$tema}' (Público: {$publico}, Nivel: {$nivel}).\n" .
				( '' !== $instruccion ? "Indicación del especialista: {$instruccion}\n" : "Haz la propuesta más clara, atractiva y pedagógica.\n" ) .
				"Versión anterior de referencia:\n{$current_raw}\n\n" .
				"Devuelve EXACTAMENTE este JSON:\n" .
				'{"nombre":"...","descripcion":"...","objetivos":["..."],"competencias":["..."],"requisitos":["..."],"audiencia":["..."],"caracteristicas_clave":["..."],"faqs":[{"pregunta":"...","respuesta":"..."}]}';
		} else {
			$unit_index  = isset( $_POST['unit_index'] ) ? absint( $_POST['unit_index'] ) + 1 : 1;
			$user_prompt = "Regenera y mejora ÚNICAMENTE la Unidad {$unit_index} del curso sobre '{$tema}' (Público: {$publico}, Nivel: {$nivel}).\n" .
				( '' !== $instruccion ? "Indicación del especialista: {$instruccion}\n" : "Mejora la profundidad educativa, la actividad práctica y la retroalimentación.\n" ) .
				"Versión anterior de la unidad:\n{$current_raw}\n\n" .
				"Conserva exactamente la misma estructura JSON de unidad (titulo, descripcion, lecciones[{titulo, duracion_min, contenido, actividad}], evaluacion{titulo, instrucciones, preguntas[{enunciado, opciones, indice_correcta, retroalimentacion}]} o null si no tenía evaluación).";
		}

		$result = Cap_IA_Client::generate(
			$system_prompt,
			$user_prompt,
			array(
				'json_mode'  => true,
				'max_tokens' => 3500,
				'timeout'    => 90,
			)
		);

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}

		$parsed = self::decode_ai_json( $result['content'] );
		if ( ! is_array( $parsed ) ) {
			wp_send_json_error( array( 'message' => 'No se pudo interpretar el JSON devuelto al regenerar.' ), 500 );
		}

		wp_send_json_success(
			array(
				'block'        => $parsed,
				'elapsed_ms'   => $result['elapsed_ms'],
				'total_tokens' => $result['total_tokens'],
			)
		);
	}

	/**
	 * Safely decode JSON even if wrapped in code fences.
	 *
	 * @param string $raw Raw model response.
	 * @return array<string, mixed>|null
	 */
	private static function decode_ai_json( $raw ) {
		$raw = trim( (string) $raw );
		if ( preg_match( '/```(?:json)?\s*(\{.*\})\s*```/s', $raw, $m ) ) {
			$raw = $m[1];
		}
		$decoded = json_decode( $raw, true );
		if ( is_array( $decoded ) ) {
			return $decoded;
		}
		$start = strpos( $raw, '{' );
		$end   = strrpos( $raw, '}' );
		if ( false !== $start && false !== $end && $end > $start ) {
			$decoded = json_decode( substr( $raw, $start, $end - $start + 1 ), true );
			if ( is_array( $decoded ) ) {
				return $decoded;
			}
		}
		return null;
	}
}
