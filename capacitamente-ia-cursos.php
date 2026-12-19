<?php
/**
 * Plugin Name:       Capacitamente - Asistente IA para Cursos
 * Plugin URI:        https://fundacioncapacitamente.com/
 * Description:       Módulo de Inteligencia Artificial Generativa integrado a LearnPress para apoyar la creación, actualización asistida, recursos educativos y medición de tiempos de cursos en Fundación Capacitamente.
 * Version:           0.7.12
 * Author:            Josué Darío Balla Guacho
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Text Domain:       capacitamente-ia-cursos
 */

defined( 'ABSPATH' ) || exit;

define( 'CAP_IA_VERSION', '0.7.12' );
define( 'CAP_IA_PLUGIN_FILE', __FILE__ );
define( 'CAP_IA_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'CAP_IA_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'CAP_IA_MENU_SLUG', 'capacitamente-ia-cursos' );

require_once CAP_IA_PLUGIN_DIR . 'includes/class-settings.php';
require_once CAP_IA_PLUGIN_DIR . 'includes/class-metrics-logger.php';
require_once CAP_IA_PLUGIN_DIR . 'includes/class-ai-client.php';
require_once CAP_IA_PLUGIN_DIR . 'includes/class-activity-validator.php';
require_once CAP_IA_PLUGIN_DIR . 'includes/class-cover-generator.php';
require_once CAP_IA_PLUGIN_DIR . 'includes/class-course-schedule.php';
require_once CAP_IA_PLUGIN_DIR . 'includes/class-course-player.php';
require_once CAP_IA_PLUGIN_DIR . 'includes/class-course-generator.php';
require_once CAP_IA_PLUGIN_DIR . 'includes/class-cascade-enricher.php';
require_once CAP_IA_PLUGIN_DIR . 'includes/class-learnpress-saver.php';
require_once CAP_IA_PLUGIN_DIR . 'includes/class-course-updater.php';
require_once CAP_IA_PLUGIN_DIR . 'includes/class-resources-generator.php';
require_once CAP_IA_PLUGIN_DIR . 'includes/class-courses-catalog.php';
require_once CAP_IA_PLUGIN_DIR . 'includes/class-students-directory.php';
require_once CAP_IA_PLUGIN_DIR . 'includes/class-users-manager.php';
require_once CAP_IA_PLUGIN_DIR . 'includes/class-certificates-manager.php';
require_once CAP_IA_PLUGIN_DIR . 'includes/class-admin-page.php';
require_once CAP_IA_PLUGIN_DIR . 'includes/class-github-updater.php';

Cap_IA_Metrics_Logger::init();
Cap_IA_Cover_Generator::init();
Cap_IA_Course_Schedule::init();
Cap_IA_Course_Player::init();
Cap_IA_Course_Generator::init();
Cap_IA_Cascade_Enricher::init();
Cap_IA_LearnPress_Saver::init();
Cap_IA_Course_Updater::init();
Cap_IA_Resources_Generator::init();
Cap_IA_Courses_Catalog::init();
Cap_IA_Students_Directory::init();
Cap_IA_Users_Manager::init();
Cap_IA_Certificates_Manager::init();
Cap_IA_GitHub_Updater::init();

/**
 * Determine whether current user can access the AI Courses module.
 */
function cap_ia_user_can_access() {
	if ( current_user_can( 'manage_options' ) ) {
		return true;
	}

	if ( ! empty( Cap_IA_Settings::get( 'allow_instructors' ) ) && current_user_can( 'edit_lp_courses' ) ) {
		return true;
	}

	return false;
}

/**
 * Capability string for menu registration.
 */
function cap_ia_required_capability() {
	if ( current_user_can( 'manage_options' ) ) {
		return 'manage_options';
	}
	if ( ! empty( Cap_IA_Settings::get( 'allow_instructors' ) ) && current_user_can( 'edit_lp_courses' ) ) {
		return 'edit_lp_courses';
	}
	return 'manage_options';
}

/**
 * Register submenu inside LearnPress (or top-level fallback if LearnPress menu is not found).
 */
