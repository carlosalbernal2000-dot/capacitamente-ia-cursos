<?php
/**
 * Native GitHub Releases Updater for Capacitamente - Asistente IA para Cursos.
 * Enables 1-click plugin updates directly inside WordPress (wp-admin/plugins.php)
 * from public GitHub Releases without manually uploading ZIP packages.
 */

defined( 'ABSPATH' ) || exit;

class Cap_IA_GitHub_Updater {

	const GITHUB_OWNER = 'carlosalbernal2000-dot';
	const GITHUB_REPO  = 'capacitamente-ia-cursos';
	const PLUGIN_SLUG  = 'capacitamente-ia-cursos';
	const CACHE_KEY    = 'cap_ia_github_latest_release';
	const CACHE_TTL    = 21600; // 6 hours.

	/**
	 * Register WordPress update and plugin action hooks.
	 */
	public static function init() {
		$basename = self::get_plugin_basename();

		add_filter( 'pre_set_site_transient_update_plugins', array( __CLASS__, 'check_for_update' ) );
		add_filter( 'plugins_api', array( __CLASS__, 'plugin_info' ), 20, 3 );
		add_filter( 'upgrader_source_selection', array( __CLASS__, 'fix_source_folder_name' ), 10, 4 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'purge_cache_after_update' ), 10, 2 );

