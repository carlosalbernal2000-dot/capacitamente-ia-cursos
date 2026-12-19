<?php
/**
 * Admin interface matching LearnPress Course Builder aesthetic (v0.3.0).
 * Active modules: Crear Curso con IA (Paso 2) + Configuración IA (Paso 1).
 * Empty submodules (Course Builder aesthetic): Actualizar Curso, Recursos y Guiones, Métricas.
 */

defined( 'ABSPATH' ) || exit;

class Cap_IA_Admin_Page {

	/**
	 * Sidebar submodules aligned with the thesis proposal & Course Builder aesthetic.
	 *
	 * @return array<string, array<string, string>>
	 */
	public static function get_tabs() {
		$tabs = array(
			'crear'         => array(
				'label'       => 'Crear Curso con IA',
				'icon'        => 'dashicons-welcome-learn-more',
				'title'       => 'Crear Curso con IA',
				'subtitle'    => 'Genera estructura, contenidos, actividades, evaluaciones y retroalimentaciones con validación humana previa a borrador en LearnPress.',
			),
			'cursos'        => array(
				'label'       => 'Ver Cursos',
				'icon'        => 'dashicons-book-alt',
				'title'       => 'Catálogo de Cursos',
				'subtitle'    => 'Explora, filtra y gestiona todos los cursos de Fundación Capacitamente en vista de lista o cuadrícula.',
			),
			'estudiantes'   => array(
				'label'       => 'Estudiantes',
				'icon'        => 'dashicons-groups',
				'title'       => 'Estudiantes Inscritos',
				'subtitle'    => 'Consulta inscripciones reales en LearnPress, progreso por curso, estado de finalización y exportación a CSV.',
			),
		);

		// Administrator-only submodule: Registered Users management.
		if ( current_user_can( 'manage_options' ) ) {
			$tabs['usuarios'] = array(
				'label'    => 'Usuarios',
				'icon'     => 'dashicons-admin-users',
				'title'    => 'Usuarios Registrados',
				'subtitle' => 'Administra todas las cuentas registradas en Fundación Capacitamente (acceso exclusivo de administrador).',
			);
		}

		$tabs['certificados']  = array(
			'label'    => 'Certificados',
			'icon'     => 'dashicons-awards',
			'title'    => 'Gestión de Certificados',
			'subtitle' => 'Emisión automática al finalizar cursos en LearnPress, verificación pública con código único y descarga en PDF.',
		);
		$tabs['actualizar']    = array(
			'label'    => 'Actualizar Curso',
			'icon'     => 'dashicons-update',
			'title'    => 'Actualizar Curso',
			'subtitle' => 'Actualización asistida con IA sobre cursos ya existentes en LearnPress.',
		);
		$tabs['recursos']      = array(
			'label'    => 'Recursos y Guiones',
			'icon'     => 'dashicons-media-document',
			'title'    => 'Recursos y Guiones',
			'subtitle' => 'Generación de recursos descargables (PDF/TXT) y guiones para material multimedia.',
		);
		$tabs['metricas']      = array(
			'label'    => 'Métricas (Antes / Después)',
			'icon'     => 'dashicons-chart-bar',
			'title'    => 'Métricas (Antes / Después)',
			'subtitle' => 'Comparación de tiempos y eficiencia antes y después de implementar IA generativa.',
		);
		$tabs['configuracion'] = array(
			'label'    => 'Configuración IA',
			'icon'     => 'dashicons-admin-generic',
			'title'    => 'Configuración IA',
			'subtitle' => 'Proveedor de IA, modelo, API Key segura y lineamientos pedagógicos de Capacitamente.',
		);

		return $tabs;
	}

