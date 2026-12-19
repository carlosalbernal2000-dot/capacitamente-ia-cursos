<?php
/**
 * Interactive Cascade Lesson Player & Mandatory Sequential Curriculum Lock for LearnPress 4.5+.
 *
 * Responsibilities:
 * 1. Renders structured didactic HTML for Course Presentation (Módulo 0) and Cascade Lessons
 *    (Introducción -> 1.1 -> 1.2 -> 1.3 -> Actividad práctica).
 * 2. Enqueues frontend cascade player CSS/JS on LearnPress course & lesson pages.
 * 3. Enforces mandatory sequential progression between lessons & modules (server-side guard + UI lock)
 *    with an optional admin preview toggle so administrators can test student locks or browse freely.
 * 4. Persists per-lesson cascade step reading progress in user_meta via AJAX.
 */

defined( 'ABSPATH' ) || exit;

class Cap_IA_Course_Player {

	const META_SEQUENTIAL = '_cap_ia_sequential';
	const META_CASCADE    = '_cap_ia_cascade_enabled';
	const ADMIN_COOKIE    = 'cap_ia_admin_preview_unlock';

	/**
	 * Register frontend hooks and AJAX endpoints.
	 */
	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'prevent_course_page_caching' ), 1 );
		add_filter( 'swcfpc_cache_current_page', array( __CLASS__, 'filter_disable_spc_cache' ), 99 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ), 40 );
		add_action( 'template_redirect', array( __CLASS__, 'enforce_sequential_access' ), 30 );
		add_filter( 'the_content', array( __CLASS__, 'enhance_course_overview' ), 20 );
		add_action( 'wp_ajax_cap_ia_save_cascade_step', array( __CLASS__, 'handle_save_step' ) );
	}

	/**
	 * Check whether the current request is a dynamic LearnPress / account page that must NEVER be edge-cached
	 * (prevents Cloudflare / Super Page Cache from serving stale anonymous nonces to logged-in students).
	 *
	 * @return bool
	 */
	private static function is_dynamic_learning_request() {
		if ( is_admin() ) {
			return false;
		}
		if ( is_singular( array( 'lp_course', 'lp_lesson', 'lp_quiz' ) ) ) {
			return true;
		}
		if ( is_page( array( 'mi-cuenta', 'perfil', 'lp-profile' ) ) ) {
			return true;
		}
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? strtolower( (string) $_SERVER['REQUEST_URI'] ) : '';
		if ( false !== strpos( $uri, '/courses/' ) || false !== strpos( $uri, '/mi-cuenta' ) || false !== strpos( $uri, '/lp-profile' ) || false !== strpos( $uri, '/lp-ajax-handle' ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Send strict no-cache headers and set DONOTCACHEPAGE on LearnPress courses/lessons and account pages.
	 */
	public static function prevent_course_page_caching() {
		if ( ! self::is_dynamic_learning_request() ) {
			return;
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		if ( ! defined( 'LSCACHE_NO_CACHE' ) ) {
			define( 'LSCACHE_NO_CACHE', true );
		}
		if ( ! headers_sent() ) {
			nocache_headers();
			header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, s-maxage=0' );
			header( 'X-WP-CF-Super-Cache: no-cache' );
		}
	}

	/**
	 * Tell Super Page Cache plugin explicitly not to cache LearnPress courses/lessons or logged-in pages.
	 *
	 * @param bool $cacheable Whether SPC may cache the page.
	 * @return bool
	 */
	public static function filter_disable_spc_cache( $cacheable ) {
		if ( is_user_logged_in() || self::is_dynamic_learning_request() ) {
			return false;
		}
		return $cacheable;
	}

	/**
	 * Determine whether sequential progression is enabled on a course.
	 *
	 * @param int $course_id Course post ID.
	 * @return bool
	 */
	public static function is_sequential_enabled( $course_id ) {
		$val = get_post_meta( absint( $course_id ), self::META_SEQUENTIAL, true );
		return '1' === (string) $val || 1 === $val || true === $val;
	}

	/**
	 * Check whether the current user is an admin who explicitly toggled free admin preview.
	 *
	 * @return bool
	 */
	private static function is_admin_unlocked() {
		return current_user_can( 'manage_options' )
			&& isset( $_COOKIE[ self::ADMIN_COOKIE ] )
			&& '1' === (string) $_COOKIE[ self::ADMIN_COOKIE ];
	}

	/**
	 * Resolve the current course ID and optional active item ID on LearnPress singular course pages.
	 *
	 * @return array{course_id: int, item_id: int}
	 */
	private static function detect_current_context() {
		$course_id = 0;
		$item_id   = 0;

		if ( is_singular( 'lp_course' ) ) {
			$course_id = absint( get_queried_object_id() );
		}

		if ( class_exists( 'LP_Global' ) ) {
			if ( method_exists( 'LP_Global', 'course' ) ) {
				$lp_course = LP_Global::course();
				if ( is_object( $lp_course ) && method_exists( $lp_course, 'get_id' ) && $lp_course->get_id() ) {
					$course_id = absint( $lp_course->get_id() );
				}
			}
			if ( method_exists( 'LP_Global', 'course_item' ) ) {
				$lp_item = LP_Global::course_item();
				if ( is_object( $lp_item ) && method_exists( $lp_item, 'get_id' ) && $lp_item->get_id() ) {
					$item_id = absint( $lp_item->get_id() );
				}
			}
		}

		return array(
			'course_id' => $course_id,
			'item_id'   => $item_id,
		);
	}

	/**
	 * Build the ordered curriculum items with server-verified completion & sequential unlock status.
	 *
	 * @param int $course_id Course ID.
	 * @param int $user_id   User ID (0 for guest).
	 * @return array{items: array<int, array<string, mixed>>, enrolled: bool, next_unlocked: array<string, mixed>|null}
	 */
	public static function get_curriculum_progress( $course_id, $user_id ) {
		global $wpdb;

		$course_id = absint( $course_id );
		$user_id   = absint( $user_id );

		$tbl_sections = $wpdb->prefix . 'learnpress_sections';
		$tbl_items    = $wpdb->prefix . 'learnpress_section_items';
		$tbl_ui       = $wpdb->prefix . 'learnpress_user_items';

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT s.section_id, s.section_name, s.section_order,
				        si.item_id, si.item_type, si.item_order,
				        p.post_title
				 FROM {$tbl_sections} s
				 INNER JOIN {$tbl_items} si ON si.section_id = s.section_id
				 INNER JOIN {$wpdb->posts} p ON p.ID = si.item_id AND p.post_status = 'publish'
				 WHERE s.section_course_id = %d
				 ORDER BY s.section_order ASC, si.item_order ASC, si.section_item_id ASC",
				$course_id
			),
			ARRAY_A
		);

		if ( empty( $rows ) ) {
			return array(
				'items'         => array(),
				'enrolled'      => false,
				'next_unlocked' => null,
			);
		}

		$enrolled      = false;
		$completed_map = array();

		if ( $user_id > 0 ) {
			$course_ui = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT user_item_id, status
					 FROM {$tbl_ui}
					 WHERE user_id = %d AND item_id = %d AND item_type = 'lp_course'
					 ORDER BY user_item_id DESC
					 LIMIT 1",
					$user_id,
					$course_id
				),
				ARRAY_A
			);

			if ( is_array( $course_ui ) && ! empty( $course_ui['user_item_id'] ) ) {
				$enrolled       = true;
				$course_ui_id   = absint( $course_ui['user_item_id'] );
				$item_statuses  = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT item_id, item_type, status, graduation
						 FROM {$tbl_ui}
						 WHERE user_id = %d AND ref_id = %d AND (parent_id = %d OR parent_id = 0)",
						$user_id,
						$course_id,
						$course_ui_id
					),
					ARRAY_A
				);

				if ( is_array( $item_statuses ) ) {
					foreach ( $item_statuses as $st ) {
						$iid    = absint( $st['item_id'] );
						$itype  = (string) ( $st['item_type'] ?? '' );
						$status = strtolower( (string) ( $st['status'] ?? '' ) );
						$grad   = strtolower( (string) ( $st['graduation'] ?? '' ) );
						if ( 'lp_quiz' === $itype ) {
							// Quizzes MUST be passed (not merely completed/failed) to unlock the next module!
							if ( 'passed' === $grad ) {
								$completed_map[ $iid ] = true;
							}
						} elseif ( 'completed' === $status || 'passed' === $grad || 'finished' === $status ) {
							$completed_map[ $iid ] = true;
						}
					}
				}
			}
		}

		$lp_course = ( function_exists( 'learn_press_get_course' ) ) ? learn_press_get_course( $course_id ) : null;

		$items            = array();
		$all_prev_done    = true;
		$next_unlocked    = null;
		$section_index    = 0;
		$seen_sections    = array();

		foreach ( $rows as $row ) {
			$sid = absint( $row['section_id'] );
			if ( ! isset( $seen_sections[ $sid ] ) ) {
				$section_index++;
				$seen_sections[ $sid ] = $section_index;
			}

			$iid       = absint( $row['item_id'] );
			$itype     = (string) $row['item_type'];
			$completed = ! empty( $completed_map[ $iid ] );
			$unlocked  = $all_prev_done;

			$item_url = '';
			if ( is_object( $lp_course ) && method_exists( $lp_course, 'get_item_link' ) ) {
				$item_url = (string) $lp_course->get_item_link( $iid );
			}
			if ( '' === $item_url ) {
				$item_url = (string) get_permalink( $iid );
			}

			$entry = array(
				'id'            => $iid,
				'type'          => $itype,
				'title'         => (string) $row['post_title'],
				'section_id'    => $sid,
				'section_index' => $seen_sections[ $sid ],
				'section_title' => (string) $row['section_name'],
				'completed'     => $completed,
				'unlocked'      => $unlocked,
				'url'           => $item_url,
			);

			if ( null === $next_unlocked && $unlocked && ! $completed ) {
				$next_unlocked = $entry;
			}

			if ( ! $completed ) {
				$all_prev_done = false;
			}

			$items[] = $entry;
		}

		if ( null === $next_unlocked && ! empty( $items ) ) {
			$next_unlocked = $items[ count( $items ) - 1 ];
		}

		return array(
			'items'         => $items,
			'enrolled'      => $enrolled,
			'next_unlocked' => $next_unlocked,
		);
	}

	/**
	 * Server-side guard: prevent students from bypassing sequential progression by pasting a locked item URL.
	 */
	public static function enforce_sequential_access() {
		if ( is_admin() || ! is_singular( 'lp_course' ) || ! is_user_logged_in() ) {
			return;
		}

		$ctx = self::detect_current_context();
		if ( $ctx['course_id'] <= 0 || $ctx['item_id'] <= 0 ) {
			return;
		}

		if ( ! self::is_sequential_enabled( $ctx['course_id'] ) ) {
			return;
		}

		if ( self::is_admin_unlocked() ) {
			return;
		}

		$progress = self::get_curriculum_progress( $ctx['course_id'], get_current_user_id() );
		if ( empty( $progress['items'] ) ) {
			return;
		}

		$target_entry = null;
		$prev_entry   = null;
		foreach ( $progress['items'] as $idx => $item ) {
			if ( (int) $item['id'] === $ctx['item_id'] ) {
				$target_entry = $item;
				if ( $idx > 0 ) {
					$prev_entry = $progress['items'][ $idx - 1 ];
				}
				break;
			}
		}

		if ( null === $target_entry || ! empty( $target_entry['unlocked'] ) ) {
			return;
		}

		$redirect_target = $progress['next_unlocked'];
		if ( ! is_array( $redirect_target ) || empty( $redirect_target['url'] ) ) {
			return;
		}

		$redirect_url = add_query_arg(
			array(
				'cap_locked' => '1',
				'cap_need'   => $prev_entry ? absint( $prev_entry['id'] ) : absint( $redirect_target['id'] ),
			),
			$redirect_target['url']
		);

		wp_safe_redirect( $redirect_url );
		exit;
	}

	/**
	 * Check whether the logged-in user has finished/passed this course and return their valid certificate info
	 * (auto-issuing the certificate if the course is finished/passed and no certificate exists yet).
	 *
	 * @param int $course_id Course post ID.
	 * @param int $user_id   WordPress user ID.
	 * @return array<string, mixed>|null
	 */
	public static function get_student_certificate_info( $course_id, $user_id ) {
		$course_id = absint( $course_id );
		$user_id   = absint( $user_id );
		if ( $course_id <= 0 || $user_id <= 0 ) {
			return null;
		}

		global $wpdb;
		$cert_row = null;

		if ( class_exists( 'Cap_IA_Certificates_Manager' ) ) {
			$tbl_certs = Cap_IA_Certificates_Manager::get_table_name();
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $tbl_certs ) ) === $tbl_certs ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$cert_row = $wpdb->get_row(
					$wpdb->prepare(
						"SELECT code, grade, issued_at, status FROM {$tbl_certs} WHERE user_id = %d AND course_id = %d AND status = 'valid' ORDER BY id DESC LIMIT 1",
						$user_id,
						$course_id
					),
					ARRAY_A
				);
			}
		}

		$is_finished = false;
		$tbl_ui      = $wpdb->prefix . 'learnpress_user_items';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $tbl_ui ) ) === $tbl_ui ) {
			$course_ui = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT user_item_id, status, graduation
					 FROM {$tbl_ui}
					 WHERE user_id = %d AND item_id = %d AND item_type = 'lp_course'
					 ORDER BY user_item_id DESC
					 LIMIT 1",
					$user_id,
					$course_id
				),
				ARRAY_A
			);
			if ( is_array( $course_ui ) ) {
				$st   = strtolower( (string) ( $course_ui['status'] ?? '' ) );
				$grad = strtolower( (string) ( $course_ui['graduation'] ?? '' ) );
				if ( 'finished' === $st || 'passed' === $grad ) {
					$is_finished = true;
				}
			}
		}

		// Auto-issue certificate on the spot if course is finished/passed and no certificate exists yet.
		if ( $is_finished && ! is_array( $cert_row ) && class_exists( 'Cap_IA_Certificates_Manager' ) ) {
			$issued = Cap_IA_Certificates_Manager::issue_certificate(
				array(
					'user_id'   => $user_id,
					'course_id' => $course_id,
				),
				true
			);
			if ( ! is_wp_error( $issued ) && is_array( $issued ) && ! empty( $issued['code'] ) ) {
				$cert_row = array(
					'code'      => (string) $issued['code'],
					'grade'     => isset( $issued['grade'] ) ? (float) $issued['grade'] : 100.0,
					'issued_at' => (string) ( $issued['issued_at'] ?? current_time( 'mysql' ) ),
				);
			}
		}

		if ( ! $is_finished && ! is_array( $cert_row ) ) {
			return null;
		}

		$code      = is_array( $cert_row ) && ! empty( $cert_row['code'] ) ? (string) $cert_row['code'] : '';
		$grade_num = is_array( $cert_row ) && isset( $cert_row['grade'] ) ? (float) $cert_row['grade'] : 100.0;
		$cert_url  = ( '' !== $code && class_exists( 'Cap_IA_Certificates_Manager' ) )
			? Cap_IA_Certificates_Manager::get_public_url( $code )
			: home_url( '/mi-cuenta/' );

		return array(
			'completed'    => true,
			'code'         => $code,
			'grade'        => rtrim( rtrim( number_format( $grade_num, 1, '.', '' ), '0' ), '.' ) . '%',
			'url'          => (string) $cert_url,
			'myAccountUrl' => (string) home_url( '/mi-cuenta/' ),
		);
	}

	/**
	 * Enqueue frontend Cascade Player CSS & JS on LearnPress course and lesson pages.
	 */
	public static function enqueue_assets() {
		if ( is_admin() || ! is_singular( 'lp_course' ) ) {
			return;
		}

		// Apply to every LearnPress classroom, including courses without AI/cascade settings.
		wp_enqueue_style(
			'cap-ia-course-chat-visibility',
			CAP_IA_PLUGIN_URL . 'assets/css/course-chat-visibility.css',
			array(),
			CAP_IA_VERSION
		);

		$ctx       = self::detect_current_context();
		$course_id = $ctx['course_id'];
		if ( $course_id <= 0 ) {
			return;
		}

		$user_id       = get_current_user_id();
		$is_sequential = self::is_sequential_enabled( $course_id );
		$has_cascade   = '1' === (string) get_post_meta( $course_id, self::META_CASCADE, true );
		$cert_info     = self::get_student_certificate_info( $course_id, $user_id );

		// Also enqueue if current item contains cascade HTML even on older courses.
		if ( ! $is_sequential && ! $has_cascade && $ctx['item_id'] > 0 ) {
			$item_post = get_post( $ctx['item_id'] );
			if ( $item_post && false !== strpos( (string) $item_post->post_content, 'cap-cascade-lesson' ) ) {
				$has_cascade = true;
			}
		}

		if ( ! $is_sequential && ! $has_cascade && empty( $cert_info ) ) {
			return;
		}

		wp_enqueue_style(
			'cap-ia-course-player',
			CAP_IA_PLUGIN_URL . 'assets/css/course-player.css',
			array(),
			CAP_IA_VERSION
		);

		wp_enqueue_script(
			'cap-ia-course-player',
			CAP_IA_PLUGIN_URL . 'assets/js/course-player.js',
			array(),
			CAP_IA_VERSION,
			true
		);

		$progress  = self::get_curriculum_progress( $course_id, $user_id );
		$saved_map = array();
		if ( $user_id > 0 ) {
			$raw = get_user_meta( $user_id, '_cap_ia_cascade_steps_' . $course_id, true );
			if ( is_array( $raw ) ) {
				$saved_map = $raw;
			}
		}

		wp_localize_script(
			'cap-ia-course-player',
			'capIaCoursePlayer',
			array(
				'ajaxUrl'           => admin_url( 'admin-ajax.php' ),
				'nonce'             => wp_create_nonce( 'cap_ia_player_nonce' ),
				'courseId'          => $course_id,
				'currentItemId'     => $ctx['item_id'],
				'userId'            => $user_id,
				'isAdmin'           => current_user_can( 'manage_options' ),
				'adminUnlocked'     => self::is_admin_unlocked(),
				'adminCookieName'   => self::ADMIN_COOKIE,
				'sequentialEnabled' => $is_sequential,
				'enrolled'          => $progress['enrolled'],
				'items'             => $progress['items'],
				'nextUnlocked'      => $progress['next_unlocked'],
				'savedSteps'        => $saved_map,
				'certificate'       => $cert_info,
				'readingWaitSec'    => 3,
			)
		);
	}

	/**
	 * AJAX: Persist the highest unlocked cascade step index for a lesson so page reloads keep progress.
	 */
	public static function handle_save_step() {
		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => 'Inicia sesión para guardar progreso.' ), 401 );
		}

		check_ajax_referer( 'cap_ia_player_nonce', 'nonce' );

		$course_id = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0;
		$item_id   = isset( $_POST['item_id'] ) ? absint( $_POST['item_id'] ) : 0;
		$step_idx  = isset( $_POST['step_index'] ) ? absint( $_POST['step_index'] ) : 0;
		$finished  = ! empty( $_POST['reading_done'] ) ? 1 : 0;

		if ( $course_id <= 0 || $item_id <= 0 ) {
			wp_send_json_error( array( 'message' => 'Parámetros inválidos.' ), 400 );
		}

		$user_id = get_current_user_id();
		$meta_k  = '_cap_ia_cascade_steps_' . $course_id;
		$saved   = get_user_meta( $user_id, $meta_k, true );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}

		$prev      = isset( $saved[ $item_id ] ) && is_array( $saved[ $item_id ] ) ? $saved[ $item_id ] : array( 'step' => 0, 'done' => 0 );
		$new_step  = max( absint( $prev['step'] ?? 0 ), $step_idx );
		$new_done  = ( ! empty( $prev['done'] ) || $finished ) ? 1 : 0;

		$saved[ $item_id ] = array(
			'step' => $new_step,
			'done' => $new_done,
		);

		update_user_meta( $user_id, $meta_k, $saved );

		wp_send_json_success(
			array(
				'item_id' => $item_id,
				'step'    => $new_step,
				'done'    => $new_done,
			)
		);
	}

	/**
	 * Add a clean visual Cascade Learning Route summary banner on the Course Overview page.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public static function enhance_course_overview( $content ) {
		if ( is_admin() || ! is_singular( 'lp_course' ) || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}

		// Do not inject inside a lesson/quiz item view.
		$ctx = self::detect_current_context();
		if ( $ctx['item_id'] > 0 ) {
			return $content;
		}

		$course_id = get_the_ID();
		if ( ! self::is_sequential_enabled( $course_id ) ) {
			return $content;
		}

		$route = '<div class="cap-ov-route">' .
			'<div class="cap-ov-route-head">' .
				'<span class="cap-ov-route-badge">Ruta Didáctica en Cascada</span>' .
				'<strong>Aprendizaje progresivo y guiado paso a paso</strong>' .
			'</div>' .
			'<div class="cap-ov-route-steps">' .
				'<div class="cap-ov-route-step"><span class="cap-ov-num">1</span><div><strong>Presentación e Introducción</strong><small>Contexto y objetivos claros</small></div></div>' .
				'<div class="cap-ov-route-step"><span class="cap-ov-num">2</span><div><strong>Lectura en Cascada</strong><small>Teoría numerada paso a paso</small></div></div>' .
				'<div class="cap-ov-route-step"><span class="cap-ov-num">3</span><div><strong>Evaluación por Módulo</strong><small>Desbloquea el siguiente nivel</small></div></div>' .
				'<div class="cap-ov-route-step"><span class="cap-ov-num">4</span><div><strong>Certificación Oficial</strong><small>Con QR de verificación</small></div></div>' .
			'</div>' .
		'</div>';

		return $route . $content;
	}

	/**
	 * Build the semantic Cascade HTML for Module 0: Course Presentation & Introduction.
	 *
	 * @param array<string, mixed> $general Course general block.
	 * @param array<string, mixed> $meta    Optional metadata (cover_url, duration_label, units_count, passing_grade).
	 * @return string
	 */
	public static function build_presentation_lesson_html( $general, $meta = array() ) {
		$course_name    = sanitize_text_field( (string) ( $general['nombre'] ?? 'Curso Capacitamente' ) );
		$descripcion    = trim( (string) ( $general['descripcion'] ?? '' ) );
		$pres           = isset( $general['presentacion'] ) && is_array( $general['presentacion'] ) ? $general['presentacion'] : array();
		$bienvenida     = trim( (string) ( $pres['bienvenida'] ?? '' ) );
		$metodologia    = trim( (string) ( $pres['metodologia'] ?? '' ) );
		$que_lograras   = trim( (string) ( $pres['que_lograras'] ?? '' ) );
		$cover_url      = isset( $meta['cover_url'] ) ? esc_url_raw( (string) $meta['cover_url'] ) : '';
		$duration_label = sanitize_text_field( (string) ( $meta['duration_label'] ?? '' ) );
		$units_count    = isset( $meta['units_count'] ) ? absint( $meta['units_count'] ) : 0;
		$passing_grade  = isset( $meta['passing_grade'] ) ? absint( $meta['passing_grade'] ) : 80;

		if ( '' === $bienvenida ) {
			$bienvenida = sprintf(
				'¡Te damos la bienvenida a %s! Este curso ha sido diseñado con una estructura pedagógica paso a paso para que construyas aprendizajes sólidos, claros y aplicables desde la primera lección.',
				$course_name
			);
		}
		if ( '' === $metodologia ) {
			$metodologia = 'Este curso es 100% en línea y a tu propio ritmo. Avanzarás de forma progresiva en cascada: leerás la introducción, cada bloque teórico numerado y la síntesis clave de cada lección, y luego responderás la evaluación del módulo para desbloquear el siguiente nivel.';
		}
		if ( '' === $que_lograras ) {
			$que_lograras = sprintf(
				'Al concluir todas las unidades y alcanzar la nota mínima de aprobación (%d%%), el sistema emitirá automáticamente tu certificado digital oficial de Fundación Capacitamente con código QR verificable.',
				$passing_grade
			);
		}

		$objetivos    = self::clean_list( $general['objetivos'] ?? array() );
		$competencias = self::clean_list( $general['competencias'] ?? array() );

		$steps = array();

		// Step 0: Presentación del Curso + Cover Image + Meta pills.
		$hero_img = '';
		if ( '' !== $cover_url ) {
			$hero_img = '<figure class="cap-step-figure">' .
				'<img src="' . esc_url( $cover_url ) . '" alt="' . esc_attr( $course_name ) . '" loading="lazy" />' .
			'</figure>';
		}

		$pills = array();
		if ( '' !== $duration_label ) {
			$pills[] = '<span class="cap-meta-pill">⏱ ' . esc_html( $duration_label ) . '</span>';
		}
		if ( $units_count > 0 ) {
			$pills[] = '<span class="cap-meta-pill">📚 ' . esc_html( $units_count . ( 1 === $units_count ? ' módulo' : ' módulos' ) ) . '</span>';
		}
		$pills[] = '<span class="cap-meta-pill">🎯 Nota mínima: ' . esc_html( $passing_grade . '%' ) . '</span>';
		$pills[] = '<span class="cap-meta-pill">🎓 Certificado oficial con QR</span>';

		$steps[] = '<section class="cap-step" data-step-index="0" data-step-code="Presentación" data-step-type="hero">' .
			'<div class="cap-step-head">' .
				'<span class="cap-step-badge is-hero">Presentación</span>' .
				'<h3 class="cap-step-title">Bienvenido/a a ' . esc_html( $course_name ) . '</h3>' .
			'</div>' .
			'<div class="cap-step-body">' .
				$hero_img .
				'<div class="cap-meta-pills">' . implode( '', $pills ) . '</div>' .
				wp_kses_post( wpautop( $bienvenida ) ) .
				( '' !== $descripcion ? '<div class="cap-step-subbox"><strong>Sobre este curso</strong>' . wp_kses_post( wpautop( $descripcion ) ) . '</div>' : '' ) .
			'</div>' .
		'</section>';

		// Step 1: Objetivos y Competencias.
		$step_idx = 1;
		if ( ! empty( $objetivos ) || ! empty( $competencias ) ) {
			$cols_html = '<div class="cap-pres-grid">';
			if ( ! empty( $objetivos ) ) {
				$lis = '';
				foreach ( $objetivos as $o ) {
					$lis .= '<li>' . esc_html( $o ) . '</li>';
				}
				$cols_html .= '<div class="cap-pres-card"><h4>🎯 Objetivos de aprendizaje</h4><ul>' . $lis . '</ul></div>';
			}
			if ( ! empty( $competencias ) ) {
				$lis = '';
				foreach ( $competencias as $c ) {
					$lis .= '<li>' . esc_html( $c ) . '</li>';
				}
				$cols_html .= '<div class="cap-pres-card"><h4>⚡ Competencias que desarrollarás</h4><ul>' . $lis . '</ul></div>';
			}
			$cols_html .= '</div>';

			$steps[] = '<section class="cap-step" data-step-index="' . $step_idx . '" data-step-code="Objetivos" data-step-type="theory">' .
				'<div class="cap-step-head">' .
					'<span class="cap-step-badge">0.1</span>' .
					'<h3 class="cap-step-title">Propósito, Objetivos y Competencias</h3>' .
				'</div>' .
				'<div class="cap-step-body">' . $cols_html . '</div>' .
			'</section>';
			$step_idx++;
		}

		// Step 2: Metodología en cascada y certificación.
		$steps[] = '<section class="cap-step" data-step-index="' . $step_idx . '" data-step-code="Metodología" data-step-type="activity">' .
			'<div class="cap-step-head">' .
				'<span class="cap-step-badge is-activity">0.' . $step_idx . '</span>' .
				'<h3 class="cap-step-title">Cómo avanzar en cascada y obtener tu certificado</h3>' .
			'</div>' .
			'<div class="cap-step-body">' .
				'<div class="cap-method-strip">' .
					'<div class="cap-method-node"><span>1</span><strong>Lee en orden</strong><small>Desbloquea cada bloque teórico</small></div>' .
					'<div class="cap-method-node"><span>2</span><strong>Completa la lección</strong><small>Al finalizar la lectura</small></div>' .
					'<div class="cap-method-node"><span>3</span><strong>Aprueba el módulo</strong><small>Se abre la siguiente unidad</small></div>' .
					'<div class="cap-method-node"><span>4</span><strong>Certifícate</strong><small>Descarga tu diploma con QR</small></div>' .
				'</div>' .
				wp_kses_post( wpautop( $metodologia ) ) .
				'<div class="cap-key-callout"><strong>🎓 Al finalizar el curso:</strong> ' . esc_html( $que_lograras ) . '</div>' .
			'</div>' .
		'</section>';

		return '<div class="cap-cascade-lesson" data-cap-cascade="1" data-lesson-kind="presentation">' .
			implode( "\n", $steps ) .
		'</div>';
	}

	/**
	 * Build the semantic Cascade HTML for a standard didactic lesson:
	 * Step 0: Introducción didáctica (+ optional illustration image + lesson roadmap pills)
	 * Step 1..N: Partes teóricas numeradas (1.1, 1.2, 1.3...) + Punto clave callout
	 * Final Step: Actividad práctica aplicada
	 *
	 * @param array<string, mixed> $lesson Lesson data array.
	 * @param array<string, mixed> $meta   Optional context (unit_num, lesson_num, image_url, fallback_cover_url).
	 * @return string
	 */
	public static function build_cascade_lesson_html( $lesson, $meta = array() ) {
		$unit_num   = isset( $meta['unit_num'] ) ? max( 1, absint( $meta['unit_num'] ) ) : 1;
		$lesson_num = isset( $meta['lesson_num'] ) ? max( 1, absint( $meta['lesson_num'] ) ) : 1;
		$title      = sanitize_text_field( (string) ( $lesson['titulo'] ?? 'Lección' ) );
		$intro      = trim( (string) ( $lesson['introduccion'] ?? '' ) );
		$legacy_txt = trim( (string) ( $lesson['contenido'] ?? '' ) );
		$sintesis   = self::clean_list( $lesson['sintesis'] ?? array() );
		$secciones  = isset( $lesson['secciones_teoricas'] ) && is_array( $lesson['secciones_teoricas'] ) ? $lesson['secciones_teoricas'] : array();

		$image_url = '';
		if ( ! empty( $lesson['imagen_url'] ) ) {
			$image_url = esc_url_raw( (string) $lesson['imagen_url'] );
		} elseif ( ! empty( $lesson['imagen_id'] ) ) {
			$maybe_url = wp_get_attachment_image_url( absint( $lesson['imagen_id'] ), 'large' );
			if ( $maybe_url ) {
				$image_url = esc_url_raw( (string) $maybe_url );
			}
		} elseif ( ! empty( $meta['image_url'] ) ) {
			$image_url = esc_url_raw( (string) $meta['image_url'] );
		} elseif ( ! empty( $meta['fallback_cover_url'] ) ) {
			$image_url = esc_url_raw( (string) $meta['fallback_cover_url'] );
		}

		// Graceful fallback if lesson arrived in legacy flat format.
		if ( '' === $intro && empty( $secciones ) && '' !== $legacy_txt ) {
			$paragraphs = array_values( array_filter( array_map( 'trim', preg_split( '/\n\s*\n/', $legacy_txt ) ) ) );
			$intro      = ! empty( $paragraphs ) ? $paragraphs[0] : $legacy_txt;
			if ( count( $paragraphs ) > 1 ) {
				foreach ( array_slice( $paragraphs, 1 ) as $p_i => $p_body ) {
					$secciones[] = array(
						'codigo'      => $unit_num . '.' . ( $p_i + 1 ),
						'titulo'      => 'Desarrollo conceptual ' . ( $p_i + 1 ),
						'contenido'   => $p_body,
						'punto_clave' => '',
					);
				}
			}
		}

		if ( '' === $intro ) {
			$intro = sprintf(
				'En esta lección exploraremos los fundamentos clave de %s de manera guiada, práctica y estructurada para que puedas dominarlos paso a paso.',
				$title
			);
		}

		$steps    = array();
		$step_idx = 0;

		// Build compact roadmap tags of the sections coming next.
		$roadmap_chips = array();
		foreach ( $secciones as $s_i => $sec ) {
			if ( ! is_array( $sec ) ) {
				continue;
			}
			$code = trim( sanitize_text_field( (string) ( $sec['codigo'] ?? '' ) ) );
			if ( '' === $code ) {
				$code = $unit_num . '.' . $lesson_num . '.' . ( $s_i + 1 );
			}
			$stitle          = trim( sanitize_text_field( (string) ( $sec['titulo'] ?? ( 'Tema ' . ( $s_i + 1 ) ) ) ) );
			$roadmap_chips[] = '<span class="cap-roadmap-chip"><strong>' . esc_html( $code ) . '</strong> ' . esc_html( $stitle ) . '</span>';
		}

		$intro_media = '';
		if ( '' !== $image_url ) {
			$intro_media = '<figure class="cap-step-figure">' .
				'<img src="' . esc_url( $image_url ) . '" alt="' . esc_attr( $title ) . '" loading="lazy" />' .
			'</figure>';
		} else {
			$intro_media = '<div class="cap-step-visual-banner">' .
				'<span class="cap-visual-kicker">Módulo ' . esc_html( (string) $unit_num ) . ' · Lección ' . esc_html( $unit_num . '.' . $lesson_num ) . '</span>' .
				'<strong>' . esc_html( $title ) . '</strong>' .
			'</div>';
		}

		$steps[] = '<section class="cap-step" data-step-index="' . $step_idx . '" data-step-code="Intro" data-step-type="intro">' .
			'<div class="cap-step-head">' .
				'<span class="cap-step-badge is-intro">Introducción</span>' .
				'<h3 class="cap-step-title">Introducción didáctica</h3>' .
			'</div>' .
			'<div class="cap-step-body">' .
				$intro_media .
				wp_kses_post( wpautop( $intro ) ) .
				( ! empty( $roadmap_chips ) ? '<div class="cap-roadmap-box"><span class="cap-roadmap-label">Contenido que descubrirás en esta lección:</span><div class="cap-roadmap-chips">' . implode( '', $roadmap_chips ) . '</div></div>' : '' ) .
			'</div>' .
		'</section>';
		$step_idx++;

		// Numbered Theoretical Parts (1.1, 1.2, 1.3...).
		foreach ( $secciones as $s_i => $sec ) {
			if ( ! is_array( $sec ) ) {
				continue;
			}
			$code = trim( sanitize_text_field( (string) ( $sec['codigo'] ?? '' ) ) );
			if ( '' === $code ) {
				$code = $unit_num . '.' . $lesson_num . '.' . ( $s_i + 1 );
			}
			$stitle = trim( sanitize_text_field( (string) ( $sec['titulo'] ?? ( 'Parte teórica ' . ( $s_i + 1 ) ) ) ) );
			$sbody  = trim( (string) ( $sec['contenido'] ?? '' ) );
			$skey   = trim( sanitize_textarea_field( (string) ( $sec['punto_clave'] ?? '' ) ) );

			if ( '' === $sbody && '' === $stitle ) {
				continue;
			}

			$key_html = '';
			if ( '' !== $skey ) {
				$key_html = '<div class="cap-key-callout">' .
					'<strong>💡 Punto clave para recordar:</strong> ' . esc_html( $skey ) .
				'</div>';
			}

			$steps[] = '<section class="cap-step" data-step-index="' . $step_idx . '" data-step-code="' . esc_attr( $code ) . '" data-step-type="theory">' .
				'<div class="cap-step-head">' .
					'<span class="cap-step-badge">' . esc_html( $code ) . '</span>' .
					'<h3 class="cap-step-title">' . esc_html( $stitle ) . '</h3>' .
				'</div>' .
				'<div class="cap-step-body">' .
					wp_kses_post( wpautop( $sbody ) ) .
					$key_html .
				'</div>' .
			'</section>';
			$step_idx++;
		}

		// Final Didactic Key Summary Step (pure online reading — NO homework or classroom tasks).
		if ( ! empty( $sintesis ) ) {
			$items_li = '';
			foreach ( $sintesis as $pt ) {
				$items_li .= '<li>' . esc_html( $pt ) . '</li>';
			}
			$steps[] = '<section class="cap-step" data-step-index="' . $step_idx . '" data-step-code="Síntesis" data-step-type="summary">' .
				'<div class="cap-step-head">' .
					'<span class="cap-step-badge is-summary">Síntesis clave</span>' .
					'<h3 class="cap-step-title">Resumen esencial de la lección</h3>' .
				'</div>' .
				'<div class="cap-step-body">' .
					'<div class="cap-summary-card">' .
						'<p class="cap-summary-lead">Repasa estas ideas fundamentales antes de completar la lección y avanzar:</p>' .
						'<ul class="cap-summary-list">' . $items_li . '</ul>' .
					'</div>' .
				'</div>' .
			'</section>';
		}

		$activity = trim( (string) ( $lesson['actividad'] ?? '' ) );
		if ( '' !== $activity ) {
			$step_idx = count( $steps );
			$steps[] = '<section class="cap-step" data-step-index="' . $step_idx . '" data-step-code="Actividad" data-step-type="activity">' .
				'<div class="cap-step-head"><span class="cap-step-badge">Actividad autoguiada</span><h3 class="cap-step-title">Aplica lo aprendido</h3></div>' .
				'<div class="cap-step-body">' . wp_kses_post( wpautop( $activity ) ) . '</div></section>';
		}

		return '<div class="cap-cascade-lesson" data-cap-cascade="1" data-lesson-kind="lesson">' .
			implode( "\n", $steps ) .
		'</div>';
	}

	/**
	 * Clean string list helper.
	 *
	 * @param mixed $raw Input list.
	 * @return array<int, string>
	 */
	private static function clean_list( $raw ) {
		if ( is_string( $raw ) ) {
			$raw = preg_split( '/\r\n|\r|\n/', $raw );
		}
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $item ) {
			$c = trim( sanitize_text_field( (string) $item ) );
			if ( '' !== $c ) {
				$out[] = $c;
			}
		}
		return $out;
	}
}
