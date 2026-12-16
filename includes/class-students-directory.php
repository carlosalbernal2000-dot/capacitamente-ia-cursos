<?php
/**
 * Enrolled Students Directory & Course Students Modal Backend.
 * Queries real LearnPress enrollment & progress tables (`learnpress_user_items`,
 * `learnpress_sections`, `learnpress_section_items`, `wp_users`) with server-side
 * filtering, pagination, student profile drill-down, and UTF-8 CSV export.
 */

defined( 'ABSPATH' ) || exit;

class Cap_IA_Students_Directory {

	/**
	 * Register AJAX and admin-post hooks.
	 */
	public static function init() {
		add_action( 'wp_ajax_cap_ia_list_students', array( __CLASS__, 'handle_ajax_list_students' ) );
		add_action( 'wp_ajax_cap_ia_get_course_students', array( __CLASS__, 'handle_ajax_course_students' ) );
		add_action( 'wp_ajax_cap_ia_get_student_detail', array( __CLASS__, 'handle_ajax_student_detail' ) );
		add_action( 'admin_post_cap_ia_export_students_csv', array( __CLASS__, 'handle_export_csv' ) );
	}

	/**
	 * Check whether LearnPress user_items table exists and inspect optional columns.
	 *
	 * @return array{exists: bool, table: string, has_graduation: bool}
	 */
	private static function get_user_items_schema() {
		global $wpdb;
		$table = $wpdb->prefix . 'learnpress_user_items';

		$exists = ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table );
		if ( ! $exists ) {
			return array(
				'exists'         => false,
				'table'          => $table,
				'has_graduation' => false,
			);
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$grad_col = $wpdb->get_var( "SHOW COLUMNS FROM {$table} LIKE 'graduation'" );

		return array(
			'exists'         => true,
			'table'          => $table,
			'has_graduation' => ! empty( $grad_col ),
		);
	}