function cap_ia_register_admin_menu() {
	global $menu;

	$capability        = cap_ia_required_capability();
	$learnpress_exists = false;

	if ( is_array( $menu ) ) {
		foreach ( $menu as $item ) {
			if ( isset( $item[2] ) && 'learn_press' === $item[2] ) {
				$learnpress_exists = true;
				break;
			}
		}
	}

	if ( $learnpress_exists ) {
		add_submenu_page(
			'learn_press',
			'Asistente IA Cursos',
			'Asistente IA Cursos',
			$capability,
			CAP_IA_MENU_SLUG,
			array( 'Cap_IA_Admin_Page', 'render' )
		);
	} else {
		add_menu_page(
			'Asistente IA Cursos',
			'Asistente IA Cursos',
			$capability,
			CAP_IA_MENU_SLUG,
			array( 'Cap_IA_Admin_Page', 'render' ),
			'dashicons-superhero-alt',
			58
		);
	}
}
add_action( 'admin_menu', 'cap_ia_register_admin_menu', 99 );

/**
 * Add quick-access button to the WordPress Admin Bar (visible only to Admins / allowed Instructors).
 */
function cap_ia_register_admin_bar_button( $wp_admin_bar ) {
	if ( ! is_user_logged_in() || ! cap_ia_user_can_access() ) {
		return;
	}

	$wp_admin_bar->add_node(
		array(
			'id'    => 'cap-ia-cursos-btn',
			'title' => '<span class="ab-icon dashicons dashicons-superhero-alt" style="margin-top:2px;"></span><span class="ab-label">Asistente IA Cursos</span>',
			'href'  => admin_url( 'admin.php?page=' . CAP_IA_MENU_SLUG ),
			'meta'  => array(
				'title' => 'Abrir el módulo Asistente IA para creación y gestión de cursos',
				'class' => 'cap-ia-admin-bar-node',
			),
		)
	);
}
add_action( 'admin_bar_menu', 'cap_ia_register_admin_bar_button', 85 );

/**
 * Inject "Asistente IA Cursos" underneath the existing items in the frontend "CURSOS"
 * navigation dropdown — strictly visible only to logged-in Admins and allowed Instructors.
 * Leaves existing menu items and the top WordPress Admin Bar button completely intact.
 *
 * @param array<int, object> $items Sorted menu item objects.
 * @param object             $args  wp_nav_menu() arguments.
 * @return array<int, object>
 */
function cap_ia_inject_courses_dropdown_item( $items, $args ) {
	if ( is_admin() || ! is_user_logged_in() || ! cap_ia_user_can_access() ) {
		return $items;
	}

	if ( ! is_array( $items ) || empty( $items ) ) {
		return $items;
	}

	// Avoid duplicating if already present in this menu.
	foreach ( $items as $item ) {
		if ( isset( $item->url ) && false !== strpos( (string) $item->url, 'page=' . CAP_IA_MENU_SLUG ) ) {
			return $items;
		}
	}

	$parent_id        = 0;
	$parent_index     = -1;
	$last_child_index = -1;
	$last_child_obj   = null;

	foreach ( $items as $idx => $item ) {
		$is_top = empty( $item->menu_item_parent ) || '0' === (string) $item->menu_item_parent;
		$title  = isset( $item->title ) ? trim( wp_strip_all_tags( (string) $item->title ) ) : '';

		if ( $is_top && 'cursos' === strtolower( $title ) ) {
			$parent_id    = isset( $item->ID ) ? (int) $item->ID : 0;
			$parent_index = $idx;
			break;
		}
	}

	if ( $parent_id <= 0 ) {
		return $items;
	}

	// Locate the last direct child of "CURSOS" (e.g., right below "Con certificación").
	foreach ( $items as $idx => $item ) {
		if ( isset( $item->menu_item_parent ) && (int) $item->menu_item_parent === $parent_id ) {
			$last_child_index = $idx;
			$last_child_obj   = $item;
		}
	}

	// Only inject into menus that actually render the CURSOS dropdown submenu (skip footer flat lists).
	if ( null === $last_child_obj ) {
		return $items;
	}

	$ai_item                        = clone $last_child_obj;
	$ai_item->ID                    = 990000 + $parent_id;
	$ai_item->db_id                 = $ai_item->ID;
	$ai_item->menu_item_parent      = (string) $parent_id;
	$ai_item->object_id             = 0;
	$ai_item->object                = 'custom';
	$ai_item->type                  = 'custom';
	$ai_item->type_label            = 'Enlace personalizado';
	$ai_item->title                 = 'Asistente IA Cursos';
	$ai_item->url                   = admin_url( 'admin.php?page=' . CAP_IA_MENU_SLUG );
	$ai_item->target                = '';
	$ai_item->attr_title            = 'Abrir el módulo Asistente IA para creación y gestión de cursos';
	$ai_item->description           = '';
	$ai_item->classes               = array( 'menu-item', 'menu-item-type-custom', 'menu-item-object-custom', 'cap-ia-nav-menu-item' );
	$ai_item->current               = false;
	$ai_item->current_item_ancestor = false;
	$ai_item->current_item_parent   = false;
	$ai_item->menu_order            = isset( $last_child_obj->menu_order ) ? ( (int) $last_child_obj->menu_order + 1 ) : 999;

	// Insert right after the last child of CURSOS.
	$insert_pos = array_search( $last_child_index, array_keys( $items ), true );
	if ( false !== $insert_pos ) {
		$before = array_slice( $items, 0, $insert_pos + 1, false );
		$after  = array_slice( $items, $insert_pos + 1, null, false );
		$items  = array_merge( $before, array( $ai_item ), $after );
	} else {
		$items[] = $ai_item;
	}

	return $items;
}
add_filter( 'wp_nav_menu_objects', 'cap_ia_inject_courses_dropdown_item', 20, 2 );

