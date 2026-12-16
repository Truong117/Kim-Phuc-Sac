<?php
/** Focused, isolated CLI tests. No WordPress bootstrap, real HTTP, DB or mail. */
if ( PHP_SAPI !== 'cli' ) { exit; }
define( 'ABSPATH', __DIR__ . '/fake-wordpress/' );
class WP_Error {
    private $code; private $message; private $data;
    public function __construct( $code, $message = '', $data = null ) { $this->code = $code; $this->message = $message; $this->data = $data; }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function add_action( $name, $callback, $priority = 10, $args = 1 ) { $GLOBALS['hooks'][$name][] = array( $callback, $args ); }
function add_filter( $name, $callback, $priority = 10, $args = 1 ) { add_action( $name, $callback, $priority, $args ); }
function do_action( $name, ...$args ) { foreach ( $GLOBALS['hooks'][$name] ?? array() as $hook ) { call_user_func_array( $hook[0], array_slice( $args, 0, $hook[1] ) ); } }
function register_activation_hook( $file, $callback ) {}
function register_deactivation_hook( $file, $callback ) {}
function get_option( $key, $default = false ) { return $GLOBALS['options'][$key] ?? $default; }
function add_option( $key, $value, $deprecated = '', $autoload = null ) { if ( array_key_exists( $key, $GLOBALS['options'] ) ) { return false; } $GLOBALS['options'][$key] = $value; return true; }
function update_option( $key, $value, $autoload = null ) { $GLOBALS['options'][$key] = $value; return true; }
function wp_cache_delete( $key, $group = '' ) {}
function wp_next_scheduled( $hook ) { return $GLOBALS['scheduled'][$hook] ?? false; }
function wp_schedule_event( $time, $schedule, $hook ) { $GLOBALS['scheduled'][$hook] = $time; return true; }
function wp_clear_scheduled_hook( $hook ) { unset( $GLOBALS['scheduled'][$hook] ); }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function wp_parse_url( $value ) { return is_string( $value ) ? parse_url( $value ) : false; }
function wp_generate_uuid4() { return '12345678-1234-4234-8234-' . str_pad( (string) ++$GLOBALS['uuid'], 12, '0', STR_PAD_LEFT ); }
function sanitize_text_field( $value ) { return trim( strip_tags( $value ) ); }
function sanitize_title( $value ) { return strtolower( preg_replace( '/[^a-zA-Z0-9_-]/', '', $value ) ); }
function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-zA-Z0-9_-]/', '', $value ) ); }
function is_email( $value ) { return is_string( $value ) && false !== filter_var( $value, FILTER_VALIDATE_EMAIL ); }
function slash_deep( $value, $slash ) { if ( is_array( $value ) ) { return array_map( static function ( $v ) use ( $slash ) { return slash_deep( $v, $slash ); }, $value ); } return is_string( $value ) ? ( $slash ? addslashes( $value ) : stripslashes( $value ) ) : $value; }
function wp_slash( $value ) { return slash_deep( $value, true ); }
function wp_unslash( $value ) { return slash_deep( $value, false ); }
function maybe_serialize( $value ) { return is_array( $value ) || is_object( $value ) ? serialize( $value ) : $value; }
function get_post_type( $id ) { return $GLOBALS['posts'][$id]->post_type ?? false; }
function get_post_status( $id ) { return $GLOBALS['posts'][$id]->post_status ?? false; }
function get_post_meta( $id, $key, $single = false ) { return $GLOBALS['meta'][$id][$key] ?? ( $single ? '' : array() ); }
function update_post_meta( $id, $key, $value ) { if ( $GLOBALS['fail_meta'] === $key ) { return false; } $GLOBALS['meta'][$id][$key] = wp_unslash( $value ); return true; }
function add_post_meta( $id, $key, $value, $unique = false ) { if ( $GLOBALS['fail_meta'] === $key || ( $unique && array_key_exists( $key, $GLOBALS['meta'][$id] ?? array() ) ) ) { return false; } $GLOBALS['meta'][$id][$key] = wp_unslash( $value ); return true; }
function wp_insert_post( $post, $error = false ) { $id = ++$GLOBALS['insert_id']; $post['ID'] = $id; $GLOBALS['posts'][$id] = (object) $post; foreach ( $post['meta_input'] ?? array() as $key => $value ) { update_post_meta( $id, $key, $value ); } return $id; }
function matches_query( $id, $query ) {
    if ( ! isset( $query['key'] ) ) { $or = ( $query['relation'] ?? 'AND' ) === 'OR'; $results = array(); foreach ( $query as $key => $item ) { if ( is_array( $item ) ) { $results[] = matches_query( $id, $item ); } } return $or ? in_array( true, $results, true ) : ! in_array( false, $results, true ); }
    $exists = array_key_exists( $query['key'], $GLOBALS['meta'][$id] ?? array() ); $value = get_post_meta( $id, $query['key'], true ); $compare = $query['compare'] ?? '=';
    if ( 'EXISTS' === $compare ) { return $exists; } if ( 'NOT EXISTS' === $compare ) { return ! $exists; } if ( ! $exists ) { return false; }
    if ( 'IN' === $compare ) { return in_array( $value, $query['value'], true ); } if ( '<=' === $compare ) { return (int) $value <= (int) $query['value']; } return $value === $query['value'];
}
function get_posts( $args ) {
    ++$GLOBALS['query_calls']; $posts = array();
    foreach ( $GLOBALS['posts'] as $id => $post ) { if ( $post->post_type !== ( $args['post_type'] ?? '' ) || $post->post_status !== ( $args['post_status'] ?? '' ) ) { continue; } if ( isset( $args['meta_query'] ) && ! matches_query( $id, $args['meta_query'] ) ) { continue; } if ( isset( $args['meta_key'] ) && ! array_key_exists( $args['meta_key'], $GLOBALS['meta'][$id] ?? array() ) ) { continue; } $posts[] = $post; }
    usort( $posts, static function ( $a, $b ) use ( $args ) { return ( $args['order'] ?? 'DESC' ) === 'ASC' ? $a->ID <=> $b->ID : $b->ID <=> $a->ID; } );
    $posts = array_slice( $posts, $args['offset'] ?? 0, $args['numberposts'] ?? 5 );
    return ( $args['fields'] ?? '' ) === 'ids' ? array_map( static function ( $post ) { return $post->ID; }, $posts ) : $posts;
}
class KpsMockDb {
    public $options = 'wp_options';
    public function prepare( $sql, ...$args ) { return array( 'sql' => $sql, 'args' => $args ); }
    public function query( $query ) {
        if ( 0 === strpos( $query['sql'], 'UPDATE' ) ) { list( $new, $key, $old ) = $query['args']; if ( maybe_serialize( get_option( $key ) ) !== $old ) { return 0; } $GLOBALS['options'][$key] = unserialize( $new ); return 1; }
        list( $key, $old ) = $query['args']; if ( maybe_serialize( get_option( $key ) ) !== $old ) { return 0; } unset( $GLOBALS['options'][$key] ); return 1;
    }
}
function wp_safe_remote_post( $url, $args ) {
    $route = basename( $url ); $path = parse_url( $url, PHP_URL_PATH );
    $expected = hash_hmac( 'sha256', $args['headers']['X-KPS-Timestamp'] . "\nPOST\n" . $path . "\n" . hash( 'sha256', $args['body'] ), getenv( 'KPS_LEADS_SECRET' ) );
    if ( $expected !== $args['headers']['X-KPS-Signature'] || abs( time() - (int) $args['headers']['X-KPS-Timestamp'] ) > 1 || 'https://kps-api-staging.onrender.com/api/inbound/wordpress/' . $route !== $url || 0 !== $args['redirection'] || true !== $args['sslverify'] || $args['timeout'] > 5 ) { throw new RuntimeException( 'Unsafe or incorrectly signed HTTP request in test' ); }
    $GLOBALS['http'][] = array( 'route' => $route, 'body' => $args['body'] );
    if ( isset( $GLOBALS['script'][$route] ) ) { $item = $GLOBALS['script'][$route]; if ( is_callable( $item ) ) { return $item( $args ); } return $item; }
    $payload = json_decode( $args['body'], true );
    if ( 'status' === $route || 'configure' === $route ) { $data = $GLOBALS['api_status']; }
    elseif ( 'consultations' === $route ) { $data = $GLOBALS['receipt']; }
    elseif ( 'receipts' === $route ) { $data = array( $GLOBALS['receipt'] ); }
    else { $data = array( 'processed' => 0 ); }
    return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( array( 'data' => $data ) ), 'headers' => array() );
}
function wp_remote_retrieve_response_code( $response ) { return $response['response']['code']; }
function wp_remote_retrieve_body( $response ) { return $response['body']; }
function wp_remote_retrieve_header( $response, $header ) { return $response['headers'][$header] ?? ''; }
function current_user_can( $cap ) { return $GLOBALS['can_admin']; }
function check_admin_referer( $name ) { if ( ! $GLOBALS['nonce_ok'] ) { throw new RuntimeException( 'Invalid nonce' ); } }
function get_current_user_id() { return 1; }
function set_transient( $key, $value, $expiry ) { $GLOBALS['transients'][$key] = $value; }
function get_transient( $key ) { return $GLOBALS['transients'][$key] ?? false; }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $value ) { return esc_html( $value ); }
function esc_url( $value ) { return esc_html( $value ); }
function checked( $value, $expected = true, $echo = true ) { $result = $value == $expected ? 'checked="checked"' : ''; if ( $echo ) { echo $result; } return $result; }
function selected( $value, $expected = true, $echo = true ) { $result = $value == $expected ? 'selected="selected"' : ''; if ( $echo ) { echo $result; } return $result; }
function wp_nonce_field( $action ) { echo '<input name="_wpnonce" value="fake-nonce">'; }
function wp_date( $format, $timestamp = null ) { return gmdate( $format, $timestamp ?? time() ); }
function absint( $value ) { return abs( (int) $value ); }
function admin_url( $path = '' ) { return 'http://localhost:10004/wp-admin/' . $path; }
function add_query_arg( $args, $url ) { return $url . '?' . http_build_query( $args ); }
function submit_button( $label, $type = '', $name = '', $wrap = true ) { echo '<button>' . esc_html( $label ) . '</button>'; }
function wp_die( $message ) { throw new RuntimeException( $message ); }

