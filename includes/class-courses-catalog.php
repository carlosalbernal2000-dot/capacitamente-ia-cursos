<?php
/**
 * Courses Catalog Backend for the "Ver Cursos" Submodule.
 * Fetches real LearnPress courses in batched SQL queries (cover, categories, level,
 * duration, modules/sections, lessons, quizzes, enrolled students, price, status),
 * supports live status toggling (Publicado / Borrador), AJAX refresh, and CSV export.
 */

defined( 'ABSPATH' ) || exit;

class Cap_IA_Courses_Catalog {

	/**
	 * Register AJAX and admin-post hooks.
	 */
	public static function init() {
		add_action( 'wp_ajax_cap_ia_list_courses', array( __CLASS__, 'handle_ajax_list' ) );
		add_action( 'wp_ajax_cap_ia_toggle_course_status', array( __CLASS__, 'handle_ajax_toggle_status' ) );
		add_action( 'wp_ajax_cap_ia_delete_courses', array( __CLASS__, 'handle_ajax_delete_courses' ) );
		add_action( 'admin_post_cap_ia_export_courses_csv', array( __CLASS__, 'handle_export_csv' ) );
	}

	/**
	 * Retrieve all LearnPress courses with aggregated metadata and summary KPIs.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_catalog_payload() {
		$posts = get_posts(
			array(
				'post_type'      => 'lp_course',
				'post_status'    => array( 'publish', 'draft', 'pending', 'private' ),
				'posts_per_page' => -1,
				'orderby'        => 'modified',
				'order'          => 'DESC',
			)
		);

		$course_ids = array();
		foreach ( $posts as $p ) {
			$course_ids[] = (int) $p->ID;
		}

		$sections_map = array();
		$lessons_map  = array();
		$quizzes_map  = array();
		$students_map = array();

		if ( ! empty( $course_ids ) ) {
			global $wpdb;
			$ids_sql = implode( ',', array_map( 'absint', $course_ids ) );

			$tbl_sections      = $wpdb->prefix . 'learnpress_sections';
			$tbl_section_items = $wpdb->prefix . 'learnpress_section_items';
			$tbl_user_items    = $wpdb->prefix . 'learnpress_user_items';

			// Sections (modules) count per course.
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $tbl_sections ) ) === $tbl_sections ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$sec_rows = $wpdb->get_results(
					"SELECT section_course_id AS course_id, COUNT(*) AS cnt
					 FROM {$tbl_sections}
					 WHERE section_course_id IN ({$ids_sql})
					 GROUP BY section_course_id",
					ARRAY_A
				);
				if ( is_array( $sec_rows ) ) {
					foreach ( $sec_rows as $row ) {
						$sections_map[ (int) $row['course_id'] ] = (int) $row['cnt'];
					}
				}

				// Lessons and quizzes count per course.
				if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $tbl_section_items ) ) === $tbl_section_items ) {
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$item_rows = $wpdb->get_results(
						"SELECT s.section_course_id AS course_id, si.item_type, COUNT(*) AS cnt
						 FROM {$tbl_section_items} si
						 INNER JOIN {$tbl_sections} s ON s.section_id = si.section_id
						 WHERE s.section_course_id IN ({$ids_sql})
						 GROUP BY s.section_course_id, si.item_type",
						ARRAY_A
					);
					if ( is_array( $item_rows ) ) {
						foreach ( $item_rows as $row ) {
							$cid = (int) $row['course_id'];
							if ( 'lp_lesson' === $row['item_type'] ) {
								$lessons_map[ $cid ] = (int) $row['cnt'];
							} elseif ( 'lp_quiz' === $row['item_type'] ) {
								$quizzes_map[ $cid ] = (int) $row['cnt'];
							}
						}
					}
				}
			}

			// Enrolled students count per course from learnpress_user_items.
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $tbl_user_items ) ) === $tbl_user_items ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$stu_rows = $wpdb->get_results(
					"SELECT item_id AS course_id, COUNT(DISTINCT user_id) AS cnt
					 FROM {$tbl_user_items}
					 WHERE item_type = 'lp_course'
					   AND item_id IN ({$ids_sql})
					   AND status IN ('enrolled', 'finished', 'in-progress', 'passed', 'failed')
					 GROUP BY item_id",
					ARRAY_A
				);
				if ( is_array( $stu_rows ) ) {
					foreach ( $stu_rows as $row ) {
						$students_map[ (int) $row['course_id'] ] = (int) $row['cnt'];
					}
				}
			}
		}

		$courses        = array();
		$published_cnt  = 0;
		$draft_cnt      = 0;
		$total_students = 0;
		$categories_set = array();

		foreach ( $posts as $p ) {
			$cid = (int) $p->ID;

			// Categories.
			$cat_names = array();
			$cat_ids   = array();
			if ( taxonomy_exists( 'course_category' ) ) {
				$terms = get_the_terms( $cid, 'course_category' );
				if ( is_array( $terms ) ) {
					foreach ( $terms as $term ) {
						$cat_names[]                  = $term->name;
						$cat_ids[]                    = (int) $term->term_id;
						$categories_set[ $term->name ] = $term->name;
					}
				}
			}

			// Level.
			$raw_level = strtolower( trim( (string) get_post_meta( $cid, '_lp_level', true ) ) );
			$level_info = self::format_level( $raw_level );

			// Duration.
			$raw_duration   = trim( (string) get_post_meta( $cid, '_lp_duration', true ) );
			$duration_label = self::format_duration( $raw_duration );

			// Price.
			$price_label = self::format_price( $cid );

			// Thumbnail.
			$thumb_url = get_the_post_thumbnail_url( $cid, 'medium_large' );
			if ( ! $thumb_url ) {
				$thumb_url = '';
			}

			// Counts.
			$modules_cnt = isset( $sections_map[ $cid ] ) ? $sections_map[ $cid ] : 0;
			$lessons_cnt = isset( $lessons_map[ $cid ] ) ? $lessons_map[ $cid ] : 0;
			$quizzes_cnt = isset( $quizzes_map[ $cid ] ) ? $quizzes_map[ $cid ] : 0;
			$real_stu    = isset( $students_map[ $cid ] ) ? $students_map[ $cid ] : 0;
			$fake_stu    = absint( get_post_meta( $cid, '_lp_students', true ) );
			$stu_cnt     = $real_stu + $fake_stu;

			$status = (string) $p->post_status;
			if ( 'publish' === $status ) {
				$published_cnt++;
			} else {
				$draft_cnt++;
			}
			$total_students += $stu_cnt;

			$author_name = get_the_author_meta( 'display_name', (int) $p->post_author );
			if ( '' === trim( (string) $author_name ) ) {
				$author_name = 'Fundación Capacitamente';
			}

			$excerpt = wp_strip_all_tags( (string) $p->post_excerpt );
			if ( '' === trim( $excerpt ) ) {
				$excerpt = wp_trim_words( wp_strip_all_tags( (string) $p->post_content ), 24, '…' );
			}

			$view_url = 'publish' === $status ? get_permalink( $cid ) : get_preview_post_link( $cid );
			if ( ! $view_url ) {
				$view_url = get_permalink( $cid );
			}

			$schedule_info = class_exists( 'Cap_IA_Course_Schedule' )
				? Cap_IA_Course_Schedule::get_schedule_info( $cid )
				: array( 'state' => 'always', 'label' => '' );

			$courses[] = array(
				'id'             => $cid,
				'title'          => html_entity_decode( get_the_title( $cid ), ENT_QUOTES, 'UTF-8' ),
				'excerpt'        => $excerpt,
				'thumbnail'      => (string) $thumb_url,
				'categories'     => $cat_names,
				'category_text'  => ! empty( $cat_names ) ? implode( ', ', $cat_names ) : 'Sin categoría',
				'author'         => (string) $author_name,
				'level_key'      => $level_info['key'],
				'level_label'    => $level_info['label'],
				'duration'       => $duration_label,
				'price'          => $price_label,
				'is_free'        => 'Gratis' === $price_label,
				'modules'        => $modules_cnt,
				'lessons'        => $lessons_cnt,
				'quizzes'        => $quizzes_cnt,
				'students'       => $stu_cnt,
				'status'         => $status,
				'status_label'   => self::format_status_label( $status ),
				'schedule_state' => (string) $schedule_info['state'],
				'schedule_label' => (string) $schedule_info['label'],
				'is_cascade'     => '1' === (string) get_post_meta( $cid, '_cap_ia_cascade_enabled', true ),
				'is_sequential'  => '1' === (string) get_post_meta( $cid, '_cap_ia_sequential', true ),
				'can_edit'       => current_user_can( 'edit_post', $cid ),
				'can_delete'     => current_user_can( 'delete_post', $cid ),
				'modified_ts'    => (int) strtotime( (string) $p->post_modified ),
				'modified_label' => mysql2date( 'd/m/Y H:i', (string) $p->post_modified ),
				'view_url'       => (string) $view_url,
				'update_ia_url'  => admin_url( 'admin.php?page=' . CAP_IA_MENU_SLUG . '&tab=actualizar&course_id=' . $cid ),
				'resources_url'  => admin_url( 'admin.php?page=' . CAP_IA_MENU_SLUG . '&tab=recursos&course_id=' . $cid ),
				'edit_lp_url'    => (string) get_edit_post_link( $cid, 'raw' ),
				'builder_url'    => home_url( '/course-builder/courses/' . $cid ),
			);
		}

		$categories_list = array_values( $categories_set );
		sort( $categories_list, SORT_NATURAL | SORT_FLAG_CASE );

		return array(
			'courses'    => $courses,
			'categories' => $categories_list,
			'summary'    => array(
				'total'     => count( $courses ),
				'published' => $published_cnt,
				'drafts'    => $draft_cnt,
				'students'  => $total_students,
			),
		);
	}

	/**
	 * Normalize LearnPress level meta into key + Spanish label.
	 *
	 * @param string $raw Raw meta value.
	 * @return array{key: string, label: string}
	 */
	private static function format_level( $raw ) {
		switch ( $raw ) {
			case 'beginner':
				return array(
					'key'   => 'beginner',
					'label' => 'Básico',
				);
			case 'intermediate':
				return array(
					'key'   => 'intermediate',
					'label' => 'Intermedio',
				);
			case 'expert':
			case 'advanced':
				return array(
					'key'   => 'expert',
					'label' => 'Avanzado',
				);
			default:
				return array(
					'key'   => 'all',
					'label' => 'Todos los niveles',
				);
		}
	}

