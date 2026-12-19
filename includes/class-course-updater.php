<?php
/**
 * Assisted AI Course Updater for existing LearnPress courses (Paso 3).
 * Supports inspecting course structure, proposing side-by-side AI updates,
 * regenerating proposals, and applying human-approved updates natively to LearnPress.
 */

defined( 'ABSPATH' ) || exit;

class Cap_IA_Course_Updater {

	/**
	 * Register AJAX hooks.
	 */
	public static function init() {
		add_action( 'wp_ajax_cap_ia_load_course_structure', array( __CLASS__, 'handle_load_structure' ) );
		add_action( 'wp_ajax_cap_ia_propose_course_update', array( __CLASS__, 'handle_propose_update' ) );
		add_action( 'wp_ajax_cap_ia_apply_course_update', array( __CLASS__, 'handle_apply_update' ) );
	}

	private static function save_post_or_fail( $post ) {
		$saved = wp_update_post( $post, true );
		if ( is_wp_error( $saved ) || ! $saved ) {
			wp_send_json_error( array( 'message' => is_wp_error( $saved ) ? $saved->get_error_message() : 'No se pudo guardar la actualización.' ), 500 );
		}
		return $saved;
	}

	/**
	 * Helper: fetch full structured snapshot of an existing LearnPress course.
	 *
	 * @param int $course_id LearnPress course post ID.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function get_course_snapshot( $course_id ) {
		$post = get_post( $course_id );
		if ( ! $post || 'lp_course' !== $post->post_type ) {
			return new WP_Error( 'cap_ia_invalid_course', 'El curso seleccionado no existe en LearnPress.' );
		}

		global $wpdb;
		$tbl_sections       = $wpdb->prefix . 'learnpress_sections';
		$tbl_section_items  = $wpdb->prefix . 'learnpress_section_items';
		$tbl_quiz_questions = $wpdb->prefix . 'learnpress_quiz_questions';
		$tbl_q_answers      = $wpdb->prefix . 'learnpress_question_answers';

		$sections_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT section_id, section_name, section_description, section_order
				 FROM {$tbl_sections}
				 WHERE section_course_id = %d
				 ORDER BY section_order ASC, section_id ASC",
				$course_id
			),
			ARRAY_A
		);

		$sections      = array();
		$total_lessons = 0;
		$total_quizzes = 0;

		if ( is_array( $sections_rows ) ) {
			foreach ( $sections_rows as $sec ) {
				$section_id = (int) $sec['section_id'];
				$items_rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT item_id, item_type, item_order
						 FROM {$tbl_section_items}
						 WHERE section_id = %d
						 ORDER BY item_order ASC, section_item_id ASC",
						$section_id
					),
					ARRAY_A
				);

				$lessons = array();
				$quizzes = array();

				if ( is_array( $items_rows ) ) {
					foreach ( $items_rows as $it ) {
						$item_id   = (int) $it['item_id'];
						$item_post = get_post( $item_id );
						if ( ! $item_post ) {
							continue;
						}

						if ( 'lp_lesson' === $it['item_type'] ) {
							$total_lessons++;
							$lessons[] = array(
								'id'       => $item_id,
								'titulo'   => $item_post->post_title,
								'duracion' => (string) get_post_meta( $item_id, '_lp_duration', true ),
								'contenido'=> wp_strip_all_tags( $item_post->post_content ),
								'html'     => $item_post->post_content,
							);
						} elseif ( 'lp_quiz' === $it['item_type'] ) {
							$total_quizzes++;
							$q_rows    = $wpdb->get_results(
								$wpdb->prepare(
									"SELECT question_id
									 FROM {$tbl_quiz_questions}
									 WHERE quiz_id = %d
									 ORDER BY question_order ASC",
									$item_id
								),
								ARRAY_A
							);
							$preguntas = array();
							if ( is_array( $q_rows ) ) {
								foreach ( $q_rows as $qr ) {
									$qid   = (int) $qr['question_id'];
									$qpost = get_post( $qid );
									if ( ! $qpost ) {
										continue;
									}
									$ans_rows = $wpdb->get_results(
										$wpdb->prepare(
											"SELECT title, is_true
											 FROM {$tbl_q_answers}
											 WHERE question_id = %d
											 ORDER BY `order` ASC, question_answer_id ASC",
											$qid
										),
										ARRAY_A
									);
									$opciones      = array();
									$correct_index = 0;
									if ( is_array( $ans_rows ) ) {
										foreach ( $ans_rows as $a_idx => $ar ) {
											$opciones[] = (string) $ar['title'];
											if ( 'yes' === (string) $ar['is_true'] ) {
												$correct_index = $a_idx;
											}
										}
									}
									$preguntas[] = array(
										'id'                => $qid,
										'enunciado'         => $qpost->post_title,
										'opciones'          => $opciones,
										'indice_correcta'   => $correct_index,
										'retroalimentacion' => (string) get_post_meta( $qid, '_lp_explanation', true ),
									);
								}
							}

							$quizzes[] = array(
								'id'            => $item_id,
								'titulo'        => $item_post->post_title,
								'instrucciones' => wp_strip_all_tags( $item_post->post_content ),
								'preguntas'     => $preguntas,
							);
						}
					}
				}

				$sections[] = array(
					'section_id'  => $section_id,
					'titulo'      => (string) $sec['section_name'],
					'descripcion' => (string) $sec['section_description'],
					'lecciones'   => $lessons,
					'cuestionarios'=> $quizzes,
				);
			}
		}

		$faqs_meta  = get_post_meta( $course_id, '_lp_faqs', true );
		$faqs_clean = array();
		if ( is_array( $faqs_meta ) ) {
			foreach ( $faqs_meta as $f ) {
				if ( is_array( $f ) && ! empty( $f[0] ) ) {
					$faqs_clean[] = array(
						'pregunta'  => (string) $f[0],
						'respuesta' => (string) ( $f[1] ?? '' ),
					);
				}
			}
		}

		$reqs = get_post_meta( $course_id, '_lp_requirements', true );
		$auds = get_post_meta( $course_id, '_lp_target_audiences', true );
		$keys = get_post_meta( $course_id, '_lp_key_features', true );

		return array(
			'course_id'      => $course_id,
			'status'         => $post->post_status,
			'status_label'   => 'publish' === $post->post_status ? 'Publicado' : ( 'draft' === $post->post_status ? 'Borrador' : ucfirst( $post->post_status ) ),
			'general'        => array(
				'nombre'                => $post->post_title,
				'descripcion'           => trim( wp_strip_all_tags( $post->post_content ) ),
				'descripcion_html'      => $post->post_content,
				'duracion'              => (string) get_post_meta( $course_id, '_lp_duration', true ),
				'nivel'                 => (string) get_post_meta( $course_id, '_lp_level', true ),
				'requisitos'            => is_array( $reqs ) ? array_values( $reqs ) : array(),
				'audiencia'             => is_array( $auds ) ? array_values( $auds ) : array(),
				'caracteristicas_clave' => is_array( $keys ) ? array_values( $keys ) : array(),
				'faqs'                  => $faqs_clean,
			),
			'sections'       => $sections,
			'total_sections' => count( $sections ),
			'total_lessons'  => $total_lessons,
			'total_quizzes'  => $total_quizzes,
			'builder_url'    => home_url( '/course-builder/courses/' . $course_id ),
			'wp_edit_url'    => admin_url( 'post.php?post=' . $course_id . '&action=edit' ),
		);
	}

	/**
	 * AJAX: Return existing course structure for the selector UI.
	 */
	public static function handle_load_structure() {
		if ( ! cap_ia_user_can_access() ) {
			wp_send_json_error( array( 'message' => 'No tienes permisos para consultar cursos.' ), 403 );
		}

		check_ajax_referer( 'cap_ia_ajax_nonce', 'nonce' );

		$course_id = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0;
		if ( $course_id <= 0 ) {
			wp_send_json_error( array( 'message' => 'Selecciona un curso válido.' ), 400 );
		}

		$snapshot = self::get_course_snapshot( $course_id );
		if ( is_wp_error( $snapshot ) ) {
			wp_send_json_error( array( 'message' => $snapshot->get_error_message() ), 404 );
		}

		wp_send_json_success( $snapshot );
	}

