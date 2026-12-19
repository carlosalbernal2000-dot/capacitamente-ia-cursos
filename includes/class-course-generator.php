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
		$num_unidades    = isset( $_POST['num_unidades'] ) ? max( 1, min( 8, absint( $_POST['num_unidades'] ) ) ) : 3;
		$lecciones_u     = isset( $_POST['lecciones_por_unidad'] ) ? max( 1, min( 5, absint( $_POST['lecciones_por_unidad'] ) ) ) : 2;
		$con_quiz        = ! empty( $_POST['incluir_evaluacion'] );
		$quiz_num_pregs  = isset( $_POST['quiz_num_preguntas'] ) ? max( 1, min( 15, absint( $_POST['quiz_num_preguntas'] ) ) ) : 3;
		$notas_extra     = isset( $_POST['notas_extra'] ) ? sanitize_textarea_field( wp_unslash( $_POST['notas_extra'] ) ) : '';

		$allowed_q_types = array( 'single_choice', 'true_or_false', 'multi_choice', 'fill_in_blanks', 'sorting_choice', 'matching_blanks' );
		$raw_types       = isset( $_POST['quiz_tipos'] ) ? sanitize_text_field( wp_unslash( $_POST['quiz_tipos'] ) ) : 'single_choice';
		$selected_types  = array_values(
			array_intersect(
				$allowed_q_types,
				array_filter( array_map( 'sanitize_key', explode( ',', $raw_types ) ) )
			)
		);
		if ( empty( $selected_types ) ) {
			$selected_types = array( 'single_choice' );
		}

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
			"MODALIDAD 100% ONLINE ASÍNCRONA (REGLA ESTRICTA): Todos los cursos son 100% en línea, autoguiados y de lectura didáctica + evaluación en plataforma. " .
			"NO hay clases en vivo, NO hay aulas presenciales, NO hay docentes recibiendo deberes ni exposiciones. " .
			"PROHIBIDO mandar tareas externas, investigaciones aparte, informes, ensayos, debates en clase ni decir 'presenta a la clase' o 'comparte con tus compañeros'. Incluye actividades autoguiadas de aplicación que se resuelvan dentro de la lección, con una solución orientativa para autoevaluarse, sin entregas ni intervención docente.\n\n" .
			"INSTRUCCIÓN CRÍTICA DE FORMATO: Debes responder EXCLUSIVAMENTE con un objeto JSON válido (sin texto adicional ni bloques markdown ```). " .
			"Todo el contenido debe estar redactado en español claro, educativo, estructurado y listo para revisión por un especialista antes de publicar en LearnPress.";

		$type_schemas = array(
			'single_choice'   => '{"tipo":"single_choice","enunciado":"Pregunta clara de opción múltiple (1 correcta)","opciones":["Opción A","Opción B","Opción C","Opción D"],"indice_correcta":0,"retroalimentacion":"Explicación pedagógica clara"}',
			'true_or_false'   => '{"tipo":"true_or_false","enunciado":"Afirmación clara para evaluar como Verdadero o Falso","respuesta_correcta":true,"retroalimentacion":"Por qué es verdadera o falsa"}',
			'multi_choice'    => '{"tipo":"multi_choice","enunciado":"Pregunta de selección múltiple (marca todas las correctas)","opciones":["Opción A","Opción B","Opción C","Opción D"],"indices_correctas":[0,2],"retroalimentacion":"Explicación de las opciones correctas"}',
			'fill_in_blanks'  => '{"tipo":"fill_in_blanks","enunciado":"Completa los espacios en blanco del siguiente párrafo","texto_con_espacios":"El componente {{sensor}} detecta el entorno y el {{motor}} ejecuta el movimiento.","banco_palabras":["sensor","motor"],"retroalimentacion":"Explicación del concepto completado"}',
			'sorting_choice'  => '{"tipo":"sorting_choice","enunciado":"Ordena correctamente los siguientes pasos en secuencia lógica","pasos_ordenados":["Paso 1","Paso 2","Paso 3","Paso 4"],"retroalimentacion":"Por qué ese es el orden correcto"}',
			'matching_blanks' => '{"tipo":"matching_blanks","enunciado":"Relaciona cada concepto con su definición o función correspondiente","pares":[{"concepto":"Concepto 1","relacion":"Palabra clave 1"},{"concepto":"Concepto 2","relacion":"Palabra clave 2"},{"concepto":"Concepto 3","relacion":"Palabra clave 3"}],"retroalimentacion":"Explicación de las relaciones correctas"}',
		);

		if ( $con_quiz ) {
			$examples_list = array();
			foreach ( $selected_types as $t_key ) {
				if ( isset( $type_schemas[ $t_key ] ) ) {
					$examples_list[] = $type_schemas[ $t_key ];
				}
			}
			$types_csv = implode( ', ', $selected_types );
			$quiz_spec = '"evaluacion": { "titulo": "Evaluación de la Unidad X", "instrucciones": "Instrucciones breves", "preguntas": [ ' . implode( ', ', $examples_list ) . ' ] }';
			$quiz_rule = "Cada unidad DEBE incluir una evaluación (cuestionario) con exactamente {$quiz_num_pregs} preguntas distribuidas entre los tipos seleccionados: [{$types_csv}]. " .
				"REGLA PEDAGÓGICA OBLIGATORIA: Todas las preguntas de la evaluación de cada unidad DEBEN nacer directamente de los conceptos, explicaciones y puntos clave desarrollados en las secciones_teoricas de las lecciones de esa misma unidad (ninguna pregunta sobre temas que no se hayan enseñado en la teoría). " .
				"Cada pregunta DEBE incluir el campo \"tipo\" usando EXACTAMENTE uno de esos tipos y respetar su estructura JSON correspondiente. " .
				"Para fill_in_blanks usa llaves dobles {{palabra}} dentro de texto_con_espacios (2 espacios máximo con palabras cortas y exactas). " .
				"Para matching_blanks usa relaciones cortas y claras (1-3 palabras) en cada par.";
		} else {
			$quiz_spec = '"evaluacion": null';
			$quiz_rule = "Establece evaluacion en null en todas las unidades.";
		}

		$user_prompt = "Genera una propuesta completa y altamente didáctica de curso e-learning en formato de aprendizaje progresivo en cascada con los siguientes parámetros:\n" .
			"- Tema: {$tema}\n" .
			"- Duración estimada: {$duracion_num} {$allowed_units[ $duracion_unit ]}\n" .
			"- Público objetivo: {$publico}\n" .
			"- Nivel: {$nivel_texto}\n" .
			"- Número exacto de unidades (módulos): {$num_unidades}\n" .
			"- Número exacto de lecciones por unidad: {$lecciones_u}\n" .
			( '' !== $notas_extra ? "- Instrucciones adicionales del especialista: {$notas_extra}\n" : '' ) .
			"\nREGLAS DE DISEÑO DIDÁCTICO (OBLIGATORIAS):\n" .
			"1. En \"general\", además de la ficha del curso, redacta una \"presentacion\" motivadora con bienvenida, metodología de estudio en cascada y qué logrará el estudiante al finalizar.\n" .
			"2. Genera exactamente {$num_unidades} unidades, cada una con exactamente {$lecciones_u} lecciones completas y profesionales.\n" .
			"3. CADA LECCIÓN debe diseñarse como un recorrido didáctico de lectura progresiva en cascada (100% lectura formativa en línea, SIN tareas ni actividades externas) con:\n" .
			"   - \"introduccion\": Introducción didáctica atractiva (2 párrafos cortos) que despierte interés, conecte con un caso real y explique qué aprenderá el estudiante en esta lectura.\n" .
			"   - \"secciones_teoricas\": Exactamente 3 partes teóricas progresivas numeradas (ej. para Unidad 1 Lección 1: códigos \"1.1.1\", \"1.1.2\", \"1.1.3\"). Cada parte teórica debe tener \"codigo\", \"titulo\", \"contenido\" (explicación sustancial, clara, didáctica con ejemplos concretos explicados en el propio texto, 2 párrafos) y \"punto_clave\" (idea esencial o regla clave que se evaluará después).\n" .
			"   - \"prompt_visual\": Breve descripción visual (1 frase concreta) de una ilustración educativa sin texto ideal para acompañar esta lección.\n" .
			"   - \"sintesis\": Arreglo de 3 a 4 ideas clave concisas en forma de lista de repaso (para leer y afianzar lo aprendido antes de la evaluación; NUNCA tareas ni deberes).\n" .
			"   - \"actividad\": Un ejercicio autoguiado concreto basado en la teoría de esta lección, realizable dentro de la plataforma, con instrucciones y solución orientativa para comprobar la respuesta. No requiere entregas.\n" .
			"4. {$quiz_rule}\n" .
			"5. Devuelve EXACTAMENTE esta estructura JSON:\n" .
			"{\n" .
			"  \"general\": {\n" .
			"    \"nombre\": \"Título atractivo y claro del curso\",\n" .
			"    \"descripcion\": \"Descripción completa del curso en 2-3 párrafos\",\n" .
			"    \"presentacion\": {\n" .
			"      \"bienvenida\": \"Mensaje cercano y motivador de bienvenida al curso 100% online\",\n" .
			"      \"metodologia\": \"Cómo avanzar 100% en línea en cascada: leer cada bloque didáctico, revisar la síntesis y aprobar la evaluación de cada módulo para desbloquear el siguiente\",\n" .
			"      \"que_lograras\": \"Resultado tangible y certificación que obtendrá el estudiante al completar el curso\"\n" .
			"    },\n" .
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
			"          \"introduccion\": \"Introducción didáctica que motiva y contextualiza la lección...\",\n" .
			"          \"prompt_visual\": \"Escena educativa clara y visual relacionada con la lección...\",\n" .
			"          \"secciones_teoricas\": [\n" .
			"            {\"codigo\": \"1.1.1\", \"titulo\": \"Concepto fundamental...\", \"contenido\": \"Desarrollo teórico claro con ejemplo real explicado...\", \"punto_clave\": \"Idea esencial para recordar y evaluar\"},\n" .
			"            {\"codigo\": \"1.1.2\", \"titulo\": \"Componentes o funcionamiento...\", \"contenido\": \"Explicación detallada paso a paso...\", \"punto_clave\": \"Idea clave 2\"},\n" .
			"            {\"codigo\": \"1.1.3\", \"titulo\": \"Casos reales y aplicaciones...\", \"contenido\": \"Ejemplos ilustrativos y buenas prácticas...\", \"punto_clave\": \"Idea clave 3\"}\n" .
			"          ],\n" .
			"          \"sintesis\": [\"Idea clave 1 que resume el concepto principal\", \"Idea clave 2 para recordar\", \"Idea clave 3 útil para la evaluación\"],\n" .
			"          \"actividad\": \"Ejercicio de aplicación autoguiado: instrucciones, caso o pregunta y solución orientativa para autoevaluarse dentro de la lección.\"\n" .
			"        }\n" .
			"      ],\n" .
			"      {$quiz_spec}\n" .
			"    }\n" .
			"  ]\n" .
			"}";

		$configured_tokens = (int) Cap_IA_Settings::get( 'max_tokens' );
		$lesson_tokens     = $num_unidades * $lecciones_u * 650;
		$quiz_tokens       = $con_quiz ? ( $num_unidades * $quiz_num_pregs * 190 ) : 0;
		$estimated_tokens  = 2500 + $lesson_tokens + $quiz_tokens;
		$max_tokens        = min( 16000, max( $configured_tokens, $estimated_tokens ) );
		$req_timeout       = ( $num_unidades * $lecciones_u >= 6 || ( $con_quiz && ( $num_unidades * $quiz_num_pregs ) > 10 ) ) ? 180 : 140;

		$system_prompt .= Cap_IA_Activity_Validator::prompt();
		$result = Cap_IA_Client::generate(
			$system_prompt,
			$user_prompt,
			array(
				'json_mode'  => true,
				'max_tokens' => $max_tokens,
				'timeout'    => $req_timeout,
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
		$system_prompt = $inst_ctx . "\n\nMODALIDAD 100% ONLINE ASÍNCRONA: Prohibido mandar tareas externas, informes ni mencionar 'presenta a la clase' o clases en vivo. Responde EXCLUSIVAMENTE con un objeto JSON válido en español (sin markdown).";

		if ( 'general' === $block_type ) {
			$user_prompt = "Regenera y mejora ÚNICAMENTE la información general del curso sobre '{$tema}' (Público: {$publico}, Nivel: {$nivel}).\n" .
				( '' !== $instruccion ? "Indicación del especialista: {$instruccion}\n" : "Haz la propuesta más clara, atractiva y pedagógica.\n" ) .
				"Versión anterior de referencia:\n{$current_raw}\n\n" .
				"Devuelve EXACTAMENTE este JSON:\n" .
				'{"nombre":"...","descripcion":"...","presentacion":{"bienvenida":"...","metodologia":"...","que_lograras":"..."},"objetivos":["..."],"competencias":["..."],"requisitos":["..."],"audiencia":["..."],"caracteristicas_clave":["..."],"faqs":[{"pregunta":"...","respuesta":"..."}]}';
		} else {
			$unit_index  = isset( $_POST['unit_index'] ) ? absint( $_POST['unit_index'] ) + 1 : 1;
			$user_prompt = "Regenera y mejora ÚNICAMENTE la Unidad {$unit_index} del curso sobre '{$tema}' (Público: {$publico}, Nivel: {$nivel}).\n" .
				( '' !== $instruccion ? "Indicación del especialista: {$instruccion}\n" : "Mejora la introducción didáctica, profundiza las 3 secciones teóricas con ejemplos claros, incluye una síntesis clave de lectura (SIN tareas ni actividades presenciales) y asegura que las preguntas de la evaluación nazcan directamente de la teoría.\n" ) .
				"Versión anterior de la unidad:\n{$current_raw}\n\n" .
				"Conserva exactamente la misma estructura JSON de unidad (titulo, descripcion, lecciones[{titulo, duracion_min, introduccion, prompt_visual, secciones_teoricas[{codigo, titulo, contenido, punto_clave}], sintesis[\"Idea clave 1\", \"Idea clave 2\", \"Idea clave 3\"], actividad}], evaluacion{titulo, instrucciones, preguntas[...]} o null si no tenía evaluación). Incluye una actividad autoguiada por lección con instrucciones y solución orientativa, sin entregas ni tareas externas.";
		}

		$system_prompt .= Cap_IA_Activity_Validator::prompt();
		$result = Cap_IA_Client::generate(
			$system_prompt,
			$user_prompt,
			array(
				'json_mode'  => true,
				'max_tokens' => 6500,
				'timeout'    => 120,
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
	public static function decode_ai_json( $raw ) {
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