	/**
	 * Format LearnPress _lp_duration (e.g. "10 hour", "0 minute") into readable Spanish.
	 *
	 * @param string $raw Raw duration string.
	 * @return string
	 */
	private static function format_duration( $raw ) {
		if ( '' === $raw ) {
			return 'De por vida';
		}

		$parts = preg_split( '/\s+/', $raw );
		$num   = isset( $parts[0] ) ? (int) $parts[0] : 0;
		$unit  = isset( $parts[1] ) ? strtolower( (string) $parts[1] ) : '';

		if ( $num <= 0 ) {
			return 'De por vida';
		}

		$units = array(
			'minute'  => 1 === $num ? 'minuto' : 'minutos',
			'minutes' => 1 === $num ? 'minuto' : 'minutos',
			'hour'    => 1 === $num ? 'hora' : 'horas',
			'hours'   => 1 === $num ? 'hora' : 'horas',
			'day'     => 1 === $num ? 'día' : 'días',
			'days'    => 1 === $num ? 'día' : 'días',
			'week'    => 1 === $num ? 'semana' : 'semanas',
			'weeks'   => 1 === $num ? 'semana' : 'semanas',
		);

		$unit_label = isset( $units[ $unit ] ) ? $units[ $unit ] : $unit;
		return trim( $num . ' ' . $unit_label );
	}

