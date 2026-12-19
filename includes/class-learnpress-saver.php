<?php
/**
 * Native LearnPress Course Draft Saver (always saves as DRAFT — human validation enforced).
 */

defined( 'ABSPATH' ) || exit;

class Cap_IA_LearnPress_Saver {

	/**
	 * Register AJAX action and one-time repair for legacy {{word}} Fill-in-Blanks questions.
	 */
	public static function init() {
		add_action( 'wp_ajax_cap_ia_save_draft_course', array( __CLASS__, 'handle_save_draft' ) );
		add_action( 'init', array( __CLASS__, 'maybe_repair_legacy_fib_questions' ), 30 );
	}

	/**
	 * Convert a passage using {{word}} placeholders into LearnPress 4.5 native [fib fill="..." id="..." ]
	 * shortcode markup plus the matching `_blanks` metadata map required by QuestionPostFIBModel.
	 *
	 * @param string $raw_passage Text containing {{word}} placeholders.
	 * @param bool   $nl2br       Whether to preserve line breaks as <br> (helpful for matching_blanks).
	 * @return array{title: string, blanks: array<string, array<string, mixed>>}
	 */
	public static function convert_passage_to_lp_fib( $raw_passage, $nl2br = false ) {
		$blanks = array();
		$idx    = 0;

		$converted = preg_replace_callback(
			'/\{\{([^{}]+)\}\}/u',
			function ( $matches ) use ( &$blanks, &$idx ) {
				$idx++;
				$fill = trim( wp_strip_all_tags( (string) $matches[1] ) );
				if ( '' === $fill ) {
					return $matches[0];
				}
				// Avoid breaking shortcode attribute quotes.
				$safe_fill = str_replace( array( '"', '[', ']' ), '', $fill );
				$blank_id  = 'fib' . $idx . '_' . strtolower( wp_generate_password( 6, false, false ) );

				$blanks[ $blank_id ] = array(
					'id'         => $blank_id,
					'fill'       => $safe_fill,
					'match_case' => 0,
					'comparison' => 'equal',
				);

				return '[fib fill="' . $safe_fill . '" id="' . $blank_id . '" ]';
			},
			(string) $raw_passage
		);

		if ( $nl2br ) {
			$converted = nl2br( (string) $converted, false );
		}

		return array(
			'title'  => (string) $converted,
			'blanks' => $blanks,
		);
	}

