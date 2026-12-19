<?php
/**
 * Human-reviewed Cascade Didactic Enricher for existing LearnPress courses.
 *
 * Allows upgrading any already-published or draft LearnPress course into the rich
 * Cascade Didactic format (Módulo 0 Presentación + Introducción didáctica +
 * 3 numbered theoretical sections with key takeaways + optional AI illustrations +
 * mandatory sequential locking) one lesson per AJAX step so it never times out.
 */

defined( 'ABSPATH' ) || exit;

class Cap_IA_Cascade_Enricher {

	/**
	 * Register AJAX endpoints.
	 */
	public static function init() {
		add_action( 'wp_ajax_cap_ia_cascade_plan', array( __CLASS__, 'handle_plan' ) );
		add_action( 'wp_ajax_cap_ia_cascade_enrich_lesson', array( __CLASS__, 'handle_enrich_lesson' ) );
		add_action( 'wp_ajax_cap_ia_cascade_apply_lesson', array( __CLASS__, 'handle_apply_lesson' ) );
	}

	/**
	 * Read-only plan. Generating or rejecting proposals never changes a course.
	 */
	public static function handle_plan() {
		if ( ! cap_ia_user_can_access() ) {
			wp_send_json_error( array( 'message' => 'No tienes permisos para transformar cursos.' ), 403 );
		}

		check_ajax_referer( 'cap_ia_ajax_nonce', 'nonce' );

		$course_id   = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0;

		if ( $course_id <= 0 || 'lp_course' !== get_post_type( $course_id ) ) {
			wp_send_json_error( array( 'message' => 'Curso no encontrado.' ), 404 );
		}

		if ( ! current_user_can( 'edit_post', $course_id ) && ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'No tienes permisos para editar este curso.' ), 403 );
		}

		global $wpdb;
		$tbl_sections = $wpdb->prefix . 'learnpress_sections';
		$tbl_items    = $wpdb->prefix . 'learnpress_section_items';

		$sections = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT section_id, section_name, section_order, section_description
				 FROM {$tbl_sections}
				 WHERE section_course_id = %d
				 ORDER BY section_order ASC, section_id ASC",
				$course_id
			),
			ARRAY_A
		);

		if ( ! is_array( $sections ) ) {
			$sections = array();
		}

		$course_post = get_post( $course_id );
		$course_name = (string) $course_post->post_title;

		// Re-query ordered regular lessons (excluding Module 0 presentation lesson).
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT s.section_id, s.section_name, s.section_order,
				        si.item_id, si.item_order, p.post_title
				 FROM {$tbl_sections} s
				 INNER JOIN {$tbl_items} si ON si.section_id = s.section_id AND si.item_type = 'lp_lesson'
				 INNER JOIN {$wpdb->posts} p ON p.ID = si.item_id AND p.post_status IN ('publish', 'draft', 'pending', 'private')
				 WHERE s.section_course_id = %d
				 ORDER BY s.section_order ASC, si.item_order ASC, si.section_item_id ASC",
				$course_id
			),
			ARRAY_A
		);

		$lessons         = array();
		$unit_map        = array();
		$unit_counter    = 0;
		$lesson_per_unit = array();

		if ( is_array( $rows ) ) {
			foreach ( $rows as $r ) {
				$lid = absint( $r['item_id'] );
				if ( '1' === (string) get_post_meta( $lid, '_cap_ia_is_presentation', true ) ) {
					continue;
				}
				$sid = absint( $r['section_id'] );
				if ( ! isset( $unit_map[ $sid ] ) ) {
					$unit_counter++;
					$unit_map[ $sid ]        = $unit_counter;
					$lesson_per_unit[ $sid ] = 0;
				}
				$lesson_per_unit[ $sid ]++;

				$lessons[] = array(
					'id'           => $lid,
					'title'        => (string) $r['post_title'],
					'section_id'   => $sid,
					'section_name' => (string) $r['section_name'],
					'unit_num'     => $unit_map[ $sid ],
					'lesson_num'   => $lesson_per_unit[ $sid ],
				);
			}
		}

		wp_send_json_success(
			array(
				'course_id'            => $course_id,
				'course_title'         => $course_name,
				'course_url'           => (string) get_permalink( $course_id ),
				'presentation_created' => false,
				'lessons'              => $lessons,
			)
		);
	}

	/**
	 * AJAX Step 2 (called once per lesson): Expand a single existing lesson with AI into full
	 * didactic cascade format (Introducción + 3 numbered theoretical sections aligned with unit quiz +
	 * Actividad práctica) and optionally generate an AI educational illustration.
	 */
	public static function handle_enrich_lesson() {
		if ( ! cap_ia_user_can_access() ) {
			wp_send_json_error( array( 'message' => 'No tienes permisos para enriquecer lecciones.' ), 403 );
		}

		check_ajax_referer( 'cap_ia_ajax_nonce', 'nonce' );

		$course_id  = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0;
		$lesson_id  = isset( $_POST['lesson_id'] ) ? absint( $_POST['lesson_id'] ) : 0;
		$section_id = isset( $_POST['section_id'] ) ? absint( $_POST['section_id'] ) : 0;
		$unit_num   = isset( $_POST['unit_num'] ) ? max( 1, absint( $_POST['unit_num'] ) ) : 1;
		$lesson_num = isset( $_POST['lesson_num'] ) ? max( 1, absint( $_POST['lesson_num'] ) ) : 1;
		$with_image = ! empty( $_POST['with_image'] );
		$style_key  = isset( $_POST['estilo'] ) ? sanitize_key( wp_unslash( $_POST['estilo'] ) ) : 'modern_illustration';

		if ( $course_id <= 0 || $lesson_id <= 0 || 'lp_lesson' !== get_post_type( $lesson_id ) ) {
			wp_send_json_error( array( 'message' => 'Lección no encontrada.' ), 404 );
		}

		if ( ! current_user_can( 'edit_post', $course_id ) && ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'No tienes permisos para editar esta lección.' ), 403 );
		}

		$membership = self::lesson_section( $course_id, $lesson_id );
		if ( ! $membership || ! current_user_can( 'edit_post', $lesson_id ) ) {
			wp_send_json_error( array( 'message' => 'La lección no pertenece al curso o no tienes permisos para editarla.' ), 403 );
		}
		$section_id = (int) $membership;
		$course_post = get_post( $course_id );
		$lesson_post = get_post( $lesson_id );
		$course_name = $course_post ? (string) $course_post->post_title : '';
		$lesson_name = $lesson_post ? (string) $lesson_post->post_title : 'Lección';
		$old_text    = wp_strip_all_tags( (string) ( $lesson_post ? $lesson_post->post_content : '' ) );

		// Gather sibling quiz questions in the same section so the theoretical sections explicitly cover them!
		$quiz_hints = array();
		if ( $section_id > 0 ) {
			global $wpdb;
			$tbl_items = $wpdb->prefix . 'learnpress_section_items';
			$tbl_qq    = $wpdb->prefix . 'learnpress_quiz_questions';
			$q_titles  = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT qp.post_title
					 FROM {$tbl_items} si
					 INNER JOIN {$tbl_qq} qq ON qq.quiz_id = si.item_id
					 INNER JOIN {$wpdb->posts} qp ON qp.ID = qq.question_id AND qp.post_status = 'publish'
					 WHERE si.section_id = %d AND si.item_type = 'lp_quiz'
					 ORDER BY qq.question_order ASC
					 LIMIT 12",
					$section_id
				)
			);
			if ( is_array( $q_titles ) ) {
				$quiz_hints = array_filter( array_map( 'trim', $q_titles ) );
			}
		}

		$inst_ctx      = (string) Cap_IA_Settings::get( 'institutional_ctx' );
		$system_prompt = $inst_ctx . "\n\n" .
			"MODALIDAD 100% ONLINE ASÍNCRONA (REGLA ESTRICTA): Este curso es completamente en línea, autoguiado y de lectura didáctica + evaluación en plataforma. " .
			"NO hay clases en vivo, NO hay aulas presenciales ni tareas externas. Incluye una actividad autoguiada de aplicación dentro de la lección con instrucciones y solución orientativa, sin entregas ni intervención docente. PROHIBIDO mandar investigaciones, informes, actividades prácticas fuera de la plataforma o decir 'presenta a la clase'.\n" .
			"INSTRUCCIÓN CRÍTICA: Responde EXCLUSIVAMENTE con un objeto JSON válido (sin markdown ni texto fuera del JSON) en español claro, ameno y altamente didáctico.";

		$code_prefix = $unit_num . '.' . $lesson_num;
		$user_prompt = "Transforma y enriquece esta lección existente al formato didáctico en cascada (lectura y actividad autoguiada online, SIN tareas ni actividades externas):\n" .
			"- Curso: {$course_name}\n" .
			"- Unidad: {$unit_num} | Lección: {$lesson_name}\n" .
			"- Contenido actual de referencia:\n{$old_text}\n" .
			"- Indicación del especialista: " . sanitize_textarea_field( wp_unslash( $_POST['instruction'] ?? '' ) ) . "\n" .
			( ! empty( $quiz_hints ) ? "- Preguntas que se evaluarán en esta unidad (asegúrate de que la teoría enseñe claramente estos conceptos):\n  * " . implode( "\n  * ", $quiz_hints ) . "\n" : '' ) .
			"\nDevuelve EXACTAMENTE este JSON:\n" .
			"{\n" .
			"  \"introduccion\": \"Introducción didáctica motivadora (2 párrafos cortos) conectando con ejemplos reales y explicando qué aprenderá el estudiante en esta lectura.\",\n" .
			"  \"prompt_visual\": \"Descripción breve de una ilustración educativa clara y sin texto para esta lección.\",\n" .
			"  \"secciones_teoricas\": [\n" .
			"    {\"codigo\": \"{$code_prefix}.1\", \"titulo\": \"Subtema 1 claro\", \"contenido\": \"Desarrollo teórico detallado en 2 párrafos claros con ejemplo concreto explicado.\", \"punto_clave\": \"Idea esencial clave para recordar y evaluar.\"},\n" .
			"    {\"codigo\": \"{$code_prefix}.2\", \"titulo\": \"Subtema 2 claro\", \"contenido\": \"Desarrollo teórico detallado en 2 párrafos claros con ejemplo ilustrativo.\", \"punto_clave\": \"Idea esencial clave 2.\"},\n" .
			"    {\"codigo\": \"{$code_prefix}.3\", \"titulo\": \"Subtema 3 claro\", \"contenido\": \"Ejemplos reales y aplicaciones clave explicadas en 2 párrafos claros.\", \"punto_clave\": \"Idea esencial clave 3.\"}\n" .
			"  ],\n" .
			"  \"sintesis\": [\"Idea clave 1 que resume lo aprendido\", \"Idea clave 2 esencial para recordar\", \"Idea clave 3 directamente útil para la evaluación\"],\n" .
			"  \"actividad\": \"Ejercicio autoguiado de aplicación en la plataforma, con instrucciones y solución orientativa, sin entregas externas.\"\n" .
			"}";

		$system_prompt .= Cap_IA_Activity_Validator::prompt();
		$ai_res = Cap_IA_Client::generate(
			$system_prompt,
			$user_prompt,
			array(
				'json_mode'  => true,
				'max_tokens' => 2800,
				'timeout'    => 90,
			)
		);

		if ( is_wp_error( $ai_res ) ) {
			wp_send_json_error( array( 'message' => $ai_res->get_error_message() ), 400 );
		}

		$parsed = Cap_IA_Course_Generator::decode_ai_json( $ai_res['content'] );
		if ( ! is_array( $parsed ) || empty( $parsed['secciones_teoricas'] ) ) {
			wp_send_json_error( array( 'message' => 'La IA devolvió una estructura incompleta para esta lección.' ), 500 );
		}

		$parsed['titulo'] = $lesson_name;

		// Preserve existing lesson illustration automatically when not regenerating images.
		$prev_struct = get_post_meta( $lesson_id, '_cap_ia_lesson_structure', true );
		if ( ! $with_image && is_array( $prev_struct ) && ! empty( $prev_struct['imagen_url'] ) ) {
			$parsed['imagen_id']  = isset( $prev_struct['imagen_id'] ) ? absint( $prev_struct['imagen_id'] ) : 0;
			$parsed['imagen_url'] = esc_url_raw( (string) $prev_struct['imagen_url'] );
		}

		// Optional AI didactic illustration for this lesson.
		$img_warning = '';
		if ( $with_image && class_exists( 'Cap_IA_Cover_Generator' ) ) {
			$visual_hint = trim( sanitize_text_field( (string) ( $parsed['prompt_visual'] ?? '' ) ) );
			$hint_full   = trim( 'Course: ' . $course_name . '. ' . $visual_hint );
			$img_saved   = Cap_IA_Cover_Generator::generate_and_save_image(
				$lesson_name,
				$style_key,
				$hint_full,
				'',
				( ( $lesson_num % 3 ) + 1 ),
				'lesson'
			);
			if ( ! is_wp_error( $img_saved ) && ! empty( $img_saved['url'] ) ) {
				$parsed['imagen_id']  = (int) $img_saved['attachment_id'];
				$parsed['imagen_url'] = (string) $img_saved['url'];
			} else {
				$img_warning = is_wp_error( $img_saved ) ? $img_saved->get_error_message() : '';
			}
		}

		$previous_token = sanitize_key( wp_unslash( $_POST['proposal_token'] ?? '' ) );
		if ( $previous_token ) {
			delete_transient( self::proposal_key( $previous_token ) );
		}
		$token = wp_generate_uuid4();
		set_transient( self::proposal_key( $token ), array(
			'course_id' => $course_id,
			'lesson_id' => $lesson_id,
			'original_content' => $lesson_post->post_content,
			'original_title' => $lesson_post->post_title,
			'proposal' => $parsed,
			'unit_num' => $unit_num,
			'lesson_num' => $lesson_num,
		), 2 * HOUR_IN_SECONDS );

		wp_send_json_success(
			array(
				'lesson_id'   => $lesson_id,
				'proposal' => $parsed,
				'proposal_token' => $token,
				'before' => wp_strip_all_tags( (string) $lesson_post->post_content ),
				'elapsed_ms' => $ai_res['elapsed_ms'],
				'total_tokens' => $ai_res['total_tokens'],
				'title'       => $lesson_name,
				'has_image'   => ! empty( $parsed['imagen_url'] ),
				'image_url'   => (string) ( $parsed['imagen_url'] ?? '' ),
				'img_warning' => $img_warning,
				'sections'    => count( $parsed['secciones_teoricas'] ),
			)
		);
	}

	/** Apply course options only after a specialist has approved a lesson. */
	private static function apply_course_settings( $course_id, $sequential, $add_pres ) {
		global $wpdb;
		$tbl_sections = $wpdb->prefix . 'learnpress_sections';
		$tbl_items = $wpdb->prefix . 'learnpress_section_items';
		$sections = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$tbl_sections} WHERE section_course_id = %d ORDER BY section_order ASC", $course_id ), ARRAY_A );
		$sections = is_array( $sections ) ? $sections : array();
		// Detect whether Module 0 Presentation already exists.
		$has_presentation = false;
		foreach ( $sections as $sec ) {
			$sec_title_l = strtolower( (string) $sec['section_name'] );
			if ( false !== strpos( $sec_title_l, 'módulo 0' ) || false !== strpos( $sec_title_l, 'modulo 0' ) || false !== strpos( $sec_title_l, 'presentación e introducción' ) ) {
				$has_presentation = true;
				break;
			}
			$pres_item = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT si.item_id
					 FROM {$tbl_items} si
					 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = si.item_id AND pm.meta_key = '_cap_ia_is_presentation' AND pm.meta_value = '1'
					 WHERE si.section_id = %d
					 LIMIT 1",
					absint( $sec['section_id'] )
				)
			);
			if ( $pres_item ) {
				$has_presentation = true;
				break;
			}
		}

		$course_post = get_post( $course_id );
		$course_name = $course_post ? (string) $course_post->post_title : ( 'Curso #' . $course_id );

		// Create Module 0: Course Presentation if requested and not yet present.
		$presentation_created = false;
		if ( $add_pres && ! $has_presentation && class_exists( 'Cap_IA_Course_Player' ) ) {
			// Shift existing section_order up by 1 so Module 0 sits cleanly at position 1.
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$tbl_sections} SET section_order = section_order + 1 WHERE section_course_id = %d",
					$course_id
				)
			);

			$inserted = $wpdb->insert(
				$tbl_sections,
				array(
					'section_name'        => 'Módulo 0: Presentación e Introducción al Curso',
					'section_course_id'   => $course_id,
					'section_order'       => 1,
					'section_description' => 'Bienvenida, objetivos de aprendizaje, competencias y guía del recorrido en cascada.',
				),
				array( '%s', '%d', '%d', '%s' )
			);

			if ( $inserted ) {
				$pres_section_id = (int) $wpdb->insert_id;
				$ia_meta         = get_post_meta( $course_id, '_cap_ia_meta', true );
				$objs            = is_array( $ia_meta ) && ! empty( $ia_meta['objetivos'] ) ? $ia_meta['objetivos'] : array();
				$comps           = is_array( $ia_meta ) && ! empty( $ia_meta['competencias'] ) ? $ia_meta['competencias'] : array();

				if ( empty( $objs ) ) {
					$kf = get_post_meta( $course_id, '_lp_key_features', true );
					if ( is_array( $kf ) ) {
						$objs = $kf;
					}
				}

				$cover_url     = (string) get_the_post_thumbnail_url( $course_id, 'large' );
				$raw_dur       = trim( (string) get_post_meta( $course_id, '_lp_duration', true ) );
				$raw_dur       = preg_replace(
					array( '/\bhours?\b/i', '/\bminutes?\b/i', '/\bdays?\b/i', '/\bweeks?\b/i' ),
					array( 'horas', 'minutos', 'días', 'semanas' ),
					$raw_dur
				);
				$passing_grade = absint( get_post_meta( $course_id, '_lp_passing_condition', true ) );
				if ( $passing_grade < 50 ) {
					$passing_grade = 80;
				}

				$clean_desc = wp_trim_words( wp_strip_all_tags( (string) ( $course_post ? $course_post->post_content : '' ) ), 60, '...' );

				$pres_html = Cap_IA_Course_Player::build_presentation_lesson_html(
					array(
						'nombre'       => $course_name,
						'descripcion'  => $clean_desc,
						'objetivos'    => $objs,
						'competencias' => $comps,
					),
					array(
						'cover_url'      => $cover_url,
						'duration_label' => $raw_dur,
						'units_count'    => count( $sections ),
						'passing_grade'  => $passing_grade,
					)
				);

				$pres_lesson_id = wp_insert_post(
					array(
						'post_type'    => 'lp_lesson',
						'post_status'  => 'publish',
						'post_title'   => '0.1 Presentación y Ruta del Curso',
						'post_content' => $pres_html,
						'post_author'  => get_current_user_id(),
					),
					true
				);

				if ( ! is_wp_error( $pres_lesson_id ) ) {
					update_post_meta( $pres_lesson_id, '_lp_duration', '10 minute' );
					update_post_meta( $pres_lesson_id, '_lp_preview', 'yes' );
					update_post_meta( $pres_lesson_id, '_cap_ia_is_presentation', 1 );

					$wpdb->insert(
						$tbl_items,
						array(
							'section_id' => $pres_section_id,
							'item_id'    => $pres_lesson_id,
							'item_order' => 1,
							'item_type'  => 'lp_lesson',
						),
						array( '%d', '%d', '%d', '%s' )
					);
					$presentation_created = true;
				}
			}
		}

		// Enable Cascade + Sequential meta flags on the course.
		update_post_meta( $course_id, '_cap_ia_cascade_enabled', 1 );
		update_post_meta( $course_id, '_cap_ia_sequential', $sequential ? 1 : 0 );
		clean_post_cache( $course_id );

		return $presentation_created;
	}

	private static function proposal_key( $token ) {
		return 'cap_ia_cascade_' . get_current_user_id() . '_' . $token;
	}

	private static function lesson_section( $course_id, $lesson_id ) {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare(
			"SELECT si.section_id FROM {$wpdb->prefix}learnpress_section_items si
			 INNER JOIN {$wpdb->prefix}learnpress_sections s ON s.section_id = si.section_id
			 WHERE s.section_course_id = %d AND si.item_id = %d AND si.item_type = 'lp_lesson' LIMIT 1",
			$course_id, $lesson_id
		) );
	}

	/** Persist only the proposal explicitly approved by its reviewing user. */
	public static function handle_apply_lesson() {
		$request_started = microtime( true );
		if ( ! cap_ia_user_can_access() ) {
			wp_send_json_error( array( 'message' => 'Sin permisos para aplicar propuestas.' ), 403 );
		}
		check_ajax_referer( 'cap_ia_ajax_nonce', 'nonce' );
		$data = json_decode( wp_unslash( $_POST['payload'] ?? '' ), true );
		if ( ! is_array( $data ) || 'approved' !== ( $data['approval'] ?? '' ) ) {
			wp_send_json_error( array( 'message' => 'Debes aprobar la propuesta antes de aplicarla.' ), 400 );
		}
		$token = sanitize_key( (string) ( $data['proposal_token'] ?? '' ) );
		$pending = get_transient( self::proposal_key( $token ) );
		if ( ! is_array( $pending ) ) {
			wp_send_json_error( array( 'message' => 'La propuesta expiró o ya fue aplicada. Genera una nueva.' ), 409 );
		}
		$course_id = absint( $pending['course_id'] );
		$lesson_id = absint( $pending['lesson_id'] );
		if ( ! current_user_can( 'edit_post', $course_id ) || ! current_user_can( 'edit_post', $lesson_id ) || ! self::lesson_section( $course_id, $lesson_id ) ) {
			wp_send_json_error( array( 'message' => 'No tienes permisos sobre esta lección o ya no pertenece al curso.' ), 403 );
		}
		$lesson = get_post( $lesson_id );
		if ( ! $lesson || $lesson->post_content !== $pending['original_content'] || $lesson->post_title !== $pending['original_title'] ) {
			wp_send_json_error( array( 'message' => 'La lección cambió después de generar la propuesta. Regenera para revisar la versión actual.' ), 409 );
		}
		$proposal = $data['proposal'] ?? null;
		if ( ! is_array( $proposal ) || empty( $proposal['secciones_teoricas'] ) || ! is_array( $proposal['secciones_teoricas'] ) || empty( trim( (string) ( $proposal['introduccion'] ?? '' ) ) ) ) {
			wp_send_json_error( array( 'message' => 'La propuesta necesita introducción y secciones teóricas.' ), 400 );
		}
		foreach ( $proposal['secciones_teoricas'] as $section ) {
			if ( ! is_array( $section ) || empty( trim( (string) ( $section['contenido'] ?? '' ) ) ) ) {
				wp_send_json_error( array( 'message' => 'Completa el contenido de cada sección antes de aprobar.' ), 400 );
			}
		}
		$proposal['titulo'] = sanitize_text_field( (string) ( $proposal['titulo'] ?? $lesson->post_title ) );
		$activity_error = Cap_IA_Activity_Validator::error( $proposal['actividad'] ?? '' );
		if ( '' !== $activity_error ) {
			wp_send_json_error( array( 'message' => $activity_error ), 400 );
		}
		// Images are selected/generated in the reviewed proposal, never supplied by another task.
		$proposal['imagen_url'] = $pending['proposal']['imagen_url'] ?? '';
		$proposal['imagen_id'] = $pending['proposal']['imagen_id'] ?? 0;
		$html = Cap_IA_Course_Player::build_cascade_lesson_html( $proposal, $pending );
		// Keep a restorable copy even on installations without lesson revisions enabled.
		update_post_meta( $lesson_id, '_cap_ia_before_cascade', array( 'content' => $lesson->post_content, 'title' => $lesson->post_title, 'structure' => get_post_meta( $lesson_id, '_cap_ia_lesson_structure', true ), 'saved_at' => current_time( 'mysql' ) ) );
		$result = wp_update_post( array( 'ID' => $lesson_id, 'post_title' => $proposal['titulo'], 'post_content' => $html ), true );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 500 );
		}
		update_post_meta( $lesson_id, '_cap_ia_lesson_structure', $proposal );
		$presentation_created = self::apply_course_settings( $course_id, ! empty( $data['sequential'] ), ! empty( $data['add_presentation'] ) );
		delete_transient( self::proposal_key( $token ) );
		$total_seconds = Cap_IA_Metrics_Logger::completed_seconds( $data['metrics'] ?? array(), $request_started );
		Cap_IA_Metrics_Logger::record( array(
			'mode' => 'ia', 'task_type' => 'actualizar_curso', 'course_id' => $course_id,
			'course_title' => get_the_title( $course_id ), 'detail' => 'Transformación en cascada aprobada: ' . $proposal['titulo'],
			'total_seconds' => $total_seconds, 'ai_ms' => $data['metrics']['ai_generation_ms'] ?? 0,
			'tokens' => $data['metrics']['total_tokens'] ?? 0, 'regenerations' => $data['metrics']['regenerations'] ?? 0,
			'operation_id' => $token,
		) );
		wp_send_json_success( array( 'lesson_id' => $lesson_id, 'total_seconds' => $total_seconds, 'presentation_created' => $presentation_created ) );
	}

}