	/**
	 * Format course price from LearnPress meta.
	 *
	 * @param int $course_id Course post ID.
	 * @return string
	 */
	private static function format_price( $course_id ) {
		$sale = get_post_meta( $course_id, '_lp_sale_price', true );
		$reg  = get_post_meta( $course_id, '_lp_regular_price', true );
		$old  = get_post_meta( $course_id, '_lp_price', true );

		$val = 0.0;
		if ( '' !== $sale && is_numeric( $sale ) && (float) $sale > 0 ) {
			$val = (float) $sale;
		} elseif ( '' !== $reg && is_numeric( $reg ) && (float) $reg > 0 ) {
			$val = (float) $reg;
		} elseif ( '' !== $old && is_numeric( $old ) && (float) $old > 0 ) {
			$val = (float) $old;
		}

		if ( $val <= 0 ) {
			return 'Gratis';
		}

		return '$' . number_format( $val, 2, '.', ',' );
	}

	/**
	 * Map WordPress post status to Spanish label.
	 *
	 * @param string $status Post status.
	 * @return string
	 */
	private static function format_status_label( $status ) {
		switch ( $status ) {
			case 'publish':
				return 'Publicado';
			case 'draft':
				return 'Borrador';
			case 'pending':
				return 'Pendiente';
			case 'private':
				return 'Privado';
			default:
				return ucfirst( $status );
		}
	}

