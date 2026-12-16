<?php
/**
 * Professional Certificates Manager for Capacitamente - Asistente IA para Cursos.
 * - Creates and manages `{prefix}cap_ia_certificates` table.
 * - Automatically issues verified certificates when students finish/pass LearnPress courses.
 * - Provides batch sync for already-finished LearnPress students, manual issuance,
 *   revocation/reactivation, deletion, CSV export, public verification page (`?cap_cert=CODE`),
 *   and a student "Mis Certificados" card inside WooCommerce `/mi-cuenta/`.
 */

defined( 'ABSPATH' ) || exit;

class Cap_IA_Certificates_Manager {

	const DB_VERSION_OPTION = 'cap_ia_certs_db_version';
	const DB_VERSION        = '1.0.0';

	/**
	 * Register hooks, DB check, LearnPress auto-issue, public viewer, and AJAX handlers.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'maybe_install_table' ), 5 );

		// LearnPress automatic certificate issuance when a student finishes a course.
		add_action( 'learn-press/user-course-finished', array( __CLASS__, 'handle_lp_course_finished' ), 20, 3 );
		add_action( 'learnpress/user/course-finished', array( __CLASS__, 'handle_lp_course_finished' ), 20, 3 );

		// Public certificate viewer (?cap_cert=CODE).
		add_action( 'template_redirect', array( __CLASS__, 'maybe_render_public_certificate' ), 1 );

		// Student self-service certificates card inside WooCommerce /mi-cuenta/ dashboard + shortcode.
		add_action( 'woocommerce_account_dashboard', array( __CLASS__, 'render_my_account_certificates' ), 25 );
		add_shortcode( 'cap_mis_certificados', array( __CLASS__, 'render_shortcode_my_certificates' ) );

		// Admin AJAX & export endpoints.
		add_action( 'wp_ajax_cap_ia_list_certificates', array( __CLASS__, 'handle_ajax_list' ) );
		add_action( 'wp_ajax_cap_ia_issue_certificate', array( __CLASS__, 'handle_ajax_issue' ) );
		add_action( 'wp_ajax_cap_ia_sync_certificates', array( __CLASS__, 'handle_ajax_sync' ) );
		add_action( 'wp_ajax_cap_ia_toggle_certificate', array( __CLASS__, 'handle_ajax_toggle_status' ) );
		add_action( 'wp_ajax_cap_ia_delete_certificate', array( __CLASS__, 'handle_ajax_delete' ) );
		add_action( 'wp_ajax_cap_ia_cert_course_candidates', array( __CLASS__, 'handle_ajax_course_candidates' ) );
		add_action( 'admin_post_cap_ia_export_certificates_csv', array( __CLASS__, 'handle_export_csv' ) );
	}

	/**
	 * Full prefixed table name.
	 *
	 * @return string
	 */
	public static function get_table_name() {
		global $wpdb;
		return $wpdb->prefix . 'cap_ia_certificates';
	}