	/**
	 * AJAX: Propose an AI update (Before vs Proposal) without modifying LearnPress yet.
	 */
	public static function handle_propose_update() {
		if ( ! cap_ia_user_can_access() ) {
			wp_send_json_error( array( 'message' => 'No tienes permisos para actualizar cursos.' ), 403 );
		}

		check_ajax_referer( 'cap_ia_ajax_nonce', 'nonce' );

		$course_id   = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0;
		$target_type = isset( $_POST['target_type'] ) ? sanitize_key( wp_unslash( $_POST['target_type'] ) ) : 'course_info';
		$item_id     = isset( $_POST['item_id'] ) ? absint( $_POST['item_id'] ) : 0;
		$goal        = isset( $_POST['update_goal'] ) ? sanitize_textarea_field( wp_unslash( $_POST['update_goal'] ) ) : '';

		if ( ! in_array( $target_type, array( 'course_info', 'lesson', 'quiz', 'new_unit' ), true ) ) {
			wp_send_json_error( array( 'message' => 'Tipo de actualización no válido.' ), 400 );
		}

		$snapshot = self::get_course_snapshot( $course_id );
		if ( is_wp_error( $snapshot ) ) {
			wp_send_json_error( array( 'message' => $snapshot->get_error_message() ), 404 );
		}

		if ( '' === trim( $goal ) ) {
			$goal = 'Actualizar, modernizar y mejorar la claridad pedagógica y aplicabilidad práctica del contenido.';
		}

		$inst_ctx      = (string) Cap_IA_Settings::get( 'institutional_ctx' );
		$system_prompt = $inst_ctx . "\n\n" .
			"Actúas como editor académico senior asistiendo en la ACTUALIZACIÓN de un curso existente en LearnPress. " .
			"Devuelve EXCLUSIVAMENTE un objeto JSON válido en español (sin markdown).";

		$before      = array();
		$user_prompt = '';
		$course_name = $snapshot['general']['nombre'];

		if ( 'course_info' === $target_type ) {
			$before = array(
				'nombre'                => $snapshot['general']['nombre'],
				'descripcion'           => $snapshot['general']['descripcion'],
				'requisitos'            => $snapshot['general']['requisitos'],
				'audiencia'             => $snapshot['general']['audiencia'],
				'caracteristicas_clave' => $snapshot['general']['caracteristicas_clave'],
				'faqs'                  => $snapshot['general']['faqs'],
			);

			$user_prompt = "Actualiza y mejora la ficha general del curso existente '{$course_name}'.\n" .
				"Objetivo de actualización del especialista: {$goal}\n\n" .
				"CONTENIDO ACTUAL:\n" . wp_json_encode( $before, JSON_UNESCAPED_UNICODE ) . "\n\n" .
				"Devuelve EXACTAMENTE este JSON:\n" .
				"{\n" .
				"  \"resumen_cambios\": [\"Mejora 1 realizada\", \"Mejora 2 realizada\", \"Mejora 3 realizada\"],\n" .
				"  \"propuesta\": {\n" .
				"    \"nombre\": \"Título mejorado o conservado\",\n" .
				"    \"descripcion\": \"Descripción actualizada y clara (2-3 párrafos)\",\n" .
				"    \"requisitos\": [\"Requisito 1\", \"Requisito 2\"],\n" .
				"    \"audiencia\": [\"Perfil 1\", \"Perfil 2\"],\n" .
				"    \"caracteristicas_clave\": [\"Característica 1\", \"Característica 2\", \"Característica 3\"],\n" .
				"    \"faqs\": [{\"pregunta\": \"...\", \"respuesta\": \"...\"}]\n" .
				"  }\n" .
				"}";
		} elseif ( 'lesson' === $target_type ) {
			$found_lesson = self::find_lesson_in_snapshot( $snapshot, $item_id );
			if ( ! $found_lesson ) {
				wp_send_json_error( array( 'message' => 'Selecciona una lección válida de este curso.' ), 400 );
			}

			$dur_num = (int) preg_replace( '/[^0-9]/', '', (string) $found_lesson['duracion'] );
			if ( $dur_num <= 0 ) {
				$dur_num = 25;
			}

			$before = array(
				'id'           => $found_lesson['id'],
				'titulo'       => $found_lesson['titulo'],
				'duracion_min' => $dur_num,
				'contenido'    => $found_lesson['contenido'],
			);

			$user_prompt = "Actualiza y mejora esta lección perteneciente al curso '{$course_name}'.\n" .
				"Objetivo de actualización del especialista: {$goal}\n\n" .
				"LECCIÓN ACTUAL:\n" . wp_json_encode( $before, JSON_UNESCAPED_UNICODE ) . "\n\n" .
				"Devuelve EXACTAMENTE este JSON:\n" .
				"{\n" .
				"  \"resumen_cambios\": [\"Cambio 1\", \"Cambio 2\", \"Cambio 3\"],\n" .
				"  \"propuesta\": {\n" .
				"    \"titulo\": \"Título actualizado de la lección\",\n" .
				"    \"duracion_min\": {$dur_num},\n" .
				"    \"contenido\": \"Contenido educativo actualizado, claro y sustancial (mínimo 2-3 párrafos)\",\n" .
				"    \"actividad\": \"Actividad práctica concreta para aplicar la lección\"\n" .
				"  }\n" .
				"}";
		} elseif ( 'quiz' === $target_type ) {
			$found_quiz = self::find_quiz_in_snapshot( $snapshot, $item_id );
			if ( ! $found_quiz ) {
				wp_send_json_error( array( 'message' => 'Selecciona un cuestionario válido de este curso.' ), 400 );
			}

			$before = $found_quiz;

			$user_prompt = "Actualiza y mejora este cuestionario (evaluación) perteneciente al curso '{$course_name}'.\n" .
				"Objetivo de actualización del especialista: {$goal}\n\n" .
				"CUESTIONARIO ACTUAL:\n" . wp_json_encode( $before, JSON_UNESCAPED_UNICODE ) . "\n\n" .
				"REGLAS: Genera entre 3 y 5 preguntas de opción múltiple (4 opciones cada una, indice_correcta de 0 a 3) con retroalimentacion pedagógica detallada para cada pregunta.\n" .
				"Devuelve EXACTAMENTE este JSON:\n" .
				"{\n" .
				"  \"resumen_cambios\": [\"Cambio 1\", \"Cambio 2\", \"Cambio 3\"],\n" .
				"  \"propuesta\": {\n" .
				"    \"titulo\": \"Título actualizado del cuestionario\",\n" .
				"    \"instrucciones\": \"Instrucciones claras para el estudiante\",\n" .
				"    \"preguntas\": [\n" .
				"      {\n" .
				"        \"enunciado\": \"Pregunta clara\",\n" .
				"        \"opciones\": [\"Opción A\", \"Opción B\", \"Opción C\", \"Opción D\"],\n" .
				"        \"indice_correcta\": 0,\n" .
				"        \"retroalimentacion\": \"Explicación pedagógica de la respuesta correcta\"\n" .
				"      }\n" .
				"    ]\n" .
				"  }\n" .
				"}";
		} else {
			// new_unit: propose a brand-new updated unit to expand the existing course.
			$existing_titles = array_map(
				function ( $s ) {
					return $s['titulo'];
				},
				$snapshot['sections']
			);

			$before = array(
				'unidades_actuales' => $existing_titles,
				'total_unidades'    => count( $existing_titles ),
			);

			$next_num    = count( $existing_titles ) + 1;
			$user_prompt = "El curso existente '{$course_name}' tiene actualmente estas unidades:\n" .
				implode( "\n", array_map( function ( $t ) { return '- ' . $t; }, $existing_titles ) ) . "\n\n" .
				"Propón UNA NUEVA UNIDAD (Unidad {$next_num}) actualizada y complementaria (sin repetir temas existentes).\n" .
				"Indicación del especialista: {$goal}\n\n" .
				"Incluye 2 lecciones bien desarrolladas con actividad práctica y 1 evaluación con 3 preguntas de opción múltiple (4 opciones, indice_correcta 0-3, retroalimentacion).\n" .
				"Devuelve EXACTAMENTE este JSON:\n" .
				"{\n" .
				"  \"resumen_cambios\": [\"Por qué esta nueva unidad aporta valor\", \"Competencia nueva cubierta\"],\n" .
				"  \"propuesta\": {\n" .
				"    \"titulo\": \"Unidad {$next_num}: ...\",\n" .
				"    \"descripcion\": \"Descripción breve de la nueva unidad\",\n" .
				"    \"lecciones\": [\n" .
				"      {\"titulo\": \"...\", \"duracion_min\": 25, \"contenido\": \"...\", \"actividad\": \"...\"}\n" .
				"    ],\n" .
				"    \"evaluacion\": {\n" .
				"      \"titulo\": \"Evaluación de la Unidad {$next_num}\",\n" .
				"      \"instrucciones\": \"Instrucciones breves\",\n" .
				"      \"preguntas\": [\n" .
				"        {\"enunciado\": \"...\", \"opciones\": [\"A\",\"B\",\"C\",\"D\"], \"indice_correcta\": 0, \"retroalimentacion\": \"...\"}\n" .
				"      ]\n" .
				"    }\n" .
				"  }\n" .
				"}";
		}

		$system_prompt .= Cap_IA_Activity_Validator::prompt();
		$result = Cap_IA_Client::generate(
			$system_prompt,
			$user_prompt,
			array(
				'json_mode'  => true,
				'max_tokens' => 4500,
				'timeout'    => 90,
			)
		);

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}

