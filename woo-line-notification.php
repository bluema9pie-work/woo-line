<?php
/**
 * Plugin Name: WooCommerce LINE 訂單通知
 * Plugin URI: https://aquarius.com.tw/
 * Description: 當有新訂單時，透過 LINE Messaging API 發送通知至指定群組
 * Version: 1.3.0
 * Author: Aquarius
 * Author URI: https://aquarius.com.tw/
 * License: GPL-3.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 *
 * @package WooCommerce_LINE_Notification
 */

if (!defined('ABSPATH')) {
    exit;
}

define('WOO_LINE_PLUGIN_FILE', __FILE__);
define('WOO_LINE_PLUGIN_PATH', plugin_dir_path(__FILE__));
define('WOO_LINE_PLUGIN_URL', plugin_dir_url(__FILE__));
define('WOO_LINE_VERSION', '1.3.0');

/**
 * 檢查 WooCommerce 是否啟用
 *
 * @return bool
 */
function woo_line_check_woocommerce_active() {
    if (!class_exists('WooCommerce')) {
        add_action('admin_notices', 'woo_line_woocommerce_inactive_notice');
        return false;
    }
    return true;
}

/**
 * 顯示 WooCommerce 未啟用提示
 *
 * @return void
 */
function woo_line_woocommerce_inactive_notice() {
    ?>
    <div class="error">
        <p><?php _e('WooCommerce LINE 訂單通知需要啟用 WooCommerce。', 'woo-line-notification'); ?></p>
    </div>
    <?php
}

/**
 * 判斷 WooCommerce 外掛是否已啟用（啟用鉤子階段 class 可能尚未載入）
 *
 * @return bool
 */
function woo_line_is_woocommerce_plugin_active() {
    if (!function_exists('is_plugin_active')) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }

    if (is_plugin_active('woocommerce/woocommerce.php')) {
        return true;
    }

    if (is_multisite()) {
        $network_plugins = get_site_option('active_sitewide_plugins', array());
        if (isset($network_plugins['woocommerce/woocommerce.php'])) {
            return true;
        }
    }

    return false;
}

/**
 * 外掛啟用時檢查相依性
 *
 * @return void
 */
function woo_line_plugin_activate() {
    // 啟用當下其他外掛可能尚未載入，不可依賴 class_exists('WooCommerce')
    if (!woo_line_is_woocommerce_plugin_active()) {
        deactivate_plugins(plugin_basename(__FILE__));
        wp_die(
            __('WooCommerce LINE 訂單通知需要啟用 WooCommerce。請先安裝並啟用 WooCommerce。', 'woo-line-notification'),
            __('外掛相依性檢查', 'woo-line-notification'),
            array('back_link' => true)
        );
    }
   
}
register_activation_hook(__FILE__, 'woo_line_plugin_activate');

/**
 * 宣告相容於 WooCommerce HPOS (高效能訂單儲存空間)
 *
 * @return void
 */
function woo_line_declare_hpos_compatibility() {
    if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', WOO_LINE_PLUGIN_FILE, true);
    }
}
add_action('before_woocommerce_init', 'woo_line_declare_hpos_compatibility');

/**
 * 在 init 階段載入外掛語系檔（符合 WordPress 6.7+ 規範）
 *
 * @return void
 */
function woo_line_load_textdomain() {
    load_plugin_textdomain('woo-line-notification', false, dirname(plugin_basename(__FILE__)) . '/languages/');
}
add_action('init', 'woo_line_load_textdomain');

/**
 * 載入外掛主要檔案和初始化
 *
 * @return void
 */
function woo_line_load_plugin() {
    if (!woo_line_check_woocommerce_active()) {
        return; 
    }

    require_once WOO_LINE_PLUGIN_PATH . 'includes/class-woo-line-api.php';
    require_once WOO_LINE_PLUGIN_PATH . 'includes/class-woo-line-settings.php';
    require_once WOO_LINE_PLUGIN_PATH . 'includes/class-woo-line-order-hooks.php';

    if (is_admin()) { 
        new Woo_Line_Settings();
    }
    new Woo_Line_Order_Hooks();
}
add_action('plugins_loaded', 'woo_line_load_plugin');

/**
 * 在外掛列表頁面加入設定連結
 *
 * @param string[] $links 現有的外掛操作連結陣列。
 * @return string[]
 */
function woo_line_add_settings_link($links) {
    $settings_link = '<a href="' . admin_url('options-general.php?page=woo_line_settings') . '">' . __('設定', 'woo-line-notification') . '</a>';
    array_unshift($links, $settings_link);
    return $links;
}
add_filter('plugin_action_links_' . plugin_basename(__FILE__), 'woo_line_add_settings_link');

/**
 * 在後台載入 CSS 樣式表和 JavaScript 腳本
 *
 * @param string $hook 目前後台頁面的 hook suffix。
 * @return void
 */
function woo_line_enqueue_admin_assets($hook) {
    // 只在此外掛的設定頁面載入
    if ('settings_page_woo_line_settings' !== $hook) {
         return;
    }

    // 載入 CSS
    $css_file_path = WOO_LINE_PLUGIN_PATH . 'assets/css/woo-line-styles.css';
    $css_file_url = WOO_LINE_PLUGIN_URL . 'assets/css/woo-line-styles.css';
    if (file_exists($css_file_path)) {
        $css_version = filemtime($css_file_path);
        wp_enqueue_style(
            'woo-line-admin-styles',
            $css_file_url,
            array(),
            $css_version
        );
    }

    $js_file_path = WOO_LINE_PLUGIN_PATH . 'assets/js/woo-line-admin.js';
    $js_file_url = WOO_LINE_PLUGIN_URL . 'assets/js/woo-line-admin.js';
    if (file_exists($js_file_path)) {
        $js_version = filemtime($js_file_path);
        wp_enqueue_script(
            'woo-line-admin-script',
            $js_file_url,
            array(),
            $js_version,
            true
        );

        wp_localize_script('woo-line-admin-script', 'wooLineAdminData', array(
            'l10n' => array(
                'confirmClearGroupId' => __('您確定要清除已選擇的 LINE 群組 ID 嗎？這將使下拉選單恢復預設值，並在儲存設定後生效。', 'woo-line-notification'),
                'groupIdCleared'      => __('群組選擇已清除。請點擊「儲存設定」按鈕以完成操作。', 'woo-line-notification'),
                'copied'              => __('已複製！', 'woo-line-notification'),
                'copyFailed'          => __('複製失敗！', 'woo-line-notification'),
            )
        ));
    }
}
add_action('admin_enqueue_scripts', 'woo_line_enqueue_admin_assets');
