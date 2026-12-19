<?php
/**
 * Metrics Logger & Before/After Comparative Analytics (Objetivo Específico 4 / Paso 5).
 * Records automatic AI task times, accepts manual baseline entries ("Antes"),
 * computes comparative indicators, and exports clean CSV for thesis tables.
 */

defined( 'ABSPATH' ) || exit;

class Cap_IA_Metrics_Logger {

	const OPTION_KEY = 'cap_ia_metrics_records';

	/** Include persistence time, measured on this server, in the completed task. */
	public static function completed_seconds( $metrics, $request_started ) {
		$client_ms = isset( $metrics['elapsed_ms'] ) ? max( 0, (float) $metrics['elapsed_ms'] ) : absint( $metrics['total_seconds'] ?? 0 ) * 1000;
		return max( 1, (int) ceil( $client_ms / 1000 + max( 0, microtime( true ) - $request_started ) ) );
	}

	/**
	 * Register admin-post handlers (manual baseline save, delete record, CSV export).
	 */
	public static function init() {
		add_action( 'admin_post_cap_ia_add_baseline', array( __CLASS__, 'handle_add_baseline' ) );
		add_action( 'admin_post_cap_ia_delete_metric', array( __CLASS__, 'handle_delete_metric' ) );
		add_action( 'admin_post_cap_ia_export_metrics_csv', array( __CLASS__, 'handle_export_csv' ) );
	}

	/**
	 * Supported thesis indicator task types.
	 *
	 * @return array<string, string>
	 */
	public static function get_task_types() {
		return array(
			'crear_curso'           => 'Creación de curso completo',
			'actualizar_curso'      => 'Actualización de contenidos',
			'actualizar_evaluacion' => 'Elaboración / actualización de evaluaciones',
			'generar_recurso'       => 'Preparación de recursos y guiones',
		);
	}

	/**
	 * Append a new metric record.
	 *
	 * @param array<string, mixed> $record Metric entry.
	 */
	public static function record( $record ) {
		$records = self::get_all();
		$operation_id = sanitize_key( (string) ( $record['operation_id'] ?? '' ) );
		if ( '' !== $operation_id ) {
			foreach ( $records as $existing ) {
				if ( ( $existing['operation_id'] ?? '' ) === $operation_id && (int) $existing['user_id'] === get_current_user_id() ) {
					return $existing;
				}
			}
		}

		$entry = array(
			'id'            => uniqid( 'capm_', true ),
			'timestamp'     => current_time( 'mysql' ),
			'user_id'       => get_current_user_id(),
			'mode'          => sanitize_key( (string) ( $record['mode'] ?? 'ia' ) ), // 'ia' or 'manual'
			'task_type'     => sanitize_key( (string) ( $record['task_type'] ?? 'crear_curso' ) ),
			'course_id'     => absint( $record['course_id'] ?? 0 ),
			'course_title'  => sanitize_text_field( (string) ( $record['course_title'] ?? '' ) ),
			'detail'        => sanitize_text_field( (string) ( $record['detail'] ?? '' ) ),
			'total_seconds' => absint( $record['total_seconds'] ?? 0 ),
			'ai_ms'         => absint( $record['ai_ms'] ?? 0 ),
			'tokens'        => absint( $record['tokens'] ?? 0 ),
			'regenerations' => absint( $record['regenerations'] ?? 0 ),
			'operation_id'  => $operation_id,
		);

		$records[] = $entry;

		if ( count( $records ) > 500 ) {
			$records = array_slice( $records, -500 );
		}

		update_option( self::OPTION_KEY, $records, false );
		return $entry;
	}

