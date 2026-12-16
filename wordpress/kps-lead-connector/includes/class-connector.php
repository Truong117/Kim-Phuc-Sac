<?php
defined( 'ABSPATH' ) || exit;

final class KPSLC_Connector {
    const CRON = 'kpslc_drain_queue';
    const SETTINGS = '_kpslc_settings';
    const HEALTH = '_kpslc_health';
    const EVENT = '_kpslc_event';
    const STATE = '_kpslc_state';
    const STATUS = '_kpslc_status';
    const NEXT = '_kpslc_next';
    const POLL = '_kpslc_poll';
    const HOST = 'kps-api-staging.onrender.com';
    const SOURCE = 'wordpress_staging';

    public static function schedules( $schedules ) {
        $schedules['kpslc_minute'] = array( 'interval' => 60, 'display' => 'KPS: mỗi phút' );
        return $schedules;
    }
    public static function activate() {
        if ( ! get_option( self::SETTINGS ) ) { add_option( self::SETTINGS, array( 'enabled' => false, 'process_mail' => false ), '', false ); }
        if ( ! wp_next_scheduled( self::CRON ) ) { wp_schedule_event( time() + 60, 'kpslc_minute', self::CRON ); }
        // Activation deliberately never scans old records, backfills, calls the API or sends email.
    }
    public static function deactivate() { wp_clear_scheduled_hook( self::CRON ); }
    public static function settings() { return array_merge( array( 'enabled' => false, 'process_mail' => false ), (array) get_option( self::SETTINGS, array() ) ); }
    public static function digest( $value ) { return hash( 'sha256', wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ); }
    public static function value( $name ) {
        $value = defined( $name ) ? constant( $name ) : getenv( $name );
        return is_string( $value ) ? trim( $value ) : '';
    }
    public static function test_recipient() { $value = self::value( 'KPS_LEADS_TEST_RECIPIENT' ); return is_email( $value ) ? $value : ''; }
    public static function config() {
        $base = self::value( 'KPS_LEADS_API_URL' );
        $parts = wp_parse_url( $base );
        if ( 'staging' !== self::value( 'KPS_LEADS_ENVIRONMENT' ) || ! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? '' ) || self::HOST !== strtolower( $parts['host'] ?? '' ) || ! empty( $parts['user'] ) || ! empty( $parts['pass'] ) || ! empty( $parts['query'] ) || ! empty( $parts['fragment'] ) || ( isset( $parts['port'] ) && 443 !== $parts['port'] ) || ! in_array( $parts['path'] ?? '', array( '', '/' ), true ) ) {
            return new WP_Error( 'kps_config', 'Cần cấu hình đúng máy chủ HTTPS staging đã khóa và môi trường staging trên server.' );
        }
        if ( '' === self::test_recipient() ) { return new WP_Error( 'kps_config', 'Server chưa có hộp nhận TEST hợp lệ. Cần kỹ thuật cấu hình trước khi kết nối.' ); }
        $key = self::value( 'KPS_LEADS_KEY_ID' ); $secret = self::value( 'KPS_LEADS_SECRET' );
        if ( ! preg_match( '/^[A-Za-z0-9._-]{1,80}$/D', $key ) || strlen( $secret ) < 32 || strlen( $secret ) > 512 ) { return new WP_Error( 'kps_config', 'Server chưa có khóa kết nối hợp lệ. Liên hệ người quản trị kỹ thuật.' ); }
        return array( 'base' => 'https://' . self::HOST, 'key' => $key, 'secret' => $secret );
    }
    public static function request( $route, $payload ) {
        if ( ! in_array( $route, array( 'status', 'configure', 'consultations', 'receipts', 'process' ), true ) ) { return new WP_Error( 'kps_route', 'Tác vụ kết nối không được cho phép.' ); }
        $config = self::config(); if ( is_wp_error( $config ) ) { return $config; }
        $raw = wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
        if ( false === $raw || strlen( $raw ) > 12000 ) { return new WP_Error( 'kps_payload', 'Dữ liệu yêu cầu không hợp lệ.' ); }
        $timestamp = (string) time(); $path = '/api/inbound/wordpress/' . $route;
        $signature = hash_hmac( 'sha256', $timestamp . "\nPOST\n" . $path . "\n" . hash( 'sha256', $raw ), $config['secret'] );
        $response = wp_safe_remote_post( $config['base'] . $path, array(
            'timeout' => 5, 'redirection' => 0, 'sslverify' => true, 'limit_response_size' => 65536,
            'headers' => array( 'Content-Type' => 'application/json', 'Accept' => 'application/json', 'X-KPS-Key-Id' => $config['key'], 'X-KPS-Timestamp' => $timestamp, 'X-KPS-Signature' => $signature ),
            'body' => $raw, 'data_format' => 'body',
        ) );
        if ( is_wp_error( $response ) ) { return new WP_Error( 'kps_transport', 'Chưa kết nối được hệ thống nội bộ. Yêu cầu đã lưu sẽ được giữ lại.', array( 'http_status' => 0 ) ); }
        $code = (int) wp_remote_retrieve_response_code( $response );
        if ( $code < 200 || $code >= 300 ) {
            $retry = wp_remote_retrieve_header( $response, 'retry-after' );
            return new WP_Error( 'kps_http', 'Hệ thống nội bộ trả về HTTP ' . $code . '.', array( 'http_status' => $code, 'retry_after' => ctype_digit( (string) $retry ) ? min( 86400, (int) $retry ) : 0 ) );
        }
        $body = wp_remote_retrieve_body( $response );
        $json = strlen( $body ) <= 65536 ? json_decode( $body, true ) : null;
        if ( ! is_array( $json ) || ! isset( $json['data'] ) || ! is_array( $json['data'] ) ) { return new WP_Error( 'kps_protocol', 'Phản hồi kết nối chưa đúng định dạng; dữ liệu WordPress vẫn được giữ.' ); }
        return $json['data'];
    }
    public static function health_error( $error ) {
        $previous = (array) get_option( self::HEALTH, array() );
        $data = is_wp_error( $error ) ? (array) $error->get_error_data() : array();
        $previous['error'] = is_wp_error( $error ) ? $error->get_error_message() : 'Cần kiểm tra kết nối.';
        $previous['checked_at'] = time();
        if ( in_array( (int) ( $data['http_status'] ?? 0 ), array( 401, 403 ), true ) ) { $previous['auth_blocked'] = true; }
        update_option( self::HEALTH, $previous, false );
    }
    public static function scope_matches( $status ) {
        return '' !== self::test_recipient() && is_array( $status ) && 1 === ( $status['schema_version'] ?? null ) && 'staging' === ( $status['environment'] ?? '' ) && self::SOURCE === ( $status['source'] ?? '' ) && self::test_recipient() === ( $status['test_recipient'] ?? '' ) && 'kimphucsac@gmail.com' === ( $status['from_email'] ?? '' );
    }
    public static function check_status() {
        $status = self::request( 'status', new stdClass() );
        if ( is_wp_error( $status ) ) { self::health_error( $status ); return $status; }
        $frontend = wp_parse_url( $status['frontend_url'] ?? '' );
        $ok = self::scope_matches( $status ) && is_bool( $status['enabled'] ?? null ) && is_int( $status['revision'] ?? null ) && isset( $status['assignees'] ) && is_array( $status['assignees'] ) && count( $status['assignees'] ) <= 100 && is_bool( $status['mail_ready'] ?? null ) && is_array( $frontend ) && 'https' === ( $frontend['scheme'] ?? '' ) && ! empty( $frontend['host'] ) && empty( $frontend['user'] ) && empty( $frontend['pass'] );
        $eligible = array();
        foreach ( $status['assignees'] ?? array() as $owner ) {
            if ( ! is_array( $owner ) || ! is_int( $owner['id'] ?? null ) || $owner['id'] < 1 || ! is_string( $owner['name'] ?? null ) || strlen( $owner['name'] ) > 200 || ! is_email( $owner['email'] ?? '' ) ) { $ok = false; break; }
            $eligible[ $owner['id'] ] = $owner;
        }
        if ( ! empty( $status['assignee'] ) && ( ! is_array( $status['assignee'] ) || ! isset( $eligible[ $status['assignee']['id'] ?? 0 ] ) || self::digest( $status['assignee'] ) !== self::digest( $eligible[ $status['assignee']['id'] ] ) ) ) { $ok = false; }
        if ( ! $ok ) { $error = new WP_Error( 'kps_scope', 'Môi trường, nguồn, người gửi hoặc hộp nhận TEST không khớp cấu hình staging đã duyệt. Chưa gửi dữ liệu.' ); self::health_error( $error ); return $error; }
        // Retain only the scoped public configuration, never response headers or credentials.
        $clean = array_intersect_key( $status, array_flip( array( 'schema_version', 'environment', 'source', 'enabled', 'revision', 'assignee', 'assignees', 'from_email', 'cc_email', 'mail_ready', 'mail_connection_status', 'test_recipient', 'frontend_url' ) ) );
        $clean['assignees'] = array_values( array_map( static function ( $owner ) { return array_intersect_key( $owner, array_flip( array( 'id', 'name', 'email' ) ) ); }, $eligible ) );
        $clean['assignee'] = empty( $status['assignee'] ) ? null : array_intersect_key( $status['assignee'], array_flip( array( 'id', 'name', 'email' ) ) );
        update_option( self::HEALTH, array( 'status' => $clean, 'checked_at' => time(), 'error' => '', 'auth_blocked' => false ), false );
        return $clean;
    }

    public static function acquire( $scope, $ttl = 60 ) {
        global $wpdb;
        $name = '_kpslc_lock_' . preg_replace( '/[^a-z0-9_]/', '', (string) $scope );
        $lock = array( 'token' => wp_generate_uuid4(), 'expires' => time() + $ttl );
        if ( add_option( $name, $lock, '', false ) ) { return array( 'name' => $name, 'value' => $lock ); }
        $old = get_option( $name );
        if ( ! is_array( $old ) || (int) ( $old['expires'] ?? PHP_INT_MAX ) >= time() ) { return false; }
        $changed = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value=%s WHERE option_name=%s AND option_value=%s", maybe_serialize( $lock ), $name, maybe_serialize( $old ) ) );
        wp_cache_delete( $name, 'options' );
        return 1 === $changed ? array( 'name' => $name, 'value' => $lock ) : false;
    }
    public static function release( $lock ) {
        global $wpdb;
        if ( ! is_array( $lock ) ) { return; }
        $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name=%s AND option_value=%s", $lock['name'], maybe_serialize( $lock['value'] ) ) );
        wp_cache_delete( $lock['name'], 'options' );
    }
    public static function valid_record( $id ) { return (int) $id > 0 && 'kps_consultation' === get_post_type( $id ) && 'private' === get_post_status( $id ); }
    public static function state( $id ) { $state = get_post_meta( $id, self::STATE, true ); return is_array( $state ) ? $state : array(); }
    public static function save_state( $id, $state ) {
        update_post_meta( $id, self::STATE, wp_slash( $state ) );
        update_post_meta( $id, self::STATUS, $state['status'] );
        update_post_meta( $id, self::NEXT, (string) (int) ( $state['next_at'] ?? 0 ) );
        if ( self::digest( self::state( $id ) ) !== self::digest( $state ) || get_post_meta( $id, self::STATUS, true ) !== $state['status'] || (int) get_post_meta( $id, self::NEXT, true ) !== (int) ( $state['next_at'] ?? 0 ) ) { throw new RuntimeException( 'Không lưu được trạng thái chuyển. Hồ sơ gốc vẫn còn; cần kiểm tra hàng chờ.' ); }
    }
    public static function recorded( $id, $fields ) {
        if ( ! self::valid_record( $id ) || ! is_array( $fields ) ) { return; }
        $lock = self::acquire( 'p' . (int) $id ); if ( ! $lock ) { return; }
        try {
            if ( get_post_meta( $id, self::EVENT, true ) ) { return; }
            foreach ( array( 'name', 'phone', 'product_slug', 'product_name' ) as $field ) { if ( ! isset( $fields[ $field ] ) || ! is_string( $fields[ $field ] ) ) { throw new RuntimeException( 'Dữ liệu cầu nối chưa hợp lệ; hồ sơ vẫn được lưu tại WordPress.' ); } }
            $name = sanitize_text_field( $fields['name'] ); $phone = $fields['phone']; $product = sanitize_title( $fields['product_slug'] );
            if ( true !== ( $fields['consent'] ?? false ) || strlen( $name ) < 2 || strlen( $name ) > 400 || ! preg_match( '/^\+?[0-9]{9,15}$/D', $phone ) || ! $product || strlen( $fields['product_name'] ) > 500 || (string) get_post_meta( $id, '_kps_phone', true ) !== $phone || (string) get_post_meta( $id, '_kps_product', true ) !== $product || '1' !== (string) get_post_meta( $id, '_kps_consent', true ) ) { throw new RuntimeException( 'Dữ liệu cầu nối không khớp hồ sơ tư vấn đã lưu.' ); }
            $body = array( 'schema_version' => 1, 'event_id' => wp_generate_uuid4(), 'wp_record_id' => (int) $id, 'created_at' => gmdate( 'c' ), 'name' => $name, 'phone' => $phone, 'product_slug' => $product, 'product_name' => sanitize_text_field( $fields['product_name'] ), 'consent' => true, 'is_test' => true );
            $raw = wp_json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
            $event = array( 'version' => 1, 'environment' => 'staging', 'source' => self::SOURCE, 'body' => $raw, 'sha256' => hash( 'sha256', $raw ) );
            add_post_meta( $id, self::EVENT, wp_slash( $event ), true );
            if ( self::digest( get_post_meta( $id, self::EVENT, true ) ) !== self::digest( $event ) ) { throw new RuntimeException( 'Chưa lưu được snapshot chuyển. Không có dữ liệu nào được gửi ra ngoài.' ); }
            self::save_state( $id, array( 'status' => 'pending', 'attempts' => 0, 'next_at' => time(), 'error' => '', 'updated_at' => time() ) );
        } catch ( Throwable $error ) { self::health_error( new WP_Error( 'kps_queue', $error->getMessage() ) ); }
        finally { self::release( $lock ); }
        // Never perform any HTTP request or email on the visitor's form request.
    }
    public static function fail( $id, $state, $error ) {
        $data = (array) $error->get_error_data(); $http = (int) ( $data['http_status'] ?? 0 );
        $attempts = (int) ( $state['attempts'] ?? 0 ) + 1;
        $blocked = in_array( $http, array( 401, 403 ), true );
        $retryable = 0 === $http || 408 === $http || 429 === $http || $http >= 500;
        $delays = array( 60, 300, 900, 3600, 10800, 21600, 43200, 86400 );
        $state['status'] = $blocked ? 'blocked' : ( $retryable && $attempts < 8 ? 'retry' : 'review' );
        $state['attempts'] = $attempts; $state['error'] = $error->get_error_message();
        $state['next_at'] = time() + max( $delays[ min( 7, $attempts - 1 ) ], (int) ( $data['retry_after'] ?? 0 ) ); $state['updated_at'] = time();
        self::save_state( $id, $state );
        if ( $blocked ) { self::health_error( $error ); }
    }
    public static function valid_receipt( $receipt, $frontend ) {
        if ( ! is_array( $receipt ) || ! is_int( $receipt['id'] ?? null ) || $receipt['id'] < 1 || ! is_string( $receipt['code'] ?? null ) || strlen( $receipt['code'] ) > 100 || ! in_array( $receipt['status'] ?? '', array( 'NEW', 'IN_PROGRESS', 'COMPLETED' ), true ) || ! in_array( $receipt['mail_status'] ?? '', array( 'queued', 'sending', 'accepted', 'unknown', 'failed', 'cancelled', 'waiting_assignment' ), true ) || true !== ( $receipt['is_test'] ?? false ) ) { return false; }
        $link = wp_parse_url( $receipt['detail_url'] ?? '' ); $origin = wp_parse_url( $frontend );
        return is_array( $link ) && is_array( $origin ) && 'https' === ( $link['scheme'] ?? '' ) && 'https' === ( $origin['scheme'] ?? '' ) && ! empty( $origin['host'] ) && strtolower( $link['host'] ?? '' ) === strtolower( $origin['host'] ) && ( $link['port'] ?? 443 ) === ( $origin['port'] ?? 443 ) && empty( $link['user'] ) && empty( $link['pass'] );
    }
    public static function clean_receipt( $receipt ) { return array_intersect_key( $receipt, array_flip( array( 'id', 'code', 'status', 'mail_status', 'detail_url', 'is_test' ) ) ); }
    public static function send_one( $id, $status ) {
        if ( ! self::scope_matches( $status ) || empty( $status['enabled'] ) ) { return; }
        $lock = self::acquire( 'p' . (int) $id ); if ( ! $lock ) { return; }
        try {
            if ( ! self::valid_record( $id ) ) { return; }
            $state = self::state( $id );
            if ( ! empty( $state ) && ( ! in_array( $state['status'] ?? '', array( 'pending', 'retry' ), true ) || (int) ( $state['next_at'] ?? 0 ) > time() ) ) { return; }
            $event = get_post_meta( $id, self::EVENT, true );
            $body = is_array( $event ) ? json_decode( $event['body'] ?? '', true ) : null;
            if ( ! is_array( $body ) || 1 !== ( $event['version'] ?? null ) || 'staging' !== ( $event['environment'] ?? '' ) || self::SOURCE !== ( $event['source'] ?? '' ) || ! hash_equals( (string) ( $event['sha256'] ?? '' ), hash( 'sha256', $event['body'] ?? '' ) ) || (int) $id !== ( $body['wp_record_id'] ?? 0 ) || true !== ( $body['is_test'] ?? false ) ) { self::save_state( $id, array( 'status' => 'review', 'attempts' => (int) ( $state['attempts'] ?? 0 ), 'error' => 'Snapshot không khớp checksum; chưa gửi.', 'next_at' => 0, 'updated_at' => time() ) ); return; }
            // JSON is re-encoded identically by request(); immutable raw-body hash was verified above.
            $response = self::request( 'consultations', $body );
            if ( is_wp_error( $response ) ) { self::fail( $id, $state, $response ); return; }
            if ( ! self::valid_receipt( $response, $status['frontend_url'] ?? '' ) ) { self::fail( $id, $state, new WP_Error( 'kps_protocol', 'Phiếu xác nhận chưa đúng nguồn/môi trường; cần đối chiếu trước khi gửi lại.' ) ); return; }
            self::save_state( $id, array( 'status' => 'sent', 'attempts' => (int) ( $state['attempts'] ?? 0 ) + 1, 'next_at' => 0, 'updated_at' => time(), 'error' => '', 'receipt' => self::clean_receipt( $response ) ) );
            update_post_meta( $id, self::POLL, (string) ( time() + 60 ) );
        } catch ( Throwable $error ) { self::health_error( new WP_Error( 'kps_queue', 'Chưa lưu được trạng thái hàng chờ; giữ nguyên event để đối chiếu/gửi lại an toàn.' ) ); }
        finally { self::release( $lock ); }
    }
    public static function poll( $status ) {
        if ( ! self::scope_matches( $status ) || empty( $status['enabled'] ) ) { return; }
        $ids = get_posts( array( 'post_type' => 'kps_consultation', 'post_status' => 'private', 'numberposts' => 20, 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'ASC', 'meta_query' => array( 'relation' => 'AND', array( 'key' => self::STATUS, 'value' => 'sent' ), array( 'relation' => 'OR', array( 'key' => self::POLL, 'value' => time(), 'compare' => '<=', 'type' => 'NUMERIC' ), array( 'key' => self::POLL, 'compare' => 'NOT EXISTS' ) ) ) ) );
        $map = array(); foreach ( $ids as $id ) { $state = self::state( $id ); if ( ! empty( $state['receipt']['id'] ) ) { $map[ (int) $state['receipt']['id'] ] = (int) $id; } }
        if ( ! $map ) { return; }
        $response = self::request( 'receipts', array( 'ids' => array_keys( $map ) ) );
        // A missing/deleted receipt must not monopolize every polling batch indefinitely.
        foreach ( $map as $id ) {
            $poll_lock = self::acquire( 'p' . $id ); if ( ! $poll_lock ) { continue; }
            try { update_post_meta( $id, self::POLL, (string) ( time() + 300 ) ); }
            finally { self::release( $poll_lock ); }
        }
        if ( is_wp_error( $response ) ) { self::health_error( $response ); return; }
        // Backend contract is {data:[receipt,...]}; request() already unwraps data.
        if ( ! is_array( $response ) || array_values( $response ) !== $response || count( $response ) > 20 ) { return; }
        foreach ( $response as $receipt ) {
            if ( ! self::valid_receipt( $receipt, $status['frontend_url'] ?? '' ) || ! isset( $map[ $receipt['id'] ] ) ) { continue; }
            $id = $map[ $receipt['id'] ]; $lock = self::acquire( 'p' . $id ); if ( ! $lock ) { continue; }
            try {
                $state = self::state( $id );
                if ( 'sent' !== ( $state['status'] ?? '' ) || (int) ( $state['receipt']['id'] ?? 0 ) !== $receipt['id'] ) { continue; }
                $state['receipt'] = self::clean_receipt( $receipt ); $state['updated_at'] = time(); self::save_state( $id, $state );
                update_post_meta( $id, self::POLL, (string) ( time() + ( in_array( $receipt['mail_status'], array( 'accepted', 'cancelled', 'unknown', 'failed' ), true ) ? 900 : 60 ) ) );
            } finally { self::release( $lock ); }
        }
    }
    public static function run() {
        $settings = self::settings(); $health = (array) get_option( self::HEALTH, array() );
        if ( empty( $settings['enabled'] ) || ! empty( $health['auth_blocked'] ) ) { return; }
        $lock = self::acquire( 'cron', 90 ); if ( ! $lock ) { return; }
        try {
            $status = self::check_status(); if ( is_wp_error( $status ) || empty( $status['enabled'] ) ) { return; }
            $ids = get_posts( array( 'post_type' => 'kps_consultation', 'post_status' => 'private', 'numberposts' => 3, 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'ASC', 'meta_query' => array( 'relation' => 'AND', array( 'key' => self::EVENT, 'compare' => 'EXISTS' ), array( 'relation' => 'OR', array( 'key' => self::STATUS, 'value' => array( 'pending', 'retry' ), 'compare' => 'IN' ), array( 'key' => self::STATUS, 'compare' => 'NOT EXISTS' ) ), array( 'relation' => 'OR', array( 'key' => self::NEXT, 'value' => time(), 'compare' => '<=', 'type' => 'NUMERIC' ), array( 'key' => self::NEXT, 'compare' => 'NOT EXISTS' ) ) ) ) );
            foreach ( array_slice( $ids, 0, 3 ) as $id ) {
                self::send_one( (int) $id, $status );
                if ( ! empty( get_option( self::HEALTH, array() )['auth_blocked'] ) ) { return; }
            }
            if ( ! empty( $settings['process_mail'] ) && ! empty( $status['mail_ready'] ) && self::test_recipient() === $status['test_recipient'] ) { $processed = self::request( 'process', new stdClass() ); if ( is_wp_error( $processed ) ) { self::health_error( $processed ); } }
            if ( empty( get_option( self::HEALTH, array() )['auth_blocked'] ) ) { self::poll( $status ); }
        } catch ( Throwable $error ) { self::health_error( new WP_Error( 'kps_worker', 'Hàng chờ cần kiểm tra; hồ sơ tư vấn vẫn được giữ nguyên.' ) ); }
        finally { self::release( $lock ); }
    }
}
