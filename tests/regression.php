<?php
/** Isolated regression checks. Run: php tests/regression.php (no WordPress/API calls). */
error_reporting( E_ALL );
set_error_handler( function ( $level, $message, $file, $line ) { throw new RuntimeException( "$message ($file:$line)" ); } );
define( 'ABSPATH', __DIR__ . '/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'CAP_IA_MENU_SLUG', 'capacitamente-ia-cursos' );

class JsonResponse extends Exception {
	public $success;
	public $data;
	public $status;
	public function __construct( $success, $data, $status = 200 ) { parent::__construct( $data['message'] ?? '' ); $this->success = $success; $this->data = $data; $this->status = $status; }
}
class PersistenceReached extends Exception {}
class WP_Error { public function __construct( $code, $message ) { $this->message = $message; } public $message; public function get_error_message() { return $this->message; } }
class Cap_IA_Settings { public static function get( $key ) { return 'max_tokens' === $key ? 8000 : 'Contexto institucional'; } }
class Cap_IA_Client {
	public static $result;
	public static $prompt;
	public static function generate( $system, $prompt, $options = array() ) { self::$prompt = $prompt; return self::$result; }
}
class TestDatabase {
	public $prefix = 'wp_';
	public $posts = 'wp_posts';
	public $postmeta = 'wp_postmeta';
	public $writes = 0;
	public $insert_id = 100;
	public $sections = array( array( 'section_id' => 1, 'section_name' => 'Unidad 1', 'section_description' => '', 'section_order' => 1 ) );
	public function prepare( $query, ...$args ) {
		$i = 0;
		return preg_replace_callback( '/%[dsf]/', function ( $match ) use ( $args, &$i ) { $value = $args[$i++]; return '%d' === $match[0] ? (string) (int) $value : "'" . addslashes( (string) $value ) . "'"; }, $query );
	}
	public function get_results( $query, $format = null ) {
		if ( false !== strpos( $query, 'INNER JOIN wp_posts' ) ) {
			return array_map( function ( $id ) { return array( 'section_id' => 1, 'section_name' => 'Unidad 1', 'section_order' => 1, 'item_id' => $id, 'item_order' => $id - 19, 'post_title' => $GLOBALS['posts'][$id]->post_title ); }, array( 20, 21 ) );
		}
		if ( false !== strpos( $query, 'FROM wp_learnpress_sections' ) ) return $this->sections;
		if ( false !== strpos( $query, 'FROM wp_learnpress_section_items' ) ) return array( array( 'item_id' => 20, 'item_type' => 'lp_lesson', 'item_order' => 1 ), array( 'item_id' => 21, 'item_type' => 'lp_lesson', 'item_order' => 2 ) );
		return array();
	}
	public function get_var( $query ) {
		if ( false !== strpos( $query, 'SHOW TABLES' ) || false !== strpos( $query, '_cap_ia_is_presentation' ) ) return null;
		if ( preg_match( '/section_course_id = (\d+).*?si.item_id = (\d+)/s', $query, $match ) ) return 10 === (int) $match[1] && in_array( (int) $match[2], array( 20, 21 ), true ) ? 1 : null;
		return null;
	}
	public function get_col( $query, $column = 0 ) { return array(); }
	public function insert( $table, $data, $format = null ) {
		$this->writes++;
		if ( ! $GLOBALS['allow_insert'] ) throw new RuntimeException( 'Unexpected database insert.' );
		$this->insert_id++;
		if ( 'wp_learnpress_sections' === $table ) { $data['section_id'] = $this->insert_id; $this->sections[] = $data; }
		return 1;
	}
	public function query( $query ) { $this->writes++; return true; }
}
function wp_send_json_success( $data ) { throw new JsonResponse( true, $data ); }
function wp_send_json_error( $data, $status = 400 ) { throw new JsonResponse( false, $data, $status ); }
function check_ajax_referer( ...$args ) {}
function cap_ia_user_can_access() { return $GLOBALS['access']; }
function current_user_can( $cap, $id = 0 ) { return $GLOBALS['access'] && ! in_array( $id, $GLOBALS['denied'], true ); }
function get_current_user_id() { return $GLOBALS['user_id']; }
function get_post( $id ) { return isset( $GLOBALS['posts'][$id] ) ? clone $GLOBALS['posts'][$id] : null; }
function get_post_type( $id ) { $post = get_post( $id ); return $post ? $post->post_type : false; }
function get_the_title( $id ) { return get_post( $id )->post_title; }
function get_post_meta( $id, $key, $single = false ) { return $GLOBALS['meta'][$id][$key] ?? ''; }
function update_post_meta( $id, $key, $value ) { $GLOBALS['meta'][$id][$key] = $value; return true; }
function get_option( $key, $default = false ) { return $GLOBALS['options'][$key] ?? $default; }
function update_option( $key, $value, $autoload = null ) { $GLOBALS['options'][$key] = $value; return true; }
function set_transient( $key, $value, $ttl ) { $GLOBALS['transients'][$key] = $value; return true; }
function get_transient( $key ) { return $GLOBALS['transients'][$key] ?? false; }
function delete_transient( $key ) { unset( $GLOBALS['transients'][$key] ); return true; }
function wp_generate_uuid4() { return sprintf( '00000000-0000-4000-8000-%012d', ++$GLOBALS['uuid'] ); }
function wp_update_post( $data, $error = false ) {
	if ( $GLOBALS['fail_update'] ) return new WP_Error( 'save_failed', 'Save failed' );
	foreach ( $data as $key => $value ) $GLOBALS['posts'][$data['ID']]->$key = $value;
	$GLOBALS['post_writes']++;
	return $data['ID'];
}
function wp_insert_post( $data, $error = false ) {
	if ( ! $GLOBALS['allow_insert'] ) throw new PersistenceReached();
	$id = 200 + count( $GLOBALS['posts'] ); $data['ID'] = $id; $GLOBALS['posts'][$id] = (object) $data; $GLOBALS['post_writes']++;
	return $id;
}
function post_type_exists( $type ) { return true; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function clean_post_cache( $id ) {}
function current_time( $format ) { return gmdate( 'Y-m-d H:i:s' ); }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function sanitize_textarea_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function wp_unslash( $value ) { return is_string( $value ) ? stripslashes( $value ) : $value; }
function absint( $value ) { return abs( (int) $value ); }
function wp_strip_all_tags( $value ) { return strip_tags( $value ); }
function wp_kses_post( $value ) { return $value; }
function wpautop( $value ) { return '<p>' . $value . '</p>'; }
function esc_html( $value ) { return htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $value ) { return esc_html( $value ); }
function esc_url( $value ) { return htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' ); }
function esc_url_raw( $value ) { return $value; }
function get_permalink( $id ) { return 'https://example.test/course/' . $id; }
function get_the_post_thumbnail_url( $id, $size ) { return ''; }
function wp_trim_words( $text, $count, $more = '' ) { return implode( ' ', array_slice( explode( ' ', $text ), 0, $count ) ); }
function home_url( $path = '' ) { return 'https://example.test' . $path; }
function admin_url( $path = '' ) { return 'https://example.test/wp-admin/' . $path; }
function wp_json_encode( $data, $flags = 0 ) { return json_encode( $data, $flags ); }
function wp_upload_dir() { return array( 'basedir' => $GLOBALS['upload_dir'], 'baseurl' => 'https://example.test/uploads', 'error' => false ); }
function wp_mkdir_p( $directory ) { return is_dir( $directory ) || mkdir( $directory, 0777, true ); }
function trailingslashit( $path ) { return rtrim( $path, '/\\' ) . '/'; }
function sanitize_title( $title ) { return preg_replace( '/[^a-z0-9]+/', '-', strtolower( $title ) ); }

foreach ( array( 'activity-validator', 'metrics-logger', 'course-generator', 'course-player', 'learnpress-saver', 'course-updater', 'resources-generator', 'cascade-enricher' ) as $class ) require_once dirname( __DIR__ ) . '/includes/class-' . $class . '.php';

function reset_fixture() {
	$GLOBALS['access'] = true; $GLOBALS['user_id'] = 7; $GLOBALS['denied'] = array(); $GLOBALS['meta'] = array();
	$GLOBALS['options'] = array(); $GLOBALS['transients'] = array(); $GLOBALS['post_writes'] = 0; $GLOBALS['fail_update'] = false;
	$GLOBALS['allow_insert'] = false;
	$GLOBALS['wpdb'] = new TestDatabase(); $GLOBALS['uuid'] = 0;
	$GLOBALS['posts'] = array();
	foreach ( array( 10 => 'lp_course', 11 => 'lp_course', 20 => 'lp_lesson', 21 => 'lp_lesson', 99 => 'lp_lesson' ) as $id => $type ) $GLOBALS['posts'][$id] = (object) array( 'ID' => $id, 'post_type' => $type, 'post_title' => 'Item ' . $id, 'post_content' => 'Contenido original ' . $id, 'post_status' => 'publish' );
	Cap_IA_Client::$result = array( 'content' => json_encode( proposal_fixture() ), 'elapsed_ms' => 1200, 'total_tokens' => 100, 'model' => 'test' );
}
function proposal_fixture() { return array( 'titulo' => 'Lección revisada', 'introduccion' => 'Introducción', 'secciones_teoricas' => array( array( 'codigo' => '1.1.1', 'titulo' => 'Conceptos', 'contenido' => 'Teoría de ejemplo', 'punto_clave' => 'Recordar' ) ), 'sintesis' => array( 'Resumen' ), 'actividad' => "Resuelve el caso.\nSolución orientativa: ejemplo." ); }
function endpoint( $callback, $post ) {
	$_POST = array_map( function ( $value ) { return is_string( $value ) ? addslashes( $value ) : $value; }, $post );
	try { call_user_func( $callback ); } catch ( JsonResponse $response ) { return $response; }
	throw new RuntimeException( 'Endpoint did not return a response.' );
}
function check( $condition, $message ) { if ( ! $condition ) throw new RuntimeException( $message ); }
function test_case( $name, $callback ) {
	reset_fixture();
	try { $callback(); echo "PASS $name\n"; $GLOBALS['passed']++; } catch ( Throwable $error ) { echo "FAIL $name: " . $error->getMessage() . "\n"; $GLOBALS['failed']++; }
}
function generate_cascade() { return endpoint( array( 'Cap_IA_Cascade_Enricher', 'handle_enrich_lesson' ), array( 'course_id' => 10, 'lesson_id' => 20, 'section_id' => 1 ) ); }
function apply_cascade( $token, $extra = array() ) { return endpoint( array( 'Cap_IA_Cascade_Enricher', 'handle_apply_lesson' ), array( 'payload' => json_encode( array_merge( array( 'proposal_token' => $token, 'approval' => 'approved', 'proposal' => proposal_fixture(), 'metrics' => array( 'elapsed_ms' => 12300 ) ), $extra ) ) ) ); }
function resource_operation() {
	Cap_IA_Client::$result['content'] = json_encode( array( 'titulo' => 'Guía', 'resumen' => 'Repaso', 'contenido' => 'Contenido del recurso' ) );
	return endpoint( array( 'Cap_IA_Resources_Generator', 'handle_generate_resource' ), array( 'course_id' => 10, 'lesson_id' => 20 ) );
}
function resource_delivery( $operation, $extra = array(), $method = 'handle_complete_resource' ) {
	return endpoint( array( 'Cap_IA_Resources_Generator', $method ), array_merge( array( 'course_id' => 10, 'lesson_id' => 20, 'operation_id' => $operation, 'approval' => 'approved', 'titulo' => 'Guía', 'contenido' => 'Texto aprobado', 'delivery' => 'download_txt', 'elapsed_ms' => 12000 ), $extra ) );
}
$GLOBALS['passed'] = 0; $GLOBALS['failed'] = 0;
$GLOBALS['upload_dir'] = sys_get_temp_dir() . '/cap-ia-regression-' . getmypid();

test_case( 'Activities require both an exercise and an explicit solution', function () {
	foreach ( array( '', array(), 'Completa el siguiente párrafo.', 'Resuelve el caso. Solución orientativa:', 'Solución orientativa: respuesta sin enunciado.' ) as $activity ) {
		check( '' !== Cap_IA_Activity_Validator::error( $activity ), 'Incomplete activity accepted' );
	}
	check( '' === Cap_IA_Activity_Validator::error( 'Calcula 2 + 2. Solución orientativa: 4.' ), 'Complete text activity rejected' );
	check( '' === Cap_IA_Activity_Validator::error( '<p>Calcula 2 + 2.</p><h4>Solución orientativa</h4><p>4.</p>' ), 'HTML solution heading rejected' );
} );
test_case( 'Incomplete approved cascade activities do not modify lessons or course options', function () {
	$token = generate_cascade()->data['proposal_token']; $p = proposal_fixture(); $p['actividad'] = 'Completa el párrafo.';
	$r = apply_cascade( $token, array( 'proposal' => $p, 'add_presentation' => true, 'sequential' => true ) );
	check( ! $r->success && 400 === $r->status && 0 === $GLOBALS['post_writes'] && empty( $GLOBALS['meta'] ) && empty( Cap_IA_Metrics_Logger::get_all() ), 'Incomplete activity persisted or logged' );
	check( apply_cascade( $token )->success, 'Cannot correct and retry the same reviewed proposal' );
} );
test_case( 'Course creation rejects incomplete activities before creating any course', function () {
	$r = endpoint( array( 'Cap_IA_LearnPress_Saver', 'handle_save_draft' ), array( 'payload' => json_encode( array( 'general' => array( 'nombre' => 'Curso', '_status' => 'approved' ), 'unidades' => array( array( '_status' => 'approved', 'lecciones' => array( array( 'titulo' => 'Lección incompleta', 'actividad' => 'Relaciona conceptos.' ) ) ) ) ) ) ) );
	check( ! $r->success && 0 === $GLOBALS['post_writes'] && 0 === $GLOBALS['wpdb']->writes, 'Incomplete course partially saved' );
} );
test_case( 'Lesson and new unit updates reject incomplete activities without writes', function () {
	foreach ( array( 'lesson', 'new_unit' ) as $target ) {
		$p = array( 'titulo' => 'Ejemplo', 'contenido' => 'Teoría', 'actividad' => 'Ejercicio sin solución.' );
		if ( 'new_unit' === $target ) $p = array( 'titulo' => 'Unidad', 'lecciones' => array( $p ) );
		$r = endpoint( array( 'Cap_IA_Course_Updater', 'handle_apply_update' ), array( 'payload' => json_encode( array( 'course_id' => 10, 'item_id' => 20, 'target_type' => $target, 'propuesta' => $p, 'approval' => 'approved' ) ) ) );
		check( ! $r->success && 400 === $r->status && 0 === $GLOBALS['post_writes'] && 0 === $GLOBALS['wpdb']->writes && empty( Cap_IA_Metrics_Logger::get_all() ), 'Incomplete update saved or logged' );
	}
} );
test_case( 'Legacy flat lesson rendering keeps the reviewed activity and solution', function () {
	$method = new ReflectionMethod( 'Cap_IA_LearnPress_Saver', 'build_lesson_content_html' );
	$html = $method->invoke( null, 'Teoría', 'Calcula 2 + 2. Solución orientativa: 4.' );
	check( false !== strpos( $html, 'Teoría' ) && false !== strpos( $html, 'Solución orientativa: 4.' ), 'Flat lesson lost its activity' );
} );

test_case( 'Cascade planning does not modify courses or metadata', function () {
	$r = endpoint( array( 'Cap_IA_Cascade_Enricher', 'handle_plan' ), array( 'course_id' => 10, 'add_presentation' => 1, 'sequential' => 1 ) );
	check( $r->success && 2 === count( $r->data['lessons'] ), 'Missing lessons' );
	check( 0 === $GLOBALS['post_writes'] && 0 === $GLOBALS['wpdb']->writes && empty( $GLOBALS['meta'] ), 'Planning changed the course' );
} );
test_case( 'Cascade generation leaves published content untouched', function () {
	$r = generate_cascade(); check( $r->success && ! empty( $r->data['proposal_token'] ), 'No proposal token' );
	check( 'Contenido original 20' === get_post( 20 )->post_content && empty( $GLOBALS['meta'] ), 'Generation published changes' );
} );
test_case( 'Cascade rejects a lesson from another course', function () {
	$r = endpoint( array( 'Cap_IA_Cascade_Enricher', 'handle_enrich_lesson' ), array( 'course_id' => 10, 'lesson_id' => 99 ) );
	check( ! $r->success && 403 === $r->status, 'Foreign lesson accepted' );
} );
test_case( 'Cascade requires explicit approval', function () {
	$token = generate_cascade()->data['proposal_token']; $r = apply_cascade( $token, array( 'approval' => 'pending' ) );
	check( ! $r->success && 0 === $GLOBALS['post_writes'], 'Pending content saved' );
} );
test_case( 'Cascade proposal belongs to the reviewing user', function () {
	$token = generate_cascade()->data['proposal_token']; $GLOBALS['user_id'] = 8; $r = apply_cascade( $token );
	check( ! $r->success && 409 === $r->status && 0 === $GLOBALS['post_writes'], 'Another user applied the proposal' );
} );
test_case( 'Cascade detects edits made after proposal generation', function () {
	$token = generate_cascade()->data['proposal_token']; $GLOBALS['posts'][20]->post_content = 'Edición reciente'; $r = apply_cascade( $token );
	check( ! $r->success && 409 === $r->status && 'Edición reciente' === get_post( 20 )->post_content, 'Recent edit overwritten' );
} );
test_case( 'Cascade applies edited proposal, preserves original and logs completion', function () {
	$token = generate_cascade()->data['proposal_token']; $p = proposal_fixture(); $p['actividad'] = 'Actividad editada por especialista. Solución orientativa: respuesta revisada.';
	$r = apply_cascade( $token, array( 'proposal' => $p ) );
	check( $r->success && false !== strpos( get_post( 20 )->post_content, 'Actividad editada por especialista' ), 'Approved activity missing' );
	check( 'Contenido original 20' === get_post_meta( 20, '_cap_ia_before_cascade', true )['content'], 'Original not preserved' );
	check( 1 === count( Cap_IA_Metrics_Logger::get_all() ) && $r->data['total_seconds'] >= 13, 'Completion time missing' );
	check( ! apply_cascade( $token )->success, 'Used proposal can be applied twice' );
} );
test_case( 'Cascade save failures keep proposal available and do not log success', function () {
	$token = generate_cascade()->data['proposal_token']; $GLOBALS['fail_update'] = true; $r = apply_cascade( $token );
	check( ! $r->success && empty( Cap_IA_Metrics_Logger::get_all() ), 'Failed save counted as completed' );
	$GLOBALS['fail_update'] = false; check( apply_cascade( $token )->success, 'Cannot retry after failed save' );
} );
test_case( 'First cascade approval creates presentation and enables selected course options only once', function () {
	$GLOBALS['allow_insert'] = true;
	$token = generate_cascade()->data['proposal_token'];
	$r = apply_cascade( $token, array( 'add_presentation' => true, 'sequential' => true ) );
	check( $r->success && $r->data['presentation_created'] && 2 === count( $GLOBALS['wpdb']->sections ), 'Presentation not created after approval' );
	check( 1 === get_post_meta( 10, '_cap_ia_sequential', true ), 'Sequential option not applied' );
	$second = apply_cascade( generate_cascade()->data['proposal_token'], array( 'add_presentation' => true, 'sequential' => true ) );
	check( $second->success && ! $second->data['presentation_created'] && 2 === count( $GLOBALS['wpdb']->sections ), 'Presentation duplicated on next approval' );
} );
test_case( 'Regenerating invalidates the prior cascade proposal', function () {
	$token = generate_cascade()->data['proposal_token'];
	$r = endpoint( array( 'Cap_IA_Cascade_Enricher', 'handle_enrich_lesson' ), array( 'course_id' => 10, 'lesson_id' => 20, 'proposal_token' => $token ) );
	check( $r->success && ! apply_cascade( $token )->success, 'Old proposal remained applicable' );
} );
foreach ( array( null, 'pending', 'rejected' ) as $status ) {
	test_case( 'Course creation blocks unit status ' . var_export( $status, true ), function () use ( $status ) {
		$unit = array( 'titulo' => 'Unidad' ); if ( null !== $status ) $unit['_status'] = $status;
		$r = endpoint( array( 'Cap_IA_LearnPress_Saver', 'handle_save_draft' ), array( 'payload' => json_encode( array( 'general' => array( 'nombre' => 'Curso', '_status' => 'approved' ), 'unidades' => array( $unit ) ) ) ) );
		check( ! $r->success && 400 === $r->status, 'Unapproved unit accepted' );
	} );
}
test_case( 'Course creation requires approval of general information', function () {
	$r = endpoint( array( 'Cap_IA_LearnPress_Saver', 'handle_save_draft' ), array( 'payload' => json_encode( array( 'general' => array( 'nombre' => 'Curso' ), 'unidades' => array( array( '_status' => 'approved' ) ) ) ) ) );
	check( ! $r->success, 'Unapproved general info accepted' );
} );
test_case( 'Approved course creation reaches persistence', function () {
	try { endpoint( array( 'Cap_IA_LearnPress_Saver', 'handle_save_draft' ), array( 'payload' => json_encode( array( 'general' => array( 'nombre' => 'Curso', '_status' => 'approved' ), 'unidades' => array( array( '_status' => 'approved' ) ) ) ) ) ); }
	catch ( PersistenceReached $expected ) { return; }
	throw new RuntimeException( 'Approved course was blocked' );
} );
test_case( 'Updates reject pending approval without modifying courses', function () {
	$r = endpoint( array( 'Cap_IA_Course_Updater', 'handle_apply_update' ), array( 'payload' => json_encode( array( 'course_id' => 10, 'target_type' => 'course_info', 'propuesta' => array( 'nombre' => 'Nuevo' ), 'approval' => 'pending' ) ) ) );
	check( ! $r->success && 0 === $GLOBALS['post_writes'], 'Unapproved update saved' );
} );
test_case( 'Failed approved update does not produce a completion metric', function () {
	$GLOBALS['fail_update'] = true;
	$r = endpoint( array( 'Cap_IA_Course_Updater', 'handle_apply_update' ), array( 'payload' => json_encode( array( 'course_id' => 10, 'target_type' => 'course_info', 'propuesta' => array( 'nombre' => 'Nuevo' ), 'approval' => 'approved' ) ) ) );
	check( ! $r->success && empty( Cap_IA_Metrics_Logger::get_all() ), 'Failed update counted as completed' );
} );
test_case( 'Resource generation returns a task identity and does not log unfinished work', function () {
	$r = resource_operation(); check( $r->success && ! empty( $r->data['operation_id'] ) && empty( Cap_IA_Metrics_Logger::get_all() ), 'Invalid generation lifecycle' );
} );
test_case( 'TXT delivery is recorded without attaching a resource', function () {
	$operation = resource_operation()->data['operation_id']; $r = resource_delivery( $operation );
	check( $r->success && 1 === count( Cap_IA_Metrics_Logger::get_all() ), 'TXT delivery not measured' );
} );
test_case( 'PDF preparation is recorded without attaching a resource', function () {
	$operation = resource_operation()->data['operation_id']; $r = resource_delivery( $operation, array( 'delivery' => 'print_pdf' ) );
	check( $r->success && false !== strpos( Cap_IA_Metrics_Logger::get_all()[0]['detail'], 'PDF' ), 'PDF preparation not measured' );
} );
test_case( 'Repeated delivery records a resource task only once', function () {
	$operation = resource_operation()->data['operation_id']; $first = resource_delivery( $operation ); $second = resource_delivery( $operation, array( 'delivery' => 'print_pdf', 'elapsed_ms' => 999000 ) );
	check( 1 === count( Cap_IA_Metrics_Logger::get_all() ) && $first->data['total_seconds'] === $second->data['total_seconds'], 'Task counted twice or timer changed' );
} );
test_case( 'Attach after download keeps a single metric and preserves resource text', function () {
	$operation = resource_operation()->data['operation_id']; resource_delivery( $operation );
	$r = resource_delivery( $operation, array(), 'handle_attach_resource' );
	check( $r->success && 1 === count( Cap_IA_Metrics_Logger::get_all() ), 'Attachment duplicated metrics' );
	$file = $GLOBALS['upload_dir'] . '/capacitamente-recursos/' . $r->data['filename'];
	check( false !== strpos( file_get_contents( $file ), 'Texto aprobado' ), 'Resource content missing' ); unlink( $file );
} );
test_case( 'Resource delivery requires approval and matching course', function () {
	$operation = resource_operation()->data['operation_id'];
	check( ! resource_delivery( $operation, array( 'approval' => 'rejected' ) )->success, 'Rejected resource delivered' );
	check( ! resource_delivery( $operation, array( 'course_id' => 11 ) )->success && empty( Cap_IA_Metrics_Logger::get_all() ), 'Wrong course accepted' );
} );
test_case( 'Resource completion requires an active operation and edit permission', function () {
	check( ! resource_delivery( 'expired' )->success, 'Expired session accepted' );
	$operation = resource_operation()->data['operation_id']; $GLOBALS['denied'] = array( 20 );
	check( ! resource_delivery( $operation )->success, 'Unauthorized delivery measured' );
} );
test_case( 'Time measurement includes server persistence time', function () {
	check( 13 === Cap_IA_Metrics_Logger::completed_seconds( array( 'elapsed_ms' => 10400 ), microtime( true ) - 2.2 ), 'Persistence time excluded' );
} );
test_case( 'Before-after summary uses completed resource tasks without duplication', function () {
	Cap_IA_Metrics_Logger::record( array( 'mode' => 'manual', 'task_type' => 'generar_recurso', 'total_seconds' => 120 ) );
	$operation = resource_operation()->data['operation_id']; resource_delivery( $operation ); resource_delivery( $operation );
	$row = Cap_IA_Metrics_Logger::get_comparative_summary()['by_type']['generar_recurso'];
	check( 1 === $row['manual_count'] && 1 === $row['ia_count'] && $row['reduction_pct'] > 80, 'Incorrect comparison' );
} );
test_case( 'Autoguided activity is rendered as a sequential lesson step', function () {
	$html = Cap_IA_Course_Player::build_cascade_lesson_html( proposal_fixture() );
	check( false !== strpos( $html, 'data-step-type="activity"' ) && false !== strpos( $html, 'Solución orientativa' ), 'Activity not visible to learner' );
} );
if ( is_dir( $GLOBALS['upload_dir'] . '/capacitamente-recursos' ) ) rmdir( $GLOBALS['upload_dir'] . '/capacitamente-recursos' );
if ( is_dir( $GLOBALS['upload_dir'] ) ) rmdir( $GLOBALS['upload_dir'] );
echo "RESULT {$GLOBALS['passed']} passed, {$GLOBALS['failed']} failed\n";
exit( $GLOBALS['failed'] > 0 ? 1 : 0 );