	/**
	 * Idempotently create the certificates table if missing.
	 */
	public static function maybe_install_table() {
		if ( get_option( self::DB_VERSION_OPTION ) === self::DB_VERSION ) {
			return;
		}

		global $wpdb;
		$table           = self::get_table_name();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE IF NOT EXISTS {$table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			code VARCHAR(40) NOT NULL,
			user_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			student_name VARCHAR(191) NOT NULL,
			student_email VARCHAR(191) NOT NULL DEFAULT '',
			course_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			course_title VARCHAR(255) NOT NULL,
			category_name VARCHAR(191) NOT NULL DEFAULT '',
			grade DECIMAL(5,2) NOT NULL DEFAULT 100.00,
			hours_label VARCHAR(80) NOT NULL DEFAULT '',
			instructor_name VARCHAR(191) NOT NULL DEFAULT 'Fundación Capacitamente',
			signer_name VARCHAR(191) NOT NULL DEFAULT 'Dirección Académica',
			signer_role VARCHAR(191) NOT NULL DEFAULT 'Fundación Capacitamente',
			status VARCHAR(20) NOT NULL DEFAULT 'valid',
			issued_at DATETIME NOT NULL,
			revoked_at DATETIME NULL DEFAULT NULL,
			notes TEXT NULL,
			created_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY (id),
			UNIQUE KEY uniq_code (code),
			KEY idx_user_course (user_id, course_id),
			KEY idx_status (status),
			KEY idx_issued_at (issued_at)
		) {$charset_collate};";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( $sql );

		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table ) {
			update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
		}
	}

	/**
	 * Ensure table exists before any direct call.
	 */
	private static function ensure_table() {
		global $wpdb;
		$table = self::get_table_name();
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			delete_option( self::DB_VERSION_OPTION );
			self::maybe_install_table();
		}
	}

	/**
	 * Generate a unique verification code (e.g., CAP-8A3F21-7C9E).
	 *
	 * @return string
	 */
	public static function generate_unique_code() {
		global $wpdb;
		$table = self::get_table_name();

		for ( $attempt = 0; $attempt < 10; $attempt++ ) {
			try {
				$hex = strtoupper( bin2hex( random_bytes( 6 ) ) );
			} catch ( Exception $e ) {
				$hex = strtoupper( substr( md5( uniqid( 'cap', true ) . wp_rand() ), 0, 12 ) );
			}
			$code = 'CAP-' . substr( $hex, 0, 6 ) . '-' . substr( $hex, 6, 4 );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE code = %s LIMIT 1", $code ) );
			if ( ! $exists ) {
				return $code;
			}
		}

		return 'CAP-' . strtoupper( substr( md5( microtime( true ) . wp_rand() ), 0, 10 ) );
	}

	/**
	 * Public verification URL for a certificate code.
	 *
	 * @param string $code Verification code.
	 * @return string
	 */
	public static function get_public_url( $code ) {
		return add_query_arg( 'cap_cert', rawurlencode( (string) $code ), home_url( '/' ) );
	}

	/**
	 * Extract readable course metadata (title, category, hours, instructor).
	 *
	 * @param int $course_id LearnPress course ID.
	 * @return array<string, string>
	 */
	public static function get_course_cert_meta( $course_id ) {
		$post = get_post( $course_id );
		if ( ! $post || 'lp_course' !== $post->post_type ) {
			return array(
				'title'      => 'Curso de Formación',
				'category'   => 'Formación Continua',
				'hours'      => '10 horas académicas',
				'instructor' => 'Fundación Capacitamente',
			);
		}

		$cat_name = 'Formación Continua';
		if ( taxonomy_exists( 'course_category' ) ) {
			$terms = get_the_terms( $course_id, 'course_category' );
			if ( is_array( $terms ) && ! empty( $terms ) ) {
				// Prefer the most specific child category when available.
				$chosen = $terms[0];
				foreach ( $terms as $t ) {
					if ( ! empty( $t->parent ) ) {
						$chosen = $t;
						break;
					}
				}
				$cat_name = (string) $chosen->name;
			}
		}

		$raw_dur = trim( (string) get_post_meta( $course_id, '_lp_duration', true ) );
		$hours   = self::format_hours_label( $raw_dur );

		$author = get_the_author_meta( 'display_name', (int) $post->post_author );
		if ( '' === trim( (string) $author ) ) {
			$author = 'Fundación Capacitamente';
		}

		return array(
			'title'      => html_entity_decode( (string) $post->post_title, ENT_QUOTES, 'UTF-8' ),
			'category'   => $cat_name,
			'hours'      => $hours,
			'instructor' => (string) $author,
		);
	}

	/**
	 * Format LearnPress duration string for certificate display.
	 *
	 * @param string $raw Raw _lp_duration.
	 * @return string
	 */
	private static function format_hours_label( $raw ) {
		if ( '' === $raw ) {
			return 'Formación continua';
		}
		$parts = preg_split( '/\s+/', $raw );
		$num   = isset( $parts[0] ) ? (int) $parts[0] : 0;
		$unit  = isset( $parts[1] ) ? strtolower( (string) $parts[1] ) : '';
		if ( $num <= 0 ) {
			return 'Formación continua';
		}
		$map = array(
			'minute'  => 1 === $num ? 'minuto' : 'minutos',
			'minutes' => 1 === $num ? 'minuto' : 'minutos',
			'hour'    => 1 === $num ? 'hora académica' : 'horas académicas',
			'hours'   => 1 === $num ? 'hora académica' : 'horas académicas',
			'day'     => 1 === $num ? 'día' : 'días',
			'days'    => 1 === $num ? 'día' : 'días',
			'week'    => 1 === $num ? 'semana' : 'semanas',
			'weeks'   => 1 === $num ? 'semana' : 'semanas',
		);
		$u   = isset( $map[ $unit ] ) ? $map[ $unit ] : $unit;
		return trim( $num . ' ' . $u );
	}

	/**
	 * Estimate student grade/completion % for a LearnPress course enrollment.
	 *
	 * @param int $user_id   WordPress user ID.
	 * @param int $course_id LearnPress course ID.
	 * @return float
	 */
	private static function compute_student_grade( $user_id, $course_id ) {
		global $wpdb;
		$tbl_ui    = $wpdb->prefix . 'learnpress_user_items';
		$tbl_meta  = $wpdb->prefix . 'learnpress_user_itemmeta';

		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $tbl_ui ) ) !== $tbl_ui ) {
			return 100.0;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ui_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT MAX(user_item_id) FROM {$tbl_ui} WHERE user_id = %d AND item_id = %d AND item_type = 'lp_course'",
				$user_id,
				$course_id
			)
		);

		if ( $ui_id > 0 && $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $tbl_meta ) ) === $tbl_meta ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$meta_val = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT meta_value FROM {$tbl_meta} WHERE learnpress_user_item_id = %d AND meta_key IN ('_lp_course_result', 'grade', 'result') LIMIT 1",
					$ui_id
				)
			);
			if ( is_numeric( $meta_val ) && (float) $meta_val > 0 && (float) $meta_val <= 100 ) {
				return round( (float) $meta_val, 2 );
			}
		}

		// Fallback: percentage of completed items in the course, or 100 if finished/passed.
		if ( $ui_id > 0 ) {
			$tbl_sections      = $wpdb->prefix . 'learnpress_sections';
			$tbl_section_items = $wpdb->prefix . 'learnpress_section_items';
			if (
				$wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $tbl_sections ) ) === $tbl_sections &&
				$wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $tbl_section_items ) ) === $tbl_section_items
			) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$total = (int) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT COUNT(*) FROM {$tbl_section_items} si INNER JOIN {$tbl_sections} s ON s.section_id = si.section_id WHERE s.section_course_id = %d AND si.item_type IN ('lp_lesson', 'lp_quiz')",
						$course_id
					)
				);
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$done = (int) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT COUNT(*) FROM {$tbl_ui} WHERE parent_id = %d AND item_type IN ('lp_lesson', 'lp_quiz') AND status = 'completed'",
						$ui_id
					)
				);
				if ( $total > 0 && $done > 0 ) {
					return round( min( 100.0, ( $done / $total ) * 100.0 ), 2 );
				}
			}
		}

		return 100.0;
	}

	/**
	 * Issue a certificate (or return existing valid one when `$skip_if_exists` is true).
	 *
	 * @param array<string, mixed> $data           Certificate fields.
	 * @param bool                 $skip_if_exists Return existing valid certificate if already issued.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function issue_certificate( $data, $skip_if_exists = true ) {
		self::ensure_table();
		global $wpdb;
		$table = self::get_table_name();

		$user_id   = absint( $data['user_id'] ?? 0 );
		$course_id = absint( $data['course_id'] ?? 0 );

		if ( $skip_if_exists && $user_id > 0 && $course_id > 0 ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$existing = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT * FROM {$table} WHERE user_id = %d AND course_id = %d AND status = 'valid' ORDER BY id DESC LIMIT 1",
					$user_id,
					$course_id
				),
				ARRAY_A
			);
			if ( is_array( $existing ) ) {
				return self::format_row( $existing );
			}
		}

		$student_name  = sanitize_text_field( (string) ( $data['student_name'] ?? '' ) );
		$student_email = sanitize_email( (string) ( $data['student_email'] ?? '' ) );

		if ( $user_id > 0 ) {
			$user = get_userdata( $user_id );
			if ( $user ) {
				if ( '' === trim( $student_name ) ) {
					$full         = trim( $user->first_name . ' ' . $user->last_name );
					$student_name = '' !== $full ? $full : ( '' !== trim( $user->display_name ) ? $user->display_name : $user->user_login );
				}
				if ( '' === $student_email ) {
					$student_email = (string) $user->user_email;
				}
			}
		}

		if ( '' === trim( $student_name ) ) {
			return new WP_Error( 'cap_cert_missing_student', 'Debes seleccionar o escribir el nombre del estudiante.' );
		}

		$course_meta  = $course_id > 0 ? self::get_course_cert_meta( $course_id ) : array();
		$course_title = sanitize_text_field( (string) ( $data['course_title'] ?? ( $course_meta['title'] ?? '' ) ) );
		if ( '' === trim( $course_title ) ) {
			return new WP_Error( 'cap_cert_missing_course', 'Debes seleccionar un curso válido.' );
		}

		$category_name   = sanitize_text_field( (string) ( $data['category_name'] ?? ( $course_meta['category'] ?? 'Formación Continua' ) ) );
		$hours_label     = sanitize_text_field( (string) ( $data['hours_label'] ?? ( $course_meta['hours'] ?? 'Formación continua' ) ) );
		$instructor_name = sanitize_text_field( (string) ( $data['instructor_name'] ?? ( $course_meta['instructor'] ?? 'Fundación Capacitamente' ) ) );
		$signer_name     = sanitize_text_field( (string) ( $data['signer_name'] ?? 'Dirección Académica' ) );
		$signer_role     = sanitize_text_field( (string) ( $data['signer_role'] ?? 'Fundación Capacitamente' ) );
		$notes           = sanitize_textarea_field( (string) ( $data['notes'] ?? '' ) );

		$grade = isset( $data['grade'] ) && is_numeric( $data['grade'] )
			? (float) $data['grade']
			: ( $user_id > 0 && $course_id > 0 ? self::compute_student_grade( $user_id, $course_id ) : 100.0 );
		$grade = max( 0.0, min( 100.0, round( $grade, 2 ) ) );

		$code      = self::generate_unique_code();
		$issued_at = ! empty( $data['issued_at'] ) ? sanitize_text_field( (string) $data['issued_at'] ) : current_time( 'mysql' );

		$inserted = $wpdb->insert(
			$table,
			array(
				'code'            => $code,
				'user_id'         => $user_id,
				'student_name'    => $student_name,
				'student_email'   => $student_email,
				'course_id'       => $course_id,
				'course_title'    => $course_title,
				'category_name'   => $category_name,
				'grade'           => $grade,
				'hours_label'     => $hours_label,
				'instructor_name' => $instructor_name,
				'signer_name'     => $signer_name,
				'signer_role'     => $signer_role,
				'status'          => 'valid',
				'issued_at'       => $issued_at,
				'notes'           => $notes,
				'created_by'      => get_current_user_id(),
			),
			array( '%s', '%d', '%s', '%s', '%d', '%s', '%s', '%f', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d' )
		);

		if ( false === $inserted ) {
			return new WP_Error( 'cap_cert_db_error', 'No se pudo guardar el certificado en la base de datos.' );
		}

		$id = (int) $wpdb->insert_id;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
		return is_array( $row ) ? self::format_row( $row ) : new WP_Error( 'cap_cert_fetch_error', 'Certificado creado pero no recuperado.' );
	}

	/**
	 * LearnPress hook: automatically issue certificate when a student finishes/passes a course.
	 *
	 * @param int   $course_id Course ID.
	 * @param int   $user_id   User ID.
	 * @param mixed $return    Optional LP return payload.
	 */
	public static function handle_lp_course_finished( $course_id, $user_id = 0, $return = null ) {
		$course_id = absint( $course_id );
		$user_id   = absint( $user_id );
		if ( $course_id <= 0 || $user_id <= 0 ) {
			return;
		}

		// Do not auto-issue if graduation explicitly failed.
		global $wpdb;
		$tbl_ui = $wpdb->prefix . 'learnpress_user_items';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $tbl_ui ) ) === $tbl_ui ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$grad_col = $wpdb->get_var( "SHOW COLUMNS FROM {$tbl_ui} LIKE 'graduation'" );
			if ( ! empty( $grad_col ) ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$grad = $wpdb->get_var(
					$wpdb->prepare(
						"SELECT graduation FROM {$tbl_ui} WHERE user_id = %d AND item_id = %d AND item_type = 'lp_course' ORDER BY user_item_id DESC LIMIT 1",
						$user_id,
						$course_id
					)
				);
				if ( 'failed' === strtolower( trim( (string) $grad ) ) ) {
					return;
				}
			}
		}

		self::issue_certificate(
			array(
				'user_id'   => $user_id,
				'course_id' => $course_id,
				'notes'     => 'Emitido automáticamente al finalizar el curso en LearnPress.',
			),
			true
		);
	}

	/**
	 * Batch-issue certificates for all students who already finished/passed LearnPress courses
	 * and do not yet have a valid certificate.
	 *
	 * @return array{created: int, skipped: int}
	 */
	public static function sync_completed_learnpress_courses() {
		self::ensure_table();
		global $wpdb;
		$tbl_ui = $wpdb->prefix . 'learnpress_user_items';

		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $tbl_ui ) ) !== $tbl_ui ) {
			return array(
				'created' => 0,
				'skipped' => 0,
			);
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$has_grad  = ! empty( $wpdb->get_var( "SHOW COLUMNS FROM {$tbl_ui} LIKE 'graduation'" ) );
		$grad_cond = $has_grad
			? "(ui.status IN ('finished', 'passed') OR ui.graduation = 'passed') AND ui.graduation != 'failed'"
			: "ui.status IN ('finished', 'passed')";

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			"SELECT ui.user_id, ui.item_id AS course_id, ui.end_time
			 FROM {$tbl_ui} ui
			 INNER JOIN (
				SELECT MAX(user_item_id) AS max_id
				FROM {$tbl_ui}
				WHERE item_type = 'lp_course'
				GROUP BY user_id, item_id
			 ) latest ON latest.max_id = ui.user_item_id
			 INNER JOIN {$wpdb->users} u ON u.ID = ui.user_id
			 INNER JOIN {$wpdb->posts} p ON p.ID = ui.item_id AND p.post_type = 'lp_course'
			 WHERE {$grad_cond}",
			ARRAY_A
		);

		$created = 0;
		$skipped = 0;
		$table   = self::get_table_name();

		if ( is_array( $rows ) ) {
			foreach ( $rows as $r ) {
				$uid = (int) $r['user_id'];
				$cid = (int) $r['course_id'];

				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$exists = $wpdb->get_var(
					$wpdb->prepare(
						"SELECT id FROM {$table} WHERE user_id = %d AND course_id = %d LIMIT 1",
						$uid,
						$cid
					)
				);
				if ( $exists ) {
					$skipped++;
					continue;
				}

				$issued_at = ! empty( $r['end_time'] ) && 0 !== strpos( (string) $r['end_time'], '0000-00-00' )
					? (string) $r['end_time']
					: current_time( 'mysql' );

				$res = self::issue_certificate(
					array(
						'user_id'   => $uid,
						'course_id' => $cid,
						'issued_at' => $issued_at,
						'notes'     => 'Sincronizado automáticamente desde cursos finalizados en LearnPress.',
					),
					true
				);

				if ( ! is_wp_error( $res ) ) {
					$created++;
				}
			}
		}

		return array(
			'created' => $created,
			'skipped' => $skipped,
		);
	}

	/**
	 * Format a raw certificate DB row for JSON / UI display.
	 *
	 * @param array<string, mixed> $row Raw DB row.
	 * @return array<string, mixed>
	 */
	public static function format_row( $row ) {
		$code      = (string) ( $row['code'] ?? '' );
		$uid       = (int) ( $row['user_id'] ?? 0 );
		$grade     = round( (float) ( $row['grade'] ?? 100 ), 2 );
		$status    = (string) ( $row['status'] ?? 'valid' );
		$issued_at = (string) ( $row['issued_at'] ?? '' );

		$issued_human = '' !== $issued_at
			? (string) mysql2date( 'd/m/Y H:i', $issued_at )
			: '—';
		$issued_long  = '' !== $issued_at
			? (string) date_i18n( 'j \d\e F \d\e Y', strtotime( $issued_at ) )
			: '';

		return array(
			'id'              => (int) $row['id'],
			'code'            => $code,
			'user_id'         => $uid,
			'student_name'    => (string) $row['student_name'],
			'student_email'   => (string) $row['student_email'],
			'avatar_url'      => $uid > 0 ? (string) get_avatar_url( $uid, array( 'size' => 64 ) ) : '',
			'course_id'       => (int) $row['course_id'],
			'course_title'    => (string) $row['course_title'],
			'category_name'   => (string) $row['category_name'],
			'grade'           => $grade,
			'grade_label'     => number_format( $grade, 1, '.', '' ) . '%',
			'hours_label'     => (string) $row['hours_label'],
			'instructor_name' => (string) $row['instructor_name'],
			'signer_name'     => (string) $row['signer_name'],
			'signer_role'     => (string) $row['signer_role'],
			'status'          => $status,
			'status_label'    => 'valid' === $status ? 'Válido' : 'Anulado',
			'issued_at'       => $issued_at,
			'issued_human'    => $issued_human,
			'issued_long'     => $issued_long,
			'notes'           => (string) ( $row['notes'] ?? '' ),
			'public_url'      => self::get_public_url( $code ),
		);
	}

	/**
	 * Fetch certificate KPIs.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_kpis() {
		self::ensure_table();
		global $wpdb;
		$table = self::get_table_name();
		$today = current_time( 'Y-m-d' );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
					COUNT(*) AS total,
					SUM(CASE WHEN status = 'valid' THEN 1 ELSE 0 END) AS valid_cnt,
					SUM(CASE WHEN status = 'revoked' THEN 1 ELSE 0 END) AS revoked_cnt,
					SUM(CASE WHEN DATE(issued_at) = %s THEN 1 ELSE 0 END) AS today_cnt
				 FROM {$table}",
				$today
			),
			ARRAY_A
		);

		$total   = isset( $row['total'] ) ? (int) $row['total'] : 0;
		$valid   = isset( $row['valid_cnt'] ) ? (int) $row['valid_cnt'] : 0;
		$revoked = isset( $row['revoked_cnt'] ) ? (int) $row['revoked_cnt'] : 0;
		$today_c = isset( $row['today_cnt'] ) ? (int) $row['today_cnt'] : 0;

		return array(
			'total'       => $total,
			'valid'       => $valid,
			'revoked'     => $revoked,
			'today'       => $today_c,
			'valid_pct'   => $total > 0 ? round( ( $valid / $total ) * 100, 1 ) : 0,
			'revoked_pct' => $total > 0 ? round( ( $revoked / $total ) * 100, 1 ) : 0,
		);
	}

	/**
	 * Query certificates with filters & pagination.
	 *
	 * @param array<string, mixed> $args Filters.
	 * @return array<string, mixed>
	 */
	public static function query_certificates( $args = array() ) {
		self::ensure_table();
		global $wpdb;
		$table = self::get_table_name();

		$search    = isset( $args['search'] ) ? trim( (string) $args['search'] ) : '';
		$course_id = isset( $args['course_id'] ) ? absint( $args['course_id'] ) : 0;
		$status    = isset( $args['status'] ) ? sanitize_key( (string) $args['status'] ) : 'all';
		$date      = isset( $args['date'] ) ? sanitize_text_field( (string) $args['date'] ) : '';
		$page      = isset( $args['page'] ) ? max( 1, absint( $args['page'] ) ) : 1;
		$per_page  = isset( $args['per_page'] ) ? max( 5, min( 200, absint( $args['per_page'] ) ) ) : 15;
		$no_limit  = ! empty( $args['no_limit'] );

		$where  = array( '1=1' );
		$params = array();

		if ( '' !== $search ) {
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$where[]  = '(code LIKE %s OR student_name LIKE %s OR student_email LIKE %s OR course_title LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		if ( $course_id > 0 ) {
			$where[]  = 'course_id = %d';
			$params[] = $course_id;
		}

		if ( in_array( $status, array( 'valid', 'revoked' ), true ) ) {
			$where[]  = 'status = %s';
			$params[] = $status;
		}

		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			$where[]  = 'DATE(issued_at) = %s';
			$params[] = $date;
		}

		$where_sql = implode( ' AND ', $where );
		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}";

		if ( ! empty( $params ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$total = (int) $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) );
		} else {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$total = (int) $wpdb->get_var( $count_sql );
		}

		$total_pages = $no_limit ? 1 : max( 1, (int) ceil( $total / $per_page ) );
		if ( $page > $total_pages ) {
			$page = $total_pages;
		}

		$sql = "SELECT * FROM {$table} WHERE {$where_sql} ORDER BY issued_at DESC, id DESC";
		if ( ! $no_limit ) {
			$offset        = ( $page - 1 ) * $per_page;
			$sql          .= ' LIMIT %d OFFSET %d';
			$query_params  = array_merge( $params, array( $per_page, $offset ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$rows = $wpdb->get_results( $wpdb->prepare( $sql, $query_params ), ARRAY_A );
		} elseif ( ! empty( $params ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A );
		} else {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$rows = $wpdb->get_results( $sql, ARRAY_A );
		}

		$items = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $r ) {
				$items[] = self::format_row( $r );
			}
		}

		return array(
			'items'       => $items,
			'total'       => $total,
			'page'        => $page,
			'per_page'    => $per_page,
			'total_pages' => $total_pages,
		);
	}

	/**
	 * Fetch a single certificate by verification code.
	 *
	 * @param string $code Verification code.
	 * @return array<string, mixed>|null
	 */
	public static function get_by_code( $code ) {
		self::ensure_table();
		global $wpdb;
		$table = self::get_table_name();
		$code  = strtoupper( trim( (string) $code ) );
		if ( '' === $code ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE code = %s LIMIT 1", $code ), ARRAY_A );
		return is_array( $row ) ? self::format_row( $row ) : null;
	}

	/**
	 * Public certificate viewer endpoint: `/?cap_cert=CODE`.
	 */
	public static function maybe_render_public_certificate() {
		if ( empty( $_GET['cap_cert'] ) ) {
			return;
		}

		$code = sanitize_text_field( wp_unslash( $_GET['cap_cert'] ) );
		$cert = self::get_by_code( $code );

		status_header( $cert ? 200 : 404 );
		nocache_headers();

		require_once CAP_IA_PLUGIN_DIR . 'includes/class-certificate-template.php';
		Cap_IA_Certificate_Template::render_page( $cert, $code );
		exit;
	}

	/**
	 * Display student's earned certificates card inside WooCommerce `/mi-cuenta/` dashboard.
	 */
	public static function render_my_account_certificates() {
		if ( ! is_user_logged_in() ) {
			return;
		}
		echo self::build_user_certificates_html( get_current_user_id(), true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Shortcode `[cap_mis_certificados]` for displaying the logged-in user's certificates anywhere.
	 *
	 * @return string
	 */
	public static function render_shortcode_my_certificates() {
		if ( ! is_user_logged_in() ) {
			return '<p>Inicia sesión para consultar tus certificados obtenidos en Fundación Capacitamente.</p>';
		}
		return self::build_user_certificates_html( get_current_user_id(), false );
	}

	/**
	 * Build clean frontend HTML list of a user's valid certificates.
	 *
	 * @param int  $user_id       User ID.
	 * @param bool $hide_if_empty Hide card on `/mi-cuenta/` if user has 0 certificates.
	 * @return string
	 */
	private static function build_user_certificates_html( $user_id, $hide_if_empty ) {
		self::ensure_table();
		global $wpdb;
		$table = self::get_table_name();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE user_id = %d AND status = 'valid' ORDER BY issued_at DESC",
				$user_id
			),
			ARRAY_A
		);

		if ( empty( $rows ) ) {
			return $hide_if_empty ? '' : '<p>Aún no tienes certificados emitidos. Al finalizar tus cursos aparecerán aquí automáticamente.</p>';
		}

		ob_start();
		?>
		<div style="margin-top:24px;padding:20px 22px;background:#ffffff;border:1px solid #e2e8f0;border-radius:12px;box-shadow:0 4px 14px rgba(15,23,42,0.04);">
			<div style="display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:14px;flex-wrap:wrap;">
				<div>
					<h3 style="margin:0 0 2px;font-size:18px;color:#0f2957;">Mis Certificados — Fundación Capacitamente</h3>
					<p style="margin:0;font-size:13px;color:#64748b;">Descarga o verifica tus certificados oficiales de aprobación.</p>
				</div>
			</div>
			<div style="display:grid;gap:10px;">
				<?php foreach ( $rows as $r ) : ?>
					<?php $c = self::format_row( $r ); ?>
					<div style="display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap;padding:12px 14px;background:#f8fafc;border:1px solid #e6ebf5;border-radius:10px;">
						<div>
							<strong style="display:block;font-size:14.5px;color:#0f172a;"><?php echo esc_html( $c['course_title'] ); ?></strong>
							<span style="font-size:12px;color:#64748b;">
								Código: <code><?php echo esc_html( $c['code'] ); ?></code> · Emitido: <?php echo esc_html( $c['issued_long'] ); ?> · <?php echo esc_html( $c['grade_label'] ); ?>
							</span>
						</div>
						<a href="<?php echo esc_url( $c['public_url'] ); ?>" target="_blank" rel="noopener"
						   style="display:inline-flex;align-items:center;gap:6px;padding:8px 14px;border-radius:8px;background:linear-gradient(135deg,#1d4ed8,#4f46e5);color:#ffffff;font-size:13px;font-weight:600;text-decoration:none;">
							Ver / Descargar PDF
						</a>
					</div>
				<?php endforeach; ?>
			</div>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * AJAX: List certificates with KPIs and filters.
	 */
	public static function handle_ajax_list() {
		if ( ! cap_ia_user_can_access() ) {
			wp_send_json_error( array( 'message' => 'No tienes permisos para consultar certificados.' ), 403 );
		}
		check_ajax_referer( 'cap_ia_ajax_nonce', 'nonce' );

		$res         = self::query_certificates(
			array(
				'search'    => isset( $_POST['search'] ) ? sanitize_text_field( wp_unslash( $_POST['search'] ) ) : '',
				'course_id' => isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0,
				'status'    => isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : 'all',
				'date'      => isset( $_POST['date'] ) ? sanitize_text_field( wp_unslash( $_POST['date'] ) ) : '',
				'page'      => isset( $_POST['page'] ) ? absint( $_POST['page'] ) : 1,
				'per_page'  => isset( $_POST['per_page'] ) ? absint( $_POST['per_page'] ) : 15,
			)
		);
		$res['kpis'] = self::get_kpis();

		wp_send_json_success( $res );
	}

	/**
	 * AJAX: Return enrolled students & default metadata for a selected course (Issue modal).
	 */
	public static function handle_ajax_course_candidates() {
		if ( ! cap_ia_user_can_access() ) {
			wp_send_json_error( array( 'message' => 'No tienes permisos.' ), 403 );
		}
		check_ajax_referer( 'cap_ia_ajax_nonce', 'nonce' );

		$course_id = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0;
		$meta      = self::get_course_cert_meta( $course_id );
		$enrolled  = array();

		if ( $course_id > 0 && class_exists( 'Cap_IA_Students_Directory' ) ) {
			$res = Cap_IA_Students_Directory::query_enrollments(
				array(
					'course_id' => $course_id,
					'no_limit'  => true,
					'sort'      => 'name_asc',
				)
			);
			foreach ( $res['items'] as $item ) {
				$enrolled[] = array(
					'user_id'      => $item['user_id'],
					'name'         => $item['name'],
					'email'        => $item['email'],
					'status_label' => $item['status_label'],
					'progress_pct' => $item['progress_pct'],
				);
			}
		}

		wp_send_json_success(
			array(
				'meta'     => $meta,
				'students' => $enrolled,
			)
		);
	}

	/**
	 * AJAX: Manually issue a certificate from the admin modal.
	 */
	public static function handle_ajax_issue() {
		if ( ! cap_ia_user_can_access() ) {
			wp_send_json_error( array( 'message' => 'No tienes permisos para emitir certificados.' ), 403 );
		}
		check_ajax_referer( 'cap_ia_ajax_nonce', 'nonce' );

		$course_id = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0;
		$user_id   = isset( $_POST['user_id'] ) ? absint( $_POST['user_id'] ) : 0;

		$res = self::issue_certificate(
			array(
				'user_id'         => $user_id,
				'course_id'       => $course_id,
				'student_name'    => isset( $_POST['student_name'] ) ? sanitize_text_field( wp_unslash( $_POST['student_name'] ) ) : '',
				'student_email'   => isset( $_POST['student_email'] ) ? sanitize_email( wp_unslash( $_POST['student_email'] ) ) : '',
				'grade'           => isset( $_POST['grade'] ) && '' !== $_POST['grade'] ? (float) $_POST['grade'] : 100.0,
				'hours_label'     => isset( $_POST['hours_label'] ) ? sanitize_text_field( wp_unslash( $_POST['hours_label'] ) ) : '',
				'instructor_name' => isset( $_POST['instructor_name'] ) ? sanitize_text_field( wp_unslash( $_POST['instructor_name'] ) ) : '',
				'signer_name'     => isset( $_POST['signer_name'] ) ? sanitize_text_field( wp_unslash( $_POST['signer_name'] ) ) : 'Dirección Académica',
				'notes'           => isset( $_POST['notes'] ) ? sanitize_textarea_field( wp_unslash( $_POST['notes'] ) ) : '',
			),
			false
		);

		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ), 400 );
		}

		wp_send_json_success(
			array(
				'certificate' => $res,
				'kpis'        => self::get_kpis(),
				'message'     => 'Certificado emitido correctamente con código ' . $res['code'] . '.',
			)
		);
	}

	/**
	 * AJAX: Sync already-finished LearnPress enrollments into certificates.
	 */
	public static function handle_ajax_sync() {
		if ( ! cap_ia_user_can_access() ) {
			wp_send_json_error( array( 'message' => 'No tienes permisos para sincronizar certificados.' ), 403 );
		}
		check_ajax_referer( 'cap_ia_ajax_nonce', 'nonce' );

		$counts = self::sync_completed_learnpress_courses();
		$msg    = $counts['created'] > 0
			? sprintf( 'Se emitieron %d certificados nuevos para estudiantes aprobados/finalizados (%d ya existían).', $counts['created'], $counts['skipped'] )
			: sprintf( 'Todos los estudiantes finalizados ya contaban con certificado (%d verificados).', $counts['skipped'] );

		wp_send_json_success(
			array(
				'created' => $counts['created'],
				'skipped' => $counts['skipped'],
				'kpis'    => self::get_kpis(),
				'message' => $msg,
			)
		);
	}

	/**
	 * AJAX: Toggle certificate between valid and revoked (Anular / Reactivar).
	 */
	public static function handle_ajax_toggle_status() {
		if ( ! cap_ia_user_can_access() ) {
			wp_send_json_error( array( 'message' => 'No tienes permisos para modificar certificados.' ), 403 );
		}
		check_ajax_referer( 'cap_ia_ajax_nonce', 'nonce' );
		self::ensure_table();

		$cert_id = isset( $_POST['cert_id'] ) ? absint( $_POST['cert_id'] ) : 0;
		$status  = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : '';

		if ( $cert_id <= 0 || ! in_array( $status, array( 'valid', 'revoked' ), true ) ) {
			wp_send_json_error( array( 'message' => 'Parámetros inválidos.' ), 400 );
		}

		global $wpdb;
		$table = self::get_table_name();

		$wpdb->update(
			$table,
			array(
				'status'     => $status,
				'revoked_at' => 'revoked' === $status ? current_time( 'mysql' ) : null,
			),
			array( 'id' => $cert_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);

		wp_send_json_success(
			array(
				'id'      => $cert_id,
				'status'  => $status,
				'kpis'    => self::get_kpis(),
				'message' => 'revoked' === $status ? 'Certificado anulado correctamente.' : 'Certificado reactivado como válido.',
			)
		);
	}

	/**
	 * AJAX: Permanently delete a certificate record.
	 */
	public static function handle_ajax_delete() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Solo un administrador puede eliminar certificados.' ), 403 );
		}
		check_ajax_referer( 'cap_ia_ajax_nonce', 'nonce' );
		self::ensure_table();

		$cert_id = isset( $_POST['cert_id'] ) ? absint( $_POST['cert_id'] ) : 0;
		if ( $cert_id <= 0 ) {
			wp_send_json_error( array( 'message' => 'Certificado inválido.' ), 400 );
		}

		global $wpdb;
		$wpdb->delete( self::get_table_name(), array( 'id' => $cert_id ), array( '%d' ) );

		wp_send_json_success(
			array(
				'id'      => $cert_id,
				'kpis'    => self::get_kpis(),
				'message' => 'Certificado eliminado permanentemente.',
			)
		);
	}

	/**
	 * Admin-Post: Export filtered certificates to UTF-8 BOM CSV.
	 */
	public static function handle_export_csv() {
		if ( ! cap_ia_user_can_access() ) {
			wp_die( esc_html__( 'No tienes permisos para exportar certificados.', 'capacitamente-ia-cursos' ) );
		}
		check_admin_referer( 'cap_ia_export_certificates_csv' );

		$res = self::query_certificates(
			array(
				'search'    => isset( $_GET['search'] ) ? sanitize_text_field( wp_unslash( $_GET['search'] ) ) : '',
				'course_id' => isset( $_GET['course_id'] ) ? absint( $_GET['course_id'] ) : 0,
				'status'    => isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : 'all',
				'date'      => isset( $_GET['date'] ) ? sanitize_text_field( wp_unslash( $_GET['date'] ) ) : '',
				'no_limit'  => true,
			)
		);

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=capacitamente-certificados-' . gmdate( 'Y-m-d' ) . '.csv' );

		$out = fopen( 'php://output', 'w' );
		if ( false === $out ) {
			exit;
		}
		fwrite( $out, "\xEF\xBB\xBF" );

		fputcsv(
			$out,
			array(
				'Código',
				'Estudiante',
				'Correo',
				'Curso',
				'Categoría',
				'Calificación',
				'Horas',
				'Instructor',
				'Fecha de emisión',
				'Estado',
				'URL de verificación',
			)
		);

		foreach ( $res['items'] as $c ) {
			fputcsv(
				$out,
				array(
					$c['code'],
					$c['student_name'],
					$c['student_email'],
					$c['course_title'],
					$c['category_name'],
					$c['grade_label'],
					$c['hours_label'],
					$c['instructor_name'],
					$c['issued_human'],
					$c['status_label'],
					$c['public_url'],
				)
			);
		}

		fclose( $out );
		exit;
	}
}