		$parsed = self::decode_json( $result['content'] );
		if ( ! is_array( $parsed ) || empty( $parsed['propuesta'] ) ) {
			wp_send_json_error( array( 'message' => 'La IA devolvió una respuesta incompleta. Intenta nuevamente.' ), 500 );
		}

		wp_send_json_success(
			array(
				'target_type'     => $target_type,
				'course_id'       => $course_id,
				'item_id'         => $item_id,
				'before'          => $before,
				'resumen_cambios' => isset( $parsed['resumen_cambios'] ) && is_array( $parsed['resumen_cambios'] ) ? $parsed['resumen_cambios'] : array(),
				'propuesta'       => $parsed['propuesta'],
				'model'           => $result['model'],
				'elapsed_ms'      => $result['elapsed_ms'],
				'total_tokens'    => $result['total_tokens'],
			)
		);
	}

	/**
	 * AJAX: Apply a human-approved update natively into LearnPress.
	 */
	public static function handle_apply_update() {
		$request_started = microtime( true );
		if ( ! cap_ia_user_can_access() ) {
			wp_send_json_error( array( 'message' => 'No tienes permisos para aplicar cambios.' ), 403 );
		}

		check_ajax_referer( 'cap_ia_ajax_nonce', 'nonce' );

		$raw  = isset( $_POST['payload'] ) ? wp_unslash( $_POST['payload'] ) : '';
		$data = json_decode( $raw, true );

		if ( ! is_array( $data ) || empty( $data['course_id'] ) || empty( $data['target_type'] ) || empty( $data['propuesta'] ) || ! is_array( $data['propuesta'] ) ) {
			wp_send_json_error( array( 'message' => 'Datos de actualización incompletos.' ), 400 );
		}

		$course_id   = absint( $data['course_id'] );
		if ( 'approved' !== ( $data['approval'] ?? '' ) ) {
			wp_send_json_error( array( 'message' => 'Debes aprobar explícitamente la propuesta antes de aplicar cambios.' ), 400 );
		}
		if ( ! current_user_can( 'edit_post', $course_id ) ) {
			wp_send_json_error( array( 'message' => 'No tienes permisos para editar este curso.' ), 403 );
		}
		$target_type = sanitize_key( (string) $data['target_type'] );
		$item_id     = absint( $data['item_id'] ?? 0 );
		$propuesta   = $data['propuesta'];
		$metrics     = isset( $data['metrics'] ) && is_array( $data['metrics'] ) ? $data['metrics'] : array();

		$course_post = get_post( $course_id );
		if ( ! $course_post || 'lp_course' !== $course_post->post_type ) {
			wp_send_json_error( array( 'message' => 'Curso no encontrado en LearnPress.' ), 404 );
		}
		if ( in_array( $target_type, array( 'lesson', 'quiz' ), true ) ) {
			$snapshot = self::get_course_snapshot( $course_id );
			$belongs = ! is_wp_error( $snapshot ) && ( 'lesson' === $target_type ? self::find_lesson_in_snapshot( $snapshot, $item_id ) : self::find_quiz_in_snapshot( $snapshot, $item_id ) );
			if ( ! $belongs || ! current_user_can( 'edit_post', $item_id ) ) {
				wp_send_json_error( array( 'message' => 'El elemento no pertenece al curso o no tienes permisos para editarlo.' ), 403 );
			}
		}

		$summary_msg = '';
		$detail_note = '';
		$activity_lessons = 'lesson' === $target_type ? array( $propuesta ) : ( 'new_unit' === $target_type ? (array) ( $propuesta['lecciones'] ?? array() ) : array() );
		foreach ( $activity_lessons as $activity_lesson ) {
			$activity_error = Cap_IA_Activity_Validator::error( $activity_lesson['actividad'] ?? '' );
			if ( '' !== $activity_error ) {
				wp_send_json_error( array( 'message' => sanitize_text_field( $activity_lesson['titulo'] ?? 'Lección' ) . ': ' . $activity_error ), 400 );
			}
		}

		if ( 'course_info' === $target_type ) {
			$new_title = sanitize_text_field( (string) ( $propuesta['nombre'] ?? $course_post->post_title ) );
			$new_desc  = wp_kses_post( wpautop( (string) ( $propuesta['descripcion'] ?? '' ) ) );

			self::save_post_or_fail(
				array(
					'ID'           => $course_id,
					'post_title'   => '' !== trim( $new_title ) ? $new_title : $course_post->post_title,
					'post_content' => $new_desc,
				)
			);

			$reqs = self::sanitize_list( $propuesta['requisitos'] ?? array() );
			$auds = self::sanitize_list( $propuesta['audiencia'] ?? array() );
			$keys = self::sanitize_list( $propuesta['caracteristicas_clave'] ?? array() );

			update_post_meta( $course_id, '_lp_requirements', $reqs );
			update_post_meta( $course_id, '_lp_target_audiences', $auds );
			update_post_meta( $course_id, '_lp_key_features', $keys );

			$faqs_clean = array();
			if ( ! empty( $propuesta['faqs'] ) && is_array( $propuesta['faqs'] ) ) {
				foreach ( $propuesta['faqs'] as $f ) {
					if ( is_array( $f ) && ! empty( $f['pregunta'] ) ) {
						$faqs_clean[] = array(
							sanitize_text_field( (string) $f['pregunta'] ),
							sanitize_textarea_field( (string) ( $f['respuesta'] ?? '' ) ),
						);
					}
				}
			}
			update_post_meta( $course_id, '_lp_faqs', $faqs_clean );

			$summary_msg = 'Información general del curso actualizada correctamente en LearnPress (se conservó revisión previa en WordPress).';
			$detail_note = 'Actualización de ficha general';
		} elseif ( 'lesson' === $target_type ) {
			$lesson_post = get_post( $item_id );
			if ( ! $lesson_post || 'lp_lesson' !== $lesson_post->post_type ) {
				wp_send_json_error( array( 'message' => 'La lección indicada no existe.' ), 404 );
			}

			$l_title   = sanitize_text_field( (string) ( $propuesta['titulo'] ?? $lesson_post->post_title ) );
			$l_dur     = max( 5, absint( $propuesta['duracion_min'] ?? 25 ) );
			$l_html    = wp_kses_post( wpautop( trim( (string) ( $propuesta['contenido'] ?? '' ) ) ) );
			$actividad = trim( (string) ( $propuesta['actividad'] ?? '' ) );

			if ( '' !== $actividad ) {
				$l_html .= "\n\n<div class=\"cap-ia-lesson-activity\" style=\"background:#f5f6ff;border-left:4px solid #6366f1;padding:14px 18px;border-radius:8px;margin-top:20px;\">" .
					"<h4 style=\"margin-top:0;color:#4338ca;\">Actividad práctica</h4>" .
					wp_kses_post( wpautop( $actividad ) ) .
					'</div>';
			}

			self::save_post_or_fail(
				array(
					'ID'           => $item_id,
					'post_title'   => '' !== trim( $l_title ) ? $l_title : $lesson_post->post_title,
					'post_content' => $l_html,
				)
			);
			update_post_meta( $item_id, '_lp_duration', $l_dur . ' minute' );

			$summary_msg = sprintf( 'Lección "%s" (#%d) actualizada correctamente en LearnPress.', $l_title, $item_id );
			$detail_note = 'Actualización de lección #' . $item_id;
		} elseif ( 'quiz' === $target_type ) {
			$quiz_post = get_post( $item_id );
			if ( ! $quiz_post || 'lp_quiz' !== $quiz_post->post_type ) {
				wp_send_json_error( array( 'message' => 'El cuestionario indicado no existe.' ), 404 );
			}

			$q_title = sanitize_text_field( (string) ( $propuesta['titulo'] ?? $quiz_post->post_title ) );
			$q_intro = wp_kses_post( wpautop( (string) ( $propuesta['instrucciones'] ?? '' ) ) );

			self::save_post_or_fail(
				array(
					'ID'           => $item_id,
					'post_title'   => '' !== trim( $q_title ) ? $q_title : $quiz_post->post_title,
					'post_content' => $q_intro,
				)
			);

			global $wpdb;
			$tbl_quiz_questions = $wpdb->prefix . 'learnpress_quiz_questions';
			$tbl_q_answers      = $wpdb->prefix . 'learnpress_question_answers';
			$answer_cols        = $wpdb->get_col( "DESC {$tbl_q_answers}", 0 );
			if ( ! is_array( $answer_cols ) ) {
				$answer_cols = array();
			}

			// Detach old question links for this quiz (posts remain in WP as history) and attach updated questions.
			$wpdb->delete( $tbl_quiz_questions, array( 'quiz_id' => $item_id ), array( '%d' ) );

			$q_count   = 0;
			$preguntas = isset( $propuesta['preguntas'] ) && is_array( $propuesta['preguntas'] ) ? $propuesta['preguntas'] : array();

			foreach ( $preguntas as $p_idx => $preg ) {
				if ( ! is_array( $preg ) || empty( $preg['enunciado'] ) ) {
					continue;
				}
				$qid = wp_insert_post(
					array(
						'post_type'    => 'lp_question',
						'post_status'  => 'publish',
						'post_title'   => sanitize_text_field( (string) $preg['enunciado'] ),
						'post_content' => '',
						'post_author'  => get_current_user_id(),
					),
					true
				);
				if ( is_wp_error( $qid ) ) {
					continue;
				}

				update_post_meta( $qid, '_lp_type', 'single_choice' );
				update_post_meta( $qid, '_lp_mark', 1 );
				update_post_meta( $qid, '_lp_explanation', sanitize_textarea_field( (string) ( $preg['retroalimentacion'] ?? '' ) ) );

				$wpdb->insert(
					$tbl_quiz_questions,
					array(
						'quiz_id'        => $item_id,
						'question_id'    => $qid,
						'question_order' => $p_idx + 1,
					),
					array( '%d', '%d', '%d' )
				);

				$opciones      = isset( $preg['opciones'] ) && is_array( $preg['opciones'] ) ? $preg['opciones'] : array();
				$correct_index = isset( $preg['indice_correcta'] ) ? (int) $preg['indice_correcta'] : 0;

				foreach ( $opciones as $o_idx => $opt_text ) {
					$row = array(
						'question_id' => $qid,
						'title'       => sanitize_text_field( (string) $opt_text ),
						'value'       => 'opt_' . ( $o_idx + 1 ) . '_' . wp_generate_password( 6, false, false ),
						'order'       => $o_idx + 1,
						'is_true'     => ( $o_idx === $correct_index ) ? 'yes' : 'no',
					);
					if ( ! empty( $answer_cols ) ) {
						$row = array_intersect_key( $row, array_flip( $answer_cols ) );
					}
					$wpdb->insert( $tbl_q_answers, $row );
				}
				$q_count++;
			}

			$summary_msg = sprintf( 'Cuestionario "%s" actualizado con %d preguntas y retroalimentaciones en LearnPress.', $q_title, $q_count );
			$detail_note = 'Actualización de cuestionario #' . $item_id . ' (' . $q_count . ' preguntas)';
		} elseif ( 'new_unit' === $target_type ) {
			global $wpdb;
			$tbl_sections       = $wpdb->prefix . 'learnpress_sections';
			$tbl_section_items  = $wpdb->prefix . 'learnpress_section_items';
			$tbl_quiz_questions = $wpdb->prefix . 'learnpress_quiz_questions';
			$tbl_q_answers      = $wpdb->prefix . 'learnpress_question_answers';
			$answer_cols        = $wpdb->get_col( "DESC {$tbl_q_answers}", 0 );
			if ( ! is_array( $answer_cols ) ) {
				$answer_cols = array();
			}

			$max_order = (int) $wpdb->get_var(
				$wpdb->prepare( "SELECT COALESCE(MAX(section_order), 0) FROM {$tbl_sections} WHERE section_course_id = %d", $course_id )
			);

			$sec_title = sanitize_text_field( (string) ( $propuesta['titulo'] ?? 'Nueva Unidad' ) );
			$sec_desc  = sanitize_textarea_field( (string) ( $propuesta['descripcion'] ?? '' ) );

			$wpdb->insert(
				$tbl_sections,
				array(
					'section_name'        => $sec_title,
					'section_course_id'   => $course_id,
					'section_order'       => $max_order + 1,
					'section_description' => $sec_desc,
				),
				array( '%s', '%d', '%d', '%s' )
			);
			$section_id = (int) $wpdb->insert_id;
			$item_order = 1;
			$l_created  = 0;
			$q_created  = 0;

			if ( $section_id > 0 && ! empty( $propuesta['lecciones'] ) && is_array( $propuesta['lecciones'] ) ) {
				foreach ( $propuesta['lecciones'] as $lec ) {
					if ( ! is_array( $lec ) ) {
						continue;
					}
					$l_title = sanitize_text_field( (string) ( $lec['titulo'] ?? 'Lección' ) );
					$l_dur   = max( 5, absint( $lec['duracion_min'] ?? 25 ) );
					$l_html  = wp_kses_post( wpautop( trim( (string) ( $lec['contenido'] ?? '' ) ) ) );
					$act     = trim( (string) ( $lec['actividad'] ?? '' ) );
					if ( '' !== $act ) {
						$l_html .= "\n\n<div class=\"cap-ia-lesson-activity\" style=\"background:#f5f6ff;border-left:4px solid #6366f1;padding:14px 18px;border-radius:8px;margin-top:20px;\">" .
							"<h4 style=\"margin-top:0;color:#4338ca;\">Actividad práctica</h4>" .
							wp_kses_post( wpautop( $act ) ) .
							'</div>';
					}
					$lid = wp_insert_post(
						array(
							'post_type'    => 'lp_lesson',
							'post_status'  => 'publish',
							'post_title'   => $l_title,
							'post_content' => $l_html,
							'post_author'  => get_current_user_id(),
						),
						true
					);
					if ( ! is_wp_error( $lid ) ) {
						update_post_meta( $lid, '_lp_duration', $l_dur . ' minute' );
						update_post_meta( $lid, '_lp_preview', 'no' );
						$wpdb->insert(
							$tbl_section_items,
							array(
								'section_id' => $section_id,
								'item_id'    => $lid,
								'item_order' => $item_order++,
								'item_type'  => 'lp_lesson',
							),
							array( '%d', '%d', '%d', '%s' )
						);
						$l_created++;
					}
				}
			}

			if ( $section_id > 0 && ! empty( $propuesta['evaluacion'] ) && is_array( $propuesta['evaluacion'] ) && ! empty( $propuesta['evaluacion']['preguntas'] ) ) {
				$ev   = $propuesta['evaluacion'];
				$qzid = wp_insert_post(
					array(
						'post_type'    => 'lp_quiz',
						'post_status'  => 'publish',
						'post_title'   => sanitize_text_field( (string) ( $ev['titulo'] ?? ( 'Evaluación - ' . $sec_title ) ) ),
						'post_content' => wp_kses_post( wpautop( (string) ( $ev['instrucciones'] ?? '' ) ) ),
						'post_author'  => get_current_user_id(),
					),
					true
				);
				if ( ! is_wp_error( $qzid ) ) {
					update_post_meta( $qzid, '_lp_duration', '20 minute' );
					update_post_meta( $qzid, '_lp_passing_grade', 70 );
					update_post_meta( $qzid, '_lp_instant_check', 'yes' );
					update_post_meta( $qzid, '_lp_show_correct_review', 'yes' );
					update_post_meta( $qzid, '_lp_retake_count', -1 );

					$wpdb->insert(
						$tbl_section_items,
						array(
							'section_id' => $section_id,
							'item_id'    => $qzid,
							'item_order' => $item_order++,
							'item_type'  => 'lp_quiz',
						),
						array( '%d', '%d', '%d', '%s' )
					);
					$q_created++;

					foreach ( $ev['preguntas'] as $p_idx => $preg ) {
						if ( ! is_array( $preg ) || empty( $preg['enunciado'] ) ) {
							continue;
						}
						$qid = wp_insert_post(
							array(
								'post_type'    => 'lp_question',
								'post_status'  => 'publish',
								'post_title'   => sanitize_text_field( (string) $preg['enunciado'] ),
								'post_content' => '',
								'post_author'  => get_current_user_id(),
							),
							true
						);
						if ( is_wp_error( $qid ) ) {
							continue;
						}
						update_post_meta( $qid, '_lp_type', 'single_choice' );
						update_post_meta( $qid, '_lp_mark', 1 );
						update_post_meta( $qid, '_lp_explanation', sanitize_textarea_field( (string) ( $preg['retroalimentacion'] ?? '' ) ) );

						$wpdb->insert(
							$tbl_quiz_questions,
							array(
								'quiz_id'        => $qzid,
								'question_id'    => $qid,
								'question_order' => $p_idx + 1,
							),
							array( '%d', '%d', '%d' )
						);

						$opciones      = isset( $preg['opciones'] ) && is_array( $preg['opciones'] ) ? $preg['opciones'] : array();
						$correct_index = isset( $preg['indice_correcta'] ) ? (int) $preg['indice_correcta'] : 0;
						foreach ( $opciones as $o_idx => $opt_text ) {
							$row = array(
								'question_id' => $qid,
								'title'       => sanitize_text_field( (string) $opt_text ),
								'value'       => 'opt_' . ( $o_idx + 1 ) . '_' . wp_generate_password( 6, false, false ),
								'order'       => $o_idx + 1,
								'is_true'     => ( $o_idx === $correct_index ) ? 'yes' : 'no',
							);
							if ( ! empty( $answer_cols ) ) {
								$row = array_intersect_key( $row, array_flip( $answer_cols ) );
							}
							$wpdb->insert( $tbl_q_answers, $row );
						}
					}
				}
			}

			$summary_msg = sprintf( 'Nueva unidad "%s" agregada al curso (%d lecciones, %d cuestionario).', $sec_title, $l_created, $q_created );
			$detail_note = 'Nueva unidad agregada: ' . $sec_title;
		} else {
			wp_send_json_error( array( 'message' => 'Tipo de actualización no soportado.' ), 400 );
		}

		// Refresh LearnPress internal caches & log metric for thesis evaluation.
		clean_post_cache( $course_id );
		wp_update_post( array( 'ID' => $course_id ) );
		$total_seconds = Cap_IA_Metrics_Logger::completed_seconds( $metrics, $request_started );

		Cap_IA_Metrics_Logger::record(
			array(
				'mode'          => 'ia',
				'task_type'     => 'quiz' === $target_type ? 'actualizar_evaluacion' : 'actualizar_curso',
				'course_id'     => $course_id,
				'course_title'  => get_the_title( $course_id ),
				'detail'        => $detail_note,
				'total_seconds' => $total_seconds,
				'ai_ms'         => absint( $metrics['ai_generation_ms'] ?? 0 ),
				'tokens'        => absint( $metrics['total_tokens'] ?? 0 ),
				'regenerations' => absint( $metrics['regenerations'] ?? 0 ),
			)
		);

		wp_send_json_success(
			array(
				'course_id'          => $course_id,
				'total_seconds'      => $total_seconds,
				'course_title'       => get_the_title( $course_id ),
				'message'            => $summary_msg,
				'course_builder_url' => home_url( '/course-builder/courses/' . $course_id ),
				'wp_edit_url'        => admin_url( 'post.php?post=' . $course_id . '&action=edit' ),
			)
		);
	}

	private static function find_lesson_in_snapshot( $snapshot, $lesson_id ) {
		foreach ( $snapshot['sections'] as $sec ) {
			foreach ( $sec['lecciones'] as $l ) {
				if ( (int) $l['id'] === (int) $lesson_id ) {
					return $l;
				}
			}
		}
		return null;
	}

	private static function find_quiz_in_snapshot( $snapshot, $quiz_id ) {
		foreach ( $snapshot['sections'] as $sec ) {
			foreach ( $sec['cuestionarios'] as $q ) {
				if ( (int) $q['id'] === (int) $quiz_id ) {
					return $q;
				}
			}
		}
		return null;
	}

	private static function sanitize_list( $raw ) {
		if ( is_string( $raw ) ) {
			$raw = preg_split( '/\r\n|\r|\n/', $raw );
		}
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $v ) {
			$clean = trim( sanitize_text_field( (string) $v ) );
			if ( '' !== $clean ) {
				$out[] = $clean;
			}
		}
		return $out;
	}

	private static function decode_json( $raw ) {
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
