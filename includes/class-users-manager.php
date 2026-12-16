<?php
/**
 * Administrator-Only Registered Users Manager.
 * Strictly restricted to `manage_options` (and `delete_users` for deletion).
 * Supports fast server-side search, role & enrollment filtering, pagination,
 * safe bulk/single deletion (never deletes self or other administrators), and UTF-8 CSV export.
 */

defined( 'ABSPATH' ) || exit;

class Cap_IA_Users_Manager {

	/**
	 * Register AJAX and admin-post endpoints.
	 */
	public static function init() {
		add_action( 'wp_ajax_cap_ia_list_users', array( __CLASS__, 'handle_ajax_list_users' ) );
		add_action( 'wp_ajax_cap_ia_delete_users', array( __CLASS__, 'handle_ajax_delete_users' ) );
		add_action( 'admin_post_cap_ia_export_users_csv', array( __CLASS__, 'handle_export_csv' ) );
	}

	/**
	 * Strict admin-only access guard.
	 *
	 * @return bool
	 */
	public static function user_can_manage() {
		return is_user_logged_in() && current_user_can( 'manage_options' );
	}

	/**
	 * Map WordPress role slugs to clean Spanish labels and badge classes.
	 *
	 * @param string $role Role slug.
	 * @return array{label: string, badge: string}
	 */
	private static function format_role( $role ) {
		$role = strtolower( trim( (string) $role ) );
		$map  = array(
			'administrator' => array( 'label' => 'Administrador', 'badge' => 'is-admin' ),
			'lp_teacher'    => array( 'label' => 'Instructor LP', 'badge' => 'is-instructor' ),
			'editor'        => array( 'label' => 'Editor', 'badge' => 'is-instructor' ),
			'author'        => array( 'label' => 'Autor', 'badge' => 'is-instructor' ),
			'shop_manager'  => array( 'label' => 'Gestor Tienda', 'badge' => 'is-instructor' ),
			'customer'      => array( 'label' => 'Cliente', 'badge' => 'is-student' ),
			'subscriber'    => array( 'label' => 'Suscriptor', 'badge' => 'is-sub' ),
		);

		if ( isset( $map[ $role ] ) ) {
			return $map[ $role ];
		}

		$wp_roles = wp_roles();
		if ( $wp_roles && isset( $wp_roles->role_names[ $role ] ) ) {
			return array(
				'label' => translate_user_role( $wp_roles->role_names[ $role ] ),
				'badge' => 'is-sub',
			);
		}

		return array(
			'label' => '' !== $role ? ucfirst( $role ) : 'Sin rol',
			'badge' => 'is-sub',
		);
	}

	/**
	 * Return available roles list with user counts for the filter dropdown.
	 *
	 * @return array<int, array{slug: string, label: string, count: int}>
	 */
	public static function get_role_options() {
		$counts = count_users();
		$avail  = isset( $counts['avail_roles'] ) && is_array( $counts['avail_roles'] ) ? $counts['avail_roles'] : array();
		$opts   = array();

		foreach ( $avail as $slug => $cnt ) {
			if ( (int) $cnt <= 0 || 'none' === $slug ) {
				continue;
			}
			$meta   = self::format_role( $slug );
			$opts[] = array(
				'slug'  => (string) $slug,
				'label' => $meta['label'],
				'count' => (int) $cnt,
			);
		}

		usort(
			$opts,
			function ( $a, $b ) {
				return $b['count'] - $a['count'];
			}
		);

		return $opts;
	}

