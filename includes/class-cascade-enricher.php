<?php
/**
 * 1-Click Cascade Didactic Enricher for existing LearnPress courses.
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
	}

	/**
	 * AJAX Step 1: Prepare course for Cascade mode:
	 * - Enables `_cap_ia_cascade_enabled` & `_cap_ia_sequential`
	 * - Optionally inserts Module 0 ("Presentación e Introducción al Curso") if missing
	 * - Returns the ordered list of regular lessons to enrich one by one.
	 */
	public static function handle_plan() {
		if ( ! cap_ia_user_can_access() ) {
			wp_send_json_error( array( 'message' => 'No tienes permisos para transformar cursos.' ), 403 );
		}

		check_ajax_referer( 'cap_ia_ajax_nonce', 'nonce' );

		$course_id   = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0;
		$sequential  = ! empty( $_POST['sequential'] );
		$add_pres    = ! empty( $_POST['add_presentation'] );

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

		// Re-query ordered regular lessons (excluding Module 0 presentation lesson).
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT s.section_id, s.section_name, s.section_order,
				        si.item_id, si.item_order, p.post_title
				 FROM {$tbl_sections} s
				 INNER JOIN {$tbl_items} si ON si.section_id = s.section_id AND si.item_type = 'lp_lesson'
				 INNER JOIN {$wpdb->posts} p ON p.ID = si.item_id AND p.post_status = 'publish'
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
				'presentation_created' => $presentation_created,
				'sequential'           => $sequential,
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
			"NO hay clases en vivo, NO hay aulas presenciales ni tareas externas. PROHIBIDO mandar investigaciones, informes, actividades prácticas fuera de la plataforma o decir 'presenta a la clase'.\n" .
			"INSTRUCCIÓN CRÍTICA: Responde EXCLUSIVAMENTE con un objeto JSON válido (sin markdown ni texto fuera del JSON) en español claro, ameno y altamente didáctico.";

		$code_prefix = $unit_num . '.' . $lesson_num;
		$user_prompt = "Transforma y enriquece esta lección existente al formato didáctico en cascada (100% lectura online autodirigida, SIN tareas ni actividades externas):\n" .
			"- Curso: {$course_name}\n" .
			"- Unidad: {$unit_num} | Lección: {$lesson_name}\n" .
			"- Contenido actual de referencia:\n{$old_text}\n" .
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
			"  \"sintesis\": [\"Idea clave 1 que resume lo aprendido\", \"Idea clave 2 esencial para recordar\", \"Idea clave 3 directamente útil para la evaluación\"]\n" .
			"}";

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

		$html = Cap_IA_Course_Player::build_cascade_lesson_html(
			$parsed,
			array(
				'unit_num'   => $unit_num,
				'lesson_num' => $lesson_num,
			)
		);

		$updated = wp_update_post(
			array(
				'ID'           => $lesson_id,
				'post_content' => $html,
			),
			true
		);

		if ( is_wp_error( $updated ) ) {
			wp_send_json_error( array( 'message' => 'Error al actualizar la lección: ' . $updated->get_error_message() ), 500 );
		}

		update_post_meta( $lesson_id, '_cap_ia_lesson_structure', $parsed );

		wp_send_json_success(
			array(
				'lesson_id'   => $lesson_id,
				'title'       => $lesson_name,
				'has_image'   => ! empty( $parsed['imagen_url'] ),
				'image_url'   => (string) ( $parsed['imagen_url'] ?? '' ),
				'img_warning' => $img_warning,
				'sections'    => count( $parsed['secciones_teoricas'] ),
			)
		);
	}
}