	/**
	 * Retrieve all metric records (newest first).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_all() {
		$records = get_option( self::OPTION_KEY, array() );
		return is_array( $records ) ? $records : array();
	}

	/**
	 * Compute Before (manual) vs. After (IA) summary statistics by indicator and overall.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_comparative_summary() {
		$records = self::get_all();
		$types   = self::get_task_types();
		$by_type = array();

		foreach ( $types as $slug => $label ) {
			$by_type[ $slug ] = array(
				'label'          => $label,
				'manual_count'   => 0,
				'manual_sum_sec' => 0,
				'ia_count'       => 0,
				'ia_sum_sec'     => 0,
				'ia_tokens'      => 0,
				'ia_regens'      => 0,
			);
		}

		$overall = array(
			'manual_count'   => 0,
			'manual_sum_sec' => 0,
			'ia_count'       => 0,
			'ia_sum_sec'     => 0,
			'ia_tokens'      => 0,
			'ia_regens'      => 0,
		);

		foreach ( $records as $r ) {
			$mode = (string) ( $r['mode'] ?? 'ia' );
			$t    = (string) ( $r['task_type'] ?? 'crear_curso' );
			$secs = absint( $r['total_seconds'] ?? 0 );

			if ( ! isset( $by_type[ $t ] ) ) {
				continue;
			}

			if ( 'manual' === $mode ) {
				$by_type[ $t ]['manual_count']++;
				$by_type[ $t ]['manual_sum_sec'] += $secs;
				$overall['manual_count']++;
				$overall['manual_sum_sec'] += $secs;
			} else {
				$by_type[ $t ]['ia_count']++;
				$by_type[ $t ]['ia_sum_sec'] += $secs;
				$by_type[ $t ]['ia_tokens']  += absint( $r['tokens'] ?? 0 );
				$by_type[ $t ]['ia_regens']  += absint( $r['regenerations'] ?? 0 );
				$overall['ia_count']++;
				$overall['ia_sum_sec'] += $secs;
				$overall['ia_tokens']  += absint( $r['tokens'] ?? 0 );
				$overall['ia_regens']  += absint( $r['regenerations'] ?? 0 );
			}
		}

		foreach ( $by_type as $slug => &$row ) {
			$row['manual_avg_min'] = $row['manual_count'] > 0 ? round( ( $row['manual_sum_sec'] / $row['manual_count'] ) / 60, 2 ) : null;
			$row['ia_avg_min']     = $row['ia_count'] > 0 ? round( ( $row['ia_sum_sec'] / $row['ia_count'] ) / 60, 2 ) : null;
			if ( null !== $row['manual_avg_min'] && null !== $row['ia_avg_min'] && $row['manual_avg_min'] > 0 ) {
				$row['saved_min']     = round( $row['manual_avg_min'] - $row['ia_avg_min'], 2 );
				$row['reduction_pct'] = round( ( ( $row['manual_avg_min'] - $row['ia_avg_min'] ) / $row['manual_avg_min'] ) * 100, 1 );
			} else {
				$row['saved_min']     = null;
				$row['reduction_pct'] = null;
			}
		}
		unset( $row );

		$overall['manual_avg_min'] = $overall['manual_count'] > 0 ? round( ( $overall['manual_sum_sec'] / $overall['manual_count'] ) / 60, 2 ) : null;
		$overall['ia_avg_min']     = $overall['ia_count'] > 0 ? round( ( $overall['ia_sum_sec'] / $overall['ia_count'] ) / 60, 2 ) : null;
		if ( null !== $overall['manual_avg_min'] && null !== $overall['ia_avg_min'] && $overall['manual_avg_min'] > 0 ) {
			$overall['reduction_pct'] = round( ( ( $overall['manual_avg_min'] - $overall['ia_avg_min'] ) / $overall['manual_avg_min'] ) * 100, 1 );
		} else {
			$overall['reduction_pct'] = null;
		}

		return array(
			'overall' => $overall,
			'by_type' => $by_type,
			'records' => array_reverse( $records ),
		);
	}

	/**
	 * Handle manual baseline entry submission ("Antes").
	 */
	public static function handle_add_baseline() {
		if ( ! cap_ia_user_can_access() ) {
			wp_die( esc_html__( 'Sin permisos.', 'capacitamente-ia-cursos' ) );
		}

		check_admin_referer( 'cap_ia_add_baseline', 'cap_ia_baseline_nonce' );

		$types        = self::get_task_types();
		$task_type    = isset( $_POST['task_type'] ) ? sanitize_key( wp_unslash( $_POST['task_type'] ) ) : 'crear_curso';
		if ( ! array_key_exists( $task_type, $types ) ) {
			$task_type = 'crear_curso';
		}

		$minutes      = isset( $_POST['duration_minutes'] ) ? max( 0.5, (float) $_POST['duration_minutes'] ) : 30.0;
		$course_title = isset( $_POST['course_title'] ) ? sanitize_text_field( wp_unslash( $_POST['course_title'] ) ) : 'Curso de referencia';
		$detail       = isset( $_POST['detail'] ) ? sanitize_text_field( wp_unslash( $_POST['detail'] ) ) : 'Medición línea base manual';

		self::record(
			array(
				'mode'          => 'manual',
				'task_type'     => $task_type,
				'course_id'     => 0,
				'course_title'  => $course_title,
				'detail'        => $detail,
				'total_seconds' => (int) round( $minutes * 60 ),
				'ai_ms'         => 0,
				'tokens'        => 0,
				'regenerations' => 0,
			)
		);

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'  => CAP_IA_MENU_SLUG,
					'tab'   => 'metricas',
					'saved' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Delete a single metric record (e.g., removing a test run before final thesis stats).
	 */
	public static function handle_delete_metric() {
		if ( ! cap_ia_user_can_access() ) {
			wp_die( esc_html__( 'Sin permisos.', 'capacitamente-ia-cursos' ) );
		}

		check_admin_referer( 'cap_ia_delete_metric', 'nonce' );

		$target_id = isset( $_GET['metric_id'] ) ? sanitize_text_field( wp_unslash( $_GET['metric_id'] ) ) : '';
		if ( '' !== $target_id ) {
			$records  = self::get_all();
			$filtered = array_values(
				array_filter(
					$records,
					function ( $r ) use ( $target_id ) {
						return (string) ( $r['id'] ?? '' ) !== $target_id;
					}
				)
			);
			update_option( self::OPTION_KEY, $filtered, false );
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'    => CAP_IA_MENU_SLUG,
					'tab'     => 'metricas',
					'deleted' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Export all metrics as UTF-8 BOM CSV (opens directly in Excel with accents intact).
	 */
	public static function handle_export_csv() {
		if ( ! cap_ia_user_can_access() ) {
			wp_die( esc_html__( 'Sin permisos.', 'capacitamente-ia-cursos' ) );
		}

		check_admin_referer( 'cap_ia_export_csv', 'nonce' );

		$records = self::get_all();
		$types   = self::get_task_types();

		nocache_headers();
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="capacitamente-metricas-ia-' . gmdate( 'Ymd-His' ) . '.csv"' );

		$out = fopen( 'php://output', 'w' );
		// UTF-8 BOM for Microsoft Excel compatibility.
		fwrite( $out, "\xEF\xBB\xBF" );

		fputcsv(
			$out,
			array( 'Fecha', 'Modalidad', 'Indicador', 'Curso', 'Detalle', 'Tiempo (segundos)', 'Tiempo (minutos)', 'Latencia IA (ms)', 'Tokens', 'Regeneraciones' )
		);

		foreach ( $records as $r ) {
			$secs = absint( $r['total_seconds'] ?? 0 );
			$t    = (string) ( $r['task_type'] ?? '' );
			fputcsv(
				$out,
				array(
					(string) ( $r['timestamp'] ?? '' ),
					'manual' === ( $r['mode'] ?? '' ) ? 'Antes (Manual)' : 'Después (Con IA)',
					isset( $types[ $t ] ) ? $types[ $t ] : $t,
					(string) ( $r['course_title'] ?? '' ),
					(string) ( $r['detail'] ?? '' ),
					$secs,
					round( $secs / 60, 2 ),
					absint( $r['ai_ms'] ?? 0 ),
					absint( $r['tokens'] ?? 0 ),
					absint( $r['regenerations'] ?? 0 ),
				)
			);
		}

		fclose( $out );
		exit;
	}
}