$hooks = array(); $wpdb = new KpsMockDb();
require dirname( __DIR__ ) . '/kps-lead-connector.php';
function reset_fixture() {
    $GLOBALS['options'] = array(); $GLOBALS['meta'] = array(); $GLOBALS['posts'] = array(); $GLOBALS['http'] = array(); $GLOBALS['script'] = array(); $GLOBALS['scheduled'] = array(); $GLOBALS['transients'] = array(); $GLOBALS['uuid'] = 0; $GLOBALS['insert_id'] = 100; $GLOBALS['fail_meta'] = ''; $GLOBALS['query_calls'] = 0; $GLOBALS['can_admin'] = true; $GLOBALS['nonce_ok'] = true; $_POST = array(); $_GET = array(); $_SERVER['REQUEST_METHOD'] = 'POST';
    putenv( 'KPS_LEADS_API_URL=https://kps-api-staging.onrender.com' ); putenv( 'KPS_LEADS_KEY_ID=isolated-test-key' ); putenv( 'KPS_LEADS_SECRET=' . str_repeat( 'mock-no-credential-', 3 ) ); putenv( 'KPS_LEADS_ENVIRONMENT=staging' ); putenv( 'KPS_LEADS_TEST_RECIPIENT=recipient@example.test' );
    $owner = array( 'id' => 10, 'name' => 'Sales Test', 'email' => 'sale@example.com' );
    $GLOBALS['api_status'] = array( 'schema_version' => 1, 'environment' => 'staging', 'source' => 'wordpress_staging', 'enabled' => true, 'revision' => 1, 'assignee' => $owner, 'assignees' => array( $owner ), 'from_email' => 'kimphucsac@gmail.com', 'cc_email' => 'shared@example.com', 'mail_ready' => false, 'mail_connection_status' => 'not_connected', 'test_recipient' => 'recipient@example.test', 'frontend_url' => 'https://internal-staging.example.com' );
    $GLOBALS['receipt'] = array( 'id' => 42, 'code' => 'WP-TEST-42', 'status' => 'NEW', 'mail_status' => 'queued', 'detail_url' => 'https://internal-staging.example.com/leads/42', 'is_test' => true );
}
function record( $id = 1 ) {
    $GLOBALS['posts'][$id] = (object) array( 'ID' => $id, 'post_type' => 'kps_consultation', 'post_status' => 'private', 'post_title' => 'TEST record' );
    $GLOBALS['meta'][$id] = array( '_kps_phone' => '0000000000', '_kps_product' => 'general', '_kps_consent' => '1' );
    return array( 'name' => "TEST D'Anh \\ sample", 'phone' => '0000000000', 'product_slug' => 'general', 'product_name' => 'Tư vấn lựa chọn sản phẩm', 'consent' => true );
}
function queue( $id = 1 ) { KPSLC_Connector::recorded( $id, record( $id ) ); }
function http_error( $code, $retry = '' ) { return array( 'response' => array( 'code' => $code ), 'body' => '{"error":"not exposed"}', 'headers' => array( 'retry-after' => $retry ) ); }
function assert_true( $condition, $message = 'Assertion failed' ) { if ( ! $condition ) { throw new RuntimeException( $message ); } }
$results = array();
function test( $name, $callback ) { reset_fixture(); try { $callback(); $GLOBALS['results'][] = array( 'name' => $name, 'passed' => true ); } catch ( Throwable $error ) { $GLOBALS['results'][] = array( 'name' => $name, 'passed' => false, 'error' => $error->getMessage() ); } }