	/**
	 * Render the full Course Builder-style workspace shell.
	 */
	public static function render() {
		if ( ! cap_ia_user_can_access() ) {
			wp_die( esc_html__( 'No tienes permisos para acceder a este módulo.', 'capacitamente-ia-cursos' ) );
		}

		$tabs       = self::get_tabs();
		$active_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'crear';

		if ( ! array_key_exists( $active_tab, $tabs ) ) {
			$active_tab = 'crear';
		}

		$current      = $tabs[ $active_tab ];
		$settings     = Cap_IA_Settings::get_all();
		$has_api_key  = '' !== trim( (string) $settings['api_key'] );
		$course_id    = isset( $_GET['course_id'] ) ? absint( $_GET['course_id'] ) : 0;
		$course_title = '';

		if ( $course_id > 0 && 'lp_course' === get_post_type( $course_id ) ) {
			$course_title = get_the_title( $course_id );
		}
		?>
		<div class="wrap cap-ia-wrap">
			<h1 class="screen-reader-text">Asistente IA Cursos</h1>
			<hr class="wp-header-end">

			<div class="cap-cb-shell">
				<!-- Top White Bar (Course Builder aesthetic) -->
				<header class="cap-cb-topbar">
					<div class="cap-cb-brand">
						<span class="cap-cb-logo-mark" aria-hidden="true">
							<span class="dashicons dashicons-superhero-alt"></span>
						</span>
						<span class="cap-cb-brand-name">Asistente IA</span>
						<span class="cap-cb-brand-sub">Course Builder</span>
					</div>

					<div class="cap-cb-topbar-right">
						<?php if ( $has_api_key ) : ?>
							<span class="cap-cb-pill is-ready">
								<span class="cap-cb-dot"></span>
								API lista · <?php echo esc_html( (string) $settings['model'] ); ?>
							</span>
						<?php else : ?>
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . CAP_IA_MENU_SLUG . '&tab=configuracion' ) ); ?>" class="cap-cb-pill is-warn">
								<span class="cap-cb-dot"></span>
								Configurar API
							</a>
						<?php endif; ?>
					</div>
				</header>

				<!-- Workspace Body: Left White Sidebar + Main Light Canvas -->
				<div class="cap-cb-body">
					<aside class="cap-cb-sidebar" aria-label="Submódulos del Asistente IA">
						<nav class="cap-cb-nav">
							<?php foreach ( $tabs as $slug => $tab ) : ?>
								<?php
								$url       = add_query_arg(
									array(
										'page' => CAP_IA_MENU_SLUG,
										'tab'  => $slug,
									),
									admin_url( 'admin.php' )
								);
								$is_active = ( $slug === $active_tab );
								?>
								<a href="<?php echo esc_url( $url ); ?>"
								   class="cap-cb-nav-item <?php echo $is_active ? 'is-active' : ''; ?>"
								   aria-current="<?php echo $is_active ? 'page' : 'false'; ?>">
									<span class="dashicons <?php echo esc_attr( $tab['icon'] ); ?>"></span>
									<span><?php echo esc_html( $tab['label'] ); ?></span>
								</a>
							<?php endforeach; ?>
						</nav>

						<div class="cap-cb-sidebar-footer">
							<a href="<?php echo esc_url( home_url( '/course-builder/courses/' ) ); ?>" class="cap-cb-footer-link">
								<span class="dashicons dashicons-welcome-learn-more"></span>
								<span>Ir a Course Builder</span>
							</a>
							<a href="<?php echo esc_url( admin_url( 'edit.php?post_type=lp_course' ) ); ?>" class="cap-cb-footer-link">
								<span class="dashicons dashicons-wordpress-alt"></span>
								<span>Back to WordPress</span>
							</a>
						</div>
					</aside>

					<main class="cap-cb-main">
						<?php
						if ( 'crear' === $active_tab ) {
							self::render_crear_tab( $current, $has_api_key );
						} elseif ( 'cursos' === $active_tab ) {
							self::render_cursos_tab( $current );
						} elseif ( 'estudiantes' === $active_tab ) {
							self::render_estudiantes_tab( $current, $course_id );
						} elseif ( 'usuarios' === $active_tab ) {
							if ( ! current_user_can( 'manage_options' ) ) {
								wp_die( esc_html__( 'Este módulo es exclusivo para administradores.', 'capacitamente-ia-cursos' ) );
							}
							self::render_usuarios_tab( $current );
						} elseif ( 'certificados' === $active_tab ) {
							self::render_certificados_tab( $current );
						} elseif ( 'actualizar' === $active_tab ) {
							self::render_actualizar_tab( $current, $has_api_key, $course_id );
						} elseif ( 'recursos' === $active_tab ) {
							self::render_recursos_tab( $current, $has_api_key, $course_id );
						} elseif ( 'metricas' === $active_tab ) {
							self::render_metricas_tab( $current );
						} elseif ( 'configuracion' === $active_tab ) {
							self::render_configuracion_tab( $current, $settings );
						}
						?>
					</main>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render Paso 2: Crear Curso con IA (Parametrized Generator + Human Validation + LearnPress Draft Saver).
	 */
	private static function render_crear_tab( $current, $has_api_key ) {
		$categories = array();
		if ( taxonomy_exists( 'course_category' ) ) {
			$terms = get_terms(
				array(
					'taxonomy'   => 'course_category',
					'hide_empty' => false,
				)
			);
			if ( ! is_wp_error( $terms ) && is_array( $terms ) ) {
				$by_id = array();
				foreach ( $terms as $t ) {
					$by_id[ $t->term_id ] = $t;
				}
				foreach ( $terms as $t ) {
					$label = $t->name;
					if ( ! empty( $t->parent ) && isset( $by_id[ $t->parent ] ) ) {
						$label = $by_id[ $t->parent ]->name . ' → ' . $t->name;
					}
					$categories[] = array(
						'id'    => $t->term_id,
						'label' => $label,
					);
				}
				usort(
					$categories,
					function ( $a, $b ) {
						return strcasecmp( $a['label'], $b['label'] );
					}
				);
			}
		}
		?>
		<div class="cap-cb-page-head">
			<div>
				<h2><?php echo esc_html( $current['title'] ); ?></h2>
				<p class="cap-cb-page-sub"><?php echo esc_html( $current['subtitle'] ); ?></p>
			</div>
			<div class="cap-cb-head-actions">
				<span class="cap-cb-timer-badge" id="cap-ia-timer-badge" hidden>
					<span class="dashicons dashicons-clock"></span>
					<span id="cap-ia-timer-text">00:00</span>
				</span>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . CAP_IA_MENU_SLUG . '&tab=cursos' ) ); ?>" class="cap-cb-btn cap-cb-btn-outline">
					Ver Cursos
				</a>
			</div>
		</div>

		<?php if ( ! $has_api_key ) : ?>
			<div class="cap-cb-alert is-warning">
				<strong>Falta configurar tu API Key.</strong> Ve a
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . CAP_IA_MENU_SLUG . '&tab=configuracion' ) ); ?>">Configuración IA</a>
				para guardar y probar tu clave antes de generar cursos.
			</div>
		<?php endif; ?>

		<!-- Step 1 Card: Parameters -->
		<section class="cap-cb-card" id="cap-ia-params-card">
			<div class="cap-cb-card-head">
				<h3>1. Parámetros del Curso</h3>
				<span class="cap-cb-soft-tag">Validación humana obligatoria antes de publicar</span>
			</div>

			<form id="cap-ia-generate-form" class="cap-cb-form">
				<div class="cap-cb-grid cap-cb-grid-2">
					<div class="cap-cb-field cap-cb-span-2">
						<label for="cap-tema">Tema del curso <span class="cap-req">*</span></label>
						<input type="text" id="cap-tema" name="tema" required placeholder="Ej. Inteligencia Artificial aplicada a la Gestión Educativa / Marketing Digital para Emprendedores">
					</div>

					<div class="cap-cb-field">
						<label for="cap-categoria">Categoría de LearnPress</label>
						<select id="cap-categoria" name="category_id">
							<option value="0">— Sin categoría específica —</option>
							<?php foreach ( $categories as $cat ) : ?>
								<option value="<?php echo esc_attr( (string) $cat['id'] ); ?>">
									<?php echo esc_html( $cat['label'] ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</div>

					<div class="cap-cb-field">
						<label for="cap-nivel">Nivel del curso</label>
						<select id="cap-nivel" name="nivel">
							<option value="beginner">Principiante / Básico</option>
							<option value="intermediate">Intermedio</option>
							<option value="expert">Avanzado</option>
							<option value="all">Todos los niveles</option>
						</select>
					</div>

					<div class="cap-cb-field">
						<label for="cap-publico">Público objetivo <span class="cap-req">*</span></label>
						<input type="text" id="cap-publico" name="publico" required value="Docentes, estudiantes universitarios y profesionales" placeholder="Ej. Emprendedores, docentes de secundaria, jóvenes profesionales">
					</div>

					<div class="cap-cb-field">
						<label>Duración estimada</label>
						<div class="cap-cb-inline-pair">
							<input type="number" id="cap-duracion-num" name="duracion_num" min="1" max="500" value="10">
							<select id="cap-duracion-unit" name="duracion_unit">
								<option value="hour" selected>Horas</option>
								<option value="week">Semanas</option>
								<option value="day">Días</option>
								<option value="minute">Minutos</option>
							</select>
						</div>
					</div>
				</div>

				<div class="cap-cb-grid cap-cb-grid-3">
					<div class="cap-cb-field">
						<label for="cap-unidades">Número de unidades (secciones)</label>
						<select id="cap-unidades" name="num_unidades">
							<option value="2">2 unidades</option>
							<option value="3" selected>3 unidades (Recomendado)</option>
							<option value="4">4 unidades</option>
							<option value="5">5 unidades</option>
							<option value="6">6 unidades</option>
						</select>
					</div>

					<div class="cap-cb-field">
						<label for="cap-lecciones">Lecciones por unidad</label>
						<select id="cap-lecciones" name="lecciones_por_unidad">
							<option value="2" selected>2 lecciones</option>
							<option value="3">3 lecciones</option>
							<option value="4">4 lecciones</option>
						</select>
					</div>

					<div class="cap-cb-field cap-cb-field-center">
						<label class="cap-cb-check-label">
							<input type="checkbox" id="cap-incluir-quiz" name="incluir_evaluacion" value="1" checked>
							<span>Incluir evaluación con retroalimentación por unidad</span>
						</label>
					</div>
				</div>

				<div class="cap-cb-field">
					<label for="cap-notas">Enfoque o instrucciones adicionales (opcional)</label>
					<textarea id="cap-notas" name="notas_extra" rows="2" placeholder="Ej. Incluir casos prácticos de Ecuador, enfoque práctico sin tecnicismos excesivos, herramientas gratuitas..."></textarea>
				</div>

				<!-- Subpanel: Vigencia del Curso y Portada IA -->
				<div class="cap-cb-subpanel">
					<div class="cap-cb-subpanel-head">
						<span class="dashicons dashicons-calendar-alt"></span>
						<strong>Vigencia del Curso y Portada con IA</strong>
						<small>Opcional: define fechas de disponibilidad y estilo visual de la portada</small>
					</div>
					<div class="cap-cb-grid cap-cb-grid-3">
						<div class="cap-cb-field">
							<label for="cap-fecha-inicio">Activo desde (opcional)</label>
							<input type="date" id="cap-fecha-inicio" name="fecha_inicio">
						</div>
						<div class="cap-cb-field">
							<label for="cap-fecha-fin">Activo hasta (opcional)</label>
							<input type="date" id="cap-fecha-fin" name="fecha_fin">
						</div>
						<div class="cap-cb-field">
							<label for="cap-cover-style">Estilo de portada IA</label>
							<select id="cap-cover-style" name="cover_style">
								<?php foreach ( Cap_IA_Cover_Generator::get_styles() as $st_key => $st_meta ) : ?>
									<option value="<?php echo esc_attr( $st_key ); ?>"><?php echo esc_html( $st_meta['label'] ); ?></option>
								<?php endforeach; ?>
							</select>
						</div>
					</div>
					<label class="cap-cb-check-label" style="margin-top:4px;">
						<input type="checkbox" id="cap-auto-cover" name="auto_cover" value="1" checked>
						<span>Generar automáticamente una portada referente al curso con IA (luego podrás cambiarla manualmente o generar alternativas)</span>
					</label>
					<label class="cap-cb-check-label" style="margin-top:6px;">
						<input type="checkbox" id="cap-cascade-sequential" name="modo_cascada_secuencial" value="1" checked>
						<span><strong>Experiencia didáctica en cascada + bloqueo secuencial obligatorio</strong> (Presentación → Introducción → 1.1, 1.2, 1.3 → Módulo siguiente al completar el anterior)</span>
					</label>
					<label class="cap-cb-check-label" style="margin-top:6px;">
						<input type="checkbox" id="cap-auto-lesson-images" name="auto_lesson_images" value="1">
						<span>Generar automáticamente ilustraciones educativas con IA para cada lección (también podrás generarlas o subirlas individualmente en el paso 2)</span>
					</label>
				</div>

				<!-- Subpanel: Configuración Avanzada de Evaluaciones y Tipos de Preguntas -->
				<div class="cap-cb-subpanel" id="cap-quiz-config-panel">
					<div class="cap-cb-subpanel-head">
						<span class="dashicons dashicons-editor-help"></span>
						<strong>Configuración de Evaluaciones, Tiempo y Tipos de Preguntas</strong>
						<small>100% compatible con LearnPress 4.5</small>
					</div>

					<div class="cap-cb-grid cap-cb-grid-3">
						<div class="cap-cb-field">
							<label for="cap-quiz-tiempo">Límite de tiempo por prueba</label>
							<div class="cap-cb-inline-pair">
								<input type="number" id="cap-quiz-tiempo" name="quiz_tiempo_min" min="5" max="180" value="20">
								<span class="cap-cb-unit-tag">min</span>
							</div>
							<label class="cap-cb-check-label cap-cb-check-sm">
								<input type="checkbox" id="cap-quiz-sin-limite" name="quiz_sin_limite" value="1">
								<span>Sin límite de tiempo</span>
							</label>
						</div>

						<div class="cap-cb-field">
							<label for="cap-quiz-num-preg">Preguntas por evaluación (1–15)</label>
							<div class="cap-cb-inline-pair">
								<input type="number" id="cap-quiz-num-preg" name="quiz_num_preguntas" min="1" max="15" value="3">
								<span class="cap-cb-unit-tag">máx. 15</span>
							</div>
						</div>

						<div class="cap-cb-field">
							<label for="cap-quiz-puntaje">Puntaje por pregunta</label>
							<select id="cap-quiz-puntaje" name="quiz_puntaje_pregunta">
								<option value="1" selected>1 punto</option>
								<option value="2">2 puntos</option>
								<option value="5">5 puntos</option>
								<option value="10">10 puntos</option>
							</select>
						</div>

						<div class="cap-cb-field">
							<label for="cap-quiz-nota">Nota mínima por prueba (%)</label>
							<input type="number" id="cap-quiz-nota" name="quiz_nota_min" min="50" max="100" value="70">
						</div>

						<div class="cap-cb-field">
							<label for="cap-curso-nota">Nota mínima del curso (%)</label>
							<input type="number" id="cap-curso-nota" name="curso_nota_min" min="50" max="100" value="80">
						</div>

						<div class="cap-cb-field">
							<label for="cap-curso-eval">Criterio de aprobación</label>
							<select id="cap-curso-eval" name="curso_evaluacion">
								<option value="evaluate_quiz" selected>Promedio de evaluaciones (Recomendado)</option>
								<option value="evaluate_lesson">Lecciones completadas</option>
								<option value="evaluate_final_quiz">Evaluación final</option>
							</select>
						</div>
					</div>

					<div class="cap-cb-field" style="margin-top:10px;margin-bottom:0;">
						<label>Tipos de preguntas a incluir en las evaluaciones (elige uno o varios)</label>
						<div class="cap-qtype-grid" id="cap-quiz-types-grid">
							<label class="cap-qtype-card">
								<input type="checkbox" name="quiz_tipo_item" value="single_choice" checked>
								<span class="cap-qtype-body">
									<strong>Opción múltiple</strong>
									<small>1 respuesta correcta</small>
								</span>
							</label>
							<label class="cap-qtype-card">
								<input type="checkbox" name="quiz_tipo_item" value="true_or_false" checked>
								<span class="cap-qtype-body">
									<strong>Verdadero / Falso</strong>
									<small>Afirmaciones clave</small>
								</span>
							</label>
							<label class="cap-qtype-card">
								<input type="checkbox" name="quiz_tipo_item" value="multi_choice">
								<span class="cap-qtype-body">
									<strong>Selección múltiple</strong>
									<small>Varias respuestas correctas</small>
								</span>
							</label>
							<label class="cap-qtype-card">
								<input type="checkbox" name="quiz_tipo_item" value="fill_in_blanks">
								<span class="cap-qtype-body">
									<strong>Completar párrafos</strong>
									<small>Escribir palabras en espacios</small>
								</span>
							</label>
							<label class="cap-qtype-card">
								<input type="checkbox" name="quiz_tipo_item" value="sorting_choice">
								<span class="cap-qtype-body">
									<strong>Arrastrar y ordenar</strong>
									<small>Secuencia lógica (Sorting)</small>
								</span>
							</label>
							<label class="cap-qtype-card">
								<input type="checkbox" name="quiz_tipo_item" value="matching_blanks">
								<span class="cap-qtype-body">
									<strong>Relacionar conceptos</strong>
									<small>Emparejar con banco de términos</small>
								</span>
							</label>
						</div>
					</div>
				</div>

				<div class="cap-cb-form-footer">
					<button type="submit" class="cap-cb-btn cap-cb-btn-primary" id="cap-btn-generate" <?php disabled( ! $has_api_key ); ?>>
						<span class="dashicons dashicons-superhero-alt"></span>
						<span>Generar Propuesta con IA</span>
					</button>
					<span class="cap-cb-muted-hint" id="cap-generate-status"></span>
				</div>
			</form>
		</section>

		<!-- Error / Success feedback area -->
		<div id="cap-ia-global-feedback" class="cap-cb-alert" hidden></div>

		<!-- Step 2: Human Validation Workspace (populated dynamically by JS) -->
		<section id="cap-ia-review-workspace" hidden>
			<div class="cap-cb-sticky-bar">
				<div class="cap-cb-review-summary">
					<strong>2. Validación Humana</strong>
					<span class="cap-cb-count-pill is-approved" id="cap-count-approved">0 aprobados</span>
					<span class="cap-cb-count-pill is-pending" id="cap-count-pending">0 pendientes</span>
					<span class="cap-cb-count-pill is-rejected" id="cap-count-rejected">0 rechazados</span>
					<span class="cap-cb-meta-text" id="cap-review-telemetry"></span>
				</div>
				<div class="cap-cb-sticky-actions">
					<button type="button" class="cap-cb-btn cap-cb-btn-outline" id="cap-btn-save-draft">
						<span class="dashicons dashicons-saved"></span>
						<span>Publicar aprobados</span>
					</button>
					<button type="button" class="cap-cb-btn cap-cb-btn-primary" id="cap-btn-approve-all">
						<span class="dashicons dashicons-yes-alt"></span>
						<span>Aprobar todo y Publicar</span>
					</button>
				</div>
			</div>

			<!-- General Course Info Review Card -->
			<div class="cap-cb-card" id="cap-block-general"></div>

			<!-- Units Review Cards Container -->
			<div id="cap-blocks-units"></div>
		</section>

		<!-- Step 3: Draft Saved Confirmation Card -->
		<section class="cap-cb-card cap-cb-success-card" id="cap-ia-saved-card" hidden></section>
		<?php
	}

	/**
	 * Render Submodule: Catálogo de Cursos (Vista Lista y Cuadrícula + Filtros + Vista Rápida).
	 */
	private static function render_cursos_tab( $current ) {
		$catalog    = Cap_IA_Courses_Catalog::get_catalog_payload();
		$summary    = $catalog['summary'];
		$categories = $catalog['categories'];
		$export_url = wp_nonce_url(
			admin_url( 'admin-post.php?action=cap_ia_export_courses_csv' ),
			'cap_ia_export_courses_csv'
		);
		?>
		<div class="cap-cb-page-head">
			<div>
				<h2><?php echo esc_html( $current['title'] ); ?></h2>
				<p class="cap-cb-page-sub"><?php echo esc_html( $current['subtitle'] ); ?></p>
			</div>
			<div class="cap-cb-head-actions">
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . CAP_IA_MENU_SLUG . '&tab=crear' ) ); ?>" class="cap-cb-btn cap-cb-btn-primary">
					<span class="dashicons dashicons-plus-alt2"></span>
					Crear Curso con IA
				</a>
			</div>
		</div>

		<!-- KPI Summary Strip -->
		<div class="cap-cat-kpi-grid" id="cap-courses-kpis">
			<div class="cap-cat-kpi-card">
				<div class="cap-cat-kpi-icon is-indigo">
					<span class="dashicons dashicons-book-alt"></span>
				</div>
				<div>
					<span class="cap-cat-kpi-label">Total de cursos</span>
					<strong class="cap-cat-kpi-value" id="cap-kpi-total"><?php echo esc_html( (string) $summary['total'] ); ?></strong>
				</div>
			</div>
			<div class="cap-cat-kpi-card">
				<div class="cap-cat-kpi-icon is-emerald">
					<span class="dashicons dashicons-yes-alt"></span>
				</div>
				<div>
					<span class="cap-cat-kpi-label">Publicados</span>
					<strong class="cap-cat-kpi-value is-emerald" id="cap-kpi-published"><?php echo esc_html( (string) $summary['published'] ); ?></strong>
				</div>
			</div>
			<div class="cap-cat-kpi-card">
				<div class="cap-cat-kpi-icon is-amber">
					<span class="dashicons dashicons-edit-page"></span>
				</div>
				<div>
					<span class="cap-cat-kpi-label">Borradores / Pendientes</span>
					<strong class="cap-cat-kpi-value is-amber" id="cap-kpi-drafts"><?php echo esc_html( (string) $summary['drafts'] ); ?></strong>
				</div>
			</div>
			<div class="cap-cat-kpi-card">
				<div class="cap-cat-kpi-icon is-cyan">
					<span class="dashicons dashicons-groups"></span>
				</div>
				<div>
					<span class="cap-cat-kpi-label">Estudiantes inscritos</span>
					<strong class="cap-cat-kpi-value is-cyan" id="cap-kpi-students"><?php echo esc_html( number_format_i18n( (int) $summary['students'] ) ); ?></strong>
				</div>
			</div>
		</div>

		<!-- Filter Bar Card -->
		<section class="cap-cb-card cap-cat-filter-card" id="cap-courses-catalog-root">
			<div class="cap-cat-filters">
				<div class="cap-cat-filter-field cap-cat-search-field">
					<label for="cap-cat-search">Buscar curso</label>
					<div class="cap-cat-input-wrap">
						<span class="dashicons dashicons-search"></span>
						<input type="text" id="cap-cat-search" placeholder="Nombre, categoría, autor o ID..." autocomplete="off">
					</div>
				</div>

				<div class="cap-cat-filter-field">
					<label for="cap-cat-category">Categoría</label>
					<select id="cap-cat-category">
						<option value="all">Todas</option>
						<?php foreach ( $categories as $cat_name ) : ?>
							<option value="<?php echo esc_attr( $cat_name ); ?>"><?php echo esc_html( $cat_name ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>

				<div class="cap-cat-filter-field">
					<label for="cap-cat-level">Nivel</label>
					<select id="cap-cat-level">
						<option value="all">Todos</option>
						<option value="beginner">Básico</option>
						<option value="intermediate">Intermedio</option>
						<option value="expert">Avanzado</option>
						<option value="all_levels">Todos los niveles</option>
					</select>
				</div>

				<div class="cap-cat-filter-field">
					<label for="cap-cat-status">Estado</label>
					<select id="cap-cat-status">
						<option value="all">Todos</option>
						<option value="publish">Publicado</option>
						<option value="draft">Borrador</option>
						<option value="pending">Pendiente</option>
					</select>
				</div>

				<div class="cap-cat-filter-action">
					<button type="button" id="cap-cat-reset" class="cap-cb-btn cap-cb-btn-outline cap-cat-reset-btn">
						<span class="dashicons dashicons-image-rotate"></span>
						Limpiar
					</button>
				</div>
			</div>
		</section>

		<div id="cap-cat-toast" class="cap-cb-alert" hidden></div>

		<!-- Main Courses Listing Card -->
		<section class="cap-cb-card cap-cat-main-card">
			<div class="cap-cat-toolbar">
				<div class="cap-cat-toolbar-left">
					<h3>Listado de Cursos</h3>
					<span class="cap-cat-count-pill" id="cap-cat-count-pill">
						<?php echo esc_html( sprintf( '%d cursos', (int) $summary['total'] ) ); ?>
					</span>
				</div>

				<div class="cap-cat-toolbar-right">
					<!-- View Switcher: List / Grid -->
					<div class="cap-cat-view-switch" role="group" aria-label="Cambiar vista">
						<button type="button" class="cap-cat-view-btn is-active" data-view="list" title="Vista en lista">
							<span class="dashicons dashicons-list-view"></span>
							<span>Lista</span>
						</button>
						<button type="button" class="cap-cat-view-btn" data-view="grid" title="Vista en cuadrícula">
							<span class="dashicons dashicons-grid-view"></span>
							<span>Cuadrícula</span>
						</button>
					</div>

					<a href="<?php echo esc_url( $export_url ); ?>" class="cap-cb-btn cap-cb-btn-outline cap-cb-btn-sm" title="Exportar listado a CSV">
						<span class="dashicons dashicons-upload"></span>
						Exportar
					</a>

					<button type="button" id="cap-cat-refresh" class="cap-cb-btn cap-cb-btn-outline cap-cb-btn-sm cap-cat-icon-only" title="Actualizar listado">
						<span class="dashicons dashicons-update"></span>
					</button>
				</div>
			</div>

			<div class="cap-cat-subbar">
				<div class="cap-cat-perpage">
					<label class="cap-cat-selectall-inline" title="Seleccionar todos los cursos visibles en esta página">
						<input type="checkbox" id="cap-cat-select-page">
						<span>Seleccionar visibles</span>
					</label>
					<span style="color:#cbd5e1;">|</span>
					<span>Mostrar</span>
					<select id="cap-cat-perpage" aria-label="Registros por página">
						<option value="10" selected>10</option>
						<option value="20">20</option>
						<option value="50">50</option>
						<option value="9999">Todos</option>
					</select>
					<span>registros</span>
				</div>

				<div class="cap-cat-sort-wrap">
					<label for="cap-cat-sort">Ordenar por:</label>
					<select id="cap-cat-sort">
						<option value="modified_desc">Más recientes</option>
						<option value="title_asc">Nombre (A–Z)</option>
						<option value="students_desc">Más estudiantes</option>
						<option value="modules_desc">Más módulos</option>
						<option value="status_asc">Estado</option>
					</select>
				</div>
			</div>

			<!-- Bulk Selection Action Bar (shown when 1+ courses are checked) -->
			<div class="cap-cat-bulk-bar" id="cap-cat-bulk-bar" hidden>
				<div class="cap-cat-bulk-left">
					<span class="cap-cat-bulk-count" id="cap-cat-bulk-count">0 cursos seleccionados</span>
					<button type="button" class="cap-cat-bulk-clear" id="cap-cat-bulk-clear">Limpiar selección</button>
				</div>
				<div class="cap-cat-bulk-right">
					<button type="button" class="cap-cb-btn cap-cat-btn-danger cap-cb-btn-sm" id="cap-cat-bulk-delete">
						<span class="dashicons dashicons-trash"></span>
						<span>Eliminar seleccionados</span>
					</button>
				</div>
			</div>

			<!-- Dynamic Table / Grid Host -->
			<div id="cap-cat-view-host" class="cap-cat-view-host"></div>

			<!-- Pagination Footer -->
			<div class="cap-cat-footer" id="cap-cat-footer">
				<div class="cap-cat-footer-info" id="cap-cat-footer-info"></div>
				<div class="cap-cat-pagination" id="cap-cat-pagination"></div>
			</div>
		</section>

		<!-- Quick Preview Modal -->
		<div id="cap-cat-modal" class="cap-cat-modal" hidden aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="cap-cat-modal-title">
			<div class="cap-cat-modal-backdrop" data-close-modal="1"></div>
			<div class="cap-cat-modal-dialog">
				<button type="button" class="cap-cat-modal-close" data-close-modal="1" aria-label="Cerrar vista previa">
					<span class="dashicons dashicons-no-alt"></span>
				</button>
				<div id="cap-cat-modal-body" class="cap-cat-modal-body"></div>
			</div>
		</div>

		<!-- Delete Courses Confirmation Modal -->
		<div id="cap-cat-delete-modal" class="cap-cat-modal" hidden aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="cap-cat-del-title">
			<div class="cap-cat-modal-backdrop" data-close-del-modal="1"></div>
			<div class="cap-cat-modal-dialog" style="max-width:540px;">
				<button type="button" class="cap-cat-modal-close" data-close-del-modal="1" aria-label="Cerrar">
					<span class="dashicons dashicons-no-alt"></span>
				</button>
				<div class="cap-cat-del-hero">
					<div class="cap-stu-avatar is-lg" style="background:rgba(255,255,255,0.2);"><span class="dashicons dashicons-trash"></span></div>
					<div>
						<h3 id="cap-cat-del-title">Confirmar eliminación de cursos</h3>
						<div class="cap-stu-modal-hero-meta" id="cap-cat-del-subtitle">Revisa los cursos seleccionados antes de continuar</div>
					</div>
				</div>
				<div class="cap-cat-modal-content">
					<div id="cap-cat-del-warning" class="cap-cb-alert is-warning" hidden></div>
					<ul id="cap-cat-del-list" class="cap-cat-del-list"></ul>
					<label class="cap-cb-check-label" style="margin:12px 0 4px;">
						<input type="checkbox" id="cap-cat-del-permanent" value="1">
						<span>Eliminar permanentemente (irreversible). Si lo dejas sin marcar, se enviarán a la papelera de WordPress.</span>
					</label>
					<div class="cap-cat-modal-actions">
						<button type="button" class="cap-cb-btn cap-cb-btn-outline cap-cb-btn-sm" data-close-del-modal="1">Cancelar</button>
						<button type="button" class="cap-cb-btn cap-cat-btn-danger cap-cb-btn-sm" id="cap-cat-del-confirm">
							<span class="dashicons dashicons-trash"></span>
							<span>Eliminar ahora</span>
						</button>
					</div>
				</div>
			</div>
		</div>

		<!-- 1-Click Transform to Didactic Cascade Modal -->
		<div id="cap-cat-cascade-modal" class="cap-cat-modal" hidden aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="cap-cat-casc-title">
			<div class="cap-cat-modal-backdrop" data-close-casc-modal="1"></div>
			<div class="cap-cat-modal-dialog" style="max-width:960px;">
				<button type="button" class="cap-cat-modal-close" data-close-casc-modal="1" aria-label="Cerrar">
					<span class="dashicons dashicons-no-alt"></span>
				</button>
				<div class="cap-stu-modal-hero" style="background:linear-gradient(135deg,#4f46e5 0%,#0891b2 100%);">
					<div class="cap-stu-avatar is-lg" style="background:rgba(255,255,255,0.2);"><span class="dashicons dashicons-superhero-alt"></span></div>
					<div>
						<h3 id="cap-cat-casc-title">Transformar a Curso Didáctico en Cascada</h3>
						<div class="cap-stu-modal-hero-meta" id="cap-cat-casc-subtitle">Enriquece cada lección con IA, partes teóricas numeradas e imágenes</div>
					</div>
				</div>
				<div class="cap-cat-modal-content">
					<p class="cap-cb-muted" style="margin-top:0;">
						Genera propuestas de lecciones en cascada con teoría, síntesis y actividad autoguiada. Revisa y edita cada propuesta antes de aprobarla. Las lecciones rechazadas conservan su contenido actual. Las opciones del curso se aplican al aprobar la primera lección.
					</p>
					<div style="display:flex;flex-direction:column;gap:8px;margin:12px 0;">
						<label class="cap-cb-check-label">
							<input type="checkbox" id="cap-casc-add-pres" value="1" checked>
							<span>Crear <strong>Módulo 0: Presentación e Introducción al Curso</strong> (si aún no existe)</span>
						</label>
						<label class="cap-cb-check-label">
							<input type="checkbox" id="cap-casc-sequential" value="1" checked>
							<span>Activar <strong>bloqueo secuencial obligatorio</strong> entre lecciones y módulos</span>
						</label>
						<label class="cap-cb-check-label">
							<input type="checkbox" id="cap-casc-with-images" value="1" checked>
							<span>Generar también una <strong>ilustración educativa con IA</strong> para cada lección</span>
						</label>
					</div>
					<div class="cap-cascade-progress-box" id="cap-casc-progress-box" hidden>
						<div style="display:flex;justify-content:space-between;font-size:12.5px;font-weight:700;margin-bottom:6px;">
							<span id="cap-casc-progress-label">Preparando curso...</span>
							<span id="cap-casc-progress-pct">0%</span>
						</div>
						<div class="cap-stu-prog-track"><div class="cap-stu-prog-fill" id="cap-casc-progress-fill" style="width:0%;"></div></div>
						<div id="cap-casc-progress-log" class="cap-cascade-progress-log"></div>
					</div>
					<div id="cap-casc-result" class="cap-cb-alert is-success" hidden></div>
					<div id="cap-casc-review" class="cap-cascade-review" hidden></div>
					<div class="cap-cat-modal-actions" style="margin-top:14px;">
						<button type="button" class="cap-cb-btn cap-cb-btn-outline cap-cb-btn-sm" data-close-casc-modal="1">Cerrar</button>
						<a href="#" id="cap-casc-open-course" class="cap-cb-btn cap-cb-btn-outline cap-cb-btn-sm" target="_blank" rel="noopener" hidden>Abrir curso en vivo ↗</a>
						<button type="button" class="cap-cb-btn cap-cb-btn-primary cap-cb-btn-sm" id="cap-casc-run-btn">
							<span class="dashicons dashicons-superhero-alt"></span>
							<span>Generar propuestas para revisar</span>
						</button>
					</div>
				</div>
			</div>
		</div>

		<script type="application/json" id="cap-courses-initial-data"><?php echo wp_json_encode( $catalog, JSON_HEX_TAG | JSON_HEX_AMP ); ?></script>
		<?php
	}

	/**
	 * Render Submodule: Estudiantes Inscritos (Directorio + Progreso + Perfil + Exportación CSV).
	 */
	private static function render_estudiantes_tab( $current, $preselected_course_id = 0 ) {
		$kpis         = Cap_IA_Students_Directory::get_global_kpis();
		$courses_opts = Cap_IA_Students_Directory::get_courses_filter_options();
		$initial_list = Cap_IA_Students_Directory::query_enrollments(
			array(
				'course_id' => $preselected_course_id,
				'page'      => 1,
				'per_page'  => 15,
				'sort'      => 'recent',
			)
		);
		$export_base  = add_query_arg(
			array(
				'action'   => 'cap_ia_export_students_csv',
				'_wpnonce' => wp_create_nonce( 'cap_ia_export_students_csv' ),
			),
			admin_url( 'admin-post.php' )
		);
		$initial_data = array(
			'mode'        => 'enrollments',
			'course_id'   => (int) $preselected_course_id,
			'kpis'        => $kpis,
			'result'      => $initial_list,
			'export_base' => $export_base,
		);
		?>
		<div class="cap-cb-page-head">
			<div>
				<h2><?php echo esc_html( $current['title'] ); ?></h2>
				<p class="cap-cb-page-sub"><?php echo esc_html( $current['subtitle'] ); ?></p>
			</div>
			<div class="cap-cb-head-actions">
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . CAP_IA_MENU_SLUG . '&tab=cursos' ) ); ?>" class="cap-cb-btn cap-cb-btn-outline">
					Ver Cursos
				</a>
			</div>
		</div>

		<!-- KPI Strip -->
		<div class="cap-cat-kpi-grid">
			<div class="cap-cat-kpi-card">
				<div class="cap-cat-kpi-icon is-indigo">
					<span class="dashicons dashicons-groups"></span>
				</div>
				<div>
					<span class="cap-cat-kpi-label">Estudiantes únicos</span>
					<strong class="cap-cat-kpi-value" id="cap-stu-kpi-unique"><?php echo esc_html( number_format_i18n( $kpis['unique_students'] ) ); ?></strong>
				</div>
			</div>
			<div class="cap-cat-kpi-card">
				<div class="cap-cat-kpi-icon is-cyan">
					<span class="dashicons dashicons-welcome-learn-more"></span>
				</div>
				<div>
					<span class="cap-cat-kpi-label">Inscripciones totales</span>
					<strong class="cap-cat-kpi-value is-cyan" id="cap-stu-kpi-enrollments"><?php echo esc_html( number_format_i18n( $kpis['total_enrollments'] ) ); ?></strong>
				</div>
			</div>
			<div class="cap-cat-kpi-card">
				<div class="cap-cat-kpi-icon is-amber">
					<span class="dashicons dashicons-clock"></span>
				</div>
				<div>
					<span class="cap-cat-kpi-label">En progreso / Inscritos</span>
					<strong class="cap-cat-kpi-value is-amber" id="cap-stu-kpi-progress"><?php echo esc_html( number_format_i18n( $kpis['in_progress'] ) ); ?></strong>
				</div>
			</div>
			<div class="cap-cat-kpi-card">
				<div class="cap-cat-kpi-icon is-emerald">
					<span class="dashicons dashicons-awards"></span>
				</div>
				<div>
					<span class="cap-cat-kpi-label">Completados / Aprobados</span>
					<strong class="cap-cat-kpi-value is-emerald" id="cap-stu-kpi-completed"><?php echo esc_html( number_format_i18n( $kpis['completed'] ) ); ?></strong>
				</div>
			</div>
		</div>

		<!-- Filter Bar -->
		<section class="cap-cb-card cap-cat-filter-card" id="cap-students-directory-root">
			<div class="cap-cat-filters cap-stu-filters">
				<div class="cap-cat-filter-field cap-cat-search-field">
					<label for="cap-stu-search">Buscar estudiante o curso</label>
					<div class="cap-cat-input-wrap">
						<span class="dashicons dashicons-search"></span>
						<input type="text" id="cap-stu-search" placeholder="Nombre, correo, usuario o curso..." autocomplete="off">
					</div>
				</div>

				<div class="cap-cat-filter-field">
					<label for="cap-stu-course">Curso de LearnPress</label>
					<select id="cap-stu-course">
						<option value="0">Todos los cursos</option>
						<?php foreach ( $courses_opts as $opt ) : ?>
							<option value="<?php echo esc_attr( (string) $opt['id'] ); ?>" <?php selected( $preselected_course_id, $opt['id'] ); ?>>
								<?php echo esc_html( $opt['title'] ); ?>
							</option>
						<?php endforeach; ?>
					</select>
				</div>

				<div class="cap-cat-filter-field">
					<label for="cap-stu-status">Estado</label>
					<select id="cap-stu-status">
						<option value="all">Todos</option>
						<option value="in_progress">En progreso / Inscrito</option>
						<option value="completed">Completado / Aprobado</option>
						<option value="passed">Aprobado</option>
						<option value="failed">Reprobado</option>
					</select>
				</div>

				<div class="cap-cat-filter-action">
					<button type="button" id="cap-stu-reset" class="cap-cb-btn cap-cb-btn-outline cap-cat-reset-btn">
						<span class="dashicons dashicons-image-rotate"></span>
						Limpiar
					</button>
				</div>
			</div>
		</section>

		<div id="cap-stu-toast" class="cap-cb-alert" hidden></div>

		<!-- Main Directory Card -->
		<section class="cap-cb-card cap-cat-main-card">
			<div class="cap-cat-toolbar">
				<div class="cap-cat-toolbar-left">
					<h3>Listado de Estudiantes</h3>
					<span class="cap-cat-count-pill" id="cap-stu-count-pill">
						<?php echo esc_html( sprintf( '%d registros', (int) $initial_list['total'] ) ); ?>
					</span>
				</div>

				<div class="cap-cat-toolbar-right">
					<div class="cap-cat-view-switch" role="group" aria-label="Modo de agrupación">
						<button type="button" class="cap-stu-mode-btn is-active" data-mode="enrollments" title="Ver cada inscripción por curso">
							<span class="dashicons dashicons-list-view"></span>
							<span>Por inscripciones</span>
						</button>
						<button type="button" class="cap-stu-mode-btn" data-mode="grouped" title="Agrupar por estudiante único">
							<span class="dashicons dashicons-admin-users"></span>
							<span>Por estudiante</span>
						</button>
					</div>

					<a href="<?php echo esc_url( $export_base ); ?>" id="cap-stu-export" class="cap-cb-btn cap-cb-btn-outline cap-cb-btn-sm" title="Exportar resultados filtrados a CSV">
						<span class="dashicons dashicons-upload"></span>
						Exportar CSV
					</a>

					<button type="button" id="cap-stu-refresh" class="cap-cb-btn cap-cb-btn-outline cap-cb-btn-sm cap-cat-icon-only" title="Recargar estudiantes">
						<span class="dashicons dashicons-update"></span>
					</button>
				</div>
			</div>

			<div class="cap-cat-subbar">
				<div class="cap-cat-perpage">
					<span>Mostrar</span>
					<select id="cap-stu-perpage" aria-label="Registros por página">
						<option value="15" selected>15</option>
						<option value="25">25</option>
						<option value="50">50</option>
						<option value="100">100</option>
					</select>
					<span>registros</span>
				</div>

				<div class="cap-cat-sort-wrap">
					<label for="cap-stu-sort">Ordenar por:</label>
					<select id="cap-stu-sort">
						<option value="recent">Inscripción más reciente</option>
						<option value="name_asc">Nombre (A–Z)</option>
						<option value="course_asc">Curso (A–Z)</option>
						<option value="oldest">Más antiguos</option>
					</select>
				</div>
			</div>

			<div id="cap-stu-table-host" class="cap-cat-view-host"></div>

			<div class="cap-cat-footer">
				<div class="cap-cat-footer-info" id="cap-stu-footer-info"></div>
				<div class="cap-cat-pagination" id="cap-stu-pagination"></div>
			</div>
		</section>

		<!-- Student Profile & Courses Modal -->
		<div id="cap-stu-modal" class="cap-cat-modal" hidden aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="cap-stu-modal-title">
			<div class="cap-cat-modal-backdrop" data-close-stu-modal="1"></div>
			<div class="cap-cat-modal-dialog">
				<button type="button" class="cap-cat-modal-close" data-close-stu-modal="1" aria-label="Cerrar detalle del estudiante">
					<span class="dashicons dashicons-no-alt"></span>
				</button>
				<div id="cap-stu-modal-body" class="cap-cat-modal-body"></div>
			</div>
		</div>

		<script type="application/json" id="cap-students-initial-data"><?php echo wp_json_encode( $initial_data, JSON_HEX_TAG | JSON_HEX_AMP ); ?></script>
		<?php
	}

	/**
	 * Render Administrator-Only Submodule: Usuarios Registrados (con checklist y eliminación segura).
	 */
	private static function render_usuarios_tab( $current ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$kpis         = Cap_IA_Users_Manager::get_kpis();
		$role_opts    = Cap_IA_Users_Manager::get_role_options();
		$initial_list = Cap_IA_Users_Manager::query_users(
			array(
				'page'     => 1,
				'per_page' => 15,
				'sort'     => 'recent',
			)
		);
		$export_base  = add_query_arg(
			array(
				'action'   => 'cap_ia_export_users_csv',
				'_wpnonce' => wp_create_nonce( 'cap_ia_export_users_csv' ),
			),
			admin_url( 'admin-post.php' )
		);
		$initial_data = array(
			'kpis'        => $kpis,
			'result'      => $initial_list,
			'export_base' => $export_base,
		);
		?>
		<div class="cap-cb-page-head">
			<div>
				<h2><?php echo esc_html( $current['title'] ); ?></h2>
				<p class="cap-cb-page-sub"><?php echo esc_html( $current['subtitle'] ); ?></p>
			</div>
			<div class="cap-cb-head-actions">
				<span class="cap-usr-admin-badge">
					<span class="dashicons dashicons-shield-alt"></span>
					Solo Administrador
				</span>
			</div>
		</div>

		<!-- KPI Strip -->
		<div class="cap-cat-kpi-grid">
			<div class="cap-cat-kpi-card">
				<div class="cap-cat-kpi-icon is-indigo">
					<span class="dashicons dashicons-admin-users"></span>
				</div>
				<div>
					<span class="cap-cat-kpi-label">Total registrados</span>
					<strong class="cap-cat-kpi-value" id="cap-usr-kpi-total"><?php echo esc_html( number_format_i18n( $kpis['total'] ) ); ?></strong>
				</div>
			</div>
			<div class="cap-cat-kpi-card">
				<div class="cap-cat-kpi-icon is-emerald">
					<span class="dashicons dashicons-groups"></span>
				</div>
				<div>
					<span class="cap-cat-kpi-label">Clientes / Estudiantes</span>
					<strong class="cap-cat-kpi-value is-emerald" id="cap-usr-kpi-students"><?php echo esc_html( number_format_i18n( $kpis['students'] ) ); ?></strong>
				</div>
			</div>
			<div class="cap-cat-kpi-card">
				<div class="cap-cat-kpi-icon is-amber">
					<span class="dashicons dashicons-shield"></span>
				</div>
				<div>
					<span class="cap-cat-kpi-label">Admins / Instructores</span>
					<strong class="cap-cat-kpi-value is-amber" id="cap-usr-kpi-staff"><?php echo esc_html( number_format_i18n( $kpis['staff'] ) ); ?></strong>
				</div>
			</div>
			<div class="cap-cat-kpi-card">
				<div class="cap-cat-kpi-icon is-cyan">
					<span class="dashicons dashicons-calendar-alt"></span>
				</div>
				<div>
					<span class="cap-cat-kpi-label">Nuevos (30 días)</span>
					<strong class="cap-cat-kpi-value is-cyan" id="cap-usr-kpi-new"><?php echo esc_html( number_format_i18n( $kpis['new_30d'] ) ); ?></strong>
				</div>
			</div>
		</div>

		<!-- Filter Bar -->
		<section class="cap-cb-card cap-cat-filter-card" id="cap-users-manager-root">
			<div class="cap-cat-filters cap-stu-filters">
				<div class="cap-cat-filter-field cap-cat-search-field">
					<label for="cap-usr-search">Buscar usuario</label>
					<div class="cap-cat-input-wrap">
						<span class="dashicons dashicons-search"></span>
						<input type="text" id="cap-usr-search" placeholder="Nombre, correo, usuario o ID..." autocomplete="off">
					</div>
				</div>

				<div class="cap-cat-filter-field">
					<label for="cap-usr-role">Rol de WordPress</label>
					<select id="cap-usr-role">
						<option value="all">Todos los roles</option>
						<?php foreach ( $role_opts as $opt ) : ?>
							<option value="<?php echo esc_attr( $opt['slug'] ); ?>">
								<?php echo esc_html( sprintf( '%s (%s)', $opt['label'], number_format_i18n( $opt['count'] ) ) ); ?>
							</option>
						<?php endforeach; ?>
					</select>
				</div>

				<div class="cap-cat-filter-field">
					<label for="cap-usr-enrollment">Cursos en LearnPress</label>
					<select id="cap-usr-enrollment">
						<option value="all">Todos</option>
						<option value="with_courses">Con cursos inscritos</option>
						<option value="no_courses">Sin cursos inscritos</option>
					</select>
				</div>

				<div class="cap-cat-filter-action">
					<button type="button" id="cap-usr-reset" class="cap-cb-btn cap-cb-btn-outline cap-cat-reset-btn">
						<span class="dashicons dashicons-image-rotate"></span>
						Limpiar
					</button>
				</div>
			</div>
		</section>

		<div id="cap-usr-toast" class="cap-cb-alert" hidden></div>

		<!-- Main Users Card -->
		<section class="cap-cb-card cap-cat-main-card">
			<div class="cap-cat-toolbar">
				<div class="cap-cat-toolbar-left">
					<h3>Listado de Usuarios Registrados</h3>
					<span class="cap-cat-count-pill" id="cap-usr-count-pill">
						<?php echo esc_html( sprintf( '%s usuarios', number_format_i18n( (int) $initial_list['total'] ) ) ); ?>
					</span>
				</div>

				<div class="cap-cat-toolbar-right">
					<a href="<?php echo esc_url( $export_base ); ?>" id="cap-usr-export" class="cap-cb-btn cap-cb-btn-outline cap-cb-btn-sm">
						<span class="dashicons dashicons-upload"></span>
						Exportar CSV
					</a>
					<button type="button" id="cap-usr-refresh" class="cap-cb-btn cap-cb-btn-outline cap-cb-btn-sm cap-cat-icon-only" title="Actualizar lista">
						<span class="dashicons dashicons-update"></span>
					</button>
				</div>
			</div>

			<div class="cap-cat-subbar">
				<div class="cap-cat-perpage">
					<label class="cap-cat-selectall-inline" title="Seleccionar todos los usuarios eliminables en esta página">
						<input type="checkbox" id="cap-usr-select-page">
						<span>Seleccionar visibles</span>
					</label>
					<span style="color:#cbd5e1;">|</span>
					<span>Mostrar</span>
					<select id="cap-usr-perpage" aria-label="Registros por página">
						<option value="15" selected>15</option>
						<option value="25">25</option>
						<option value="50">50</option>
						<option value="100">100</option>
					</select>
					<span>registros</span>
				</div>

				<div class="cap-cat-sort-wrap">
					<label for="cap-usr-sort">Ordenar por:</label>
					<select id="cap-usr-sort">
						<option value="recent">Registro más reciente</option>
						<option value="oldest">Más antiguos</option>
						<option value="name_asc">Nombre (A–Z)</option>
						<option value="email_asc">Correo (A–Z)</option>
					</select>
				</div>
			</div>

			<!-- Bulk Selection Action Bar -->
			<div class="cap-cat-bulk-bar" id="cap-usr-bulk-bar" hidden>
				<div class="cap-cat-bulk-left">
					<span class="cap-cat-bulk-count" id="cap-usr-bulk-count">0 usuarios seleccionados</span>
					<button type="button" class="cap-cat-bulk-clear" id="cap-usr-bulk-clear">Limpiar selección</button>
				</div>
				<div class="cap-cat-bulk-right">
					<button type="button" class="cap-cb-btn cap-cat-btn-danger cap-cb-btn-sm" id="cap-usr-bulk-delete">
						<span class="dashicons dashicons-trash"></span>
						<span>Eliminar seleccionados</span>
					</button>
				</div>
			</div>

			<div id="cap-usr-table-host" class="cap-cat-view-host"></div>

			<div class="cap-cat-footer">
				<div class="cap-cat-footer-info" id="cap-usr-footer-info"></div>
				<div class="cap-cat-pagination" id="cap-usr-pagination"></div>
			</div>
		</section>

		<!-- User Profile & Courses Modal -->
		<div id="cap-usr-detail-modal" class="cap-cat-modal" hidden aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="cap-usr-detail-title">
			<div class="cap-cat-modal-backdrop" data-close-usr-modal="detail"></div>
			<div class="cap-cat-modal-dialog">
				<button type="button" class="cap-cat-modal-close" data-close-usr-modal="detail" aria-label="Cerrar">
					<span class="dashicons dashicons-no-alt"></span>
				</button>
				<div id="cap-usr-detail-body" class="cap-cat-modal-body"></div>
			</div>
		</div>

		<!-- Safe Delete Users Confirmation Modal -->
		<div id="cap-usr-delete-modal" class="cap-cat-modal" hidden aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="cap-usr-del-title">
			<div class="cap-cat-modal-backdrop" data-close-usr-modal="delete"></div>
			<div class="cap-cat-modal-dialog" style="max-width:560px;">
				<button type="button" class="cap-cat-modal-close" data-close-usr-modal="delete" aria-label="Cerrar">
					<span class="dashicons dashicons-no-alt"></span>
				</button>
				<div class="cap-cat-del-hero">
					<div class="cap-stu-avatar is-lg" style="background:rgba(255,255,255,0.2);"><span class="dashicons dashicons-trash"></span></div>
					<div>
						<h3 id="cap-usr-del-title">Confirmar eliminación de usuarios</h3>
						<div class="cap-stu-modal-hero-meta" id="cap-usr-del-subtitle">Esta acción elimina permanentemente la cuenta de WordPress</div>
					</div>
				</div>
				<div class="cap-cat-modal-content">
					<div id="cap-usr-del-warning" class="cap-cb-alert is-warning" hidden></div>
					<ul id="cap-usr-del-list" class="cap-cat-del-list"></ul>
					<p class="cap-cb-muted" style="font-size:12px;margin:10px 0 0;">
						Por seguridad, tu propia cuenta y las cuentas con rol Administrador están protegidas y nunca pueden borrarse desde aquí.
					</p>
					<div class="cap-cat-modal-actions">
						<button type="button" class="cap-cb-btn cap-cb-btn-outline cap-cb-btn-sm" data-close-usr-modal="delete">Cancelar</button>
						<button type="button" class="cap-cb-btn cap-cat-btn-danger cap-cb-btn-sm" id="cap-usr-del-confirm">
							<span class="dashicons dashicons-trash"></span>
							<span>Eliminar permanentemente</span>
						</button>
					</div>
				</div>
			</div>
		</div>

		<script type="application/json" id="cap-users-initial-data"><?php echo wp_json_encode( $initial_data, JSON_HEX_TAG | JSON_HEX_AMP ); ?></script>
		<?php
	}

	/**
	 * Render Submodule: Gestión de Certificados (KPIs, emisión automática/manual, detalles, PDF y verificación).
	 */
	private static function render_certificados_tab( $current ) {
		$kpis         = Cap_IA_Certificates_Manager::get_kpis();
		$courses_opts = Cap_IA_Students_Directory::get_courses_filter_options();
		$initial_list = Cap_IA_Certificates_Manager::query_certificates(
			array(
				'page'     => 1,
				'per_page' => 15,
			)
		);
		$export_base  = add_query_arg(
			array(
				'action'   => 'cap_ia_export_certificates_csv',
				'_wpnonce' => wp_create_nonce( 'cap_ia_export_certificates_csv' ),
			),
			admin_url( 'admin-post.php' )
		);
		$initial_data = array(
			'kpis'        => $kpis,
			'result'      => $initial_list,
			'export_base' => $export_base,
			'can_delete'  => current_user_can( 'manage_options' ),
		);
		?>
		<div class="cap-cb-page-head">
			<div>
				<h2><?php echo esc_html( $current['title'] ); ?></h2>
				<p class="cap-cb-page-sub"><?php echo esc_html( $current['subtitle'] ); ?></p>
			</div>
			<div class="cap-cb-head-actions">
				<button type="button" id="cap-cert-sync-btn" class="cap-cb-btn cap-cb-btn-outline" title="Emitir certificados a estudiantes que ya aprobaron o finalizaron cursos en LearnPress">
					<span class="dashicons dashicons-update-alt"></span>
					Sincronizar aprobados
				</button>
				<button type="button" id="cap-cert-open-issue" class="cap-cb-btn cap-cb-btn-primary">
					<span class="dashicons dashicons-plus-alt2"></span>
					Generar Certificado
				</button>
			</div>
		</div>

		<!-- KPI Strip -->
		<div class="cap-cat-kpi-grid">
			<div class="cap-cat-kpi-card">
				<div class="cap-cat-kpi-icon is-indigo">
					<span class="dashicons dashicons-awards"></span>
				</div>
				<div>
					<span class="cap-cat-kpi-label">Total Certificados</span>
					<strong class="cap-cat-kpi-value" id="cap-cert-kpi-total"><?php echo esc_html( number_format_i18n( (int) $kpis['total'] ) ); ?></strong>
					<small class="cap-cert-kpi-sub">Todos los tiempos</small>
				</div>
			</div>
			<div class="cap-cat-kpi-card">
				<div class="cap-cat-kpi-icon is-emerald">
					<span class="dashicons dashicons-yes-alt"></span>
				</div>
				<div>
					<span class="cap-cat-kpi-label">Válidos</span>
					<strong class="cap-cat-kpi-value is-emerald" id="cap-cert-kpi-valid"><?php echo esc_html( number_format_i18n( (int) $kpis['valid'] ) ); ?></strong>
					<small class="cap-cert-kpi-sub is-emerald" id="cap-cert-kpi-valid-pct"><?php echo esc_html( $kpis['valid_pct'] . '% del total' ); ?></small>
				</div>
			</div>
			<div class="cap-cat-kpi-card">
				<div class="cap-cat-kpi-icon is-rose">
					<span class="dashicons dashicons-dismiss"></span>
				</div>
				<div>
					<span class="cap-cat-kpi-label">Anulados</span>
					<strong class="cap-cat-kpi-value is-rose" id="cap-cert-kpi-revoked"><?php echo esc_html( number_format_i18n( (int) $kpis['revoked'] ) ); ?></strong>
					<small class="cap-cert-kpi-sub is-rose" id="cap-cert-kpi-revoked-pct"><?php echo esc_html( $kpis['revoked_pct'] . '% del total' ); ?></small>
				</div>
			</div>
			<div class="cap-cat-kpi-card">
				<div class="cap-cat-kpi-icon is-cyan">
					<span class="dashicons dashicons-calendar-alt"></span>
				</div>
				<div>
					<span class="cap-cat-kpi-label">Emitidos hoy</span>
					<strong class="cap-cat-kpi-value is-cyan" id="cap-cert-kpi-today"><?php echo esc_html( number_format_i18n( (int) $kpis['today'] ) ); ?></strong>
					<small class="cap-cert-kpi-sub">Últimas 24 horas</small>
				</div>
			</div>
		</div>

		<div id="cap-cert-toast" class="cap-cb-alert" hidden></div>

		<!-- Filter Bar -->
		<section class="cap-cb-card cap-cat-filter-card" id="cap-certificates-root">
			<div class="cap-cat-filters cap-cert-filters">
				<div class="cap-cat-filter-field cap-cat-search-field">
					<label for="cap-cert-search">Buscar estudiante o código</label>
					<div class="cap-cat-input-wrap">
						<span class="dashicons dashicons-search"></span>
						<input type="text" id="cap-cert-search" placeholder="Nombre, correo, código CAP-..." autocomplete="off">
					</div>
				</div>

				<div class="cap-cat-filter-field">
					<label for="cap-cert-course">Curso</label>
					<select id="cap-cert-course">
						<option value="0">Todos los cursos</option>
						<?php foreach ( $courses_opts as $opt ) : ?>
							<option value="<?php echo esc_attr( (string) $opt['id'] ); ?>"><?php echo esc_html( $opt['title'] ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>

				<div class="cap-cat-filter-field">
					<label for="cap-cert-status">Estado</label>
					<select id="cap-cert-status">
						<option value="all">Todos los estados</option>
						<option value="valid">Válidos</option>
						<option value="revoked">Anulados</option>
					</select>
				</div>

				<div class="cap-cat-filter-field">
					<label for="cap-cert-date">Fecha de emisión</label>
					<input type="date" id="cap-cert-date" class="cap-cert-date-input">
				</div>

				<div class="cap-cat-filter-action">
					<button type="button" id="cap-cert-reset" class="cap-cb-btn cap-cb-btn-outline cap-cat-reset-btn">
						<span class="dashicons dashicons-image-rotate"></span>
						Limpiar
					</button>
				</div>
			</div>
		</section>

		<!-- Certificates Table Card -->
		<section class="cap-cb-card cap-cat-main-card">
			<div class="cap-cat-toolbar">
				<div class="cap-cat-toolbar-left">
					<h3>Lista de Certificados</h3>
					<span class="cap-cat-count-pill" id="cap-cert-count-pill">
						<?php echo esc_html( sprintf( '%d certificados', (int) $initial_list['total'] ) ); ?>
					</span>
				</div>

				<div class="cap-cat-toolbar-right">
					<a href="<?php echo esc_url( $export_base ); ?>" id="cap-cert-export" class="cap-cb-btn cap-cb-btn-outline cap-cb-btn-sm">
						<span class="dashicons dashicons-upload"></span>
						Exportar CSV
					</a>
					<button type="button" id="cap-cert-refresh" class="cap-cb-btn cap-cb-btn-outline cap-cb-btn-sm cap-cat-icon-only" title="Actualizar lista">
						<span class="dashicons dashicons-update"></span>
					</button>
				</div>
			</div>

			<div id="cap-cert-table-host" class="cap-cat-view-host"></div>

			<div class="cap-cat-footer">
				<div class="cap-cat-footer-info" id="cap-cert-footer-info"></div>
				<div class="cap-cat-pagination" id="cap-cert-pagination"></div>
			</div>
		</section>

		<!-- Modal: Issue New Certificate -->
		<div id="cap-cert-issue-modal" class="cap-cat-modal" hidden aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="cap-cert-issue-title">
			<div class="cap-cat-modal-backdrop" data-close-cert-modal="issue"></div>
			<div class="cap-cat-modal-dialog" style="max-width:640px;">
				<button type="button" class="cap-cat-modal-close" data-close-cert-modal="issue" aria-label="Cerrar">
					<span class="dashicons dashicons-no-alt"></span>
				</button>
				<div class="cap-stu-modal-hero">
					<div class="cap-stu-avatar is-lg"><span class="dashicons dashicons-awards"></span></div>
					<div>
						<h3 id="cap-cert-issue-title">Generar Nuevo Certificado</h3>
						<div class="cap-stu-modal-hero-meta">Se generará un código único verificable con marca de agua de Fundación Capacitamente</div>
					</div>
				</div>
				<div class="cap-cat-modal-content">
					<form id="cap-cert-issue-form" class="cap-cb-form">
						<div class="cap-cb-grid cap-cb-grid-2">
							<div class="cap-cb-field cap-cb-span-2">
								<label for="cap-ci-course">Curso de LearnPress <span class="cap-req">*</span></label>
								<select id="cap-ci-course" name="course_id" required>
									<option value="0">— Selecciona un curso —</option>
									<?php foreach ( $courses_opts as $opt ) : ?>
										<option value="<?php echo esc_attr( (string) $opt['id'] ); ?>"><?php echo esc_html( $opt['title'] ); ?></option>
									<?php endforeach; ?>
								</select>
							</div>

							<div class="cap-cb-field cap-cb-span-2">
								<label for="cap-ci-student-select">Estudiante inscrito en el curso</label>
								<select id="cap-ci-student-select" name="user_id">
									<option value="0">— Selecciona primero un curso o escribe manualmente abajo —</option>
								</select>
							</div>

							<div class="cap-cb-field">
								<label for="cap-ci-student-name">Nombre completo en el certificado <span class="cap-req">*</span></label>
								<input type="text" id="cap-ci-student-name" name="student_name" required placeholder="Ej. Tatiana Arias">
							</div>

							<div class="cap-cb-field">
								<label for="cap-ci-student-email">Correo electrónico</label>
								<input type="email" id="cap-ci-student-email" name="student_email" placeholder="correo@ejemplo.com">
							</div>

							<div class="cap-cb-field">
								<label for="cap-ci-grade">Calificación final (%)</label>
								<input type="number" id="cap-ci-grade" name="grade" min="0" max="100" step="0.1" value="100">
							</div>

							<div class="cap-cb-field">
								<label for="cap-ci-hours">Duración / Horas certificadas</label>
								<input type="text" id="cap-ci-hours" name="hours_label" placeholder="Ej. 15 horas académicas">
							</div>

							<div class="cap-cb-field">
								<label for="cap-ci-instructor">Instructor certificado</label>
								<input type="text" id="cap-ci-instructor" name="instructor_name" value="Fundación Capacitamente">
							</div>

							<div class="cap-cb-field">
								<label for="cap-ci-signer">Firma Dirección Académica</label>
								<input type="text" id="cap-ci-signer" name="signer_name" value="Dirección Académica">
							</div>
						</div>

						<div id="cap-ci-feedback" class="cap-cb-alert" hidden></div>

						<div class="cap-cat-modal-actions">
							<button type="button" class="cap-cb-btn cap-cb-btn-outline cap-cb-btn-sm" data-close-cert-modal="issue">Cancelar</button>
							<button type="submit" id="cap-ci-submit" class="cap-cb-btn cap-cb-btn-primary cap-cb-btn-sm">
								<span class="dashicons dashicons-awards"></span>
								Emitir Certificado
							</button>
						</div>
					</form>
				</div>
			</div>
		</div>

		<!-- Modal: Certificate Details -->
		<div id="cap-cert-detail-modal" class="cap-cat-modal" hidden aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="cap-cert-detail-title">
			<div class="cap-cat-modal-backdrop" data-close-cert-modal="detail"></div>
			<div class="cap-cat-modal-dialog" style="max-width:650px;">
				<button type="button" class="cap-cat-modal-close" data-close-cert-modal="detail" aria-label="Cerrar">
					<span class="dashicons dashicons-no-alt"></span>
				</button>
				<div id="cap-cert-detail-body" class="cap-cat-modal-body"></div>
			</div>
		</div>

		<script type="application/json" id="cap-certificates-initial-data"><?php echo wp_json_encode( $initial_data, JSON_HEX_TAG | JSON_HEX_AMP ); ?></script>
		<?php
	}

	/**
	 * Render Paso 3: Actualizar Curso Existente (Actualización Asistida con IA).
	 */
	private static function render_actualizar_tab( $current, $has_api_key, $preselected_id ) {
		$courses = get_posts(
			array(
				'post_type'      => 'lp_course',
				'post_status'    => array( 'publish', 'draft', 'pending', 'private' ),
				'posts_per_page' => 100,
				'orderby'        => 'modified',
				'order'          => 'DESC',
			)
		);
		?>
		<div class="cap-cb-page-head">
			<div>
				<h2><?php echo esc_html( $current['title'] ); ?></h2>
				<p class="cap-cb-page-sub"><?php echo esc_html( $current['subtitle'] ); ?></p>
			</div>
			<div class="cap-cb-head-actions">
				<span class="cap-cb-timer-badge" id="cap-upd-timer-badge" hidden>
					<span class="dashicons dashicons-clock"></span>
					<span id="cap-upd-timer-text">00:00</span>
				</span>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . CAP_IA_MENU_SLUG . '&tab=cursos' ) ); ?>" class="cap-cb-btn cap-cb-btn-outline">
					Ver Cursos
				</a>
			</div>
		</div>

		<?php if ( ! $has_api_key ) : ?>
			<div class="cap-cb-alert is-warning">
				<strong>Falta configurar tu API Key.</strong> Ve a
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . CAP_IA_MENU_SLUG . '&tab=configuracion' ) ); ?>">Configuración IA</a>
				antes de generar propuestas de actualización.
			</div>
		<?php endif; ?>

		<section class="cap-cb-card" id="cap-upd-select-card">
			<div class="cap-cb-card-head">
				<h3>1. Seleccionar Curso y Elemento a Actualizar</h3>
				<span class="cap-cb-soft-tag">Comparación Antes vs. Propuesta IA</span>
			</div>

			<form id="cap-upd-form" class="cap-cb-form" data-preselected="<?php echo esc_attr( (string) $preselected_id ); ?>">
				<div class="cap-cb-grid cap-cb-grid-2">
					<div class="cap-cb-field cap-cb-span-2">
						<label for="cap-upd-course">Curso existente en LearnPress <span class="cap-req">*</span></label>
						<select id="cap-upd-course" name="course_id" required>
							<option value="0">— Selecciona un curso de Fundación Capacitamente —</option>
							<?php foreach ( $courses as $c ) : ?>
								<?php
								$st_label = 'publish' === $c->post_status ? 'Publicado' : ( 'draft' === $c->post_status ? 'Borrador' : ucfirst( $c->post_status ) );
								?>
								<option value="<?php echo esc_attr( (string) $c->ID ); ?>" <?php selected( $preselected_id, $c->ID ); ?>>
									<?php echo esc_html( sprintf( '%s [%s · #%d]', $c->post_title, $st_label, $c->ID ) ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</div>
				</div>

				<div id="cap-upd-course-summary" class="cap-cb-course-summary" hidden></div>

				<div id="cap-upd-target-controls" hidden>
					<div class="cap-cb-grid cap-cb-grid-2">
						<div class="cap-cb-field">
							<label for="cap-upd-target-type">¿Qué deseas actualizar?</label>
							<select id="cap-upd-target-type" name="target_type">
								<option value="course_info">Información general del curso (descripción, requisitos, FAQ)</option>
								<option value="lesson">Una lección específica existente</option>
								<option value="quiz">Un cuestionario / evaluación existente</option>
								<option value="new_unit">Agregar una nueva unidad actualizada al curso</option>
							</select>
						</div>

						<div class="cap-cb-field" id="cap-upd-item-wrap" hidden>
							<label for="cap-upd-item-id" id="cap-upd-item-label">Selecciona el elemento</label>
							<select id="cap-upd-item-id" name="item_id"></select>
						</div>
					</div>

					<div class="cap-cb-field">
						<label>Objetivos rápidos de actualización</label>
						<div class="cap-cb-preset-chips" id="cap-upd-presets">
							<button type="button" class="cap-cb-chip" data-goal="Actualizar contenidos a tendencias y herramientas actuales (2026), manteniendo un tono claro y práctico.">Actualizar a tendencias actuales</button>
							<button type="button" class="cap-cb-chip" data-goal="Mejorar claridad pedagógica, añadir ejemplos concretos aplicados al contexto de Ecuador y reforzar la actividad práctica.">Mejorar claridad y ejemplos prácticos</button>
							<button type="button" class="cap-cb-chip" data-goal="Fortalecer las preguntas evaluativas con casos aplicados y redactar retroalimentaciones pedagógicas más detalladas.">Reforzar evaluación y retroalimentación</button>
							<button type="button" class="cap-cb-chip" data-goal="Ampliar el curso con una unidad complementaria moderna enfocada en aplicación práctica y herramientas actuales.">Ampliar con nueva unidad</button>
						</div>
					</div>

					<div class="cap-cb-field">
						<label for="cap-upd-goal">Indicación de actualización para la IA</label>
						<textarea id="cap-upd-goal" name="update_goal" rows="2" placeholder="Describe qué deseas actualizar, mejorar o incorporar..."></textarea>
					</div>

					<div class="cap-cb-form-footer">
						<button type="submit" class="cap-cb-btn cap-cb-btn-primary" id="cap-upd-btn-propose" <?php disabled( ! $has_api_key ); ?>>
							<span class="dashicons dashicons-superhero-alt"></span>
							<span>Generar Propuesta de Actualización</span>
						</button>
						<span class="cap-cb-muted-hint" id="cap-upd-status-text"></span>
					</div>
				</div>
			</form>
		</section>

		<div id="cap-upd-feedback" class="cap-cb-alert" hidden></div>

		<!-- Side-by-Side Comparison & Human Validation Workspace -->
		<section id="cap-upd-review-workspace" hidden>
			<div class="cap-cb-sticky-bar">
				<div class="cap-cb-review-summary">
					<strong>2. Revisión Antes vs. Propuesta IA</strong>
					<span class="cap-cb-count-pill is-pending" id="cap-upd-decision-pill">Pendiente de validación</span>
					<span class="cap-cb-meta-text" id="cap-upd-telemetry"></span>
				</div>
				<div class="cap-cb-sticky-actions">
					<button type="button" class="cap-cb-btn cap-cb-btn-outline cap-cb-btn-sm" id="cap-upd-btn-toggle-regen">🔄 Regenerar</button>
					<button type="button" class="cap-cb-btn cap-cb-btn-approve cap-cb-btn-sm" id="cap-upd-btn-approve">✓ Aprobar</button>
					<button type="button" class="cap-cb-btn cap-cb-btn-reject cap-cb-btn-sm" id="cap-upd-btn-reject">✕ Rechazar</button>
					<button type="button" class="cap-cb-btn cap-cb-btn-primary" id="cap-upd-btn-apply" disabled>
						<span class="dashicons dashicons-saved"></span>
						<span>Aplicar actualización aprobada</span>
					</button>
				</div>
			</div>

			<div class="cap-cb-regen-row" id="cap-upd-regen-row" hidden>
				<input type="text" id="cap-upd-regen-input" placeholder="Ej. Haz la propuesta más concisa y añade un caso práctico adicional...">
				<button type="button" class="cap-cb-btn cap-cb-btn-primary cap-cb-btn-sm" id="cap-upd-btn-run-regen">Regenerar propuesta</button>
			</div>

			<div class="cap-cb-card" id="cap-upd-changes-summary" hidden></div>

			<div class="cap-cb-compare-grid" id="cap-upd-compare-grid"></div>
		</section>

		<section class="cap-cb-card cap-cb-success-card" id="cap-upd-saved-card" hidden></section>
		<?php
	}

	/**
	 * Render Paso 4: Recursos Educativos y Guiones Multimedia.
	 */
	private static function render_recursos_tab( $current, $has_api_key, $preselected_id = 0 ) {
		$courses = get_posts(
			array(
				'post_type'      => 'lp_course',
				'post_status'    => array( 'publish', 'draft', 'pending', 'private' ),
				'posts_per_page' => 100,
				'orderby'        => 'modified',
				'order'          => 'DESC',
			)
		);
		$types   = Cap_IA_Resources_Generator::get_resource_types();
		?>
		<div class="cap-cb-page-head">
			<div>
				<h2><?php echo esc_html( $current['title'] ); ?></h2>
				<p class="cap-cb-page-sub"><?php echo esc_html( $current['subtitle'] ); ?></p>
			</div>
			<div class="cap-cb-head-actions">
				<span class="cap-cb-timer-badge" id="cap-res-timer-badge" hidden>
					<span class="dashicons dashicons-clock"></span>
					<span id="cap-res-timer-text">00:00</span>
				</span>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . CAP_IA_MENU_SLUG . '&tab=cursos' ) ); ?>" class="cap-cb-btn cap-cb-btn-outline">
					Ver Cursos
				</a>
			</div>
		</div>

		<?php if ( ! $has_api_key ) : ?>
			<div class="cap-cb-alert is-warning">
				<strong>Falta configurar tu API Key.</strong> Ve a
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . CAP_IA_MENU_SLUG . '&tab=configuracion' ) ); ?>">Configuración IA</a>
				para habilitar la generación de recursos.
			</div>
		<?php endif; ?>

		<section class="cap-cb-card">
			<div class="cap-cb-card-head">
				<h3>1. Configurar Recurso o Guion Multimedia</h3>
				<span class="cap-cb-soft-tag">Exportable a TXT / PDF y adjuntable a LearnPress</span>
			</div>

			<form id="cap-res-form" class="cap-cb-form" data-preselected="<?php echo esc_attr( (string) $preselected_id ); ?>">
				<div class="cap-cb-grid cap-cb-grid-2">
					<div class="cap-cb-field">
						<label for="cap-res-course">Curso de LearnPress <span class="cap-req">*</span></label>
						<select id="cap-res-course" name="course_id" required>
							<option value="0">— Selecciona un curso —</option>
							<?php foreach ( $courses as $c ) : ?>
								<?php
								$st_label = 'publish' === $c->post_status ? 'Publicado' : ( 'draft' === $c->post_status ? 'Borrador' : ucfirst( $c->post_status ) );
								?>
								<option value="<?php echo esc_attr( (string) $c->ID ); ?>" <?php selected( $preselected_id, $c->ID ); ?>>
									<?php echo esc_html( sprintf( '%s [%s · #%d]', $c->post_title, $st_label, $c->ID ) ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</div>

					<div class="cap-cb-field">
						<label for="cap-res-lesson">Alcance (curso completo o lección específica)</label>
						<select id="cap-res-lesson" name="lesson_id" disabled>
							<option value="0">Todo el curso (general)</option>
						</select>
					</div>
				</div>

				<div class="cap-cb-field">
					<label for="cap-res-type">Tipo de recurso / insumo multimedia</label>
					<select id="cap-res-type" name="resource_type">
						<?php foreach ( $types as $slug => $label ) : ?>
							<option value="<?php echo esc_attr( $slug ); ?>"><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>

				<div class="cap-cb-field">
					<label for="cap-res-notes">Indicaciones adicionales (opcional)</label>
					<textarea id="cap-res-notes" name="notes" rows="2" placeholder="Ej. Tono cercano para estudiantes jóvenes, incluir checklist imprimible o ejemplo de caso real en Ecuador..."></textarea>
				</div>

				<div class="cap-cb-form-footer">
					<button type="submit" class="cap-cb-btn cap-cb-btn-primary" id="cap-res-btn-generate" <?php disabled( ! $has_api_key ); ?>>
						<span class="dashicons dashicons-media-document"></span>
						<span>Generar Recurso / Guion con IA</span>
					</button>
					<span class="cap-cb-muted-hint" id="cap-res-status-text"></span>
				</div>
			</form>
		</section>

		<div id="cap-res-feedback" class="cap-cb-alert" hidden></div>

		<section id="cap-res-review-workspace" hidden>
			<div class="cap-cb-sticky-bar">
				<div class="cap-cb-review-summary">
					<strong>2. Validación Humana y Exportación</strong>
					<span class="cap-cb-count-pill is-pending" id="cap-res-decision-pill">Pendiente de revisión</span>
					<span class="cap-cb-meta-text" id="cap-res-telemetry"></span>
				</div>
				<div class="cap-cb-sticky-actions">
					<button type="button" class="cap-cb-btn cap-cb-btn-outline cap-cb-btn-sm" id="cap-res-btn-regen">🔄 Regenerar</button>
					<button type="button" class="cap-cb-btn cap-cb-btn-approve cap-cb-btn-sm" id="cap-res-btn-approve">✓ Aprobar</button>
					<button type="button" class="cap-cb-btn cap-cb-btn-reject cap-cb-btn-sm" id="cap-res-btn-reject">✕ Rechazar</button>
				</div>
			</div>

			<div class="cap-cb-card cap-cb-review-card is-pending" id="cap-res-editor-card">
				<div class="cap-cb-field">
					<label for="cap-res-edit-title">Título del recurso / guion</label>
					<input type="text" id="cap-res-edit-title" value="">
				</div>
				<div class="cap-cb-field">
					<label for="cap-res-edit-summary">Resumen breve</label>
					<input type="text" id="cap-res-edit-summary" value="">
				</div>
				<div class="cap-cb-field">
					<label for="cap-res-edit-content">Contenido completo (editable antes de exportar o adjuntar)</label>
					<textarea id="cap-res-edit-content" rows="16" style="font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:13px;line-height:1.6;"></textarea>
				</div>

				<div class="cap-cb-form-footer">
					<button type="button" class="cap-cb-btn cap-cb-btn-primary" id="cap-res-btn-attach" disabled>
						<span class="dashicons dashicons-paperclip"></span>
						<span>Guardar y adjuntar a LearnPress</span>
					</button>
					<button type="button" class="cap-cb-btn cap-cb-btn-outline" id="cap-res-btn-download-txt" disabled>
						Descargar .TXT
					</button>
					<button type="button" class="cap-cb-btn cap-cb-btn-outline" id="cap-res-btn-print-pdf" disabled>
						Imprimir / Guardar PDF
					</button>
				</div>
			</div>
		</section>

		<section class="cap-cb-card cap-cb-success-card" id="cap-res-saved-card" hidden></section>
		<?php
	}

	/**
	 * Render Paso 5: Métricas (Antes / Después) — Objetivo Específico 4.
	 */
	private static function render_metricas_tab( $current ) {
		$summary    = Cap_IA_Metrics_Logger::get_comparative_summary();
		$overall    = $summary['overall'];
		$by_type    = $summary['by_type'];
		$records    = $summary['records'];
		$task_types = Cap_IA_Metrics_Logger::get_task_types();

		$export_url = wp_nonce_url(
			admin_url( 'admin-post.php?action=cap_ia_export_metrics_csv' ),
			'cap_ia_export_csv',
			'nonce'
		);

		$is_saved   = isset( $_GET['saved'] ) && '1' === $_GET['saved'];
		$is_deleted = isset( $_GET['deleted'] ) && '1' === $_GET['deleted'];
		?>
		<div class="cap-cb-page-head">
			<div>
				<h2><?php echo esc_html( $current['title'] ); ?></h2>
				<p class="cap-cb-page-sub"><?php echo esc_html( $current['subtitle'] ); ?></p>
			</div>
			<div class="cap-cb-head-actions">
				<a href="<?php echo esc_url( $export_url ); ?>" class="cap-cb-btn cap-cb-btn-primary">
					<span class="dashicons dashicons-download"></span>
					<span>Exportar CSV (Excel)</span>
				</a>
			</div>
		</div>

		<?php if ( $is_saved ) : ?>
			<div class="cap-cb-alert is-success">
				<strong>Medición de línea base ("Antes") registrada correctamente.</strong> La tabla comparativa se ha actualizado.
			</div>
		<?php endif; ?>
		<?php if ( $is_deleted ) : ?>
			<div class="cap-cb-alert is-info">
				Registro eliminado del historial de métricas.
			</div>
		<?php endif; ?>

		<!-- KPI Summary Row -->
		<div class="cap-cb-kpi-grid">
			<div class="cap-cb-kpi-card">
				<span class="cap-cb-kpi-label">Promedio Antes (Manual)</span>
				<strong class="cap-cb-kpi-val">
					<?php echo null !== $overall['manual_avg_min'] ? esc_html( $overall['manual_avg_min'] . ' min' ) : '—'; ?>
				</strong>
				<small><?php echo esc_html( $overall['manual_count'] . ' mediciones base' ); ?></small>
			</div>

			<div class="cap-cb-kpi-card">
				<span class="cap-cb-kpi-label">Promedio Después (Con IA)</span>
				<strong class="cap-cb-kpi-val is-purple">
					<?php echo null !== $overall['ia_avg_min'] ? esc_html( $overall['ia_avg_min'] . ' min' ) : '—'; ?>
				</strong>
				<small><?php echo esc_html( $overall['ia_count'] . ' tareas asistidas' ); ?></small>
			</div>

			<div class="cap-cb-kpi-card">
				<span class="cap-cb-kpi-label">Reducción de Tiempo</span>
				<strong class="cap-cb-kpi-val is-green">
					<?php echo null !== $overall['reduction_pct'] ? esc_html( $overall['reduction_pct'] . '%' ) : '—'; ?>
				</strong>
				<small>Comparativa Antes vs. Después</small>
			</div>

			<div class="cap-cb-kpi-card">
				<span class="cap-cb-kpi-label">Consumo IA Acumulado</span>
				<strong class="cap-cb-kpi-val">
					<?php echo esc_html( number_format_i18n( (int) $overall['ia_tokens'] ) ); ?>
				</strong>
				<small><?php echo esc_html( 'tokens · ' . $overall['ia_regens'] . ' regeneraciones' ); ?></small>
			</div>
		</div>

		<!-- Comparative Table by Thesis Indicator -->
		<section class="cap-cb-card">
			<div class="cap-cb-card-head">
				<h3>Comparativa por Indicador (Antes vs. Después)</h3>
				<span class="cap-cb-soft-tag">Diseño Preexperimental · Obj. Esp. 4</span>
			</div>

			<div class="cap-cb-table-wrap">
				<table class="cap-cb-table">
					<thead>
						<tr>
							<th>Indicador del proceso</th>
							<th>Antes · Manual (Prom.)</th>
							<th>Después · Con IA (Prom.)</th>
							<th>Tiempo ahorrado</th>
							<th>Reducción (%)</th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $by_type as $row ) : ?>
							<tr>
								<td><strong><?php echo esc_html( $row['label'] ); ?></strong></td>
								<td>
									<?php if ( null !== $row['manual_avg_min'] ) : ?>
										<?php echo esc_html( $row['manual_avg_min'] . ' min' ); ?>
										<small class="cap-cb-muted">(n=<?php echo esc_html( (string) $row['manual_count'] ); ?>)</small>
									<?php else : ?>
										<span class="cap-cb-muted">Sin línea base</span>
									<?php endif; ?>
								</td>
								<td>
									<?php if ( null !== $row['ia_avg_min'] ) : ?>
										<strong><?php echo esc_html( $row['ia_avg_min'] . ' min' ); ?></strong>
										<small class="cap-cb-muted">(n=<?php echo esc_html( (string) $row['ia_count'] ); ?>)</small>
									<?php else : ?>
										<span class="cap-cb-muted">Sin registros IA</span>
									<?php endif; ?>
								</td>
								<td>
									<?php echo null !== $row['saved_min'] ? esc_html( $row['saved_min'] . ' min' ) : '—'; ?>
								</td>
								<td>
									<?php if ( null !== $row['reduction_pct'] ) : ?>
										<span class="cap-cb-count-pill <?php echo $row['reduction_pct'] >= 0 ? 'is-approved' : 'is-rejected'; ?>">
											<?php echo esc_html( ( $row['reduction_pct'] >= 0 ? '-' : '+' ) . abs( $row['reduction_pct'] ) . '%' ); ?>
										</span>
									<?php else : ?>
										—
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		</section>

		<!-- Manual Baseline Registration Form ("Antes") -->
		<section class="cap-cb-card">
			<div class="cap-cb-card-head">
				<h3>Registrar Medición de Línea Base Manual ("Antes")</h3>
				<span class="cap-cb-soft-tag">Para comparar contra tus procesos con IA</span>
			</div>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="cap-cb-form">
				<input type="hidden" name="action" value="cap_ia_add_baseline">
				<?php wp_nonce_field( 'cap_ia_add_baseline', 'cap_ia_baseline_nonce' ); ?>

				<div class="cap-cb-grid cap-cb-grid-3">
					<div class="cap-cb-field">
						<label for="cap-base-type">Indicador medido</label>
						<select id="cap-base-type" name="task_type">
							<?php foreach ( $task_types as $slug => $label ) : ?>
								<option value="<?php echo esc_attr( $slug ); ?>"><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
					</div>

					<div class="cap-cb-field">
						<label for="cap-base-min">Tiempo manual empleado (minutos) <span class="cap-req">*</span></label>
						<input type="number" id="cap-base-min" name="duration_minutes" step="0.5" min="0.5" max="2000" required value="90">
					</div>

					<div class="cap-cb-field">
						<label for="cap-base-course">Curso o tarea de referencia</label>
						<input type="text" id="cap-base-course" name="course_title" required placeholder="Ej. Curso piloto sin IA">
					</div>
				</div>

				<div class="cap-cb-field">
					<label for="cap-base-detail">Observación / actividad medida</label>
					<input type="text" id="cap-base-detail" name="detail" placeholder="Ej. Diseño manual de 3 unidades, 6 lecciones y 2 cuestionarios en Word + carga manual en LearnPress">
				</div>

				<div class="cap-cb-form-footer">
					<button type="submit" class="cap-cb-btn cap-cb-btn-primary">Registrar línea base manual</button>
				</div>
			</form>
		</section>

		<!-- Full Audit Log Table -->
		<section class="cap-cb-card">
			<div class="cap-cb-card-head">
				<h3>Historial Detallado de Mediciones</h3>
				<span class="cap-cb-soft-tag"><?php echo esc_html( count( $records ) . ' registros' ); ?></span>
			</div>

			<?php if ( empty( $records ) ) : ?>
				<p class="cap-cb-muted-hint">Aún no hay mediciones registradas. Al guardar un curso, actualizarlo, generar un recurso o añadir una línea base manual, los tiempos aparecerán aquí automáticamente.</p>
			<?php else : ?>
				<div class="cap-cb-table-wrap">
					<table class="cap-cb-table">
						<thead>
							<tr>
								<th>Fecha</th>
								<th>Modalidad</th>
								<th>Indicador</th>
								<th>Curso / Detalle</th>
								<th>Tiempo</th>
								<th>Tokens</th>
								<th></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $records as $r ) : ?>
								<?php
								$is_manual = ( 'manual' === (string) ( $r['mode'] ?? '' ) );
								$t_slug    = (string) ( $r['task_type'] ?? '' );
								$t_label   = isset( $task_types[ $t_slug ] ) ? $task_types[ $t_slug ] : $t_slug;
								$mins      = round( absint( $r['total_seconds'] ?? 0 ) / 60, 2 );
								$del_url   = wp_nonce_url(
									add_query_arg(
										array(
											'action'    => 'cap_ia_delete_metric',
											'metric_id' => (string) ( $r['id'] ?? '' ),
										),
										admin_url( 'admin-post.php' )
									),
									'cap_ia_delete_metric',
									'nonce'
								);
								?>
								<tr>
									<td><small><?php echo esc_html( (string) ( $r['timestamp'] ?? '' ) ); ?></small></td>
									<td>
										<span class="cap-cb-count-pill <?php echo $is_manual ? 'is-pending' : 'is-approved'; ?>">
											<?php echo $is_manual ? 'Antes (Manual)' : 'Después (IA)'; ?>
										</span>
									</td>
									<td><?php echo esc_html( $t_label ); ?></td>
									<td>
										<strong><?php echo esc_html( (string) ( $r['course_title'] ?? '' ) ); ?></strong><br>
										<small class="cap-cb-muted"><?php echo esc_html( (string) ( $r['detail'] ?? '' ) ); ?></small>
									</td>
									<td><strong><?php echo esc_html( $mins . ' min' ); ?></strong></td>
									<td><?php echo esc_html( number_format_i18n( absint( $r['tokens'] ?? 0 ) ) ); ?></td>
									<td>
										<a href="<?php echo esc_url( $del_url ); ?>" class="cap-cb-del-link" onclick="return confirm('¿Eliminar este registro de métrica?');">Eliminar</a>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Render Configuración IA inside the new Course Builder aesthetic.
	 */
	private static function render_configuracion_tab( $current, $settings ) {
		$providers  = Cap_IA_Settings::get_providers();
		$provider   = (string) $settings['provider'];
		$models     = isset( $providers[ $provider ]['models'] ) ? $providers[ $provider ]['models'] : $providers['openai']['models'];
		$masked_key = Cap_IA_Settings::mask_api_key( (string) $settings['api_key'] );
		$is_updated = isset( $_GET['updated'] ) && '1' === $_GET['updated'];
		?>
		<div class="cap-cb-page-head">
			<div>
				<h2><?php echo esc_html( $current['title'] ); ?></h2>
				<p class="cap-cb-page-sub"><?php echo esc_html( $current['subtitle'] ); ?></p>
			</div>
		</div>

		<?php if ( $is_updated ) : ?>
			<div class="cap-cb-alert is-success">
				<strong>Configuración guardada correctamente.</strong> Puedes usar <em>Probar conexión con la IA</em> para validar el estado del servicio.
			</div>
		<?php endif; ?>

		<?php if ( ! current_user_can( 'manage_options' ) ) : ?>
			<div class="cap-cb-alert is-warning">
				Solo un usuario con rol <strong>Administrador</strong> puede modificar las credenciales de la API de IA.
			</div>
			<?php
			return;
		endif;
		?>

		<section class="cap-cb-card">
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="cap-cb-form" id="cap-ia-settings-form">
				<input type="hidden" name="action" value="cap_ia_save_settings">
				<?php wp_nonce_field( 'cap_ia_save_settings', 'cap_ia_nonce' ); ?>

				<div class="cap-cb-grid cap-cb-grid-2">
					<div class="cap-cb-field">
						<label for="cap-ia-provider">Proveedor de IA Generativa</label>
						<select id="cap-ia-provider" name="provider">
							<?php foreach ( $providers as $key => $info ) : ?>
								<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $provider, $key ); ?>>
									<?php echo esc_html( $info['label'] ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</div>

					<div class="cap-cb-field">
						<label for="cap-ia-model">Modelo de lenguaje</label>
						<select id="cap-ia-model" name="model">
							<?php foreach ( $models as $model_id => $model_label ) : ?>
								<option value="<?php echo esc_attr( $model_id ); ?>" <?php selected( (string) $settings['model'], $model_id ); ?>>
									<?php echo esc_html( $model_label ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</div>
				</div>

				<div class="cap-cb-field">
					<label for="cap-ia-api-key">API Key del proveedor</label>
					<div class="cap-cb-inline-pair">
						<input
							type="password"
							id="cap-ia-api-key"
							name="api_key"
							value=""
							autocomplete="new-password"
							placeholder="<?php echo '' !== $masked_key ? esc_attr( 'Clave guardada: ' . $masked_key . ' (déjalo vacío para conservarla)' ) : 'Pega aquí tu API Key (ej. sk-proj-...)'; ?>"
						>
						<button type="button" class="cap-cb-btn cap-cb-btn-outline" id="cap-ia-toggle-key">Mostrar</button>
					</div>
					<?php if ( '' !== $masked_key ) : ?>
						<p class="cap-cb-help is-ok">
							Clave guardada de forma segura: <code><?php echo esc_html( $masked_key ); ?></code>
							<label class="cap-cb-clear-check">
								<input type="checkbox" name="clear_api_key" value="1"> Borrar clave
							</label>
						</p>
					<?php endif; ?>
				</div>

				<div class="cap-cb-grid cap-cb-grid-2">
					<div class="cap-cb-field">
						<label for="cap-ia-temperature">Temperatura creativa (0.0 – 1.0)</label>
						<input type="number" id="cap-ia-temperature" name="temperature" step="0.1" min="0" max="1" value="<?php echo esc_attr( (string) $settings['temperature'] ); ?>">
					</div>

					<div class="cap-cb-field">
						<label for="cap-ia-max-tokens">Límite de tokens por solicitud</label>
						<input type="number" id="cap-ia-max-tokens" name="max_tokens" step="500" min="500" max="16000" value="<?php echo esc_attr( (string) $settings['max_tokens'] ); ?>">
					</div>
				</div>

				<div class="cap-cb-field">
					<label for="cap-ia-context">Lineamientos pedagógicos institucionales (System Prompt)</label>
					<textarea id="cap-ia-context" name="institutional_ctx" rows="4"><?php echo esc_textarea( (string) $settings['institutional_ctx'] ); ?></textarea>
				</div>

				<div class="cap-cb-field">
					<label class="cap-cb-check-box">
						<input type="checkbox" name="allow_instructors" value="1" <?php checked( 1, (int) $settings['allow_instructors'] ); ?>>
						<span>
							<strong>Permitir acceso a Instructores de LearnPress</strong><br>
							<small>Pueden crear y actualizar borradores con IA, sin acceso a modificar esta pestaña de credenciales.</small>
						</span>
					</label>
				</div>

				<div class="cap-cb-form-footer">
					<button type="submit" class="cap-cb-btn cap-cb-btn-primary">Guardar Configuración</button>
					<button type="button" class="cap-cb-btn cap-cb-btn-outline" id="cap-ia-test-btn">
						<span class="dashicons dashicons-yes-alt"></span>
						<span>Probar conexión con la IA</span>
					</button>
				</div>

				<div id="cap-ia-test-result" class="cap-cb-alert" hidden></div>
			</form>
		</section>
		<?php
	}
}
