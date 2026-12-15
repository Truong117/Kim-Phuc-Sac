<?php
defined( 'ABSPATH' ) || exit;

final class KPSLC_Admin {
    const PAGE = 'kps-lead-connector';
    public static function menu() {
        add_submenu_page( 'edit.php?post_type=kps_consultation', 'Kết nối nội bộ KPS', 'Kết nối nội bộ', 'manage_options', self::PAGE, array( __CLASS__, 'page' ) );
        add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
    }
    public static function assets() {
        if ( self::PAGE === ( $_GET['page'] ?? '' ) && current_user_can( 'manage_options' ) ) { wp_enqueue_style( 'kpslc-admin', plugins_url( '../assets/admin.css', __FILE__ ), array(), '0.1.1' ); }
    }
    public static function url( $tab = 'requests', $args = array() ) {
        return add_query_arg( array_merge( array( 'post_type' => 'kps_consultation', 'page' => self::PAGE, 'tab' => $tab ), $args ), admin_url( 'edit.php' ) );
    }
    public static function guard() {
        if ( ! current_user_can( 'manage_options' ) ) { throw new RuntimeException( 'Bạn cần quyền quản trị để sử dụng kết nối này.' ); }
        if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) { throw new RuntimeException( 'Thao tác này cần được thực hiện bằng biểu mẫu quản trị.' ); }
        check_admin_referer( 'kpslc_admin' );
    }
    public static function notice() {
        if ( ! current_user_can( 'manage_options' ) ) { return; }
        $health = (array) get_option( KPSLC_Connector::HEALTH, array() );
        if ( ! empty( $health['error'] ) ) { echo '<div class="notice notice-warning"><p><strong>Kết nối tư vấn KPS:</strong> ' . esc_html( $health['error'] ) . ' <a href="' . esc_url( self::url( 'test' ) ) . '">Kiểm tra kết nối</a></p></div>'; }
    }
    private static function begin_form( $operation, $tab ) {
        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="kpslc_admin"><input type="hidden" name="operation" value="' . esc_attr( $operation ) . '"><input type="hidden" name="tab" value="' . esc_attr( $tab ) . '">';
        wp_nonce_field( 'kpslc_admin' );
    }
    private static function require_status() {
        $status = KPSLC_Connector::check_status();
        if ( is_wp_error( $status ) ) { throw new RuntimeException( $status->get_error_message() ); }
        if ( empty( $status['enabled'] ) ) { throw new RuntimeException( 'Phía hệ thống nội bộ đang tạm dừng nhận yêu cầu.' ); }
        return $status;
    }
    public static function retry( $id ) {
        if ( ! KPSLC_Connector::valid_record( $id ) || ! get_post_meta( $id, KPSLC_Connector::EVENT, true ) ) { throw new RuntimeException( 'Không tìm thấy yêu cầu hợp lệ trong hàng chờ của kết nối này.' ); }
        $lock = KPSLC_Connector::acquire( 'p' . (int) $id ); if ( ! $lock ) { throw new RuntimeException( 'Yêu cầu đang được xử lý. Vui lòng tải lại sau.' ); }
        try {
            $state = KPSLC_Connector::state( $id );
            if ( ! in_array( $state['status'] ?? '', array( 'retry', 'blocked', 'review' ), true ) ) { throw new RuntimeException( 'Chỉ gửi lại yêu cầu đang chờ thử lại hoặc cần kiểm tra.' ); }
            $state['status'] = 'pending'; $state['attempts'] = 0; $state['next_at'] = time(); $state['updated_at'] = time(); $state['error'] = ''; $state['manual_retry_at'] = time();
            KPSLC_Connector::save_state( $id, $state );
        } finally { KPSLC_Connector::release( $lock ); }
    }
    public static function create_test( $request_token ) {
        if ( ! preg_match( '/^[a-f0-9-]{36}$/D', $request_token ) ) { throw new RuntimeException( 'Phiên tạo yêu cầu thử không hợp lệ. Tải lại trang rồi thử lại.' ); }
        $option = '_kpslc_test_' . hash( 'sha256', $request_token );
        if ( ! add_option( $option, array( 'started_at' => time() ), '', false ) ) { throw new RuntimeException( 'Yêu cầu thử của lần bấm này đã được tạo hoặc đang xử lý. Xem tab Yêu cầu trước khi tạo lần khác.' ); }
        $id = wp_insert_post( array( 'post_type' => 'kps_consultation', 'post_status' => 'private', 'post_title' => 'TEST KET NOI KPS - KHONG LIEN HE - ' . wp_date( 'd/m/Y H:i' ), 'post_content' => 'Yêu cầu TEST tích hợp WordPress. Không phải khách hàng thật. Không liên hệ số điện thoại thử.', 'meta_input' => array( '_kps_phone' => '0000000000', '_kps_product' => 'general', '_kps_consent' => '1' ) ), true );
        if ( is_wp_error( $id ) || ! $id ) { throw new RuntimeException( 'Chưa tạo được hồ sơ thử tại WordPress. Chưa gửi dữ liệu ra ngoài.' ); }
        update_option( $option, array( 'started_at' => time(), 'record_id' => (int) $id ), false );
        do_action( 'kps_consultation_recorded', (int) $id, array( 'name' => 'TEST WordPress - KHONG LIEN HE', 'phone' => '0000000000', 'product_slug' => 'general', 'product_name' => 'Tư vấn lựa chọn sản phẩm', 'consent' => true ) );
        if ( ! get_post_meta( $id, KPSLC_Connector::EVENT, true ) ) { throw new RuntimeException( 'Hồ sơ thử đã lưu nhưng chưa vào hàng chờ; xem cảnh báo kết nối.' ); }
        return (int) $id;
    }
    public static function handle() {
        $tab = 'test';
        try {
            self::guard();
            $operation = isset( $_POST['operation'] ) && is_string( $_POST['operation'] ) ? sanitize_key( wp_unslash( $_POST['operation'] ) ) : '';
            $tab = isset( $_POST['tab'] ) && is_string( $_POST['tab'] ) && in_array( $_POST['tab'], array( 'requests', 'configure', 'test' ), true ) ? $_POST['tab'] : 'test';
            switch ( $operation ) {
                case 'check':
                    $status = KPSLC_Connector::check_status(); if ( is_wp_error( $status ) ) { throw new RuntimeException( $status->get_error_message() ); }
                    break;
                case 'settings':
                    $enabled = isset( $_POST['enabled'] ) && '1' === $_POST['enabled']; $mail = $enabled && isset( $_POST['process_mail'] ) && '1' === $_POST['process_mail'];
                    if ( $enabled ) { $status = self::require_status(); if ( $mail && empty( $status['mail_ready'] ) ) { throw new RuntimeException( 'Kết nối email TEST chưa sẵn sàng; chưa bật xử lý email.' ); } }
                    update_option( KPSLC_Connector::SETTINGS, array( 'enabled' => $enabled, 'process_mail' => $mail ), false );
                    break;
                case 'owner':
                    $status = self::require_status();
                    $id = isset( $_POST['assignee_user_id'] ) && is_string( $_POST['assignee_user_id'] ) && ctype_digit( $_POST['assignee_user_id'] ) ? (int) $_POST['assignee_user_id'] : 0;
                    $revision = isset( $_POST['expected_revision'] ) && is_string( $_POST['expected_revision'] ) && ctype_digit( $_POST['expected_revision'] ) ? (int) $_POST['expected_revision'] : -1;
                    $eligible = array_column( $status['assignees'], 'id' );
                    if ( ! in_array( $id, $eligible, true ) || $revision !== $status['revision'] ) { throw new RuntimeException( 'Danh sách người nhận hoặc cấu hình đã thay đổi. Kiểm tra kết nối rồi chọn lại.' ); }
                    $result = KPSLC_Connector::request( 'configure', array( 'assignee_user_id' => $id, 'expected_revision' => $revision ) );
                    if ( is_wp_error( $result ) ) { KPSLC_Connector::health_error( $result ); throw new RuntimeException( $result->get_error_message() ); }
                    $confirmed = self::require_status();
                    if ( $id !== ( $confirmed['assignee']['id'] ?? null ) ) { throw new RuntimeException( 'Hệ thống nội bộ chưa xác nhận người nhận mới. Không lưu bản cấu hình riêng tại WordPress.' ); }
                    break;
                case 'retry':
                    self::require_status();
                    $id = isset( $_POST['record_id'] ) && is_string( $_POST['record_id'] ) && ctype_digit( $_POST['record_id'] ) ? (int) $_POST['record_id'] : 0;
                    self::retry( $id );
                    break;
                case 'test':
                    $status = self::require_status();
                    if ( empty( KPSLC_Connector::settings()['enabled'] ) ) { throw new RuntimeException( 'Bật đồng bộ trước khi tạo yêu cầu thử.' ); }
                    if ( '1' !== ( $_POST['confirm_test'] ?? '' ) ) { throw new RuntimeException( 'Vui lòng xác nhận tạo hồ sơ TEST với dữ liệu giả.' ); }
                    self::create_test( isset( $_POST['test_token'] ) && is_string( $_POST['test_token'] ) ? wp_unslash( $_POST['test_token'] ) : '' );
                    break;
                default: throw new RuntimeException( 'Thao tác quản trị không được hỗ trợ.' );
            }
            wp_safe_redirect( self::url( $tab, array( 'updated' => '1' ) ) );
        } catch ( Throwable $error ) {
            if ( current_user_can( 'manage_options' ) ) { set_transient( '_kpslc_admin_error_' . get_current_user_id(), $error->getMessage(), 60 ); }
            wp_safe_redirect( self::url( $tab, array( 'error' => '1' ) ) );
        }
        exit;
    }
    public static function page() {
        if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Bạn không có quyền xem trang này.' ); }
        $tab = isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) && in_array( $_GET['tab'], array( 'requests', 'configure', 'test' ), true ) ? $_GET['tab'] : 'requests';
        $health = (array) get_option( KPSLC_Connector::HEALTH, array() ); $status = (array) ( $health['status'] ?? array() ); $settings = KPSLC_Connector::settings();
        // Core moves admin notices after .wp-header-end; keep this anchor outside any flex/grid.
        echo '<div class="wrap kpslc-wrap"><h1>Kết nối tư vấn với hệ thống nội bộ</h1><hr class="wp-header-end">';
        $error = get_transient( '_kpslc_admin_error_' . get_current_user_id() );
        if ( ! empty( $_GET['error'] ) && $error ) { echo '<div class="notice notice-error"><p>' . esc_html( $error ) . '</p></div>'; }
        if ( ! empty( $_GET['updated'] ) ) { echo '<div class="notice notice-success"><p>Đã hoàn tất thao tác. Kiểm tra trạng thái bên dưới; hàng chờ được xử lý theo lịch.</p></div>'; }
        echo '<div class="kpslc-heading"><div><p class="kpslc-eyebrow">KIM PHỤC SẮC · BẢN THỬ NGHIỆM</p><p class="kpslc-intro">Yêu cầu được lưu tại đây và chuyển đến người phụ trách tư vấn trong hệ thống nội bộ.</p></div><span class="kpslc-badge ' . ( $settings['enabled'] ? 'kpslc-green' : '' ) . '">' . esc_html( $settings['enabled'] ? 'Đồng bộ đang bật' : 'Đang tạm dừng đồng bộ' ) . '</span></div>';
        echo '<nav class="nav-tab-wrapper">';
        foreach ( array( 'requests' => 'Yêu cầu', 'configure' => 'Cấu hình', 'test' => 'Kiểm tra' ) as $key => $label ) { echo '<a class="nav-tab ' . ( $tab === $key ? 'nav-tab-active' : '' ) . '" href="' . esc_url( self::url( $key ) ) . '">' . esc_html( $label ) . '</a>'; }
        echo '</nav><div class="kpslc-body">';
        if ( 'requests' === $tab ) { self::requests( $status ); }
        elseif ( 'configure' === $tab ) { self::configuration( $settings, $status ); }
        else { self::tests( $settings, $health, $status ); }
        echo '</div><p class="description">Bản thử nghiệm: thư chỉ gửi tới ' . esc_html( KPSLC_Connector::test_recipient() ?: 'hộp nhận thư thử cần được quản trị cấu hình' ) . '; không gửi Cc thật. Hãy kiểm tra cả hộp thư đến và thư rác để xác nhận đã nhận thư.</p></div>';
    }
    private static function requests( $status ) {
        $page = max( 1, isset( $_GET['paged'] ) && is_scalar( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1 );
        $posts = get_posts( array( 'post_type' => 'kps_consultation', 'post_status' => 'private', 'numberposts' => 20, 'offset' => ( $page - 1 ) * 20, 'orderby' => 'ID', 'order' => 'DESC', 'meta_key' => KPSLC_Connector::EVENT ) );
        echo '<div class="kpslc-card"><h2>Trạng thái chuyển yêu cầu</h2><p>“Đã chuyển” là hệ thống nội bộ đã ghi nhận. Việc phân công và chăm sóc yêu cầu được quản lý tại đó.</p><table class="widefat striped"><thead><tr><th>Yêu cầu đã lưu</th><th>Đồng bộ</th><th>Phiếu nội bộ / email</th><th>Thao tác</th></tr></thead><tbody>';
        $labels = array( 'pending' => 'Chờ chuyển', 'retry' => 'Sẽ thử lại', 'blocked' => 'Cần kiểm tra kết nối', 'review' => 'Cần đối chiếu', 'sent' => 'Đã chuyển' );
        $mail_labels = array( 'queued' => 'Email chờ xử lý', 'sending' => 'Email đang xử lý', 'accepted' => 'Máy chủ email đã nhận', 'unknown' => 'Email cần đối chiếu', 'failed' => 'Email gửi lỗi', 'cancelled' => 'Email đã hủy', 'waiting_assignment' => 'Chờ phân công người tư vấn' );
        foreach ( $posts as $post ) {
            $state = KPSLC_Connector::state( $post->ID ); $receipt = $state['receipt'] ?? array();
            echo '<tr><td><strong>#' . esc_html( $post->ID ) . '</strong> ' . esc_html( $post->post_title ) . '<br><small>TEST · ' . esc_html( get_post_meta( $post->ID, '_kps_phone', true ) ) . '</small></td><td><span class="kpslc-badge">' . esc_html( $labels[ $state['status'] ?? 'pending' ] ?? 'Cần kiểm tra' ) . '</span>';
            if ( ! empty( $state['error'] ) ) { echo '<p class="description">' . esc_html( $state['error'] ) . '</p>'; }
            echo '</td><td>';
            if ( KPSLC_Connector::valid_receipt( $receipt, $status['frontend_url'] ?? '' ) ) { echo '<a href="' . esc_url( $receipt['detail_url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $receipt['code'] ) . ' ↗</a><p>' . esc_html( $mail_labels[ $receipt['mail_status'] ] ?? 'Chưa xác nhận email' ) . '</p>'; }
            else { echo 'Chưa có phiếu nội bộ'; }
            echo '</td><td>';
            if ( in_array( $state['status'] ?? '', array( 'retry', 'blocked', 'review' ), true ) ) { self::begin_form( 'retry', 'requests' ); echo '<input type="hidden" name="record_id" value="' . esc_attr( $post->ID ) . '">'; submit_button( 'Đưa lại vào hàng chờ', 'secondary small', 'submit', false ); echo '</form>'; }
            echo '</td></tr>';
        }
        if ( ! $posts ) { echo '<tr><td colspan="4">Chưa có yêu cầu mới vào kết nối. Hồ sơ cũ vẫn ở menu Lịch tư vấn; không tự gửi bù.</td></tr>'; }
        echo '</tbody></table><div class="kpslc-pagination">';
        if ( $page > 1 ) { echo '<a class="button" href="' . esc_url( self::url( 'requests', array( 'paged' => $page - 1 ) ) ) . '">Trang trước</a> '; }
        if ( count( $posts ) === 20 ) { echo '<a class="button" href="' . esc_url( self::url( 'requests', array( 'paged' => $page + 1 ) ) ) . '">Trang tiếp</a>'; }
        echo '</div></div>';
    }
    private static function configuration( $settings, $status ) {
        echo '<div class="kpslc-grid"><section class="kpslc-card"><h2>1. Đồng bộ và email thử</h2>';
        self::begin_form( 'settings', 'configure' );
        echo '<p><label><input type="checkbox" name="enabled" value="1" ' . checked( ! empty( $settings['enabled'] ), true, false ) . '> Bật chuyển yêu cầu mới sang hệ thống nội bộ</label></p><p class="description">Khi tạm dừng, biểu mẫu vẫn nhận và lưu yêu cầu; hàng chờ được giữ nguyên.</p><p><label><input type="checkbox" name="process_mail" value="1" ' . checked( ! empty( $settings['process_mail'] ), true, false ) . '> Bật bước gửi email thử từ trang này</label></p><p class="description">Chỉ bật khi kết nối email đã sẵn sàng. Thư thử chỉ tới ' . esc_html( KPSLC_Connector::test_recipient() ?: 'hộp nhận thư thử cần được quản trị cấu hình' ) . '; không gửi Cc thật. Tắt mục này chỉ dừng bước gửi từ trang này; lịch gửi riêng trong hệ thống nội bộ vẫn có thể hoạt động.</p>';
        submit_button( 'Lưu trạng thái đồng bộ', 'primary' ); echo '</form></section><section class="kpslc-card"><h2>2. Người nhận tư vấn</h2>';
        if ( $status ) {
            self::begin_form( 'owner', 'configure' );
            echo '<label for="kpslc-owner">Người phụ trách mặc định</label><p><select id="kpslc-owner" name="assignee_user_id" required><option value="">Chọn người nhận tư vấn</option>';
            foreach ( $status['assignees'] ?? array() as $owner ) { echo '<option value="' . esc_attr( $owner['id'] ) . '" ' . selected( $status['assignee']['id'] ?? 0, $owner['id'], false ) . '>' . esc_html( $owner['name'] . ' — ' . $owner['email'] ) . '</option>'; }
            echo '</select><input type="hidden" name="expected_revision" value="' . esc_attr( $status['revision'] ) . '"></p><p class="description">Đây là danh sách người được phép nhận tư vấn trong hệ thống nội bộ ở lần kiểm tra gần nhất. Dùng tab Kiểm tra để làm mới. Người nhận mới chỉ được xác nhận sau khi lưu thành công tại hệ thống nội bộ.</p>';
            submit_button( 'Lưu người nhận tại hệ thống nội bộ', 'secondary' ); echo '</form>';
        } else { echo '<p>Kiểm tra kết nối trước để lấy danh sách người được phép nhận tư vấn.</p>'; }
        echo '<dl class="kpslc-details"><dt>Người gửi (From)</dt><dd>' . esc_html( $status['from_email'] ?? 'kimphucsac@gmail.com' ) . '</dd><dt>Cc chung</dt><dd>' . esc_html( $status['cc_email'] ?? 'Chưa đọc cấu hình nội bộ' ) . '</dd><dt>Hộp nhận thư thử</dt><dd>' . esc_html( KPSLC_Connector::test_recipient() ?: 'Chưa được quản trị cấu hình' ) . '</dd></dl><p class="description">Địa chỉ gửi và Cc chỉ hiển thị tại đây. Tài khoản gửi thư và cách gửi thông báo được quản lý trong hệ thống nội bộ.</p></section></div>';
    }
    private static function tests( $settings, $health, $status ) {
        $config = KPSLC_Connector::config();
        echo '<div class="kpslc-grid"><section class="kpslc-card"><h2>Kiểm tra kết nối</h2><p>Đọc cấu hình và kiểm tra kết nối. Không tạo yêu cầu hoặc gửi thư.</p><dl class="kpslc-details"><dt>Địa chỉ nội bộ</dt><dd>' . esc_html( KPSLC_Connector::HOST ) . '</dd><dt>Kết nối bảo mật</dt><dd>' . esc_html( is_wp_error( $config ) ? 'Cần người quản trị cấu hình' : 'Đã cấu hình · khóa luôn được che' ) . '</dd><dt>Lần kiểm tra gần nhất</dt><dd>' . esc_html( empty( $health['checked_at'] ) ? 'Chưa kiểm tra' : wp_date( 'd/m/Y H:i:s', $health['checked_at'] ) ) . '</dd><dt>Lịch xử lý tiếp</dt><dd>' . esc_html( wp_next_scheduled( KPSLC_Connector::CRON ) ? wp_date( 'd/m/Y H:i:s', wp_next_scheduled( KPSLC_Connector::CRON ) ) : 'Chưa có lịch; cần người quản trị kiểm tra' ) . '</dd><dt>Kết nối email</dt><dd>' . esc_html( ! empty( $status['mail_ready'] ) ? 'Sẵn sàng cho bước gửi thử' : 'Chưa sẵn sàng' ) . '</dd></dl>';
        self::begin_form( 'check', 'test' ); submit_button( 'Kiểm tra kết nối — không gửi thư', 'secondary' ); echo '</form></section><section class="kpslc-card"><h2>Tạo yêu cầu TEST</h2><p>Dùng tên TEST và số điện thoại giả. Yêu cầu được lưu tại đây rồi chuyển vào hệ thống nội bộ; không dùng thông tin khách thật.</p><p><strong>Hộp nhận thư thử:</strong> ' . esc_html( KPSLC_Connector::test_recipient() ?: 'Chưa được quản trị cấu hình' ) . '<br>Cc thật được tắt trong bản thử nghiệm.</p><p>' . esc_html( ! empty( $settings['process_mail'] ) ? 'Bước gửi email thử từ trang này đang bật.' : 'Bước gửi email từ trang này đang tắt. Hệ thống nội bộ vẫn có thể gửi theo lịch riêng.' ) . '</p>';
        self::begin_form( 'test', 'test' ); echo '<input type="hidden" name="test_token" value="' . esc_attr( wp_generate_uuid4() ) . '"><p><label><input type="checkbox" name="confirm_test" value="1" required> Tôi xác nhận tạo dữ liệu TEST, không phải khách thật.</label></p>'; submit_button( 'Tạo một yêu cầu TEST', 'primary' ); echo '</form></section></div><div class="kpslc-card"><h2>Đọc kết quả</h2><ol><li>Xem tab Yêu cầu: yêu cầu đã lưu và có mã phiếu nội bộ.</li><li>Mở phiếu nội bộ để kiểm tra người phụ trách và thông báo.</li><li>Khi được phép thử email, bật bước gửi email thử rồi kiểm tra hộp thư đến và thư rác.</li></ol><p class="description">Máy chủ email chấp nhận thư chưa đồng nghĩa đã nhận được thư. Lịch xử lý cần website có lượt truy cập; nếu chậm, hãy nhờ quản trị kiểm tra lịch xử lý.</p></div>';
    }
}
