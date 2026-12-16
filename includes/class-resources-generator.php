<?php
/**
 * Educational Resources & Multimedia Scripts Generator (Paso 4).
 * Generates downloadable study guides, activity sheets, video scripts, and slide outlines
 * with human validation, TXT/PDF export, and native WordPress/LearnPress attachment.
 */

defined( 'ABSPATH' ) || exit;

class Cap_IA_Resources_Generator {

	/**
	 * Register AJAX endpoints.
	 */
	public static function init() {
		add_action( 'wp_ajax_cap_ia_generate_resource', array( __CLASS__, 'handle_generate_resource' ) );
		add_action( 'wp_ajax_cap_ia_attach_resource', array( __CLASS__, 'handle_attach_resource' ) );
	}

	/**
	 * Available resource types.
	 *
	 * @return array<string, string>
	 */
	public static function get_resource_types() {
		return array(
			'guia_estudio'    => 'Guía de estudio descargable (resumen, conceptos clave, glosario y autoevaluación)',
			'taller_practico' => 'Hoja de actividad / Taller práctico (instrucciones paso a paso y rúbrica)',
			'guion_video'     => 'Guion de video educativo (escenas, locución, apoyo visual y tiempos)',
			'diapositivas'    => 'Estructura de diapositivas (título, puntos clave, sugerencia visual y notas)',
		);
	}

	/**
	 * AJAX: Generate an educational resource or multimedia script for an existing LearnPress course.
	 */
	public static function handle_generate_resource() {
		if ( ! cap_ia_user_can_access() ) {
			wp_send_json_error( array( 'message' => 'No tienes permisos para generar recursos.' ), 403 );
		}

		check_ajax_referer( 'cap_ia_ajax_nonce', 'nonce' );

		$course_id     = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0;
		$lesson_id     = isset( $_POST['lesson_id'] ) ? absint( $_POST['lesson_id'] ) : 0;
		$resource_type = isset( $_POST['resource_type'] ) ? sanitize_key( wp_unslash( $_POST['resource_type'] ) ) : 'guia_estudio';
		$notes         = isset( $_POST['notes'] ) ? sanitize_textarea_field( wp_unslash( $_POST['notes'] ) ) : '';

		$types = self::get_resource_types();
		if ( ! array_key_exists( $resource_type, $types ) ) {
			$resource_type = 'guia_estudio';
		}

		$snapshot = Cap_IA_Course_Updater::get_course_snapshot( $course_id );
		if ( is_wp_error( $snapshot ) ) {
			wp_send_json_error( array( 'message' => $snapshot->get_error_message() ), 404 );
		}

		$context_title = $snapshot['general']['nombre'];
		$context_body  = "Curso: {$snapshot['general']['nombre']}\n" .
			"Descripción: {$snapshot['general']['descripcion']}\n";

		if ( $lesson_id > 0 ) {
			$lesson_post = get_post( $lesson_id );
			if ( $lesson_post && 'lp_lesson' === $lesson_post->post_type ) {
				$context_title .= ' — ' . $lesson_post->post_title;
				$context_body  .= "\nLección específica: {$lesson_post->post_title}\n" .
					"Contenido de la lección:\n" . wp_strip_all_tags( $lesson_post->post_content );
			}
		} else {
			$unit_lines = array();
			foreach ( $snapshot['sections'] as $sec ) {
				$l_titles = array_map(
					function ( $l ) {
						return $l['titulo'];
					},
					$sec['lecciones']
				);
				$unit_lines[] = '- ' . $sec['titulo'] . ( ! empty( $l_titles ) ? ': ' . implode( ', ', $l_titles ) : '' );
			}
			if ( ! empty( $unit_lines ) ) {
				$context_body .= "\nEstructura del curso:\n" . implode( "\n", $unit_lines );
			}
		}

		$type_instructions = array(
			'guia_estudio'    => 'Redacta una Guía de Estudio completa lista para entregar a estudiantes en formato documento: incluye Título, Objetivos de repaso, Síntesis por temas, Conceptos clave y glosario, Consejos prácticos y 5 preguntas de autoevaluación reflexiva.',
			'taller_practico' => 'Redacta una Hoja de Actividad / Taller Práctico listo para descargar: incluye Título, Propósito, Materiales o herramientas necesarias, Instrucciones paso a paso numeradas, Entregable esperado y una Rúbrica simple de evaluación (Excelente / Satisfactorio / En proceso).',
			'guion_video'     => 'Redacta un Guion de Video Educativo profesional de 4 a 6 minutos: incluye Título, Duración estimada, Público, y una secuencia numerada de ESCENAS indicando para cada una: [TIEMPO], [TEXTO / IMAGEN EN PANTALLA] y [LOCUCIÓN / NARRADOR] con gancho inicial, desarrollo práctico y cierre con llamado a la acción.',
			'diapositivas'    => 'Redacta la estructura completa de una Presentación de 8 a 10 diapositivas: para cada diapositiva indica [DIAPOSITIVA N], Título, 3-4 viñetas concisas en pantalla, Sugerencia de recurso visual/gráfico y Notas del expositor.',
		);

		$inst_ctx      = (string) Cap_IA_Settings::get( 'institutional_ctx' );
		$system_prompt = $inst_ctx . "\n\n" .
			"Responde EXCLUSIVAMENTE con un objeto JSON válido en español (sin markdown).";

		$user_prompt = "Genera el siguiente recurso educativo para Fundación Capacitamente:\n" .
			"Tipo: {$types[ $resource_type ]}\n" .
			"Instrucción específica: {$type_instructions[ $resource_type ]}\n" .
			( '' !== trim( $notes ) ? "Indicaciones adicionales del especialista: {$notes}\n" : '' ) .
			"\nCONTEXTO DEL CURSO:\n{$context_body}\n\n" .
			"Devuelve EXACTAMENTE este JSON:\n" .
			"{\n" .
			"  \"titulo\": \"Título claro y profesional del recurso\",\n" .
			"  \"resumen\": \"Resumen breve (1-2 líneas) del propósito del material\",\n" .
			"  \"contenido\": \"Contenido completo, bien estructurado en texto limpio con encabezados claros, viñetas y saltos de línea listo para exportar a PDF o TXT\"\n" .
			"}";

		$result = Cap_IA_Client::generate(
			$system_prompt,
			$user_prompt,
			array(
				'json_mode'  => true,
				'max_tokens' => 4000,
				'timeout'    => 90,
			)
		);

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}

