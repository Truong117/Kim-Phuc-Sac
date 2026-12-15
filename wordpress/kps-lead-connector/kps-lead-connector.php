<?php
/**
 * Plugin Name: KPS Lead Connector — Staging
 * Description: Lưu hàng chờ và chuyển yêu cầu tư vấn sang hệ thống nội bộ, với cấu hình và trạng thái dành cho quản trị.
 * Version: 0.1.1
 * Requires PHP: 7.4
 */
defined( 'ABSPATH' ) || exit;
require_once __DIR__ . '/includes/class-connector.php';
require_once __DIR__ . '/includes/class-admin.php';

add_action( 'kps_consultation_recorded', array( 'KPSLC_Connector', 'recorded' ), 10, 2 );
add_filter( 'cron_schedules', array( 'KPSLC_Connector', 'schedules' ) );
add_action( KPSLC_Connector::CRON, array( 'KPSLC_Connector', 'run' ) );
add_action( 'admin_menu', array( 'KPSLC_Admin', 'menu' ) );
add_action( 'admin_post_kpslc_admin', array( 'KPSLC_Admin', 'handle' ) );
add_action( 'admin_notices', array( 'KPSLC_Admin', 'notice' ) );
register_activation_hook( __FILE__, array( 'KPSLC_Connector', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'KPSLC_Connector', 'deactivate' ) );