test( 'Activation schedules only; no network, old-record scan or backfill', function () { record(); KPSLC_Connector::activate(); assert_true( ! KPSLC_Connector::settings()['enabled'] && ! KPSLC_Connector::settings()['process_mail'] && empty( $GLOBALS['http'] ) && 0 === $GLOBALS['query_calls'] && '' === get_post_meta( 1, KPSLC_Connector::EVENT, true ) && count( $GLOBALS['scheduled'] ) === 1 ); } );
test( 'Only explicit recorded hook is registered; no save_post or public API', function () { assert_true( isset( $GLOBALS['hooks']['kps_consultation_recorded'] ) && ! isset( $GLOBALS['hooks']['save_post'] ) && ! isset( $GLOBALS['hooks']['rest_api_init'] ) ); } );
test( 'Queue is durable, correctly slashed, UUID/hash pinned and no HTTP', function () { queue(); $event = get_post_meta( 1, KPSLC_Connector::EVENT, true ); $body = json_decode( $event['body'], true ); assert_true( $event['sha256'] === hash( 'sha256', $event['body'] ) && $body['name'] === "TEST D'Anh \\ sample" && true === $body['is_test'] && $body['wp_record_id'] === 1 && preg_match( '/^[a-f0-9-]{36}$/', $body['event_id'] ) && 'pending' === KPSLC_Connector::state( 1 )['status'] && empty( $GLOBALS['http'] ) ); } );
test( 'Repeated action retains original event UUID and payload', function () { queue(); $before = get_post_meta( 1, KPSLC_Connector::EVENT, true ); $fields = record( 1 ); $GLOBALS['meta'][1][KPSLC_Connector::EVENT] = $before; $fields['name'] = 'Changed on second action'; KPSLC_Connector::recorded( 1, $fields ); assert_true( $before === get_post_meta( 1, KPSLC_Connector::EVENT, true ) && empty( $GLOBALS['http'] ) ); } );
test( 'Wrong post type/public post cannot enter queue', function () { $fields = record(); $GLOBALS['posts'][1]->post_status = 'publish'; KPSLC_Connector::recorded( 1, $fields ); assert_true( '' === get_post_meta( 1, KPSLC_Connector::EVENT, true ) ); } );
test( 'Consent and stored form data mismatch blocks snapshot', function () { $fields = record(); $fields['phone'] = '1111111111'; KPSLC_Connector::recorded( 1, $fields ); assert_true( '' === get_post_meta( 1, KPSLC_Connector::EVENT, true ) && ! empty( get_option( KPSLC_Connector::HEALTH )['error'] ) && empty( $GLOBALS['http'] ) ); } );
test( 'Snapshot write failure never sends; original private lead remains', function () { $GLOBALS['fail_meta'] = KPSLC_Connector::EVENT; queue(); assert_true( '' === get_post_meta( 1, KPSLC_Connector::EVENT, true ) && KPSLC_Connector::valid_record( 1 ) && empty( $GLOBALS['http'] ) ); } );
test( 'Snapshot with missing state is recovered by worker without new UUID', function () { $GLOBALS['fail_meta'] = KPSLC_Connector::STATE; queue(); $event = get_post_meta( 1, KPSLC_Connector::EVENT, true ); $GLOBALS['fail_meta'] = ''; update_option( KPSLC_Connector::SETTINGS, array( 'enabled' => true ) ); KPSLC_Connector::run(); assert_true( 'sent' === KPSLC_Connector::state( 1 )['status'] && $event === get_post_meta( 1, KPSLC_Connector::EVENT, true ) ); } );
test( 'Exact HTTPS pinned origin rejects arbitrary URLs/ports/paths/credentials', function () { foreach ( array( 'http://kps-api-staging.onrender.com', 'https://evil.example.com', 'https://kps-api-staging.onrender.com@evil.example.com', 'https://kps-api-staging.onrender.com:444', 'https://kps-api-staging.onrender.com/path', 'https://kps-api-staging.onrender.com?x=1', 'https://user:pass@kps-api-staging.onrender.com' ) as $url ) { putenv( 'KPS_LEADS_API_URL=' . $url ); assert_true( is_wp_error( KPSLC_Connector::request( 'status', new stdClass() ) ) ); } assert_true( empty( $GLOBALS['http'] ) ); } );
test( 'Environment flag is mandatory, no HTTP when not staging', function () { putenv( 'KPS_LEADS_ENVIRONMENT=production' ); assert_true( is_wp_error( KPSLC_Connector::request( 'status', new stdClass() ) ) && empty( $GLOBALS['http'] ) ); } );
test( 'Private server test recipient is required and cannot be empty or arbitrary body input', function () { putenv( 'KPS_LEADS_TEST_RECIPIENT' ); assert_true( is_wp_error( KPSLC_Connector::request( 'status', new stdClass() ) ) && empty( $GLOBALS['http'] ) ); putenv( 'KPS_LEADS_TEST_RECIPIENT=not-an-email' ); assert_true( is_wp_error( KPSLC_Connector::request( 'status', new stdClass() ) ) && empty( $GLOBALS['http'] ) ); } );
test( 'HMAC covers exact path/raw body; bounded TLS/no redirects; {} is object', function () { $status = KPSLC_Connector::check_status(); assert_true( ! is_wp_error( $status ) && '{}' === $GLOBALS['http'][0]['body'] ); } );
test( 'Endpoint action allowlist prevents user-selected paths', function () { assert_true( is_wp_error( KPSLC_Connector::request( '../users', array() ) ) && empty( $GLOBALS['http'] ) ); } );
test( 'Scope mismatch environment/source/from/test-target is rejected', function () { foreach ( array( 'environment' => 'production', 'source' => 'other_source', 'from_email' => 'other@gmail.com', 'test_recipient' => 'other@example.com' ) as $key => $bad ) { $before = $GLOBALS['api_status'][$key]; $GLOBALS['api_status'][$key] = $bad; assert_true( is_wp_error( KPSLC_Connector::check_status() ) ); $GLOBALS['api_status'][$key] = $before; } } );
test( 'Ineligible canonical owner is not accepted as configuration', function () { $GLOBALS['api_status']['assignee']['id'] = 99; assert_true( is_wp_error( KPSLC_Connector::check_status() ) ); } );
test( 'Pause retains queued records and performs no network', function () { queue(); KPSLC_Connector::run(); assert_true( empty( $GLOBALS['http'] ) && 'pending' === KPSLC_Connector::state( 1 )['status'] ); } );
test( 'Worker sends at most 3 lead events and mail processing defaults off', function () { for ( $i = 1; $i <= 5; ++$i ) { queue( $i ); } update_option( KPSLC_Connector::SETTINGS, array( 'enabled' => true ) ); KPSLC_Connector::run(); $routes = array_column( $GLOBALS['http'], 'route' ); assert_true( 3 === count( array_filter( $routes, static function ( $route ) { return 'consultations' === $route; } ) ) && ! in_array( 'process', $routes, true ) && 'pending' === KPSLC_Connector::state( 4 )['status'] ); } );
test( 'Email processing requires explicit switch and mail-ready', function () { update_option( KPSLC_Connector::SETTINGS, array( 'enabled' => true, 'process_mail' => true ) ); KPSLC_Connector::run(); assert_true( ! in_array( 'process', array_column( $GLOBALS['http'], 'route' ), true ) ); $GLOBALS['api_status']['mail_ready'] = true; KPSLC_Connector::run(); assert_true( 1 === count( array_filter( array_column( $GLOBALS['http'], 'route' ), static function ( $route ) { return 'process' === $route; } ) ) ); } );
test( 'Timeout retry retains exactly the same event payload', function () { queue(); $event = get_post_meta( 1, KPSLC_Connector::EVENT, true ); $GLOBALS['script']['consultations'] = new WP_Error( 'network', 'secret-looking body must not be exposed' ); KPSLC_Connector::send_one( 1, $GLOBALS['api_status'] ); $state = KPSLC_Connector::state( 1 ); assert_true( 'retry' === $state['status'] && false === strpos( $state['error'], 'secret-looking' ) ); unset( $GLOBALS['script']['consultations'] ); $state['next_at'] = 0; KPSLC_Connector::save_state( 1, $state ); $GLOBALS['meta'][1]['_kps_phone'] = '1111111111'; KPSLC_Connector::send_one( 1, $GLOBALS['api_status'] ); assert_true( 'sent' === KPSLC_Connector::state( 1 )['status'] && $event === get_post_meta( 1, KPSLC_Connector::EVENT, true ) && $GLOBALS['http'][0]['body'] === $GLOBALS['http'][1]['body'] ); } );
test( 'HTTP429 Retry-After respected; HTTP500 retries; HTTP409 requires review', function () { queue(); foreach ( array( 429, 500, 409 ) as $code ) { $GLOBALS['script']['consultations'] = http_error( $code, '1200' ); KPSLC_Connector::save_state( 1, array( 'status' => 'pending', 'attempts' => 0, 'next_at' => 0 ) ); KPSLC_Connector::send_one( 1, $GLOBALS['api_status'] ); $state = KPSLC_Connector::state( 1 ); assert_true( ( 409 === $code ? 'review' : 'retry' ) === $state['status'] && $state['next_at'] >= time() + 1199 ); } } );
test( 'HTTP401/403 stops automatic sending until explicit connection check', function () { queue(); update_option( KPSLC_Connector::SETTINGS, array( 'enabled' => true ) ); $GLOBALS['script']['consultations'] = http_error( 401 ); KPSLC_Connector::run(); assert_true( 'blocked' === KPSLC_Connector::state( 1 )['status'] && true === get_option( KPSLC_Connector::HEALTH )['auth_blocked'] ); $count = count( $GLOBALS['http'] ); KPSLC_Connector::run(); assert_true( count( $GLOBALS['http'] ) === $count ); KPSLC_Connector::check_status(); assert_true( false === get_option( KPSLC_Connector::HEALTH )['auth_blocked'] ); } );
test( 'Checksum tamper never makes network request', function () { queue(); $GLOBALS['meta'][1][KPSLC_Connector::EVENT]['body'] .= ' '; KPSLC_Connector::send_one( 1, $GLOBALS['api_status'] ); assert_true( empty( $GLOBALS['http'] ) && 'review' === KPSLC_Connector::state( 1 )['status'] ); } );
test( 'Per-record lock excludes competing queue/sender and safe stale CAS', function () { $fields = record(); $lock = KPSLC_Connector::acquire( 'p1' ); KPSLC_Connector::recorded( 1, $fields ); assert_true( '' === get_post_meta( 1, KPSLC_Connector::EVENT, true ) ); $GLOBALS['options'][$lock['name']]['expires'] = time() - 1; $new = KPSLC_Connector::acquire( 'p1' ); assert_true( is_array( $new ) && $new['value']['token'] !== $lock['value']['token'] ); KPSLC_Connector::release( $lock ); assert_true( get_option( $new['name'] ) === $new['value'] ); KPSLC_Connector::release( $new ); assert_true( false === get_option( $new['name'] ) ); } );
test( 'Known receipt only; extra fields not stored, unrelated poll IDs ignored', function () { queue(); $GLOBALS['receipt']['unnecessary_private_field'] = 'should-not-store'; KPSLC_Connector::send_one( 1, $GLOBALS['api_status'] ); assert_true( ! isset( KPSLC_Connector::state( 1 )['receipt']['unnecessary_private_field'] ) ); $GLOBALS['meta'][1][KPSLC_Connector::POLL] = '0'; $GLOBALS['receipt']['id'] = 999; KPSLC_Connector::poll( $GLOBALS['api_status'] ); assert_true( 42 === KPSLC_Connector::state( 1 )['receipt']['id'] ); } );
test( 'Actual plain-list receipts contract updates mail and care statuses after polling', function () { queue(); KPSLC_Connector::send_one( 1, $GLOBALS['api_status'] ); $GLOBALS['meta'][1][KPSLC_Connector::POLL] = '0'; $GLOBALS['receipt']['mail_status'] = 'accepted'; $GLOBALS['receipt']['status'] = 'IN_PROGRESS'; KPSLC_Connector::poll( $GLOBALS['api_status'] ); $state = KPSLC_Connector::state( 1 ); assert_true( 'accepted' === $state['receipt']['mail_status'] && 'IN_PROGRESS' === $state['receipt']['status'] && (int) get_post_meta( 1, KPSLC_Connector::POLL, true ) >= time() + 899 ); } );
test( 'Receipt external URL/production flag cannot be accepted', function () { $receipt = $GLOBALS['receipt']; $receipt['detail_url'] = 'https://evil.example.com/42'; assert_true( ! KPSLC_Connector::valid_receipt( $receipt, $GLOBALS['api_status']['frontend_url'] ) ); $receipt = $GLOBALS['receipt']; $receipt['is_test'] = false; assert_true( ! KPSLC_Connector::valid_receipt( $receipt, $GLOBALS['api_status']['frontend_url'] ) ); } );
test( 'Manual retry keeps snapshot and never resubmits acknowledged lead', function () { queue(); $event = get_post_meta( 1, KPSLC_Connector::EVENT, true ); KPSLC_Connector::save_state( 1, array( 'status' => 'review', 'attempts' => 8, 'next_at' => 0 ) ); KPSLC_Admin::retry( 1 ); assert_true( 'pending' === KPSLC_Connector::state( 1 )['status'] && $event === get_post_meta( 1, KPSLC_Connector::EVENT, true ) && empty( $GLOBALS['http'] ) ); KPSLC_Connector::send_one( 1, $GLOBALS['api_status'] ); try { KPSLC_Admin::retry( 1 ); throw new RuntimeException( 'Expected rejection' ); } catch ( RuntimeException $error ) { assert_true( 'Expected rejection' !== $error->getMessage() ); } } );
test( 'Admin capability, POST and nonce checks deny without HTTP', function () { foreach ( array( 'capability', 'post', 'nonce' ) as $case ) { $GLOBALS['can_admin'] = 'capability' !== $case; $_SERVER['REQUEST_METHOD'] = 'post' === $case ? 'GET' : 'POST'; $GLOBALS['nonce_ok'] = 'nonce' !== $case; try { KPSLC_Admin::guard(); throw new RuntimeException( 'Expected denial' ); } catch ( RuntimeException $error ) { assert_true( 'Expected denial' !== $error->getMessage() ); } } assert_true( empty( $GLOBALS['http'] ) && empty( $GLOBALS['options'] ) ); } );
test( 'TEST creation is synthetic, explicit-hook-only and duplicate-click guarded', function () { $id = KPSLC_Admin::create_test( '12345678-1234-4234-8234-000000000001' ); $event = json_decode( get_post_meta( $id, KPSLC_Connector::EVENT, true )['body'], true ); assert_true( true === $event['is_test'] && '0000000000' === $event['phone'] && empty( $GLOBALS['http'] ) ); try { KPSLC_Admin::create_test( '12345678-1234-4234-8234-000000000001' ); } catch ( RuntimeException $error ) {} assert_true( 1 === count( $GLOBALS['posts'] ) ); } );
test( 'Admin tabs escape server names; never expose secret or editable From/Cc', function () { $GLOBALS['api_status']['assignees'][0]['name'] = '<script>alert(1)</script>'; $GLOBALS['api_status']['assignee'] = $GLOBALS['api_status']['assignees'][0]; KPSLC_Connector::check_status(); foreach ( array( 'requests', 'configure', 'test' ) as $tab ) { $_GET = array( 'tab' => $tab ); ob_start(); KPSLC_Admin::page(); $html = ob_get_clean(); assert_true( false === strpos( $html, getenv( 'KPS_LEADS_SECRET' ) ) && false === strpos( $html, '<script>alert(1)</script>' ) && false === strpos( $html, 'name="from_email"' ) && false === strpos( $html, 'name="cc_email"' ) && false !== strpos( $html, 'recipient@example.test' ) ); } assert_true( count( $GLOBALS['http'] ) === 1 ); } );

$passed = count( array_filter( $results, static function ( $row ) { return $row['passed']; } ) );
$report = array( 'status' => $passed === count( $results ) ? 'passed' : 'failed', 'passed' => $passed, 'total' => count( $results ), 'tests' => $results, 'no_real_network_database_mail_or_wordpress_bootstrap' => true, 'plugin_sha256' => hash_file( 'sha256', dirname( __DIR__ ) . '/kps-lead-connector.php' ), 'core_sha256' => hash_file( 'sha256', dirname( __DIR__ ) . '/includes/class-connector.php' ), 'admin_sha256' => hash_file( 'sha256', dirname( __DIR__ ) . '/includes/class-admin.php' ) );
file_put_contents( __DIR__ . '/results.json', json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) . "\n" );
echo json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE );
exit( $passed === count( $results ) ? 0 : 1 );
