<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * 處理與 LINE Messaging API 的互動
 */
class Woo_Line_Api {

    /**
     * 初始化 API 類別，載入設定並註冊 Webhook
     *
     * @return void
     */
    public static function init() {
        add_action('rest_api_init', array(__CLASS__, 'register_webhook_route'));
    }

    /**
     * 發送 LINE 通知 (新訂單或取消訂單)
     * 
     * @param int    $order_id 訂單 ID
     * @param string $type     通知類型 ('new_order', 'cancelled', 或 'test_latest_order')
     * @return void
     */
    public static function send_notification($order_id, $type = 'new_order') {
        $options = get_option('woo_line_settings', array());
        if (!is_array($options)) {
            $options = array();
        }
        $channel_access_token = defined('WOO_LINE_CHANNEL_ACCESS_TOKEN') ? WOO_LINE_CHANNEL_ACCESS_TOKEN : (isset($options['channel_access_token']) ? $options['channel_access_token'] : '');
        $enable_logging = isset($options['enable_logging']) && $options['enable_logging'] === 'yes';
        $lock_key = '';
        $lock_acquired = false;

        try {
            $order_id = absint($order_id);
            if (!$order_id) {
                throw new Exception('無效的訂單 ID');
            }

            // processing 與 new_order 共用同一則「主要通知」模板與去重鍵
            $normalized_type = ($type === 'processing') ? 'new_order' : $type;
            $notification_key = '_line_notification_sent_' . $normalized_type;
            if ($normalized_type !== 'test_latest_order') {
                $lock_key = 'woo_line_lock_' . $order_id . '_' . $normalized_type;
                if (!self::acquire_notification_lock($lock_key, 60)) {
                    return;
                }
                $lock_acquired = true;
            }

            $order = wc_get_order($order_id);
            if (!$order instanceof WC_Order) {
                throw new Exception('無法取得訂單物件，訂單 ID：' . $order_id);
            }

            if ($normalized_type !== 'test_latest_order' && $order->get_meta($notification_key, true)) {
                return;
            }

            $group_id = isset($options['group_id']) ? $options['group_id'] : '';
            if (empty($channel_access_token) || empty($group_id)) {
                throw new Exception('LINE 設定不完整（請檢查 Channel Access Token 和 Group ID）');
            }

            $items_list = array();
            $order_items = $order->get_items();
            foreach ($order_items as $item_id => $item) {
                try {
                    $items_list[] = sprintf(
                        "%s x %d",
                        $item->get_name(),
                        $item->get_quantity()
                    );
                } catch (Exception $e) {
                    continue;
                }
            }
            $products_text = !empty($items_list) ? " " . implode("\n ", $items_list) : "無商品資料";

            $date_created = $order->get_date_created();
            $order_time = $date_created ? wp_date('Y-m-d H:i:s', $date_created->getTimestamp()) : '';
            $price_decimals = function_exists('wc_get_price_decimals') ? wc_get_price_decimals() : 0;

            // 建立簡碼陣列
            $shortcodes = array(
                '[order-id]' => (string) $order->get_order_number(),
                '[order-time]' => $order_time,
                '[order-name]' => trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()),
                '[order-product]' => $products_text,
                '[payment-method]' => (string) $order->get_payment_method_title(),
                '[total]' => number_format((float) $order->get_total(), $price_decimals),
                '[customer_note]' => $order->get_customer_note() ?: '',
                '[order-admin-link]' => self::get_order_admin_edit_url($order)
            );

            $order_data = $order->get_data();

            if (isset($order_data['billing']) && is_array($order_data['billing'])) {
                foreach ($order_data['billing'] as $key => $value) {
                    if (is_scalar($value) && $value !== '') {
                        $shortcodes['[billing_' . $key . ']'] = (string) $value;
                    }
                }
            }

            if (isset($order_data['shipping']) && is_array($order_data['shipping'])) {
                foreach ($order_data['shipping'] as $key => $value) {
                    if (is_scalar($value) && $value !== '') {
                        $shortcodes['[shipping_' . $key . ']'] = (string) $value;
                    }
                }
            }

            // 獲取運送方式名稱
            $shipping_methods = $order->get_shipping_methods();
            $shipping_method_names = array();
            if (!empty($shipping_methods)) {
                foreach ($shipping_methods as $shipping_method) {
                    $shipping_method_names[] = $shipping_method->get_name();
                }
                $shortcodes['[shipping-method]'] = implode(', ', $shipping_method_names);
            } else {
                // 如果訂單沒有運送方式 (例如虛擬商品)，則給予預設值
                $shortcodes['[shipping-method]'] = __('無', 'woo-line-notification');
            }

            $meta_data = $order->get_meta_data();
            foreach ($meta_data as $meta) {
                if (!$meta instanceof WC_Meta_Data) {
                    continue;
                }
                $meta_item = $meta->get_data();
                if (!is_array($meta_item) || !isset($meta_item['key']) || !isset($meta_item['value'])) {
                    continue;
                }
                $meta_key = $meta_item['key'];
                $meta_value = $meta_item['value'];
                $shortcode_key = '[' . $meta_key . ']';
                if (strpos($meta_key, '_') !== 0 &&
                    is_scalar($meta_value) &&
                    $meta_value !== '' &&
                    !isset($shortcodes[$shortcode_key])) {
                    $shortcodes[$shortcode_key] = (string) $meta_value;
                }
            }

            // 根據通知類型選擇模板
            $template = '';
            switch ($normalized_type) {
                case 'cancelled':
                    $template = isset($options['cancelled_message_template']) ? $options['cancelled_message_template'] : '';
                    if (empty($template)) {
                        $template = self::get_default_cancelled_message_template();
                    }
                    break;
                case 'new_order':
                case 'test_latest_order':
                default:
                    $template = isset($options['message_template']) ? $options['message_template'] : '';
                    if (empty($template)) {
                        $template = self::get_default_message_template();
                    }
                    break;
            }

            // 單次替換簡碼（避免二次替換），並僅清理符合簡碼命名格式的未定義佔位符
            $replace_map = $shortcodes;
            if (preg_match_all('/\[[a-zA-Z0-9_-]+\]/', $template, $matches)) {
                foreach ($matches[0] as $shortcode) {
                    if (!isset($replace_map[$shortcode])) {
                        $replace_map[$shortcode] = '';
                    }
                }
            }
            $message = strtr($template, $replace_map);
            $message = str_replace(array("\r\n", "\r"), "\n", $message);
            $message = preg_replace('/:[^\S\n]*\n/', ":\n", $message);
            $message = preg_replace('/：[^\S\n]*\n/', "：\n", $message);
            $message = preg_replace("/\n(?:[^\S\n]*\n){2,}/", "\n\n", $message);
            $message = self::truncate_line_message($message);

            if (trim($message) === '') {
                throw new Exception('通知訊息內容為空，無法發送');
            }

            $headers = array(
                'Content-Type' => 'application/json',
                'Authorization' => 'Bearer ' . $channel_access_token
            );

            $body = array(
                'to' => $group_id,
                'messages' => array(
                    array(
                        'type' => 'text',
                        'text' => $message
                    )
                )
            );

            $encoded_body = wp_json_encode($body);
            if ($encoded_body === false) {
                throw new Exception('LINE 通知訊息 JSON 編碼失敗');
            }

            $args = array(
                'body' => $encoded_body,
                'headers' => $headers,
                'method' => 'POST',
                'data_format' => 'body'
            );

            $response = wp_remote_post('https://api.line.me/v2/bot/message/push', $args);

            if (is_wp_error($response)) {
                if ($enable_logging) {
                    error_log('WooLine Notification Error (Order ID: ' . $order_id . ', Type: ' . $type . '): ' . $response->get_error_message());
                }
                throw new Exception('LINE 通知發送失敗：' . $response->get_error_message());
            }

            $response_code = wp_remote_retrieve_response_code($response);
            if ($response_code !== 200) {
                $response_body = json_decode(wp_remote_retrieve_body($response), true);
                $error_message = (is_array($response_body) && isset($response_body['message']) && is_string($response_body['message'])) ? $response_body['message'] : '未知錯誤';
                if ($enable_logging) {
                    error_log('WooLine Notification Error (API Response ' . $response_code . '): ' . $error_message);
                }
                throw new Exception('LINE API 錯誤（' . $response_code . '）：' . $error_message);
            }

            if ($normalized_type !== 'test_latest_order') {
                // 使用訂單物件 meta API，相容 HPOS 與傳統 post meta，且不觸發完整 save 流程
                $order->update_meta_data($notification_key, 'yes');
                $order->save_meta_data();
            }

        } catch (Exception $e) {
            if ($enable_logging) {
                error_log('WooLine Notification Error (Order ID: ' . $order_id . ', Type: ' . $type . '): ' . $e->getMessage());
            }
            if ($type === 'test_latest_order') {
                throw $e;
            }
        } finally {
            if ($lock_acquired && $lock_key !== '') {
                self::release_notification_lock($lock_key);
            }
        }
    }

    /**
     * 嘗試取得原子防重發鎖（支援外部物件快取與資料庫 UNIQUE 鍵）
     *
     * @param string $lock_key 鎖定鍵名
     * @param int    $ttl      鎖定有效秒數
     * @return bool 成功取得鎖回傳 true，否則回傳 false
     */
    private static function acquire_notification_lock($lock_key, $ttl = 60) {
        $now = time();
        $expires_at = $now + $ttl;

        if (function_exists('wp_using_ext_object_cache') && wp_using_ext_object_cache()) {
            return (bool) wp_cache_add($lock_key, (string) $expires_at, 'woo_line_locks', $ttl);
        }

        if (add_option($lock_key, (string) $expires_at, '', false)) {
            return true;
        }

        // 檢查既有鎖是否已過期（避免先前行程異常中斷造成死鎖）
        wp_cache_delete($lock_key, 'options');
        $existing_expires = (int) get_option($lock_key, 0);
        if ($existing_expires > $now) {
            return false;
        }

        /** @var wpdb $wpdb */
        global $wpdb;
        if (isset($wpdb) && is_object($wpdb)) {
            $wpdb->query(
                $wpdb->prepare(
                    "DELETE FROM {$wpdb->options} WHERE option_name = %s AND CAST(option_value AS UNSIGNED) <= %d",
                    $lock_key,
                    $now
                )
            );
            wp_cache_delete($lock_key, 'options');
            wp_cache_delete('notoptions', 'options');
            return (bool) add_option($lock_key, (string) $expires_at, '', false);
        }

        return false;
    }

    /**
     * 釋放防重發鎖
     *
     * @param string $lock_key 鎖定鍵名
     * @return void
     */
    private static function release_notification_lock($lock_key) {
        if (function_exists('wp_using_ext_object_cache') && wp_using_ext_object_cache()) {
            wp_cache_delete($lock_key, 'woo_line_locks');
            return;
        }

        delete_option($lock_key);
    }

    /**
     * 取得訂單後台編輯網址（相容 HPOS 與傳統儲存，不受前台/Webhook 權限影響且不含 HTML 實體）
     *
     * @param WC_Order $order
     * @return string
     */
    private static function get_order_admin_edit_url($order) {
        $order_id = $order->get_id();
        $is_hpos = class_exists('\Automattic\WooCommerce\Utilities\OrderUtil')
            && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();

        if ($is_hpos) {
            return admin_url('admin.php?page=wc-orders&action=edit&id=' . $order_id);
        }

        return admin_url('post.php?post=' . $order_id . '&action=edit');
    }

    /**
     * 計算 UTF-8 字串對應的 UTF-16 code units 長度（與 LINE Messaging API 字數計算一致）
     *
     * @param string $text
     * @return int
     */
    private static function get_utf16_length($text) {
        if (function_exists('mb_convert_encoding')) {
            return intdiv(strlen(mb_convert_encoding($text, 'UTF-16BE', 'UTF-8')), 2);
        }

        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($chars)) {
            return strlen($text);
        }

        $units = 0;
        foreach ($chars as $char) {
            $units += (strlen($char) === 4) ? 2 : 1;
        }
        return $units;
    }

    /**
     * 確保 LINE 文字訊息不超過官方 5,000 UTF-16 code units 上限，且不截斷多位元組字元
     *
     * @param string $message
     * @param int    $max_length
     * @return string
     */
    private static function truncate_line_message($message, $max_length = 5000) {
        // 任何合法 UTF-8 字串的位元組數必定 >= 其 UTF-16 code units 數，可先快速略過短訊息
        if (strlen($message) <= $max_length) {
            return $message;
        }

        if (self::get_utf16_length($message) <= $max_length) {
            return $message;
        }

        $suffix = "\n...(內容過長已截斷)";
        $suffix_units = self::get_utf16_length($suffix);
        $budget = max(0, $max_length - $suffix_units);

        $chars = preg_split('//u', $message, -1, PREG_SPLIT_NO_EMPTY);
        if (is_array($chars)) {
            $result = '';
            $used = 0;
            foreach ($chars as $char) {
                $char_units = (strlen($char) === 4) ? 2 : 1;
                if ($used + $char_units > $budget) {
                    break;
                }
                $result .= $char;
                $used += $char_units;
            }
            return $result . $suffix;
        }

        if (function_exists('mb_strcut')) {
            return mb_strcut($message, 0, $budget, 'UTF-8') . $suffix;
        }

        return substr($message, 0, $budget) . $suffix;
    }

    /**
     * 取得預設的新訂單模板（與設定頁 sanitize 預設值保持一致）
     *
     * @return string
     */
    private static function get_default_message_template() {
        return "🔔 您有新訂單！\n訂單編號: [order-id]\n訂購時間: [order-time]\n訂購人: [order-name]\n訂購項目:\n[order-product]\n付款方式: [payment-method]\n總金額: [total] 元\n訂單備註: [customer_note]";
    }

    /**
     * 取得預設的取消訂單模板（與設定頁 sanitize 預設值保持一致）
     *
     * @return string
     */
    private static function get_default_cancelled_message_template() {
        return "⚠️ 訂單已取消通知！\n訂單編號: [order-id]\n訂購人: [billing_last_name][billing_first_name]\n取消訂單項目:\n[order-product]\n訂單金額: [total] 元";
    }

    /**
     * 發送簡單測試訊息以驗證 Access Token 和 Group ID
     *
     * @return array 包含狀態和訊息的陣列
     */
    public static function send_test_message() {
        $options = get_option('woo_line_settings', array());
        if (!is_array($options)) {
            $options = array();
        }
        $channel_access_token = defined('WOO_LINE_CHANNEL_ACCESS_TOKEN') ? WOO_LINE_CHANNEL_ACCESS_TOKEN : (isset($options['channel_access_token']) ? $options['channel_access_token'] : '');
        $group_id = isset($options['group_id']) ? $options['group_id'] : '';
        $enable_logging = isset($options['enable_logging']) && $options['enable_logging'] === 'yes';

        if (empty($channel_access_token)) {
            return array(
                'status' => 'error',
                'message' => '請先設定 Channel Access Token。'
            );
        }

        $headers = array(
            'Authorization' => 'Bearer ' . $channel_access_token
        );
        $args = array(
            'headers' => $headers,
            'method' => 'GET'
        );
        $response = wp_remote_get('https://api.line.me/v2/bot/info', $args);
        
        if (is_wp_error($response)) {
            if ($enable_logging) {
                error_log('WooLine Test Message Error (wp_remote_get): ' . $response->get_error_message());
            }
            return array(
                'status' => 'error',
                'message' => 'LINE API 連線失敗：' . $response->get_error_message()
            );
        }

        $response_code = wp_remote_retrieve_response_code($response);
        if ($response_code !== 200) {
            $response_body = json_decode(wp_remote_retrieve_body($response), true);
            $error_message = (is_array($response_body) && isset($response_body['message']) && is_string($response_body['message'])) ? $response_body['message'] : '未知錯誤';
            if ($enable_logging) {
                error_log('WooLine Test Message Error (API Response ' . $response_code . '): ' . $error_message);
            }
            return array(
                'status' => 'error',
                'message' => 'Channel Access Token 無效，請確認是否正確。'
            );
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        $bot_name = (is_array($body) && isset($body['displayName']) && is_string($body['displayName']) && $body['displayName'] !== '') ? $body['displayName'] : '您的 LINE Bot';

        if (empty($group_id)) {
            return array(
                'status' => 'error',
                'message' => '請先設定群組 ID 並確保 Bot 已加入該群組。'
            );
        }

        $message = "🔍 這是一則測試訊息\n";
        $message .= "來自：" . $bot_name . "\n\n";
        $message .= "如果您看到這則訊息，代表：\n";
        $message .= "1. Channel Access Token 設定正確\n";
        $message .= "2. 群組 ID 設定正確\n";
        $message .= "3. Bot 確實是此群組成員\n";

        $headers = array(
            'Content-Type' => 'application/json',
            'Authorization' => 'Bearer ' . $channel_access_token
        );

        $body = array(
            'to' => $group_id,
            'messages' => array(
                array(
                    'type' => 'text',
                    'text' => $message
                )
            )
        );

        $encoded_body = wp_json_encode($body);
        if ($encoded_body === false) {
            return array(
                'status' => 'error',
                'message' => '測試訊息 JSON 編碼失敗。'
            );
        }

        $args = array(
            'body' => $encoded_body,
            'headers' => $headers,
            'method' => 'POST',
            'data_format' => 'body'
        );

        $response = wp_remote_post('https://api.line.me/v2/bot/message/push', $args);

        if (is_wp_error($response)) {
            if ($enable_logging) {
                error_log('WooLine Test Message Error (Push wp_remote_post): ' . $response->get_error_message());
            }
            return array(
                'status' => 'error',
                'message' => '發送測試訊息失敗：' . $response->get_error_message()
            );
        }

        $response_code = wp_remote_retrieve_response_code($response);
        if ($response_code !== 200) {
            $response_body = json_decode(wp_remote_retrieve_body($response), true);
            $push_error_message = (is_array($response_body) && isset($response_body['message']) && is_string($response_body['message'])) ? $response_body['message'] : '未知錯誤';
            if ($enable_logging) {
                error_log('WooLine Test Message Error (Push API Response ' . $response_code . '): ' . $push_error_message);
            }
            return array(
                'status' => 'error',
                'message' => '發送測試訊息失敗 (API ' . $response_code . ')：' . $push_error_message
            );
        }

        return array(
            'status' => 'success',
            'message' => '測試訊息已成功發送至群組！'
        );
    }

    /**
     * 發送包含最新訂單資訊的測試訊息
     *
     * @return array 包含狀態和訊息的陣列
     */
    public static function send_latest_order_test() {
        $options = get_option('woo_line_settings', array());
        if (!is_array($options)) {
            $options = array();
        }
        $enable_logging = isset($options['enable_logging']) && $options['enable_logging'] === 'yes';

        try {
            $orders = wc_get_orders(array(
                'type' => 'shop_order',
                'limit' => 1,
                'orderby' => 'date',
                'order' => 'DESC',
                'status' => array_keys(wc_get_order_statuses())
            ));

            if (empty($orders) || !is_array($orders) || !$orders[0] instanceof WC_Order) {
                return array(
                    'status' => 'error',
                    'message' => '找不到任何訂單來進行測試。'
                );
            }

            $latest_order = $orders[0];
            $order_id = $latest_order->get_id();

            self::send_notification($order_id, 'test_latest_order');

            return array(
                'status' => 'success',
                'message' => '已成功使用最新訂單 (ID: ' . $order_id . ') 的資料發送測試訊息到指定的群組。'
            );

        } catch (Exception $e) {
            if ($enable_logging) {
                error_log('WooLine Latest Order Test Error: ' . $e->getMessage());
            }
            return array(
                'status' => 'error',
                'message' => '發送最新訂單測試訊息時發生錯誤：' . $e->getMessage()
            );
        }
    }

    /**
     * 註冊 LINE Webhook 的 REST API 路由
     *
     * @return void
     */
    public static function register_webhook_route() {
        register_rest_route('woo-line/v1', '/webhook', array(
            'methods' => 'POST',
            'callback' => array(__CLASS__, 'handle_webhook'),
            'permission_callback' => '__return_true' // 確保任何人都可以訪問此端點
        ));
    }

    /**
     * 處理來自 LINE 的 Webhook 請求
     * 主要用於自動抓取 Bot 被加入的群組 ID 和名稱
     *
     * @param WP_REST_Request $request The request object.
     * @return WP_REST_Response Response object.
     */
    public static function handle_webhook($request) {
        $options = get_option('woo_line_settings', array());
        if (!is_array($options)) {
            $options = array();
        }
        $channel_secret = defined('WOO_LINE_CHANNEL_SECRET') ? WOO_LINE_CHANNEL_SECRET : (isset($options['channel_secret']) ? $options['channel_secret'] : '');
        $enable_logging = isset($options['enable_logging']) && $options['enable_logging'] === 'yes';

        if (empty($channel_secret)) {
            self::log_webhook_event('error', 'Channel Secret 未設定，無法驗證 Webhook 簽名。', $enable_logging);
            return new WP_REST_Response(array('message' => 'Channel Secret not configured'), 400);
        }

        $signature = $request->get_header('X-Line-Signature');
        $body = $request->get_body();

        if (empty($signature)) {
            self::log_webhook_event('error', 'Webhook 請求缺少 X-Line-Signature。', $enable_logging);
            return new WP_REST_Response(array('message' => 'Signature not found'), 400);
        }

        // 驗證簽名
        $hash = hash_hmac('sha256', $body, $channel_secret, true);
        $calculated_signature = base64_encode($hash);

        if (!hash_equals($calculated_signature, $signature)) {
            self::log_webhook_event('error', 'Webhook 簽名驗證失敗。', $enable_logging);
            return new WP_REST_Response(array('message' => 'Invalid signature'), 400);
        }

        $events = json_decode($body, true);
        if (is_array($events) && isset($events['events']) && is_array($events['events'])) {
            $current_groups = get_option('woo_line_groups', array());
            if (!is_array($current_groups)) {
                $current_groups = array();
            }
            $updated = false;

            foreach ($events['events'] as $event) {
                if (!is_array($event)) {
                    continue;
                }
                $event_type = isset($event['type']) ? $event['type'] : null;
                $source_type = (isset($event['source']) && is_array($event['source']) && isset($event['source']['type'])) ? $event['source']['type'] : null;
                $group_id = ($source_type === 'group' && isset($event['source']['groupId']) && is_string($event['source']['groupId'])) ? $event['source']['groupId'] : null;

                if (!$group_id) {
                    continue;
                }

                self::log_webhook_event('info', '收到來自 Group ID [' . $group_id . '] 的事件: [' . $event_type . ']', $enable_logging);

                // leave 事件：Bot 離開群組時從記錄中移除
                // 注意：leave 事件同樣帶有 groupId，不可放在 elseif，否則永遠不會執行
                if ($event_type === 'leave') {
                    if (isset($current_groups[$group_id])) {
                        unset($current_groups[$group_id]);
                        $updated = true;
                        self::log_webhook_event('info', 'Bot 已離開 Group ID [' . $group_id . ']，已從記錄中移除。', $enable_logging);
                    }
                    continue;
                }

                // join / message 事件：記錄尚未儲存的群組
                if (($event_type === 'join' || $event_type === 'message') && !isset($current_groups[$group_id])) {
                    $group_name = self::get_group_name($group_id);
                    if ($group_name !== false) {
                        $current_groups[$group_id] = $group_name;
                        $updated = true;
                        self::log_webhook_event('info', '已成功記錄新的 Group ID [' . $group_id . ']，名稱: [' . $group_name . ']。', $enable_logging);
                    } else {
                        self::log_webhook_event('warning', '無法獲取 Group ID [' . $group_id . '] 的名稱。', $enable_logging);
                    }
                }
            }

            if ($updated) {
                update_option('woo_line_groups', $current_groups);
            }
        }

        return new WP_REST_Response(array('status' => 'success'), 200);
    }

    /**
     * 嘗試透過 LINE API 取得群組名稱
     *
     * @param string $group_id
     * @return string|false 群組名稱或 false
     */
    private static function get_group_name($group_id) {
        $options = get_option('woo_line_settings', array());
        if (!is_array($options)) {
            $options = array();
        }
        $channel_access_token = defined('WOO_LINE_CHANNEL_ACCESS_TOKEN') ? WOO_LINE_CHANNEL_ACCESS_TOKEN : (isset($options['channel_access_token']) ? $options['channel_access_token'] : '');
        $enable_logging = isset($options['enable_logging']) && $options['enable_logging'] === 'yes';

        if (empty($channel_access_token)) {
            self::log_webhook_event('error', '嘗試獲取群組名稱失敗：Channel Access Token 未設定。', $enable_logging);
            return false;
        }

        $url = 'https://api.line.me/v2/bot/group/' . rawurlencode($group_id) . '/summary';
        $headers = array(
            'Authorization' => 'Bearer ' . $channel_access_token
        );
        $args = array(
            'headers' => $headers,
            'method' => 'GET'
        );

        $response = wp_remote_get($url, $args);

        if (is_wp_error($response)) {
            self::log_webhook_event('error', '獲取群組名稱 API 呼叫失敗 (Group ID: ' . $group_id . '): ' . $response->get_error_message(), $enable_logging);
            return false;
        }

        $response_code = wp_remote_retrieve_response_code($response);
        if ($response_code === 200) {
            $body = json_decode(wp_remote_retrieve_body($response), true);
            return (is_array($body) && isset($body['groupName']) && is_string($body['groupName']) && $body['groupName'] !== '')
                ? $body['groupName']
                : ('群組 ' . $group_id);
        } else {
            $response_body = json_decode(wp_remote_retrieve_body($response), true);
            $error_message = (is_array($response_body) && isset($response_body['message']) && is_string($response_body['message'])) ? $response_body['message'] : '未知錯誤';
            self::log_webhook_event('error', '獲取群組名稱 API 回應錯誤 (Group ID: ' . $group_id . ', Code: ' . $response_code . '): ' . $error_message, $enable_logging);
            return false;
        }
    }
    
    /**
     * 記錄 Webhook 事件 (如果啟用日誌記錄)
     *
     * @param string $level          日誌等級 ('info', 'warning', 'error')
     * @param string $message        日誌內容
     * @param bool   $enable_logging 是否啟用日誌記錄
     * @return void
     */
    private static function log_webhook_event($level, $message, $enable_logging) {
        if ($enable_logging) {
            error_log('WooLine Webhook [' . strtoupper($level) . ']: ' . $message);
        }
    }
}

// 初始化 API 類別
Woo_Line_Api::init(); 