/**
 * Add contextual "Actualizar con IA" row action on LearnPress courses list.
 */
function cap_ia_course_row_action( $actions, $post ) {
	if ( ! isset( $post->post_type ) || 'lp_course' !== $post->post_type ) {
		return $actions;
	}

	if ( ! cap_ia_user_can_access() ) {
		return $actions;
	}

	$url = add_query_arg(
		array(
			'page'      => CAP_IA_MENU_SLUG,
			'tab'       => 'actualizar',
			'course_id' => absint( $post->ID ),
		),
		admin_url( 'admin.php' )
	);

	$actions['cap_ia_update'] = '<a href="' . esc_url( $url ) . '">Actualizar con IA</a>';

	return $actions;
}
add_filter( 'post_row_actions', 'cap_ia_course_row_action', 20, 2 );

/**
 * Register settings save handler and AJAX endpoints.
 */
add_action( 'admin_post_cap_ia_save_settings', array( 'Cap_IA_Settings', 'handle_save' ) );
add_action( 'wp_ajax_cap_ia_test_connection', array( 'Cap_IA_Client', 'handle_ajax_test_connection' ) );

/**
 * Enqueue module styles and scripts strictly on our plugin admin page.
 */
function cap_ia_enqueue_admin_assets( $hook_suffix ) {
	if ( false === strpos( (string) $hook_suffix, CAP_IA_MENU_SLUG ) ) {
		return;
	}

	wp_enqueue_media();

	wp_enqueue_style(
		'cap-ia-admin-css',
		CAP_IA_PLUGIN_URL . 'assets/css/admin.css',
		array(),
		CAP_IA_VERSION
	);

	wp_enqueue_script(
		'cap-ia-admin-js',
		CAP_IA_PLUGIN_URL . 'assets/js/admin.js',
		array(),
		CAP_IA_VERSION,
		true
	);

	wp_localize_script(
		'cap-ia-admin-js',
		'capIaAdmin',
		array(
			'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
			'nonce'     => wp_create_nonce( 'cap_ia_ajax_nonce' ),
			'providers' => Cap_IA_Settings::get_providers(),
			'hasApiKey' => '' !== trim( (string) Cap_IA_Settings::get( 'api_key' ) ),
			'configUrl' => admin_url( 'admin.php?page=' . CAP_IA_MENU_SLUG . '&tab=configuracion' ),
		)
	);
}
add_action( 'admin_enqueue_scripts', 'cap_ia_enqueue_admin_assets' );