	/**
	 * Persist `_blanks` metadata for a LearnPress 4.5 Fill-in-Blanks answer row.
	 *
	 * @param int                         $answer_id Inserted question_answer_id.
	 * @param array<string, array<mixed>> $blanks    Blanks map keyed by blank id.
	 */
	public static function save_fib_answer_meta( $answer_id, $blanks ) {
		$answer_id = absint( $answer_id );
		if ( $answer_id <= 0 || empty( $blanks ) ) {
			return;
		}

		if ( function_exists( 'learn_press_update_question_answer_meta' ) ) {
			learn_press_update_question_answer_meta( $answer_id, '_blanks', $blanks );
			return;
		}

		global $wpdb;
		$tbl_meta = $wpdb->prefix . 'learnpress_question_answermeta';
		$existing = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT meta_id FROM {$tbl_meta} WHERE learnpress_question_answer_id = %d AND meta_key = '_blanks' LIMIT 1",
				$answer_id
			)
		);

		$serialized = maybe_serialize( $blanks );
		if ( $existing ) {
			$wpdb->update(
				$tbl_meta,
				array( 'meta_value' => $serialized ),
				array( 'meta_id' => absint( $existing ) ),
				array( '%s' ),
				array( '%d' )
			);
		} else {
			$wpdb->insert(
				$tbl_meta,
				array(
					'learnpress_question_answer_id' => $answer_id,
					'meta_key'                      => '_blanks',
					'meta_value'                    => $serialized,
				),
				array( '%d', '%s', '%s' )
			);
		}
	}

	/**
	 * One-time automatic repair: convert any existing AI-created `fill_in_blanks` question answers
	 * still storing raw `{{word}}` syntax into LearnPress 4.5 native `[fib fill="..." id="..." ]` + `_blanks`.
	 */
	public static function maybe_repair_legacy_fib_questions() {
		if ( '1' === (string) get_option( 'cap_ia_fib_repaired_v1', '' ) ) {
			return;
		}

		if ( ! post_type_exists( 'lp_question' ) ) {
			return;
		}

		global $wpdb;
		$tbl_answers = $wpdb->prefix . 'learnpress_question_answers';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $tbl_answers ) ) !== $tbl_answers ) {
			return;
		}

		$rows = $wpdb->get_results(
			"SELECT qa.question_answer_id, qa.question_id, qa.title
			 FROM {$tbl_answers} qa
			 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = qa.question_id AND pm.meta_key = '_lp_type' AND pm.meta_value = 'fill_in_blanks'
			 WHERE qa.title LIKE '%{{%}}%'
			   AND qa.title NOT LIKE '%[fib %'",
			ARRAY_A
		);

		if ( is_array( $rows ) && ! empty( $rows ) ) {
			foreach ( $rows as $row ) {
				$ans_id   = absint( $row['question_answer_id'] );
				$q_id     = absint( $row['question_id'] );
				$raw_text = (string) $row['title'];
				$has_nl   = ( false !== strpos( $raw_text, "\n" ) );

				$fib = self::convert_passage_to_lp_fib( $raw_text, $has_nl );
				if ( empty( $fib['blanks'] ) ) {
					continue;
				}

				$wpdb->update(
					$tbl_answers,
					array( 'title' => $fib['title'] ),
					array( 'question_answer_id' => $ans_id ),
					array( '%s' ),
					array( '%d' )
				);

				self::save_fib_answer_meta( $ans_id, $fib['blanks'] );
				delete_post_meta( $q_id, '_lp_answers_config' );
				clean_post_cache( $q_id );
			}
		}

		update_option( 'cap_ia_fib_repaired_v1', '1', false );
	}

	/**
	 * AJAX: Save approved proposal into LearnPress as a DRAFT lp_course with sections, lessons & quizzes.
	 */
	public static function handle_save_draft() {
		$request_started = microtime( true );
		if ( ! cap_ia_user_can_access() ) {
			wp_send_json_error( array( 'message' => 'No tienes permisos para guardar cursos.' ), 403 );
		}

		check_ajax_referer( 'cap_ia_ajax_nonce', 'nonce' );

		if ( ! post_type_exists( 'lp_course' ) ) {
			wp_send_json_error( array( 'message' => 'LearnPress no está activo en este sitio.' ), 500 );
		}

		$payload_raw = isset( $_POST['payload'] ) ? wp_unslash( $_POST['payload'] ) : '';
		$data        = json_decode( $payload_raw, true );

		if ( ! is_array( $data ) || empty( $data['general'] ) || empty( $data['unidades'] ) || ! is_array( $data['unidades'] ) ) {
			wp_send_json_error( array( 'message' => 'Datos de propuesta incompletos o inválidos.' ), 400 );
		}

		$general = $data['general'];
		if ( ! is_array( $general ) || 'approved' !== ( $general['_status'] ?? '' ) ) {
			wp_send_json_error( array( 'message' => 'Debes aprobar la información general antes de guardar o publicar.' ), 400 );
		}
		foreach ( $data['unidades'] as $unit ) {
			if ( ! is_array( $unit ) || 'approved' !== ( $unit['_status'] ?? '' ) ) {
				wp_send_json_error( array( 'message' => 'Solo se pueden guardar unidades aprobadas explícitamente. Revisa las unidades pendientes o rechazadas.' ), 400 );
			}
			foreach ( (array) ( $unit['lecciones'] ?? array() ) as $lesson ) {
				$activity_error = Cap_IA_Activity_Validator::error( $lesson['actividad'] ?? '' );
				if ( '' !== $activity_error ) {
					wp_send_json_error( array( 'message' => sanitize_text_field( $lesson['titulo'] ?? 'Lección' ) . ': ' . $activity_error ), 400 );
				}
			}
		}
		$params  = isset( $data['params'] ) && is_array( $data['params'] ) ? $data['params'] : array();
		$metrics = isset( $data['metrics'] ) && is_array( $data['metrics'] ) ? $data['metrics'] : array();

		$approved_units = array_values(
			array_filter(
				$data['unidades'],
				function ( $u ) {
				return is_array( $u ) && 'approved' === ( $u['_status'] ?? '' );
				}
			)
		);

		if ( empty( $approved_units ) ) {
			wp_send_json_error( array( 'message' => 'Debes aprobar al menos una unidad antes de guardar el borrador.' ), 400 );
		}

		$course_title = sanitize_text_field( (string) ( $general['nombre'] ?? 'Curso generado con IA' ) );
		if ( '' === trim( $course_title ) ) {
			$course_title = 'Curso generado con IA';
		}

		// Build rich course description HTML including Objectives & Competencies.
		$course_html = self::build_course_content_html( $general );

		$publish_mode = isset( $params['publish_mode'] ) ? sanitize_key( (string) $params['publish_mode'] ) : 'publish';
		$post_status  = ( 'draft' === $publish_mode ) ? 'draft' : 'publish';

		$course_id = wp_insert_post(
			array(
				'post_type'    => 'lp_course',
				'post_status'  => $post_status,
				'post_title'   => $course_title,
				'post_content' => $course_html,
				'post_author'  => get_current_user_id(),
			),
			true
		);

		if ( is_wp_error( $course_id ) ) {
			wp_send_json_error( array( 'message' => 'Error al crear el curso: ' . $course_id->get_error_message() ), 500 );
		}

		// Assign AI-generated or manually uploaded cover image as Featured Image.
		$cover_attachment_id = isset( $params['cover_attachment_id'] ) ? absint( $params['cover_attachment_id'] ) : 0;
		if ( $cover_attachment_id > 0 && 'attachment' === get_post_type( $cover_attachment_id ) ) {
			set_post_thumbnail( $course_id, $cover_attachment_id );
		}

		// Save optional active course schedule dates (Desde -> Hasta).
		if ( class_exists( 'Cap_IA_Course_Schedule' ) ) {
			Cap_IA_Course_Schedule::save_dates(
				$course_id,
				(string) ( $params['fecha_inicio'] ?? '' ),
				(string) ( $params['fecha_fin'] ?? '' )
			);
		}

		// Assign LearnPress course category (including parent category automatically so Cursos gratis / Cursos certificados archives include it).
		$category_id = isset( $params['category_id'] ) ? absint( $params['category_id'] ) : 0;
		if ( $category_id > 0 && taxonomy_exists( 'course_category' ) ) {
			$term_ids = array( $category_id );
			$term_obj = get_term( $category_id, 'course_category' );
			if ( $term_obj && ! is_wp_error( $term_obj ) && ! empty( $term_obj->parent ) ) {
				$term_ids[] = (int) $term_obj->parent;
			}
			wp_set_object_terms( $course_id, array_unique( $term_ids ), 'course_category' );
		}

		// Save LearnPress standard course meta.
		$dur_num  = isset( $params['duracion_num'] ) ? max( 1, absint( $params['duracion_num'] ) ) : 10;
		$dur_unit = isset( $params['duracion_unit'] ) ? sanitize_key( (string) $params['duracion_unit'] ) : 'hour';
		if ( ! in_array( $dur_unit, array( 'minute', 'hour', 'day', 'week' ), true ) ) {
			$dur_unit = 'hour';
		}
		update_post_meta( $course_id, '_lp_duration', $dur_num . ' ' . $dur_unit );

		$level_map = array(
			'all'          => '',
			'beginner'     => 'beginner',
			'intermediate' => 'intermediate',
			'expert'       => 'expert',
		);
		$nivel_key = isset( $params['nivel'] ) ? sanitize_key( (string) $params['nivel'] ) : 'beginner';
		update_post_meta( $course_id, '_lp_level', isset( $level_map[ $nivel_key ] ) ? $level_map[ $nivel_key ] : 'beginner' );

		$reqs = self::sanitize_string_list( $general['requisitos'] ?? array() );
		$auds = self::sanitize_string_list( $general['audiencia'] ?? array() );
		$keys = self::sanitize_string_list( $general['caracteristicas_clave'] ?? array() );
		$objs = self::sanitize_string_list( $general['objetivos'] ?? array() );
		$comp = self::sanitize_string_list( $general['competencias'] ?? array() );

		if ( ! empty( $reqs ) ) {
			update_post_meta( $course_id, '_lp_requirements', $reqs );
		}
		if ( ! empty( $auds ) ) {
			update_post_meta( $course_id, '_lp_target_audiences', $auds );
		}
		if ( ! empty( $keys ) ) {
			update_post_meta( $course_id, '_lp_key_features', $keys );
		}

		$faqs_clean = array();
		if ( ! empty( $general['faqs'] ) && is_array( $general['faqs'] ) ) {
			foreach ( $general['faqs'] as $faq ) {
				if ( is_array( $faq ) && ! empty( $faq['pregunta'] ) ) {
					$faqs_clean[] = array(
						sanitize_text_field( (string) $faq['pregunta'] ),
						sanitize_textarea_field( (string) ( $faq['respuesta'] ?? '' ) ),
					);
				}
			}
		}
		if ( ! empty( $faqs_clean ) ) {
			update_post_meta( $course_id, '_lp_faqs', $faqs_clean );
		}

		$allowed_eval_modes = array( 'evaluate_lesson', 'evaluate_quiz', 'evaluate_final_quiz' );
		$course_eval_mode   = isset( $params['curso_evaluacion'] ) ? sanitize_key( (string) $params['curso_evaluacion'] ) : 'evaluate_lesson';
		if ( ! in_array( $course_eval_mode, $allowed_eval_modes, true ) ) {
			$course_eval_mode = 'evaluate_lesson';
		}
		$course_passing = isset( $params['curso_nota_min'] ) ? max( 50, min( 100, absint( $params['curso_nota_min'] ) ) ) : 80;
		$quiz_no_limit  = ! empty( $params['quiz_sin_limite'] );
		$quiz_time_min  = isset( $params['quiz_tiempo_min'] ) ? max( 5, min( 180, absint( $params['quiz_tiempo_min'] ) ) ) : 20;
		$quiz_duration  = $quiz_no_limit ? '0 minute' : ( $quiz_time_min . ' minute' );
		$quiz_passing   = isset( $params['quiz_nota_min'] ) ? max( 50, min( 100, absint( $params['quiz_nota_min'] ) ) ) : 70;
		$question_mark  = isset( $params['quiz_puntaje_pregunta'] ) ? max( 1, min( 20, absint( $params['quiz_puntaje_pregunta'] ) ) ) : 1;

		update_post_meta( $course_id, '_lp_course_result', $course_eval_mode );
		update_post_meta( $course_id, '_lp_passing_condition', $course_passing );

		// Create curriculum sections, lessons, quizzes & questions natively in LearnPress tables.
		global $wpdb;
		$tbl_sections       = $wpdb->prefix . 'learnpress_sections';
		$tbl_section_items  = $wpdb->prefix . 'learnpress_section_items';
		$tbl_quiz_questions = $wpdb->prefix . 'learnpress_quiz_questions';
		$tbl_q_answers      = $wpdb->prefix . 'learnpress_question_answers';

		$answer_cols = $wpdb->get_col( "DESC {$tbl_q_answers}", 0 );
		if ( ! is_array( $answer_cols ) ) {
			$answer_cols = array();
		}

		$sections_created  = 0;
		$lessons_created   = 0;
		$quizzes_created   = 0;
		$questions_created = 0;

		$sequential_mode = ! isset( $params['modo_cascada_secuencial'] ) || ! empty( $params['modo_cascada_secuencial'] );
		update_post_meta( $course_id, '_cap_ia_cascade_enabled', 1 );
		update_post_meta( $course_id, '_cap_ia_sequential', $sequential_mode ? 1 : 0 );

		$cover_url = $cover_attachment_id > 0 ? (string) wp_get_attachment_image_url( $cover_attachment_id, 'large' ) : '';
		$dur_map   = array(
			'minute' => 'minutos',
			'hour'   => 'horas',
			'day'    => 'días',
			'week'   => 'semanas',
		);
		$dur_label = $dur_num . ' ' . ( isset( $dur_map[ $dur_unit ] ) ? $dur_map[ $dur_unit ] : 'horas' );

		$section_order_cursor = 1;

		// Module 0: Course Presentation & Cascade Route (always first so students begin with Course Presentation).
		if ( class_exists( 'Cap_IA_Course_Player' ) ) {
			$pres_sec_inserted = $wpdb->insert(
				$tbl_sections,
				array(
					'section_name'        => 'Módulo 0: Presentación e Introducción al Curso',
					'section_course_id'   => $course_id,
					'section_order'       => $section_order_cursor++,
					'section_description' => 'Bienvenida, objetivos de aprendizaje, competencias y guía del recorrido en cascada.',
				),
				array( '%s', '%d', '%d', '%s' )
			);

			if ( $pres_sec_inserted ) {
				$pres_section_id = (int) $wpdb->insert_id;
				$sections_created++;

				$pres_html = Cap_IA_Course_Player::build_presentation_lesson_html(
					$general,
					array(
						'cover_url'      => $cover_url,
						'duration_label' => $dur_label,
						'units_count'    => count( $approved_units ),
						'passing_grade'  => $course_passing,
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
						$tbl_section_items,
						array(
							'section_id' => $pres_section_id,
							'item_id'    => $pres_lesson_id,
							'item_order' => 1,
							'item_type'  => 'lp_lesson',
						),
						array( '%d', '%d', '%d', '%s' )
					);
					$lessons_created++;
				}
			}
		}

		foreach ( $approved_units as $u_idx => $unit ) {
			$sec_title = sanitize_text_field( (string) ( $unit['titulo'] ?? ( 'Unidad ' . ( $u_idx + 1 ) ) ) );
			$sec_desc  = sanitize_textarea_field( (string) ( $unit['descripcion'] ?? '' ) );

			$inserted = $wpdb->insert(
				$tbl_sections,
				array(
					'section_name'        => $sec_title,
					'section_course_id'   => $course_id,
					'section_order'       => $section_order_cursor++,
					'section_description' => $sec_desc,
				),
				array( '%s', '%d', '%d', '%s' )
			);

			if ( ! $inserted ) {
				continue;
			}

			$section_id = (int) $wpdb->insert_id;
			$sections_created++;
			$item_order = 1;

			// Lessons inside this section.
			if ( ! empty( $unit['lecciones'] ) && is_array( $unit['lecciones'] ) ) {
				foreach ( $unit['lecciones'] as $l_idx => $lesson ) {
					if ( ! is_array( $lesson ) ) {
						continue;
					}
					$l_title = sanitize_text_field( (string) ( $lesson['titulo'] ?? 'Lección' ) );
					$l_dur   = max( 5, absint( $lesson['duracion_min'] ?? 20 ) );
					if ( class_exists( 'Cap_IA_Course_Player' ) ) {
						$l_content = Cap_IA_Course_Player::build_cascade_lesson_html(
							$lesson,
							array(
								'unit_num'   => $u_idx + 1,
								'lesson_num' => $l_idx + 1,
							)
						);
					} else {
						$l_content = self::build_lesson_content_html(
							(string) ( $lesson['contenido'] ?? '' ),
							(string) ( $lesson['actividad'] ?? '' )
						);
					}

					$lesson_id = wp_insert_post(
						array(
							'post_type'    => 'lp_lesson',
							'post_status'  => 'publish',
							'post_title'   => $l_title,
							'post_content' => $l_content,
							'post_author'  => get_current_user_id(),
						),
						true
					);

					if ( is_wp_error( $lesson_id ) ) {
						continue;
					}

					update_post_meta( $lesson_id, '_lp_duration', $l_dur . ' minute' );
					update_post_meta( $lesson_id, '_lp_preview', 'no' );
					update_post_meta( $lesson_id, '_cap_ia_lesson_structure', $lesson );

					$wpdb->insert(
						$tbl_section_items,
						array(
							'section_id' => $section_id,
							'item_id'    => $lesson_id,
							'item_order' => $item_order++,
							'item_type'  => 'lp_lesson',
						),
						array( '%d', '%d', '%d', '%s' )
					);

					$lessons_created++;
				}
			}

			// Quiz / Evaluation inside this section (if present).
			if ( ! empty( $unit['evaluacion'] ) && is_array( $unit['evaluacion'] ) && ! empty( $unit['evaluacion']['preguntas'] ) ) {
				$quiz_data = $unit['evaluacion'];
				$q_title   = sanitize_text_field( (string) ( $quiz_data['titulo'] ?? ( 'Evaluación - ' . $sec_title ) ) );
				$q_intro   = wp_kses_post( wpautop( (string) ( $quiz_data['instrucciones'] ?? '' ) ) );

				$quiz_id = wp_insert_post(
					array(
						'post_type'    => 'lp_quiz',
						'post_status'  => 'publish',
						'post_title'   => $q_title,
						'post_content' => $q_intro,
						'post_author'  => get_current_user_id(),
					),
					true
				);

				if ( ! is_wp_error( $quiz_id ) ) {
					update_post_meta( $quiz_id, '_lp_duration', $quiz_duration );
					update_post_meta( $quiz_id, '_lp_passing_grade', $quiz_passing );
					update_post_meta( $quiz_id, '_lp_instant_check', 'yes' );
					update_post_meta( $quiz_id, '_lp_show_correct_review', 'yes' );
					update_post_meta( $quiz_id, '_lp_retake_count', -1 );

					$wpdb->insert(
						$tbl_section_items,
						array(
							'section_id' => $section_id,
							'item_id'    => $quiz_id,
							'item_order' => $item_order++,
							'item_type'  => 'lp_quiz',
						),
						array( '%d', '%d', '%d', '%s' )
					);

					$quizzes_created++;

					foreach ( $quiz_data['preguntas'] as $p_idx => $preg ) {
						if ( ! is_array( $preg ) || empty( $preg['enunciado'] ) ) {
							continue;
						}

						$q_type = isset( $preg['tipo'] ) ? sanitize_key( (string) $preg['tipo'] ) : 'single_choice';
						if ( ! in_array( $q_type, array( 'single_choice', 'true_or_false', 'multi_choice', 'fill_in_blanks', 'sorting_choice', 'matching_blanks' ), true ) ) {
							$q_type = 'single_choice';
						}

						$lp_type         = ( 'matching_blanks' === $q_type ) ? 'fill_in_blanks' : $q_type;
						$question_body   = '';
						$answer_rows     = array();

						if ( 'true_or_false' === $q_type ) {
							$is_true_ans = ! empty( $preg['respuesta_correcta'] );
							$answer_rows = array(
								array( 'title' => 'Verdadero', 'is_true' => $is_true_ans ? 'yes' : 'no' ),
								array( 'title' => 'Falso', 'is_true' => $is_true_ans ? 'no' : 'yes' ),
							);
						} elseif ( 'multi_choice' === $q_type ) {
							$opciones = isset( $preg['opciones'] ) && is_array( $preg['opciones'] ) ? $preg['opciones'] : array();
							$corrects = isset( $preg['indices_correctas'] ) && is_array( $preg['indices_correctas'] )
								? array_map( 'intval', $preg['indices_correctas'] )
								: array( 0 );
							foreach ( $opciones as $o_idx => $opt_text ) {
								$answer_rows[] = array(
									'title'   => sanitize_text_field( (string) $opt_text ),
									'is_true' => in_array( (int) $o_idx, $corrects, true ) ? 'yes' : 'no',
								);
							}
						} elseif ( 'sorting_choice' === $q_type ) {
							$pasos = isset( $preg['pasos_ordenados'] ) && is_array( $preg['pasos_ordenados'] )
								? $preg['pasos_ordenados']
								: ( isset( $preg['opciones'] ) && is_array( $preg['opciones'] ) ? $preg['opciones'] : array() );
							foreach ( $pasos as $paso ) {
								$paso = sanitize_text_field( (string) $paso );
								if ( '' !== trim( $paso ) ) {
									$answer_rows[] = array(
										'title'   => $paso,
										'is_true' => 'yes',
									);
								}
							}
						} elseif ( 'fill_in_blanks' === $q_type ) {
							$passage = trim( sanitize_textarea_field( (string) ( $preg['texto_con_espacios'] ?? '' ) ) );
							if ( '' === $passage ) {
								$passage = sanitize_text_field( (string) $preg['enunciado'] );
							}
							$banco = isset( $preg['banco_palabras'] ) && is_array( $preg['banco_palabras'] )
								? array_values( array_filter( array_map( 'sanitize_text_field', $preg['banco_palabras'] ) ) )
								: array();
							if ( ! empty( $banco ) ) {
								shuffle( $banco );
								$question_body = '<p><strong>Banco de palabras sugeridas:</strong> ' . esc_html( implode( ' · ', $banco ) ) . '</p>';
							}
							$fib           = self::convert_passage_to_lp_fib( $passage, false );
							$answer_rows[] = array(
								'title'   => $fib['title'],
								'is_true' => '',
								'_blanks' => $fib['blanks'],
							);
						} elseif ( 'matching_blanks' === $q_type ) {
							$pares = isset( $preg['pares'] ) && is_array( $preg['pares'] ) ? $preg['pares'] : array();
							$lines = array();
							$bank  = array();
							foreach ( $pares as $par ) {
								if ( ! is_array( $par ) ) {
									continue;
								}
								$concepto = sanitize_text_field( (string) ( $par['concepto'] ?? '' ) );
								$relacion = sanitize_text_field( (string) ( $par['relacion'] ?? '' ) );
								if ( '' !== trim( $concepto ) && '' !== trim( $relacion ) ) {
									$lines[] = $concepto . ' → {{' . $relacion . '}}';
									$bank[]  = $relacion;
								}
							}
							if ( ! empty( $bank ) ) {
								shuffle( $bank );
								$question_body = '<p><strong>Relaciona cada concepto arrastrando o escribiendo la opción del banco de términos:</strong><br>' . esc_html( implode( ' · ', $bank ) ) . '</p>';
							}
							$raw_match     = ! empty( $lines ) ? implode( "\n", $lines ) : sanitize_text_field( (string) $preg['enunciado'] );
							$fib           = self::convert_passage_to_lp_fib( $raw_match, true );
							$answer_rows[] = array(
								'title'   => $fib['title'],
								'is_true' => '',
								'_blanks' => $fib['blanks'],
							);
						} else {
							$opciones      = isset( $preg['opciones'] ) && is_array( $preg['opciones'] ) ? $preg['opciones'] : array();
							$correct_index = isset( $preg['indice_correcta'] ) ? (int) $preg['indice_correcta'] : 0;
							foreach ( $opciones as $o_idx => $opt_text ) {
								$answer_rows[] = array(
									'title'   => sanitize_text_field( (string) $opt_text ),
									'is_true' => ( (int) $o_idx === $correct_index ) ? 'yes' : 'no',
								);
							}
						}

						$question_id = wp_insert_post(
							array(
								'post_type'    => 'lp_question',
								'post_status'  => 'publish',
								'post_title'   => sanitize_text_field( (string) $preg['enunciado'] ),
								'post_content' => $question_body,
								'post_author'  => get_current_user_id(),
							),
							true
						);

						if ( is_wp_error( $question_id ) ) {
							continue;
						}

						update_post_meta( $question_id, '_lp_type', $lp_type );
						update_post_meta( $question_id, '_lp_mark', $question_mark );
						update_post_meta( $question_id, '_lp_explanation', sanitize_textarea_field( (string) ( $preg['retroalimentacion'] ?? '' ) ) );

						$wpdb->insert(
							$tbl_quiz_questions,
							array(
								'quiz_id'        => $quiz_id,
								'question_id'    => $question_id,
								'question_order' => $p_idx + 1,
							),
							array( '%d', '%d', '%d' )
						);

						foreach ( $answer_rows as $o_idx => $ans ) {
							$row = array(
								'question_id' => $question_id,
								'title'       => (string) $ans['title'],
								'value'       => 'opt_' . ( $o_idx + 1 ) . '_' . wp_generate_password( 6, false, false ),
								'order'       => $o_idx + 1,
								'is_true'     => (string) $ans['is_true'],
							);

							// Filter strictly to existing columns in this LearnPress version.
							if ( ! empty( $answer_cols ) ) {
								$row = array_intersect_key( $row, array_flip( $answer_cols ) );
							}

							$wpdb->insert( $tbl_q_answers, $row );
							$inserted_ans_id = (int) $wpdb->insert_id;
							if ( $inserted_ans_id > 0 && ! empty( $ans['_blanks'] ) && is_array( $ans['_blanks'] ) ) {
								self::save_fib_answer_meta( $inserted_ans_id, $ans['_blanks'] );
							}
						}

						$questions_created++;
					}
				}
			}
		}

		// Store thesis audit & metrics metadata on the course for future tabs (Actualizar / Métricas).
		update_post_meta( $course_id, '_cap_ia_generated', 1 );
		update_post_meta(
			$course_id,
			'_cap_ia_meta',
			array(
				'created_at'         => current_time( 'mysql' ),
				'user_id'            => get_current_user_id(),
				'params'             => $params,
				'objetivos'          => $objs,
				'competencias'       => $comp,
				'sections_created'   => $sections_created,
				'lessons_created'    => $lessons_created,
				'quizzes_created'    => $quizzes_created,
				'questions_created'  => $questions_created,
				'total_seconds'      => isset( $metrics['total_seconds'] ) ? absint( $metrics['total_seconds'] ) : 0,
				'ai_generation_ms'   => isset( $metrics['ai_generation_ms'] ) ? absint( $metrics['ai_generation_ms'] ) : 0,
				'total_tokens'       => isset( $metrics['total_tokens'] ) ? absint( $metrics['total_tokens'] ) : 0,
				'regenerations'      => isset( $metrics['regenerations'] ) ? absint( $metrics['regenerations'] ) : 0,
				'units_rejected'     => isset( $metrics['units_rejected'] ) ? absint( $metrics['units_rejected'] ) : 0,
			)
		);

		// Trigger LearnPress internal refresh hooks so Course Builder shows exact counts immediately.
		clean_post_cache( $course_id );
		wp_update_post( array( 'ID' => $course_id ) );
		$total_seconds = Cap_IA_Metrics_Logger::completed_seconds( $metrics, $request_started );
		$course_meta = get_post_meta( $course_id, '_cap_ia_meta', true );
		$course_meta['total_seconds'] = $total_seconds;
		update_post_meta( $course_id, '_cap_ia_meta', $course_meta );

		// Record creation metric for Before/After thesis evaluation.
		if ( class_exists( 'Cap_IA_Metrics_Logger' ) ) {
			Cap_IA_Metrics_Logger::record(
				array(
					'mode'          => 'ia',
					'task_type'     => 'crear_curso',
					'course_id'     => $course_id,
					'course_title'  => $course_title,
					'detail'        => sprintf( '%d unidades, %d lecciones, %d cuestionarios', $sections_created, $lessons_created, $quizzes_created ),
					'total_seconds' => $total_seconds,
					'ai_ms'         => isset( $metrics['ai_generation_ms'] ) ? absint( $metrics['ai_generation_ms'] ) : 0,
					'tokens'        => isset( $metrics['total_tokens'] ) ? absint( $metrics['total_tokens'] ) : 0,
					'regenerations' => isset( $metrics['regenerations'] ) ? absint( $metrics['regenerations'] ) : 0,
				)
			);
		}

		$course_url    = 'publish' === $post_status ? get_permalink( $course_id ) : get_preview_post_link( $course_id );
		$catalog_url   = admin_url( 'admin.php?page=' . CAP_IA_MENU_SLUG . '&tab=cursos' );
		$update_ia_url = admin_url( 'admin.php?page=' . CAP_IA_MENU_SLUG . '&tab=actualizar&course_id=' . $course_id );
		$resources_url = admin_url( 'admin.php?page=' . CAP_IA_MENU_SLUG . '&tab=recursos&course_id=' . $course_id );

		wp_send_json_success(
			array(
				'course_id'         => $course_id,
				'total_seconds'     => $total_seconds,
				'course_title'      => $course_title,
				'post_status'       => $post_status,
				'sections_created'  => $sections_created,
				'lessons_created'   => $lessons_created,
				'quizzes_created'   => $quizzes_created,
				'questions_created' => $questions_created,
				'course_url'        => (string) $course_url,
				'catalog_url'       => $catalog_url,
				'update_ia_url'     => $update_ia_url,
				'resources_url'     => $resources_url,
				'message'           => sprintf(
					'Curso %s correctamente (#%d): %d unidades, %d lecciones, %d cuestionarios (%d preguntas).',
					'publish' === $post_status ? 'publicado' : 'guardado como borrador',
					$course_id,
					$sections_created,
					$lessons_created,
					$quizzes_created,
					$questions_created
				),
			)
		);
	}

	/**
	 * Build formatted course description HTML.
	 */
	private static function build_course_content_html( $general ) {
		$parts = array();

		$desc = trim( (string) ( $general['descripcion'] ?? '' ) );
		if ( '' !== $desc ) {
			$parts[] = wp_kses_post( wpautop( $desc ) );
		}

		$objs = self::sanitize_string_list( $general['objetivos'] ?? array() );
		if ( ! empty( $objs ) ) {
			$items   = array_map(
				function ( $o ) {
					return '<li>' . esc_html( $o ) . '</li>';
				},
				$objs
			);
			$parts[] = '<h3>Objetivos de aprendizaje</h3><ul>' . implode( '', $items ) . '</ul>';
		}

		$comps = self::sanitize_string_list( $general['competencias'] ?? array() );
		if ( ! empty( $comps ) ) {
			$items   = array_map(
				function ( $c ) {
					return '<li>' . esc_html( $c ) . '</li>';
				},
				$comps
			);
			$parts[] = '<h3>Competencias a desarrollar</h3><ul>' . implode( '', $items ) . '</ul>';
		}

		return implode( "\n\n", $parts );
	}

	/**
	 * Build formatted lesson HTML (fallback for legacy flat payloads).
	 */
	private static function build_lesson_content_html( $contenido, $actividad = '' ) {
		$html = wp_kses_post( wpautop( trim( (string) $contenido ) ) );
		if ( '' !== trim( (string) $actividad ) ) {
			$html .= '<div class="cap-ia-lesson-activity"><h4>Actividad autoguiada</h4>' . wp_kses_post( wpautop( $actividad ) ) . '</div>';
		}
		return $html;
	}

	/**
	 * Sanitize an array of strings (or newline-separated text).
	 *
	 * @param mixed $raw Input list.
	 * @return array<int, string>
	 */
	private static function sanitize_string_list( $raw ) {
		if ( is_string( $raw ) ) {
			$raw = preg_split( '/\r\n|\r|\n/', $raw );
		}
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $item ) {
			$clean = trim( sanitize_text_field( (string) $item ) );
			if ( '' !== $clean ) {
				$out[] = $clean;
			}
		}
		return $out;
	}
}