	/**
	 * AJAX: Return refreshed catalog JSON.
	 */
	public static function handle_ajax_list() {
		if ( ! cap_ia_user_can_access() ) {
			wp_send_json_error( array( 'message' => 'No tienes permisos para ver el catálogo de cursos.' ), 403 );
		}

		check_ajax_referer( 'cap_ia_ajax_nonce', 'nonce' );

		wp_send_json_success( self::get_catalog_payload() );
	}

	/**
	 * AJAX: Toggle course status between publish and draft.
	 */
	public static function handle_ajax_toggle_status() {
		if ( ! cap_ia_user_can_access() ) {
			wp_send_json_error( array( 'message' => 'No tienes permisos para cambiar el estado del curso.' ), 403 );
		}

		check_ajax_referer( 'cap_ia_ajax_nonce', 'nonce' );

		$course_id  = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0;
		$new_status = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : '';

		if ( $course_id <= 0 || 'lp_course' !== get_post_type( $course_id ) ) {
			wp_send_json_error( array( 'message' => 'Curso no válido.' ), 404 );
		}

		if ( ! current_user_can( 'edit_post', $course_id ) ) {
			wp_send_json_error( array( 'message' => 'No tienes permisos para editar este curso.' ), 403 );
		}

		if ( ! in_array( $new_status, array( 'publish', 'draft' ), true ) ) {
			wp_send_json_error( array( 'message' => 'Estado no permitido.' ), 400 );
		}

		$updated = wp_update_post(
			array(
				'ID'          => $course_id,
				'post_status' => $new_status,
			),
			true
		);

		if ( is_wp_error( $updated ) ) {
			wp_send_json_error( array( 'message' => $updated->get_error_message() ), 500 );
		}

		$view_url = 'publish' === $new_status ? get_permalink( $course_id ) : get_preview_post_link( $course_id );

		wp_send_json_success(
			array(
				'course_id'    => $course_id,
				'status'       => $new_status,
				'status_label' => self::format_status_label( $new_status ),
				'view_url'     => (string) $view_url,
				'message'      => 'publish' === $new_status
					? 'Curso publicado correctamente.'
					: 'Curso pasado a borrador correctamente.',
			)
		);
	}