	/**
	 * Compute fast global KPIs for registered users.
	 *
	 * @return array<string, int>
	 */
	public static function get_kpis() {
		global $wpdb;

		$counts = count_users();
		$total  = isset( $counts['total_users'] ) ? (int) $counts['total_users'] : 0;
		$avail  = isset( $counts['avail_roles'] ) && is_array( $counts['avail_roles'] ) ? $counts['avail_roles'] : array();

		$staff_roles = array( 'administrator', 'lp_teacher', 'editor', 'author', 'shop_manager' );
		$staff_cnt   = 0;
		foreach ( $staff_roles as $r ) {
			if ( isset( $avail[ $r ] ) ) {
				$staff_cnt += (int) $avail[ $r ];
			}
		}

		$students_cnt = max( 0, $total - $staff_cnt );
		$since_30d    = gmdate( 'Y-m-d H:i:s', time() - ( 30 * DAY_IN_SECONDS ) );

		$new_30d = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->users} WHERE user_registered >= %s",
				$since_30d
			)
		);

		return array(
			'total'    => $total,
			'students' => $students_cnt,
			'staff'    => $staff_cnt,
			'new_30d'  => $new_30d,
		);
	}

	/**
	 * Batch-fetch LearnPress enrolled courses count for a page of user IDs.
	 *
	 * @param array<int, int> $user_ids User IDs.
	 * @return array<int, int>
	 */
	private static function get_user_course_counts( $user_ids ) {
		$map = array();
		if ( empty( $user_ids ) ) {
			return $map;
		}

		global $wpdb;
		$tbl = $wpdb->prefix . 'learnpress_user_items';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $tbl ) ) !== $tbl ) {
			return $map;
		}

		$ids_sql = implode( ',', array_map( 'absint', array_unique( $user_ids ) ) );
		if ( '' === $ids_sql ) {
			return $map;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			"SELECT user_id, COUNT(DISTINCT item_id) AS cnt
			 FROM {$tbl}
			 WHERE item_type = 'lp_course'
			   AND user_id IN ({$ids_sql})
			   AND status IN ('enrolled', 'in-progress', 'finished', 'passed', 'failed')
			 GROUP BY user_id",
			ARRAY_A
		);

		if ( is_array( $rows ) ) {
			foreach ( $rows as $r ) {
				$map[ (int) $r['user_id'] ] = (int) $r['cnt'];
			}
		}

		return $map;
	}

	/**
	 * Query registered WordPress users with filters, sorting, and server-side pagination.
	 *
	 * @param array<string, mixed> $args Query filters.
	 * @return array<string, mixed>
	 */
	public static function query_users( $args = array() ) {
		global $wpdb;

		$search     = isset( $args['search'] ) ? trim( (string) $args['search'] ) : '';
		$role       = isset( $args['role'] ) ? sanitize_key( (string) $args['role'] ) : 'all';
		$enrollment = isset( $args['enrollment'] ) ? sanitize_key( (string) $args['enrollment'] ) : 'all';
		$sort       = isset( $args['sort'] ) ? sanitize_key( (string) $args['sort'] ) : 'recent';
		$page       = isset( $args['page'] ) ? max( 1, absint( $args['page'] ) ) : 1;
		$per_page   = isset( $args['per_page'] ) ? max( 5, min( 200, absint( $args['per_page'] ) ) ) : 15;
		$no_limit   = ! empty( $args['no_limit'] );

		$cap_meta_key = $wpdb->get_blog_prefix() . 'capabilities';
		$tbl_lp_ui    = $wpdb->prefix . 'learnpress_user_items';
		$has_lp_tbl   = ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $tbl_lp_ui ) ) === $tbl_lp_ui );

		$joins  = array();
		$where  = array( '1=1' );
		$params = array();

		if ( 'all' !== $role && '' !== $role ) {
			$joins[]  = "INNER JOIN {$wpdb->usermeta} um_role ON um_role.user_id = u.ID AND um_role.meta_key = %s";
			$params[] = $cap_meta_key;
			$where[]  = 'um_role.meta_value LIKE %s';
			$params[] = '%"' . $wpdb->esc_like( $role ) . '"%';
		}

		if ( $has_lp_tbl && in_array( $enrollment, array( 'with_courses', 'no_courses' ), true ) ) {
			$exists_sub = "EXISTS (
				SELECT 1 FROM {$tbl_lp_ui} ui
				WHERE ui.user_id = u.ID
				  AND ui.item_type = 'lp_course'
				  AND ui.status IN ('enrolled', 'in-progress', 'finished', 'passed', 'failed')
			)";
			if ( 'with_courses' === $enrollment ) {
				$where[] = $exists_sub;
			} else {
				$where[] = 'NOT ' . $exists_sub;
			}
		}

		if ( '' !== $search ) {
			$like = '%' . $wpdb->esc_like( $search ) . '%';
			if ( ctype_digit( $search ) ) {
				$where[]  = '(u.ID = %d OR u.display_name LIKE %s OR u.user_email LIKE %s OR u.user_login LIKE %s)';
				$params[] = absint( $search );
				$params[] = $like;
				$params[] = $like;
				$params[] = $like;
			} else {
				$where[]  = '(u.display_name LIKE %s OR u.user_email LIKE %s OR u.user_login LIKE %s)';
				$params[] = $like;
				$params[] = $like;
				$params[] = $like;
			}
		}

		$join_sql  = implode( "\n", $joins );
		$where_sql = implode( ' AND ', $where );

		$count_sql = "SELECT COUNT(DISTINCT u.ID) FROM {$wpdb->users} u {$join_sql} WHERE {$where_sql}";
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

		$order_sql = 'ORDER BY u.user_registered DESC, u.ID DESC';
		if ( 'oldest' === $sort ) {
			$order_sql = 'ORDER BY u.user_registered ASC, u.ID ASC';
		} elseif ( 'name_asc' === $sort ) {
			$order_sql = 'ORDER BY u.display_name ASC, u.ID ASC';
		} elseif ( 'email_asc' === $sort ) {
			$order_sql = 'ORDER BY u.user_email ASC, u.ID ASC';
		}

		$sql = "
			SELECT DISTINCT
				u.ID,
				u.user_login,
				u.user_email,
				u.display_name,
				u.user_registered
			FROM {$wpdb->users} u
			{$join_sql}
			WHERE {$where_sql}
			{$order_sql}
		";

		if ( ! $no_limit ) {
			$offset       = ( $page - 1 ) * $per_page;
			$sql         .= ' LIMIT %d OFFSET %d';
			$query_params = array_merge( $params, array( $per_page, $offset ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$rows = $wpdb->get_results( $wpdb->prepare( $sql, $query_params ), ARRAY_A );
		} elseif ( ! empty( $params ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A );
		} else {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$rows = $wpdb->get_results( $sql, ARRAY_A );
		}

		$rows        = is_array( $rows ) ? $rows : array();
		$user_ids    = array_map(
			function ( $r ) {
				return (int) $r['ID'];
			},
			$rows
		);
		$course_map  = self::get_user_course_counts( $user_ids );
		$current_uid = get_current_user_id();
		$items       = array();

		foreach ( $rows as $r ) {
			$uid          = (int) $r['ID'];
			$user_obj     = get_userdata( $uid );
			$roles        = ( $user_obj && is_array( $user_obj->roles ) ) ? array_values( $user_obj->roles ) : array();
			$primary_role = ! empty( $roles ) ? (string) $roles[0] : '';
			$role_meta    = self::format_role( $primary_role );
			$is_admin     = in_array( 'administrator', $roles, true ) || user_can( $uid, 'manage_options' );
			$is_self      = ( $uid === $current_uid );
			$can_delete   = ! $is_admin && ! $is_self && current_user_can( 'delete_users' );

			$display = trim( (string) $r['display_name'] );
			if ( '' === $display ) {
				$display = (string) $r['user_login'];
			}

			$reg_raw = trim( (string) $r['user_registered'] );
			$reg_fmt = ( '' !== $reg_raw && 0 !== strpos( $reg_raw, '0000-00-00' ) )
				? (string) mysql2date( 'd/m/Y H:i', $reg_raw )
				: '—';

			$items[] = array(
				'id'            => $uid,
				'name'          => $display,
				'username'      => (string) $r['user_login'],
				'email'         => (string) $r['user_email'],
				'avatar_url'    => (string) get_avatar_url( $uid, array( 'size' => 64 ) ),
				'role_slug'     => $primary_role,
				'role_label'    => $role_meta['label'],
				'role_badge'    => $role_meta['badge'],
				'courses_count' => isset( $course_map[ $uid ] ) ? $course_map[ $uid ] : 0,
				'registered_at' => $reg_fmt,
				'is_admin'      => $is_admin,
				'is_self'       => $is_self,
				'can_delete'    => $can_delete,
			);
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
	 * AJAX: Paginated list of registered users (Administrators only).
	 */
	public static function handle_ajax_list_users() {
		if ( ! self::user_can_manage() ) {
			wp_send_json_error( array( 'message' => 'Solo un administrador puede consultar usuarios registrados.' ), 403 );
		}

		check_ajax_referer( 'cap_ia_ajax_nonce', 'nonce' );

		$res         = self::query_users(
			array(
				'search'     => isset( $_POST['search'] ) ? sanitize_text_field( wp_unslash( $_POST['search'] ) ) : '',
				'role'       => isset( $_POST['role'] ) ? sanitize_key( wp_unslash( $_POST['role'] ) ) : 'all',
				'enrollment' => isset( $_POST['enrollment'] ) ? sanitize_key( wp_unslash( $_POST['enrollment'] ) ) : 'all',
				'sort'       => isset( $_POST['sort'] ) ? sanitize_key( wp_unslash( $_POST['sort'] ) ) : 'recent',
				'page'       => isset( $_POST['page'] ) ? absint( $_POST['page'] ) : 1,
				'per_page'   => isset( $_POST['per_page'] ) ? absint( $_POST['per_page'] ) : 15,
			)
		);
		$res['kpis'] = self::get_kpis();

		wp_send_json_success( $res );
	}

	/**
	 * AJAX: Safely delete one or multiple non-admin users (Administrators only).
	 */
	public static function handle_ajax_delete_users() {
		if ( ! self::user_can_manage() || ! current_user_can( 'delete_users' ) ) {
			wp_send_json_error( array( 'message' => 'Solo un administrador con permiso puede eliminar usuarios.' ), 403 );
		}

		check_ajax_referer( 'cap_ia_ajax_nonce', 'nonce' );

		$raw_ids = isset( $_POST['user_ids'] ) ? sanitize_text_field( wp_unslash( $_POST['user_ids'] ) ) : '';
		$ids     = array_values(
			array_unique(
				array_filter(
					array_map( 'absint', explode( ',', $raw_ids ) )
				)
			)
		);

		if ( empty( $ids ) ) {
			wp_send_json_error( array( 'message' => 'No seleccionaste ningún usuario para eliminar.' ), 400 );
		}

		require_once ABSPATH . 'wp-admin/includes/user.php';

		$current_uid = get_current_user_id();
		$deleted_ids = array();
		$skipped     = 0;

		foreach ( $ids as $uid ) {
			if ( $uid === $current_uid || user_can( $uid, 'manage_options' ) ) {
				$skipped++;
				continue;
			}
			$u = get_userdata( $uid );
			if ( ! $u ) {
				$skipped++;
				continue;
			}
			if ( wp_delete_user( $uid, $current_uid ) ) {
				$deleted_ids[] = $uid;
			} else {
				$skipped++;
			}
		}

		if ( empty( $deleted_ids ) ) {
			wp_send_json_error( array( 'message' => 'No se pudo eliminar ningún usuario (las cuentas de administrador y tu propia cuenta están protegidas).' ), 403 );
		}

		$cnt = count( $deleted_ids );
		$msg = 1 === $cnt
			? '1 usuario eliminado correctamente.'
			: sprintf( '%d usuarios eliminados correctamente.', $cnt );
		if ( $skipped > 0 ) {
			$msg .= sprintf( ' (%d omitidos por protección de administrador).', $skipped );
		}

		wp_send_json_success(
			array(
				'deleted_ids' => $deleted_ids,
				'skipped'     => $skipped,
				'kpis'        => self::get_kpis(),
				'message'     => $msg,
			)
		);
	}

	/**
	 * Admin-Post: Export filtered registered users to UTF-8 BOM CSV (Administrators only).
	 */
	public static function handle_export_csv() {
		if ( ! self::user_can_manage() ) {
			wp_die( esc_html__( 'Solo un administrador puede exportar los usuarios registrados.', 'capacitamente-ia-cursos' ) );
		}

		check_admin_referer( 'cap_ia_export_users_csv' );

		$res = self::query_users(
			array(
				'search'     => isset( $_GET['search'] ) ? sanitize_text_field( wp_unslash( $_GET['search'] ) ) : '',
				'role'       => isset( $_GET['role'] ) ? sanitize_key( wp_unslash( $_GET['role'] ) ) : 'all',
				'enrollment' => isset( $_GET['enrollment'] ) ? sanitize_key( wp_unslash( $_GET['enrollment'] ) ) : 'all',
				'sort'       => isset( $_GET['sort'] ) ? sanitize_key( wp_unslash( $_GET['sort'] ) ) : 'recent',
				'no_limit'   => true,
			)
		);

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=capacitamente-usuarios-' . gmdate( 'Y-m-d' ) . '.csv' );

		$out = fopen( 'php://output', 'w' );
		if ( false === $out ) {
			exit;
		}

		fwrite( $out, "\xEF\xBB\xBF" );

		fputcsv(
			$out,
			array(
				'ID',
				'Nombre',
				'Usuario',
				'Correo electrónico',
				'Rol',
				'Cursos inscritos',
				'Fecha de registro',
			)
		);

		foreach ( $res['items'] as $u ) {
			fputcsv(
				$out,
				array(
					$u['id'],
					$u['name'],
					$u['username'],
					$u['email'],
					$u['role_label'],
					$u['courses_count'],
					$u['registered_at'],
				)
			);
		}

		fclose( $out );
		exit;
	}
}