		add_filter( 'plugin_action_links_' . $basename, array( __CLASS__, 'add_action_links' ) );
		add_action( 'admin_post_cap_ia_check_github_update', array( __CLASS__, 'handle_force_check' ) );
		add_action( 'admin_notices', array( __CLASS__, 'render_check_notice' ) );
	}

	/**
	 * Return plugin basename (e.g. capacitamente-ia-cursos/capacitamente-ia-cursos.php).
	 *
	 * @return string
	 */
	public static function get_plugin_basename() {
		return plugin_basename( CAP_IA_PLUGIN_FILE );
	}

	/**
	 * Fetch latest GitHub Release metadata (cached in a transient).
	 *
	 * @param bool $force_refresh Skip cache when true.
	 * @return array<string, mixed>|null
	 */
	public static function get_latest_release( $force_refresh = false ) {
		if ( ! $force_refresh ) {
			$cached = get_site_transient( self::CACHE_KEY );
			if ( is_array( $cached ) ) {
				return ! empty( $cached['version'] ) ? $cached : null;
			}
		}

		$url = sprintf(
			'https://api.github.com/repos/%s/%s/releases/latest',
			rawurlencode( self::GITHUB_OWNER ),
			rawurlencode( self::GITHUB_REPO )
		);

		$headers = array(
			'Accept'     => 'application/vnd.github+json',
			'User-Agent' => 'Capacitamente-IA-Cursos/' . CAP_IA_VERSION . '; ' . home_url( '/' ),
		);

		$response = wp_remote_get(
			$url,
			array(
				'timeout' => 15,
				'headers' => $headers,
			)
		);

		if ( is_wp_error( $response ) ) {
			return null;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			// Cache negative/empty response briefly (10 minutes) to avoid hammering GitHub API.
			set_site_transient( self::CACHE_KEY, array( 'version' => '' ), 600 );
			return null;
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) || empty( $data['tag_name'] ) ) {
			set_site_transient( self::CACHE_KEY, array( 'version' => '' ), 600 );
			return null;
		}

		$version = ltrim( trim( (string) $data['tag_name'] ), 'vV' );
		if ( '' === $version ) {
			return null;
		}

		// Prefer the clean pre-built release asset ZIP when attached.
		$package_url = '';
		if ( ! empty( $data['assets'] ) && is_array( $data['assets'] ) ) {
			foreach ( $data['assets'] as $asset ) {
				if (
					! empty( $asset['name'] ) &&
					! empty( $asset['browser_download_url'] ) &&
					( self::PLUGIN_SLUG . '.zip' === $asset['name'] || '.zip' === substr( (string) $asset['name'], -4 ) )
				) {
					$package_url = (string) $asset['browser_download_url'];
					if ( self::PLUGIN_SLUG . '.zip' === $asset['name'] ) {
						break;
					}
				}
			}
		}

		if ( '' === $package_url && ! empty( $data['zipball_url'] ) ) {
			$package_url = (string) $data['zipball_url'];
		}

		$release = array(
			'version'      => $version,
			'tag_name'     => (string) $data['tag_name'],
			'html_url'     => ! empty( $data['html_url'] ) ? (string) $data['html_url'] : 'https://github.com/' . self::GITHUB_OWNER . '/' . self::GITHUB_REPO,
			'package'      => $package_url,
			'published_at' => ! empty( $data['published_at'] ) ? (string) $data['published_at'] : '',
			'body'         => ! empty( $data['body'] ) ? (string) $data['body'] : '',
		);

		set_site_transient( self::CACHE_KEY, $release, self::CACHE_TTL );

		return $release;
	}

	/**
	 * Inject update info into WordPress update_plugins site transient.
	 *
	 * @param object $transient WordPress update transient.
	 * @return object
	 */
	public static function check_for_update( $transient ) {
		if ( ! is_object( $transient ) || empty( $transient->checked ) ) {
			return $transient;
		}

		$release = self::get_latest_release( false );
		if ( ! is_array( $release ) || empty( $release['version'] ) || empty( $release['package'] ) ) {
			return $transient;
		}

		$basename = self::get_plugin_basename();

		$item = (object) array(
			'id'           => 'https://github.com/' . self::GITHUB_OWNER . '/' . self::GITHUB_REPO,
			'slug'         => self::PLUGIN_SLUG,
			'plugin'       => $basename,
			'new_version'  => $release['version'],
			'url'          => $release['html_url'],
			'package'      => $release['package'],
			'requires'     => '6.0',
			'requires_php' => '7.4',
		);

		if ( version_compare( $release['version'], CAP_IA_VERSION, '>' ) ) {
			$transient->response[ $basename ] = $item;
			if ( isset( $transient->no_update[ $basename ] ) ) {
				unset( $transient->no_update[ $basename ] );
			}
		} else {
			$transient->no_update[ $basename ] = $item;
			if ( isset( $transient->response[ $basename ] ) ) {
				unset( $transient->response[ $basename ] );
			}
		}

		return $transient;
	}

	/**
	 * Provide plugin details for the WordPress "View version details" modal.
	 *
	 * @param false|object|array $result Default result.
	 * @param string             $action API action.
	 * @param object             $args   Request arguments.
	 * @return false|object|array
	 */
	public static function plugin_info( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || ! is_object( $args ) || empty( $args->slug ) ) {
			return $result;
		}

		if ( self::PLUGIN_SLUG !== $args->slug ) {
			return $result;
		}

		$release = self::get_latest_release( false );
		if ( ! is_array( $release ) ) {
			return $result;
		}

		$changelog = '' !== trim( (string) $release['body'] )
			? nl2br( esc_html( (string) $release['body'] ) )
			: 'Actualización publicada desde GitHub Releases.';

		return (object) array(
			'name'          => 'Capacitamente - Asistente IA para Cursos',
			'slug'          => self::PLUGIN_SLUG,
			'version'       => $release['version'],
			'author'        => '<a href="https://fundacioncapacitamente.com/">Josué Darío Balla Guacho</a>',
			'homepage'      => 'https://github.com/' . self::GITHUB_OWNER . '/' . self::GITHUB_REPO,
			'requires'      => '6.0',
			'requires_php'  => '7.4',
			'last_updated'  => $release['published_at'],
			'download_link' => $release['package'],
			'sections'      => array(
				'description' => 'Módulo de Inteligencia Artificial Generativa integrado a LearnPress para apoyar la creación, actualización asistida, recursos educativos y medición de tiempos de cursos en Fundación Capacitamente.',
				'changelog'   => '<h4>Versión ' . esc_html( $release['version'] ) . '</h4><p>' . $changelog . '</p>',
			),
		);
	}

	/**
	 * Ensure the extracted folder matches our plugin slug when installing from GitHub zipball.
	 *
	 * @param string      $source        File source location.
	 * @param string      $remote_source Remote file source location.
	 * @param WP_Upgrader $upgrader      WP_Upgrader instance.
	 * @param array       $hook_extra    Extra arguments passed to hooked filters.
	 * @return string|WP_Error
	 */
	public static function fix_source_folder_name( $source, $remote_source, $upgrader, $hook_extra ) {
		global $wp_filesystem;

		if ( empty( $hook_extra['plugin'] ) || self::get_plugin_basename() !== $hook_extra['plugin'] ) {
			return $source;
		}

		if ( ! is_object( $wp_filesystem ) ) {
			return $source;
		}

		$expected_dir = trailingslashit( $remote_source ) . self::PLUGIN_SLUG . '/';
		$current_dir  = trailingslashit( $source );

		if ( $current_dir === $expected_dir ) {
			return $source;
		}

		if ( $wp_filesystem->move( $current_dir, $expected_dir, true ) ) {
			return $expected_dir;
		}

		return $source;
	}

	/**
	 * Clear cached GitHub release metadata after plugin upgrade completes.
	 *
	 * @param WP_Upgrader          $upgrader Upgrader instance.
	 * @param array<string, mixed> $options  Upgrade options.
	 */
	public static function purge_cache_after_update( $upgrader, $options ) {
		if (
			isset( $options['action'], $options['type'] ) &&
			'update' === $options['action'] &&
			'plugin' === $options['type']
		) {
			delete_site_transient( self::CACHE_KEY );
		}
	}

	/**
	 * Add quick links on wp-admin/plugins.php row.
	 *
	 * @param array<int, string> $links Existing action links.
	 * @return array<int, string>
	 */
	public static function add_action_links( $links ) {
		$open_url = admin_url( 'admin.php?page=' . CAP_IA_MENU_SLUG );
		array_unshift(
			$links,
			'<a href="' . esc_url( $open_url ) . '">Abrir Asistente IA</a>'
		);

		if ( current_user_can( 'manage_options' ) ) {
			$check_url = wp_nonce_url(
				admin_url( 'admin-post.php?action=cap_ia_check_github_update' ),
				'cap_ia_check_github_update'
			);
			$links[]   = '<a href="' . esc_url( $check_url ) . '">Buscar actualización (GitHub)</a>';
		}

		return $links;
	}

	/**
	 * Handle manual "Buscar actualización (GitHub)" click from plugins.php.
	 */
	public static function handle_force_check() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'No tienes permisos para buscar actualizaciones.', 'capacitamente-ia-cursos' ) );
		}

		check_admin_referer( 'cap_ia_check_github_update' );

		delete_site_transient( self::CACHE_KEY );
		$release = self::get_latest_release( true );
		delete_site_transient( 'update_plugins' );
		if ( function_exists( 'wp_update_plugins' ) ) {
			wp_update_plugins();
		}

		$status = 'uptodate';
		$ver    = CAP_IA_VERSION;

		if ( is_array( $release ) && ! empty( $release['version'] ) ) {
			$ver = $release['version'];
			if ( version_compare( $release['version'], CAP_IA_VERSION, '>' ) ) {
				$status = 'available';
			}
		} else {
			$status = 'error';
		}

		$redirect = add_query_arg(
			array(
				'cap_ia_update_check' => $status,
				'cap_ia_remote_ver'   => $ver,
			),
			admin_url( 'plugins.php' )
		);

		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Display admin notice after manual GitHub update check.
	 */
	public static function render_check_notice() {
		if ( empty( $_GET['cap_ia_update_check'] ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$status = sanitize_key( wp_unslash( $_GET['cap_ia_update_check'] ) );
		$ver    = isset( $_GET['cap_ia_remote_ver'] ) ? sanitize_text_field( wp_unslash( $_GET['cap_ia_remote_ver'] ) ) : CAP_IA_VERSION;

		if ( 'available' === $status ) {
			echo '<div class="notice notice-info is-dismissible"><p><strong>Capacitamente - Asistente IA para Cursos:</strong> Nueva versión <strong>v' . esc_html( $ver ) . '</strong> disponible desde GitHub. Haz clic en <em>Actualizar ahora</em> en la lista de plugins.</p></div>';
		} elseif ( 'uptodate' === $status ) {
			echo '<div class="notice notice-success is-dismissible"><p><strong>Capacitamente - Asistente IA para Cursos:</strong> Ya tienes la última versión publicada en GitHub (<strong>v' . esc_html( CAP_IA_VERSION ) . '</strong>).</p></div>';
		} else {
			echo '<div class="notice notice-warning is-dismissible"><p><strong>Capacitamente - Asistente IA para Cursos:</strong> No se pudo consultar GitHub Releases en este momento. Intenta nuevamente en unos segundos.</p></div>';
		}
	}
}