	/**
	 * AJAX: Delete (trash or permanently remove) one or multiple selected LearnPress courses.
	 */
	public static function handle_ajax_delete_courses() {
		if ( ! cap_ia_user_can_access() ) {
			wp_send_json_error( array( 'message' => 'No tienes permisos para eliminar cursos.' ), 403 );
		}

		check_ajax_referer( 'cap_ia_ajax_nonce', 'nonce' );

		$raw_ids   = isset( $_POST['course_ids'] ) ? sanitize_text_field( wp_unslash( $_POST['course_ids'] ) ) : '';
		$permanent = ! empty( $_POST['permanent'] );

		$ids = array_values(
			array_unique(
				array_filter(
					array_map( 'absint', explode( ',', $raw_ids ) )
				)
			)
		);

		if ( empty( $ids ) ) {
			wp_send_json_error( array( 'message' => 'No seleccionaste ningún curso para eliminar.' ), 400 );
		}

		global $wpdb;
		$tbl_sections      = $wpdb->prefix . 'learnpress_sections';
		$tbl_section_items = $wpdb->prefix . 'learnpress_section_items';
		$has_sections_tbl  = ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $tbl_sections ) ) === $tbl_sections );
		$has_items_tbl     = ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $tbl_section_items ) ) === $tbl_section_items );

		$deleted_ids = array();
		$failed_cnt  = 0;

		foreach ( $ids as $cid ) {
			if ( 'lp_course' !== get_post_type( $cid ) || ! current_user_can( 'delete_post', $cid ) ) {
				$failed_cnt++;
				continue;
			}

			if ( $permanent ) {
				if ( $has_sections_tbl ) {
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$sec_ids = $wpdb->get_col(
						$wpdb->prepare(
							"SELECT section_id FROM {$tbl_sections} WHERE section_course_id = %d",
							$cid
						)
					);
					if ( ! empty( $sec_ids ) ) {
						$sec_sql = implode( ',', array_map( 'absint', $sec_ids ) );
						if ( $has_items_tbl ) {
							// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
							$wpdb->query( "DELETE FROM {$tbl_section_items} WHERE section_id IN ({$sec_sql})" );
						}
						// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						$wpdb->query( "DELETE FROM {$tbl_sections} WHERE section_id IN ({$sec_sql})" );
					}
				}
				$res = wp_delete_post( $cid, true );
			} else {
				$res = wp_trash_post( $cid );
			}

			if ( $res ) {
				$deleted_ids[] = $cid;
			} else {
				$failed_cnt++;
			}
		}

		if ( empty( $deleted_ids ) ) {
			wp_send_json_error( array( 'message' => 'No se pudo eliminar ningún curso (verifica tus permisos).' ), 403 );
		}

		$cnt = count( $deleted_ids );
		$msg = $permanent
			? ( 1 === $cnt ? '1 curso eliminado permanentemente.' : sprintf( '%d cursos eliminados permanentemente.', $cnt ) )
			: ( 1 === $cnt ? '1 curso enviado a la papelera y retirado del sitio.' : sprintf( '%d cursos enviados a la papelera y retirados del sitio.', $cnt ) );

		wp_send_json_success(
			array(
				'deleted_ids' => $deleted_ids,
				'failed'      => $failed_cnt,
				'permanent'   => $permanent,
				'message'     => $msg,
			)
		);
	}

	/**
	 * Admin-Post: Export full LearnPress courses catalog as UTF-8 BOM CSV.
	 */
	public static function handle_export_csv() {
		if ( ! cap_ia_user_can_access() ) {
			wp_die( esc_html__( 'No tienes permisos para exportar el catálogo.', 'capacitamente-ia-cursos' ) );
		}

		check_admin_referer( 'cap_ia_export_courses_csv' );

		$payload = self::get_catalog_payload();
		$courses = isset( $payload['courses'] ) ? $payload['courses'] : array();

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=capacitamente-cursos-' . gmdate( 'Y-m-d' ) . '.csv' );

		$out = fopen( 'php://output', 'w' );
		if ( false === $out ) {
			exit;
		}

		// UTF-8 BOM for clean accents in Excel.
		fwrite( $out, "\xEF\xBB\xBF" );

		fputcsv(
			$out,
			array(
				'ID',
				'Curso',
				'Categorías',
				'Autor',
				'Nivel',
				'Duración',
				'Precio',
				'Módulos',
				'Lecciones',
				'Cuestionarios',
				'Estudiantes',
				'Estado',
				'Última actualización',
				'URL',
			)
		);

		foreach ( $courses as $c ) {
			fputcsv(
				$out,
				array(
					$c['id'],
					$c['title'],
					$c['category_text'],
					$c['author'],
					$c['level_label'],
					$c['duration'],
					$c['price'],
					$c['modules'],
					$c['lessons'],
					$c['quizzes'],
					$c['students'],
					$c['status_label'],
					$c['modified_label'],
					$c['view_url'],
				)
			);
		}

		fclose( $out );
		exit;
	}
}
