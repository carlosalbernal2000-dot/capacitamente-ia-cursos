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
		add_action( 'wp_ajax_cap_ia_complete_resource', array( __CLASS__, 'handle_complete_resource' ) );
	}

	/** Validate editing permission and course/lesson ownership on every write. */
	private static function validate_target( $course_id, $lesson_id ) {
		if ( 'lp_course' !== get_post_type( $course_id ) || ! current_user_can( 'edit_post', $course_id ) ) {
			wp_send_json_error( array( 'message' => 'No tienes permisos para editar este curso.' ), 403 );
		}
		if ( $lesson_id > 0 ) {
			global $wpdb;
			$belongs = $wpdb->get_var( $wpdb->prepare( "SELECT si.item_id FROM {$wpdb->prefix}learnpress_section_items si INNER JOIN {$wpdb->prefix}learnpress_sections s ON s.section_id = si.section_id WHERE s.section_course_id = %d AND si.item_id = %d AND si.item_type = 'lp_lesson' LIMIT 1", $course_id, $lesson_id ) );
			if ( ! $belongs || ! current_user_can( 'edit_post', $lesson_id ) ) {
				wp_send_json_error( array( 'message' => 'La lección no pertenece al curso o no tienes permisos para editarla.' ), 403 );
			}
		}
	}

	private static function operation_key( $operation_id ) {
		return 'cap_ia_resource_' . get_current_user_id() . '_' . $operation_id;
	}

	private static function approved_operation() {
		if ( 'approved' !== ( $_POST['approval'] ?? '' ) ) {
			wp_send_json_error( array( 'message' => 'Debes aprobar el recurso antes de entregarlo.' ), 400 );
		}
		$operation_id = sanitize_key( wp_unslash( $_POST['operation_id'] ?? '' ) );
		$operation = get_transient( self::operation_key( $operation_id ) );
		if ( ! is_array( $operation ) || (int) $operation['course_id'] !== absint( $_POST['course_id'] ?? 0 ) || (int) $operation['lesson_id'] !== absint( $_POST['lesson_id'] ?? 0 ) ) {
			wp_send_json_error( array( 'message' => 'La sesión del recurso expiró o no corresponde al curso. Genera nuevamente el recurso.' ), 409 );
		}
		self::validate_target( $operation['course_id'], $operation['lesson_id'] );
		return $operation_id;
	}

	/** One completed task even when the same resource is downloaded and attached. */
	private static function record_completion( $operation_id, $request_started, $detail ) {
		return Cap_IA_Metrics_Logger::record( array(
			'mode' => 'ia', 'task_type' => 'generar_recurso',
			'course_id' => absint( $_POST['course_id'] ?? 0 ),
			'course_title' => get_the_title( absint( $_POST['course_id'] ?? 0 ) ),
			'detail' => $detail,
			'total_seconds' => Cap_IA_Metrics_Logger::completed_seconds( $_POST, $request_started ),
			'ai_ms' => absint( $_POST['ai_generation_ms'] ?? 0 ),
			'tokens' => absint( $_POST['total_tokens'] ?? 0 ),
			'regenerations' => absint( $_POST['regenerations'] ?? 0 ),
			'operation_id' => $operation_id,
		) );
	}

	public static function handle_complete_resource() {
		$request_started = microtime( true );
		if ( ! cap_ia_user_can_access() ) {
			wp_send_json_error( array( 'message' => 'Sin permisos.' ), 403 );
		}
		check_ajax_referer( 'cap_ia_ajax_nonce', 'nonce' );
		$operation_id = self::approved_operation();
		$delivery = sanitize_key( wp_unslash( $_POST['delivery'] ?? '' ) );
		if ( ! in_array( $delivery, array( 'download_txt', 'print_pdf' ), true ) || '' === trim( (string) ( $_POST['contenido'] ?? '' ) ) ) {
			wp_send_json_error( array( 'message' => 'Entrega de recurso no válida.' ), 400 );
		}
		$record = self::record_completion( $operation_id, $request_started, sanitize_text_field( wp_unslash( $_POST['titulo'] ?? 'Recurso educativo' ) ) . ( 'print_pdf' === $delivery ? ' (preparado para imprimir / PDF)' : ' (descarga TXT)' ) );
		wp_send_json_success( array( 'total_seconds' => $record['total_seconds'] ) );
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
		self::validate_target( $course_id, $lesson_id );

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

		$operation_id = sanitize_key( wp_unslash( $_POST['operation_id'] ?? '' ) );
		$previous = $operation_id ? get_transient( self::operation_key( $operation_id ) ) : false;
		if ( ! is_array( $previous ) || (int) $previous['course_id'] !== $course_id || (int) $previous['lesson_id'] !== $lesson_id ) {
			$operation_id = wp_generate_uuid4();
		}
		set_transient( self::operation_key( $operation_id ), array( 'course_id' => $course_id, 'lesson_id' => $lesson_id ), 4 * HOUR_IN_SECONDS );
		wp_send_json_success(
			array(
				'operation_id' => $operation_id,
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
		$request_started = microtime( true );
		if ( ! cap_ia_user_can_access() ) {
			wp_send_json_error( array( 'message' => 'No tienes permisos para guardar recursos.' ), 403 );
		}

		check_ajax_referer( 'cap_ia_ajax_nonce', 'nonce' );
		$operation_id = self::approved_operation();

		$course_id     = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0;
		$lesson_id     = isset( $_POST['lesson_id'] ) ? absint( $_POST['lesson_id'] ) : 0;
		$resource_type = isset( $_POST['resource_type'] ) ? sanitize_key( wp_unslash( $_POST['resource_type'] ) ) : 'guia_estudio';
		$titulo        = isset( $_POST['titulo'] ) ? sanitize_text_field( wp_unslash( $_POST['titulo'] ) ) : 'Recurso educativo';
		$contenido     = isset( $_POST['contenido'] ) ? wp_unslash( $_POST['contenido'] ) : '';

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

		$record = self::record_completion( $operation_id, $request_started, $titulo . ' (' . $resource_type . ')' );

		$msg = $attached_to_lp
			? 'Recurso guardado en el servidor y adjuntado automáticamente a Materiales descargables de LearnPress.'
			: 'Recurso guardado en el servidor y listo para descargar o adjuntar en LearnPress.';

		wp_send_json_success(
			array(
				'message'        => $msg,
				'total_seconds'  => $record['total_seconds'],
				'file_url'       => $file_url,
				'filename'       => $filename,
				'attached_to_lp' => $attached_to_lp,
				'builder_url'    => home_url( '/course-builder/courses/' . $course_id ),
			)
		);
	}
}