		$raw = trim( (string) $result['content'] );
		if ( preg_match( '/```(?:json)?\s*(\{.*\})\s*```/s', $raw, $m ) ) {
			$raw = $m[1];
		}
		$parsed = json_decode( $raw, true );
		if ( ! is_array( $parsed ) || empty( $parsed['contenido'] ) ) {
			wp_send_json_error( array( 'message' => 'La IA devolvió una respuesta incompleta. Intenta nuevamente.' ), 500 );
		}

		wp_send_json_success(
			array(
				'resource'      => array(
					'titulo'    => sanitize_text_field( (string) ( $parsed['titulo'] ?? $context_title ) ),
					'resumen'   => sanitize_text_field( (string) ( $parsed['resumen'] ?? '' ) ),
					'contenido' => (string) $parsed['contenido'],
				),
				'resource_type' => $resource_type,
				'course_id'     => $course_id,
				'lesson_id'     => $lesson_id,
				'course_title'  => $snapshot['general']['nombre'],
				'model'         => $result['model'],
				'elapsed_ms'    => $result['elapsed_ms'],
				'total_tokens'  => $result['total_tokens'],
			)
		);
	}

	/**
	 * AJAX: Save approved resource as a downloadable .txt file in WP uploads and attach to LearnPress Materials (if table exists).
	 */
	public static function handle_attach_resource() {
		if ( ! cap_ia_user_can_access() ) {
			wp_send_json_error( array( 'message' => 'No tienes permisos para guardar recursos.' ), 403 );
		}

		check_ajax_referer( 'cap_ia_ajax_nonce', 'nonce' );

		$course_id     = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0;
		$lesson_id     = isset( $_POST['lesson_id'] ) ? absint( $_POST['lesson_id'] ) : 0;
		$resource_type = isset( $_POST['resource_type'] ) ? sanitize_key( wp_unslash( $_POST['resource_type'] ) ) : 'guia_estudio';
		$titulo        = isset( $_POST['titulo'] ) ? sanitize_text_field( wp_unslash( $_POST['titulo'] ) ) : 'Recurso educativo';
		$contenido     = isset( $_POST['contenido'] ) ? wp_unslash( $_POST['contenido'] ) : '';
		$total_secs    = isset( $_POST['total_seconds'] ) ? absint( $_POST['total_seconds'] ) : 0;
		$ai_ms         = isset( $_POST['ai_generation_ms'] ) ? absint( $_POST['ai_generation_ms'] ) : 0;
		$tokens        = isset( $_POST['total_tokens'] ) ? absint( $_POST['total_tokens'] ) : 0;
		$regens        = isset( $_POST['regenerations'] ) ? absint( $_POST['regenerations'] ) : 0;

		if ( $course_id <= 0 || 'lp_course' !== get_post_type( $course_id ) ) {
			wp_send_json_error( array( 'message' => 'Curso no válido.' ), 400 );
		}

		if ( '' === trim( $contenido ) ) {
			wp_send_json_error( array( 'message' => 'El contenido del recurso está vacío.' ), 400 );
		}

		$upload_dir = wp_upload_dir();
		if ( ! empty( $upload_dir['error'] ) ) {
			wp_send_json_error( array( 'message' => 'No se pudo acceder a la carpeta de subidas de WordPress.' ), 500 );
		}

		$sub_dir = trailingslashit( $upload_dir['basedir'] ) . 'capacitamente-recursos';
		$sub_url = trailingslashit( $upload_dir['baseurl'] ) . 'capacitamente-recursos';
		wp_mkdir_p( $sub_dir );

		$slug      = sanitize_title( $titulo );
		$filename  = ( '' !== $slug ? $slug : 'recurso-ia' ) . '-' . gmdate( 'Ymd-His' ) . '.txt';
		$file_path = trailingslashit( $sub_dir ) . $filename;
		$file_url  = trailingslashit( $sub_url ) . $filename;

		$full_text = "FUNDACIÓN CAPACITAMENTE — RECURSO EDUCATIVO\n" .
			str_repeat( '=', 60 ) . "\n" .
			"Curso: " . get_the_title( $course_id ) . "\n" .
			"Título: {$titulo}\n" .
			"Fecha: " . current_time( 'Y-m-d H:i' ) . "\n" .
			str_repeat( '=', 60 ) . "\n\n" .
			$contenido . "\n";

		$written = file_put_contents( $file_path, $full_text );
		if ( false === $written ) {
			wp_send_json_error( array( 'message' => 'No se pudo escribir el archivo en el servidor.' ), 500 );
		}

		// Register in LearnPress Materials table (wp_learnpress_files) if present in this LearnPress version.
		global $wpdb;
		$tbl_files       = $wpdb->prefix . 'learnpress_files';
		$table_exists    = ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $tbl_files ) ) === $tbl_files );
		$attached_to_lp  = false;
		$target_item_id  = $lesson_id > 0 ? $lesson_id : $course_id;
		$target_item_typ = $lesson_id > 0 ? 'lp_lesson' : 'lp_course';

		if ( $table_exists ) {
			$cols = $wpdb->get_col( "DESC {$tbl_files}", 0 );
			if ( is_array( $cols ) && in_array( 'file_name', $cols, true ) && in_array( 'item_id', $cols, true ) ) {
				$rel_path = '/capacitamente-recursos/' . $filename;
				$row      = array(
					'file_name'  => $titulo . '.txt',
					'file_type'  => 'txt',
					'item_id'    => $target_item_id,
					'item_type'  => $target_item_typ,
					'method'     => 'upload',
					'file_path'  => $rel_path,
					'orders'     => 1,
					'created_at' => current_time( 'mysql' ),
				);
				$row      = array_intersect_key( $row, array_flip( $cols ) );
				$inserted = $wpdb->insert( $tbl_files, $row );
				if ( $inserted ) {
					$attached_to_lp = true;
				}
			}
		}

		// Record metric for thesis evaluation (Preparación de recursos).
		if ( class_exists( 'Cap_IA_Metrics_Logger' ) ) {
			Cap_IA_Metrics_Logger::record(
				array(
					'mode'          => 'ia',
					'task_type'     => 'generar_recurso',
					'course_id'     => $course_id,
					'course_title'  => get_the_title( $course_id ),
					'detail'        => $titulo . ' (' . $resource_type . ')',
					'total_seconds' => $total_secs,
					'ai_ms'         => $ai_ms,
					'tokens'        => $tokens,
					'regenerations' => $regens,
				)
			);
		}

		$msg = $attached_to_lp
			? 'Recurso guardado en el servidor y adjuntado automáticamente a Materiales descargables de LearnPress.'
			: 'Recurso guardado en el servidor y listo para descargar o adjuntar en LearnPress.';

		wp_send_json_success(
			array(
				'message'        => $msg,
				'file_url'       => $file_url,
				'filename'       => $filename,
				'attached_to_lp' => $attached_to_lp,
				'builder_url'    => home_url( '/course-builder/courses/' . $course_id ),
			)
		);
	}
}