	/**
	 * Map course_id => total curriculum items (lessons + quizzes).
	 *
	 * @param array<int, int> $course_ids Course IDs.
	 * @return array<int, int>
	 */
	private static function get_course_item_totals( $course_ids ) {
		$totals = array();
		if ( empty( $course_ids ) ) {
			return $totals;
		}

		global $wpdb;
		$tbl_sections      = $wpdb->prefix . 'learnpress_sections';
		$tbl_section_items = $wpdb->prefix . 'learnpress_section_items';

		if (
			$wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $tbl_sections ) ) !== $tbl_sections ||
			$wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $tbl_section_items ) ) !== $tbl_section_items
		) {
			return $totals;
		}

		$ids_sql = implode( ',', array_map( 'absint', array_unique( $course_ids ) ) );
		if ( '' === $ids_sql ) {
			return $totals;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			"SELECT s.section_course_id AS course_id, COUNT(*) AS cnt
			 FROM {$tbl_section_items} si
			 INNER JOIN {$tbl_sections} s ON s.section_id = si.section_id
			 WHERE s.section_course_id IN ({$ids_sql})
			   AND si.item_type IN ('lp_lesson', 'lp_quiz')
			 GROUP BY s.section_course_id",
			ARRAY_A
		);

		if ( is_array( $rows ) ) {
			foreach ( $rows as $r ) {
				$totals[ (int) $r['course_id'] ] = (int) $r['cnt'];
			}
		}

		return $totals;
	}

	/**
	 * Map parent user_item_id => completed child lessons/quizzes count.
	 *
	 * @param array<int, int> $parent_ids Course user_item_ids.
	 * @return array<int, int>
	 */
	private static function get_completed_children_counts( $parent_ids ) {
		$counts = array();
		if ( empty( $parent_ids ) ) {
			return $counts;
		}

		global $wpdb;
		$tbl     = $wpdb->prefix . 'learnpress_user_items';
		$ids_sql = implode( ',', array_map( 'absint', array_unique( $parent_ids ) ) );
		if ( '' === $ids_sql ) {
			return $counts;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			"SELECT parent_id, COUNT(*) AS cnt
			 FROM {$tbl}
			 WHERE parent_id IN ({$ids_sql})
			   AND item_type IN ('lp_lesson', 'lp_quiz')
			   AND status = 'completed'
			 GROUP BY parent_id",
			ARRAY_A
		);

		if ( is_array( $rows ) ) {
			foreach ( $rows as $r ) {
				$counts[ (int) $r['parent_id'] ] = (int) $r['cnt'];
			}
		}

		return $counts;
	}

	/**
	 * Normalize LearnPress status + graduation into unified key, Spanish label, and CSS class.
	 *
	 * @param string $status     Raw status.
	 * @param string $graduation Raw graduation.
	 * @return array{key: string, label: string, badge: string}
	 */
	private static function normalize_status( $status, $graduation = '' ) {
		$status = strtolower( trim( (string) $status ) );
		$grad   = strtolower( trim( (string) $graduation ) );

		if ( 'passed' === $grad || 'passed' === $status ) {
			return array(
				'key'   => 'passed',
				'label' => 'Aprobado',
				'badge' => 'is-passed',
			);
		}

		if ( 'failed' === $grad || 'failed' === $status ) {
			return array(
				'key'   => 'failed',
				'label' => 'Reprobado',
				'badge' => 'is-failed',
			);
		}

		if ( 'finished' === $status || 'completed' === $status ) {
			return array(
				'key'   => 'finished',
				'label' => 'Finalizado',
				'badge' => 'is-finished',
			);
		}

		if ( 'in-progress' === $grad || 'in-progress' === $status ) {
			return array(
				'key'   => 'in-progress',
				'label' => 'En progreso',
				'badge' => 'is-progress',
			);
		}

		return array(
			'key'   => 'enrolled',
			'label' => 'Inscrito',
			'badge' => 'is-enrolled',
		);
	}

	/**
	 * Build 1-2 uppercase initials from a display name.
	 *
	 * @param string $name Display name.
	 * @return string
	 */
	private static function make_initials( $name ) {
		$parts = preg_split( '/\s+/', trim( (string) $name ) );
		if ( ! is_array( $parts ) || empty( $parts[0] ) ) {
			return 'E';
		}
		$first = mb_substr( $parts[0], 0, 1, 'UTF-8' );
		$last  = isset( $parts[1] ) && '' !== $parts[1] ? mb_substr( $parts[1], 0, 1, 'UTF-8' ) : '';
		return mb_strtoupper( $first . $last, 'UTF-8' );
	}

	/**
	 * Format MySQL datetime safely into d/m/Y H:i or em-dash when empty/zero.
	 *
	 * @param string|null $dt Datetime string.
	 * @return string
	 */
	private static function format_datetime( $dt ) {
		$dt = trim( (string) $dt );
		if ( '' === $dt || 0 === strpos( $dt, '0000-00-00' ) ) {
			return '—';
		}
		return (string) mysql2date( 'd/m/Y H:i', $dt );
	}

	/**
	 * Compute global KPI summary for the Students submodule.
	 *
	 * @return array<string, int>
	 */
	public static function get_global_kpis() {
		$schema = self::get_user_items_schema();
		if ( ! $schema['exists'] ) {
			return array(
				'unique_students'   => 0,
				'total_enrollments' => 0,
				'in_progress'       => 0,
				'completed'         => 0,
			);
		}

		global $wpdb;
		$tbl       = $schema['table'];
		$grad_expr = $schema['has_graduation'] ? 'ui.graduation' : "''";

		// Latest enrollment per (user_id, item_id) for existing courses and users.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row(
			"SELECT
				COUNT(DISTINCT ui.user_id) AS unique_students,
				COUNT(*) AS total_enrollments,
				SUM(CASE WHEN ui.status IN ('finished', 'passed', 'failed') OR {$grad_expr} IN ('passed', 'failed') THEN 1 ELSE 0 END) AS completed,
				SUM(CASE WHEN ui.status IN ('enrolled', 'in-progress') AND {$grad_expr} NOT IN ('passed', 'failed') THEN 1 ELSE 0 END) AS in_progress
			 FROM {$tbl} ui
			 INNER JOIN (
				SELECT MAX(user_item_id) AS max_id
				FROM {$tbl}
				WHERE item_type = 'lp_course'
				  AND status IN ('enrolled', 'in-progress', 'finished', 'passed', 'failed')
				GROUP BY user_id, item_id
			 ) latest ON latest.max_id = ui.user_item_id
			 INNER JOIN {$wpdb->users} u ON u.ID = ui.user_id
			 INNER JOIN {$wpdb->posts} p ON p.ID = ui.item_id AND p.post_type = 'lp_course'",
			ARRAY_A
		);

		return array(
			'unique_students'   => isset( $row['unique_students'] ) ? (int) $row['unique_students'] : 0,
			'total_enrollments' => isset( $row['total_enrollments'] ) ? (int) $row['total_enrollments'] : 0,
			'in_progress'       => isset( $row['in_progress'] ) ? (int) $row['in_progress'] : 0,
			'completed'         => isset( $row['completed'] ) ? (int) $row['completed'] : 0,
		);
	}

	/**
	 * Query latest enrollments with filters, sorting, and pagination.
	 *
	 * @param array<string, mixed> $args Query filters.
	 * @return array<string, mixed>
	 */
	public static function query_enrollments( $args = array() ) {
		$schema = self::get_user_items_schema();
		if ( ! $schema['exists'] ) {
			return array(
				'items'       => array(),
				'total'       => 0,
				'page'        => 1,
				'per_page'    => 15,
				'total_pages' => 1,
			);
		}

		global $wpdb;
		$tbl       = $schema['table'];
		$grad_col  = $schema['has_graduation'] ? 'ui.graduation' : "'' AS graduation";
		$grad_expr = $schema['has_graduation'] ? 'ui.graduation' : "''";

		$course_id = isset( $args['course_id'] ) ? absint( $args['course_id'] ) : 0;
		$status    = isset( $args['status'] ) ? sanitize_key( (string) $args['status'] ) : 'all';
		$search    = isset( $args['search'] ) ? trim( (string) $args['search'] ) : '';
		$sort      = isset( $args['sort'] ) ? sanitize_key( (string) $args['sort'] ) : 'recent';
		$page      = isset( $args['page'] ) ? max( 1, absint( $args['page'] ) ) : 1;
		$per_page  = isset( $args['per_page'] ) ? absint( $args['per_page'] ) : 15;
		$no_limit  = ! empty( $args['no_limit'] );

		if ( ! $no_limit ) {
			$per_page = max( 5, min( 200, $per_page ) );
		}

		$where  = array( '1=1' );
		$params = array();

		if ( $course_id > 0 ) {
			$where[]  = 'ui.item_id = %d';
			$params[] = $course_id;
		}

		if ( 'completed' === $status ) {
			$where[] = "(ui.status IN ('finished', 'passed') OR {$grad_expr} = 'passed')";
		} elseif ( 'passed' === $status ) {
			$where[] = "(ui.status = 'passed' OR {$grad_expr} = 'passed')";
		} elseif ( 'failed' === $status ) {
			$where[] = "(ui.status = 'failed' OR {$grad_expr} = 'failed')";
		} elseif ( 'in_progress' === $status ) {
			$where[] = "(ui.status IN ('enrolled', 'in-progress') AND {$grad_expr} NOT IN ('passed', 'failed'))";
		}

		if ( '' !== $search ) {
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$where[]  = '(u.display_name LIKE %s OR u.user_email LIKE %s OR u.user_login LIKE %s OR p.post_title LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		$where_sql = implode( ' AND ', $where );

		$from_sql = "
			FROM {$tbl} ui
			INNER JOIN (
				SELECT MAX(user_item_id) AS max_id
				FROM {$tbl}
				WHERE item_type = 'lp_course'
				  AND status IN ('enrolled', 'in-progress', 'finished', 'passed', 'failed')
				GROUP BY user_id, item_id
			) latest ON latest.max_id = ui.user_item_id
			INNER JOIN {$wpdb->users} u ON u.ID = ui.user_id
			INNER JOIN {$wpdb->posts} p ON p.ID = ui.item_id AND p.post_type = 'lp_course'
			WHERE {$where_sql}
		";

		// Total count.
		$count_sql = "SELECT COUNT(*) {$from_sql}";
		if ( ! empty( $params ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$total = (int) $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) );
		} else {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$total = (int) $wpdb->get_var( $count_sql );
		}

		$order_sql = 'ORDER BY ui.start_time DESC, ui.user_item_id DESC';
		if ( 'name_asc' === $sort ) {
			$order_sql = 'ORDER BY u.display_name ASC, ui.start_time DESC';
		} elseif ( 'course_asc' === $sort ) {
			$order_sql = 'ORDER BY p.post_title ASC, u.display_name ASC';
		} elseif ( 'oldest' === $sort ) {
			$order_sql = 'ORDER BY ui.start_time ASC, ui.user_item_id ASC';
		}

		$select_sql = "
			SELECT
				ui.user_item_id,
				ui.user_id,
				ui.item_id AS course_id,
				ui.start_time,
				ui.end_time,
				ui.status,
				{$grad_col},
				u.display_name,
				u.user_email,
				u.user_login,
				p.post_title AS course_title
			{$from_sql}
			{$order_sql}
		";

		$total_pages = $no_limit ? 1 : max( 1, (int) ceil( $total / $per_page ) );
		if ( $page > $total_pages ) {
			$page = $total_pages;
		}

		if ( ! $no_limit ) {
			$offset        = ( $page - 1 ) * $per_page;
			$select_sql   .= ' LIMIT %d OFFSET %d';
			$query_params  = array_merge( $params, array( $per_page, $offset ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$rows = $wpdb->get_results( $wpdb->prepare( $select_sql, $query_params ), ARRAY_A );
		} elseif ( ! empty( $params ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$rows = $wpdb->get_results( $wpdb->prepare( $select_sql, $params ), ARRAY_A );
		} else {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$rows = $wpdb->get_results( $select_sql, ARRAY_A );
		}

		$items = self::hydrate_enrollment_rows( is_array( $rows ) ? $rows : array() );

		return array(
			'items'       => $items,
			'total'       => $total,
			'page'        => $page,
			'per_page'    => $per_page,
			'total_pages' => $total_pages,
		);
	}

	/**
	 * Query grouped unique students (1 row per student with courses count & average progress).
	 *
	 * @param array<string, mixed> $args Query filters.
	 * @return array<string, mixed>
	 */
	public static function query_grouped_students( $args = array() ) {
		$schema = self::get_user_items_schema();
		if ( ! $schema['exists'] ) {
			return array(
				'items'       => array(),
				'total'       => 0,
				'page'        => 1,
				'per_page'    => 15,
				'total_pages' => 1,
			);
		}

		global $wpdb;
		$tbl       = $schema['table'];
		$grad_expr = $schema['has_graduation'] ? 'ui.graduation' : "''";

		$course_id = isset( $args['course_id'] ) ? absint( $args['course_id'] ) : 0;
		$status    = isset( $args['status'] ) ? sanitize_key( (string) $args['status'] ) : 'all';
		$search    = isset( $args['search'] ) ? trim( (string) $args['search'] ) : '';
		$sort      = isset( $args['sort'] ) ? sanitize_key( (string) $args['sort'] ) : 'recent';
		$page      = isset( $args['page'] ) ? max( 1, absint( $args['page'] ) ) : 1;
		$per_page  = isset( $args['per_page'] ) ? max( 5, min( 200, absint( $args['per_page'] ) ) ) : 15;

		$where  = array( '1=1' );
		$params = array();

		if ( $course_id > 0 ) {
			$where[]  = 'ui.item_id = %d';
			$params[] = $course_id;
		}

		if ( 'completed' === $status ) {
			$where[] = "(ui.status IN ('finished', 'passed') OR {$grad_expr} = 'passed')";
		} elseif ( 'passed' === $status ) {
			$where[] = "(ui.status = 'passed' OR {$grad_expr} = 'passed')";
		} elseif ( 'failed' === $status ) {
			$where[] = "(ui.status = 'failed' OR {$grad_expr} = 'failed')";
		} elseif ( 'in_progress' === $status ) {
			$where[] = "(ui.status IN ('enrolled', 'in-progress') AND {$grad_expr} NOT IN ('passed', 'failed'))";
		}

		if ( '' !== $search ) {
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$where[]  = '(u.display_name LIKE %s OR u.user_email LIKE %s OR u.user_login LIKE %s OR p.post_title LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		$where_sql = implode( ' AND ', $where );

		$from_sql = "
			FROM {$tbl} ui
			INNER JOIN (
				SELECT MAX(user_item_id) AS max_id
				FROM {$tbl}
				WHERE item_type = 'lp_course'
				  AND status IN ('enrolled', 'in-progress', 'finished', 'passed', 'failed')
				GROUP BY user_id, item_id
			) latest ON latest.max_id = ui.user_item_id
			INNER JOIN {$wpdb->users} u ON u.ID = ui.user_id
			INNER JOIN {$wpdb->posts} p ON p.ID = ui.item_id AND p.post_type = 'lp_course'
			WHERE {$where_sql}
		";

		$count_sql = "SELECT COUNT(DISTINCT ui.user_id) {$from_sql}";
		if ( ! empty( $params ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$total = (int) $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) );
		} else {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$total = (int) $wpdb->get_var( $count_sql );
		}

		$total_pages = max( 1, (int) ceil( $total / $per_page ) );
		if ( $page > $total_pages ) {
			$page = $total_pages;
		}
		$offset = ( $page - 1 ) * $per_page;

		$order_sql = 'ORDER BY last_enrolled DESC, u.display_name ASC';
		if ( 'name_asc' === $sort ) {
			$order_sql = 'ORDER BY u.display_name ASC';
		} elseif ( 'courses_desc' === $sort ) {
			$order_sql = 'ORDER BY courses_count DESC, last_enrolled DESC';
		} elseif ( 'oldest' === $sort ) {
			$order_sql = 'ORDER BY last_enrolled ASC';
		}

		$sql = "
			SELECT
				u.ID AS user_id,
				u.display_name,
				u.user_email,
				u.user_login,
				u.user_registered,
				COUNT(*) AS courses_count,
				SUM(CASE WHEN ui.status IN ('finished', 'passed') OR {$grad_expr} = 'passed' THEN 1 ELSE 0 END) AS completed_count,
				MAX(ui.start_time) AS last_enrolled,
				GROUP_CONCAT(DISTINCT p.post_title ORDER BY ui.start_time DESC SEPARATOR ' || ') AS course_names
			{$from_sql}
			GROUP BY u.ID, u.display_name, u.user_email, u.user_login, u.user_registered
			{$order_sql}
			LIMIT %d OFFSET %d
		";

		$query_params = array_merge( $params, array( $per_page, $offset ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $query_params ), ARRAY_A );

		$items = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $r ) {
				$name         = trim( (string) $r['display_name'] );
				$email        = (string) $r['user_email'];
				$courses_cnt  = (int) $r['courses_count'];
				$done_cnt     = (int) $r['completed_count'];
				$names_raw    = isset( $r['course_names'] ) ? explode( ' || ', (string) $r['course_names'] ) : array();
				$names_clean  = array_values(
					array_filter(
						array_map(
							function ( $t ) {
								return html_entity_decode( trim( (string) $t ), ENT_QUOTES, 'UTF-8' );
							},
							$names_raw
						)
					)
				);

				$items[] = array(
					'user_id'         => (int) $r['user_id'],
					'name'            => '' !== $name ? $name : (string) $r['user_login'],
					'email'           => $email,
					'username'        => (string) $r['user_login'],
					'initials'        => self::make_initials( '' !== $name ? $name : (string) $r['user_login'] ),
					'avatar_url'      => (string) get_avatar_url( (int) $r['user_id'], array( 'size' => 64 ) ),
					'registered_at'   => self::format_datetime( (string) $r['user_registered'] ),
					'courses_count'   => $courses_cnt,
					'completed_count' => $done_cnt,
					'in_progress_cnt' => max( 0, $courses_cnt - $done_cnt ),
					'last_enrolled'   => self::format_datetime( (string) $r['last_enrolled'] ),
					'course_preview'  => array_slice( $names_clean, 0, 2 ),
					'more_courses'    => max( 0, count( $names_clean ) - 2 ),
				);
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
	 * Hydrate raw enrollment SQL rows with progress %, formatted dates, avatars, and links.
	 *
	 * @param array<int, array<string, mixed>> $rows Raw DB rows.
	 * @return array<int, array<string, mixed>>
	 */
	private static function hydrate_enrollment_rows( $rows ) {
		if ( empty( $rows ) ) {
			return array();
		}

		$course_ids = array();
		$parent_ids = array();
		foreach ( $rows as $r ) {
			$course_ids[] = (int) $r['course_id'];
			$parent_ids[] = (int) $r['user_item_id'];
		}

		$totals_map    = self::get_course_item_totals( $course_ids );
		$completed_map = self::get_completed_children_counts( $parent_ids );

		$items = array();
		foreach ( $rows as $r ) {
			$uid         = (int) $r['user_id'];
			$cid         = (int) $r['course_id'];
			$ui_id       = (int) $r['user_item_id'];
			$name        = trim( (string) $r['display_name'] );
			$display     = '' !== $name ? $name : (string) $r['user_login'];
			$st          = self::normalize_status( (string) $r['status'], isset( $r['graduation'] ) ? (string) $r['graduation'] : '' );
			$total_items = isset( $totals_map[ $cid ] ) ? $totals_map[ $cid ] : 0;
			$done_items  = isset( $completed_map[ $ui_id ] ) ? $completed_map[ $ui_id ] : 0;

			if ( $total_items > 0 ) {
				$pct = (int) min( 100, round( ( $done_items / $total_items ) * 100 ) );
			} else {
				$pct = in_array( $st['key'], array( 'finished', 'passed' ), true ) ? 100 : 0;
			}

			$items[] = array(
				'user_item_id'    => $ui_id,
				'user_id'         => $uid,
				'name'            => $display,
				'email'           => (string) $r['user_email'],
				'username'        => (string) $r['user_login'],
				'initials'        => self::make_initials( $display ),
				'avatar_url'      => (string) get_avatar_url( $uid, array( 'size' => 64 ) ),
				'course_id'       => $cid,
				'course_title'    => html_entity_decode( (string) $r['course_title'], ENT_QUOTES, 'UTF-8' ),
				'enrolled_at'     => self::format_datetime( (string) $r['start_time'] ),
				'finished_at'     => self::format_datetime( (string) $r['end_time'] ),
				'status_key'      => $st['key'],
				'status_label'    => $st['label'],
				'status_badge'    => $st['badge'],
				'completed_items' => $done_items,
				'total_items'     => $total_items,
				'progress_pct'    => $pct,
				'course_url'      => (string) get_permalink( $cid ),
				'update_ia_url'   => admin_url( 'admin.php?page=' . CAP_IA_MENU_SLUG . '&tab=actualizar&course_id=' . $cid ),
			);
		}

		return $items;
	}

	/**
	 * Retrieve all courses list for filter dropdowns.
	 *
	 * @return array<int, array{id: int, title: string}>
	 */
	public static function get_courses_filter_options() {
		$posts = get_posts(
			array(
				'post_type'      => 'lp_course',
				'post_status'    => array( 'publish', 'draft', 'pending', 'private' ),
				'posts_per_page' => -1,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);

		$opts = array();
		foreach ( $posts as $p ) {
			$opts[] = array(
				'id'    => (int) $p->ID,
				'title' => html_entity_decode( (string) $p->post_title, ENT_QUOTES, 'UTF-8' ),
			);
		}
		return $opts;
	}

	/**
	 * Build full single-student profile with all enrolled courses.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function get_student_detail( $user_id ) {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return new WP_Error( 'cap_ia_invalid_user', 'El estudiante no existe.' );
		}

		$schema = self::get_user_items_schema();
		$courses = array();

		if ( $schema['exists'] ) {
			global $wpdb;
			$tbl      = $schema['table'];
			$grad_col = $schema['has_graduation'] ? 'ui.graduation' : "'' AS graduation";

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT
						ui.user_item_id,
						ui.user_id,
						ui.item_id AS course_id,
						ui.start_time,
						ui.end_time,
						ui.status,
						{$grad_col},
						u.display_name,
						u.user_email,
						u.user_login,
						p.post_title AS course_title
					 FROM {$tbl} ui
					 INNER JOIN (
						SELECT MAX(user_item_id) AS max_id
						FROM {$tbl}
						WHERE item_type = 'lp_course'
						  AND user_id = %d
						  AND status IN ('enrolled', 'in-progress', 'finished', 'passed', 'failed')
						GROUP BY user_id, item_id
					 ) latest ON latest.max_id = ui.user_item_id
					 INNER JOIN {$wpdb->users} u ON u.ID = ui.user_id
					 INNER JOIN {$wpdb->posts} p ON p.ID = ui.item_id AND p.post_type = 'lp_course'
					 ORDER BY ui.start_time DESC",
					$user_id
				),
				ARRAY_A
			);

			$courses = self::hydrate_enrollment_rows( is_array( $rows ) ? $rows : array() );
		}

		$completed = 0;
		$sum_pct   = 0;
		foreach ( $courses as $c ) {
			if ( in_array( $c['status_key'], array( 'finished', 'passed' ), true ) ) {
				$completed++;
			}
			$sum_pct += (int) $c['progress_pct'];
		}

		$avg_pct = ! empty( $courses ) ? (int) round( $sum_pct / count( $courses ) ) : 0;
		$display = '' !== trim( (string) $user->display_name ) ? (string) $user->display_name : (string) $user->user_login;

		return array(
			'student' => array(
				'user_id'       => (int) $user->ID,
				'name'          => $display,
				'email'         => (string) $user->user_email,
				'username'      => (string) $user->user_login,
				'initials'      => self::make_initials( $display ),
				'avatar_url'    => (string) get_avatar_url( (int) $user->ID, array( 'size' => 96 ) ),
				'registered_at' => self::format_datetime( (string) $user->user_registered ),
				'edit_user_url' => current_user_can( 'edit_users' ) ? (string) get_edit_user_link( (int) $user->ID ) : '',
				'total_courses' => count( $courses ),
				'completed'     => $completed,
				'avg_progress'  => $avg_pct,
			),
			'courses' => $courses,
		);
	}

	/**
	 * AJAX: List enrollments or grouped students for the Estudiantes submodule.
	 */
	public static function handle_ajax_list_students() {
		if ( ! cap_ia_user_can_access() ) {
			wp_send_json_error( array( 'message' => 'No tienes permisos para consultar estudiantes.' ), 403 );
		}

		check_ajax_referer( 'cap_ia_ajax_nonce', 'nonce' );

		$mode = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : 'enrollments';
		$args = array(
			'course_id' => isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0,
			'status'    => isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : 'all',
			'search'    => isset( $_POST['search'] ) ? sanitize_text_field( wp_unslash( $_POST['search'] ) ) : '',
			'sort'      => isset( $_POST['sort'] ) ? sanitize_key( wp_unslash( $_POST['sort'] ) ) : 'recent',
			'page'      => isset( $_POST['page'] ) ? absint( $_POST['page'] ) : 1,
			'per_page'  => isset( $_POST['per_page'] ) ? absint( $_POST['per_page'] ) : 15,
		);

		$result         = 'grouped' === $mode ? self::query_grouped_students( $args ) : self::query_enrollments( $args );
		$result['mode'] = 'grouped' === $mode ? 'grouped' : 'enrollments';
		$result['kpis'] = self::get_global_kpis();

		wp_send_json_success( $result );
	}

	/**
	 * AJAX: Return enrolled students for a specific course (used by the Students badge modal in Ver Cursos).
	 */
	public static function handle_ajax_course_students() {
		if ( ! cap_ia_user_can_access() ) {
			wp_send_json_error( array( 'message' => 'No tienes permisos para ver los estudiantes inscritos.' ), 403 );
		}

		check_ajax_referer( 'cap_ia_ajax_nonce', 'nonce' );

		$course_id = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0;
		$post      = get_post( $course_id );

		if ( ! $post || 'lp_course' !== $post->post_type ) {
			wp_send_json_error( array( 'message' => 'Curso no encontrado en LearnPress.' ), 404 );
		}

		$res       = self::query_enrollments(
			array(
				'course_id' => $course_id,
				'no_limit'  => true,
				'sort'      => 'recent',
			)
		);
		$fake_stu  = absint( get_post_meta( $course_id, '_lp_students', true ) );
		$real_cnt  = count( $res['items'] );
		$export    = add_query_arg(
			array(
				'action'    => 'cap_ia_export_students_csv',
				'course_id' => $course_id,
				'_wpnonce'  => wp_create_nonce( 'cap_ia_export_students_csv' ),
			),
			admin_url( 'admin-post.php' )
		);

		wp_send_json_success(
			array(
				'course'        => array(
					'id'                 => $course_id,
					'title'              => html_entity_decode( (string) $post->post_title, ENT_QUOTES, 'UTF-8' ),
					'real_students'      => $real_cnt,
					'fake_students'      => $fake_stu,
					'displayed_students' => $real_cnt + $fake_stu,
				),
				'students'      => $res['items'],
				'export_url'    => $export,
				'directory_url' => admin_url( 'admin.php?page=' . CAP_IA_MENU_SLUG . '&tab=estudiantes&course_id=' . $course_id ),
			)
		);
	}

	/**
	 * AJAX: Return full profile + all courses for a single student.
	 */
	public static function handle_ajax_student_detail() {
		if ( ! cap_ia_user_can_access() ) {
			wp_send_json_error( array( 'message' => 'No tienes permisos para consultar el perfil del estudiante.' ), 403 );
		}

		check_ajax_referer( 'cap_ia_ajax_nonce', 'nonce' );

		$user_id = isset( $_POST['user_id'] ) ? absint( $_POST['user_id'] ) : 0;
		$detail  = self::get_student_detail( $user_id );

		if ( is_wp_error( $detail ) ) {
			wp_send_json_error( array( 'message' => $detail->get_error_message() ), 404 );
		}

		wp_send_json_success( $detail );
	}

	/**
	 * Admin-Post: Export filtered enrollments to UTF-8 BOM CSV.
	 */
	public static function handle_export_csv() {
		if ( ! cap_ia_user_can_access() ) {
			wp_die( esc_html__( 'No tienes permisos para exportar estudiantes.', 'capacitamente-ia-cursos' ) );
		}

		check_admin_referer( 'cap_ia_export_students_csv' );

		$course_id = isset( $_GET['course_id'] ) ? absint( $_GET['course_id'] ) : 0;
		$status    = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : 'all';
		$search    = isset( $_GET['search'] ) ? sanitize_text_field( wp_unslash( $_GET['search'] ) ) : '';

		$res = self::query_enrollments(
			array(
				'course_id' => $course_id,
				'status'    => $status,
				'search'    => $search,
				'no_limit'  => true,
				'sort'      => 'recent',
			)
		);

		$suffix = $course_id > 0 ? '-curso-' . $course_id : '';

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=capacitamente-estudiantes' . $suffix . '-' . gmdate( 'Y-m-d' ) . '.csv' );

		$out = fopen( 'php://output', 'w' );
		if ( false === $out ) {
			exit;
		}

		fwrite( $out, "\xEF\xBB\xBF" );

		fputcsv(
			$out,
			array(
				'ID Usuario',
				'Estudiante',
				'Correo electrónico',
				'Usuario',
				'ID Curso',
				'Curso',
				'Fecha de inscripción',
				'Fecha de finalización',
				'Estado',
				'Ítems completados',
				'Total ítems',
				'Progreso (%)',
			)
		);

		foreach ( $res['items'] as $row ) {
			fputcsv(
				$out,
				array(
					$row['user_id'],
					$row['name'],
					$row['email'],
					$row['username'],
					$row['course_id'],
					$row['course_title'],
					$row['enrolled_at'],
					$row['finished_at'],
					$row['status_label'],
					$row['completed_items'],
					$row['total_items'],
					$row['progress_pct'] . '%',
				)
			);
		}

		fclose( $out );
		exit;
	}
}
