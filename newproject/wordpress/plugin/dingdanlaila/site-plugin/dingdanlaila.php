<?php
/**
 * Plugin Name: 叮单来啦
 * Description: 将本站 WooCommerce 收款事件异步发送到团队通知中心，并管理本站微信订阅。
 * Version: 1.4.2
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 */
defined('ABSPATH') || exit;

function ddll_table() {
    global $wpdb;
    return $wpdb->prefix . 'ddll_outbox';
}

function ddll_intervals($schedules) {
    $schedules['ddll_minute'] = ['interval' => 60, 'display' => '叮单来啦每分钟'];
    return $schedules;
}
add_filter('cron_schedules', 'ddll_intervals');

function ddll_activate() {
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $table = ddll_table();
    $collation = $wpdb->get_charset_collate();
    dbDelta("CREATE TABLE $table (
        order_id varchar(40) NOT NULL,
        payload longtext NOT NULL,
        attempts int unsigned NOT NULL DEFAULT 0,
        next_attempt bigint unsigned NOT NULL DEFAULT 0,
        PRIMARY KEY  (order_id),
        KEY due (next_attempt,order_id)
    ) $collation;");
    if (strtolower((string) $wpdb->get_var("SHOW COLUMNS FROM $table LIKE 'order_id'", 1)) === 'varchar(40)') {
        add_option('ddll_statuses', ['pending', 'processing', 'shipped', 'completed', 'refunded'], '', false);
    }
    add_option('ddll_enabled_at', time(), '', false);
    if (!wp_next_scheduled('ddll_tick')) {
        wp_schedule_event(time() + 10, 'ddll_minute', 'ddll_tick');
    }
}
add_action('plugins_loaded', function () {
    if (get_option('ddll_statuses', false) === false) {
        ddll_activate();
    }
    add_option('ddll_pending_since', time(), '', false);
});
register_activation_hook(__FILE__, 'ddll_activate');
register_deactivation_hook(__FILE__, function () { wp_clear_scheduled_hook('ddll_tick'); });

add_action('before_woocommerce_init', function () {
    if (class_exists('Automattic\WooCommerce\Utilities\FeaturesUtil')) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});

require_once __DIR__ . '/enrollment.php';

function ddll_configured() {
    return (bool) ddll_site_credentials();
}

function ddll_request($path, $data) {
    $credentials = ddll_site_credentials();
    if (!$credentials) {
        return new WP_Error('ddll_config', '请联系站点管理员输入通知中心签发的接入码。');
    }
    $body = wp_json_encode((object) $data);
    $stamp = (string) time();
    $signature = hash_hmac('sha256', $credentials['site'] . "\n" . $stamp . "\n" . $path . "\n" . $body, $credentials['secret']);
    $response = wp_remote_post($credentials['hub'] . $path, [
        'headers' => [
            'Content-Type' => 'application/json',
            'X-DD-Site' => $credentials['site'], 'X-DD-Time' => $stamp, 'X-DD-Signature' => $signature,
        ],
        'body' => $body, 'timeout' => 6, 'redirection' => 0, 'sslverify' => true,
    ]);
    if (is_wp_error($response)) {
        return new WP_Error('ddll_network', '暂时无法连接通知中心。');
    }
    $code = wp_remote_retrieve_response_code($response);
    $result = json_decode(wp_remote_retrieve_body($response), true);
    if ($code === 409 && $path === '/v1/pair/confirm') {
        return new WP_Error('ddll_owner', '此微信已绑定本站其他后台账号，请在本站先解绑后再绑定。');
    }
    if ($code < 200 || $code >= 300 || !is_array($result)) {
        return new WP_Error('ddll_response', '通知中心未确认此请求（HTTP ' . (int) $code . '）。');
    }
    return $result;
}

function ddll_status_labels() {
    return ['pending' => '待付款', 'processing' => '已付款', 'shipped' => '已发货', 'completed' => '已完成', 'refunded' => '退款成功'];
}

function ddll_capture_status($id, $from, $to, $order, $refund = null) {
    if ($to === 'refunded' && !$refund) {
        return;
    }
    $selection = get_option('ddll_statuses', []);
    if (!in_array($to, $selection, true) || $from === $to || !$order || $order->get_type() !== 'shop_order'
            || !ddll_configured() || ddll_copied_connection()) {
        return;
    }
    $created = $order->get_date_created();
    $credentials = get_option('ddll_site_credentials');
    if (!empty($credentials['created_after']) && (!$created || $created->getTimestamp() < $credentials['created_after'])) {
        return;
    }
    $occurred = $from === '' && $to === 'pending' && $created ? $created->getTimestamp() : time();
    $event = [
        'order_id' => (string) $id, 'order_number' => (string) $order->get_order_number(),
        'amount' => (string) $order->get_total(), 'currency' => $order->get_currency(),
        'order_status' => $to, 'occurred_at' => $occurred,
    ];
    if ($to === 'pending') {
        $event['buyer_name'] = trim($order->get_formatted_billing_full_name()) ?: '匿名买家';
        $event['created_at'] = $created ? $created->getTimestamp() : $occurred;
    }
    $event_key = $id . ':' . $to;
    if ($refund) {
        $event['refund_id'] = (string) $refund->get_id();
        $event['amount'] = (string) $refund->get_amount();
        $event['occurred_at'] = $refund->get_date_created()->getTimestamp();
        $event_key = $event['refund_id'] . ':refunded';
    }
    if ($to === 'processing') {
        $event['recipient'] = trim($order->get_formatted_shipping_full_name()) ?: trim($order->get_formatted_billing_full_name());
        $event['created_at'] = $created ? $created->getTimestamp() : null;
    }
    if ($to === 'shipped') {
        $event['quantity'] = (string) $order->get_item_count();
        $shipment = $order->get_meta('_oz_a_shipment');
        if (is_array($shipment) && ($shipment['state'] ?? '') === 'sent') {
            $event['carrier'] = (string) ($shipment['carrier'] ?? '');
            $event['tracking_number'] = (string) ($shipment['number'] ?? '');
        } else {
            return;
        }
    }
    global $wpdb;
    $table = ddll_table();
    return false !== $wpdb->query($wpdb->prepare("INSERT IGNORE INTO $table (order_id,payload) VALUES (%s,%s)",
        $event_key, wp_json_encode($event)));
}
add_action('woocommerce_order_refunded', function ($id, $refund_id) {
    $refund = wc_get_order($refund_id);
    if ($refund instanceof WC_Order_Refund && (int)$refund->get_parent_id() === (int)$id
        && $refund->get_date_created() && (float)$refund->get_amount() > 0) {
        ddll_capture_status($id, '', 'refunded', wc_get_order($id), $refund);
    }
}, 10, 2);
add_action('woocommerce_order_status_changed', 'ddll_capture_status', 10, 4);
add_action('woocommerce_new_order', function ($id, $order) {
    ddll_capture_status($id, '', $order->get_status(), $order);
}, 10, 2);

function ddll_checkout_pending($order) {
    if ($order && $order->get_status() === 'pending') {
        return ddll_capture_status($order->get_id(), '', 'pending', $order);
    }
}
add_action('woocommerce_checkout_order_processed', function ($id, $posted, $order) {
    ddll_checkout_pending($order);
}, 10, 3);
add_action('woocommerce_store_api_checkout_order_processed', 'ddll_checkout_pending');

// Only durable local work runs during checkout. The hub also deduplicates acknowledged events.
function ddll_capture($id) {
    global $wpdb;
    $enabled = (int) get_option('ddll_enabled_at');
    if (ddll_copied_connection()) {
        return true;
    }
    if (get_option('ddll_statuses', false) !== false) {
        return true;
    }
    $order = wc_get_order($id);
    if (!$enabled || !$order || $order->get_type() !== 'shop_order' || !$order->is_paid()) {
        return true;
    }
    $created_after = get_option('ddll_site_credentials')['created_after'] ?? 0;
    if ($created_after) {
        $created = $order->get_date_created();
        if (!$created || $created->getTimestamp() < $created_after) {
            return true;
        }
    }
    $date = $order->get_date_paid();
    if (!$date || $date->getTimestamp() < $enabled) {
        return true;
    }
    $payload = wp_json_encode([
        'order_id' => (string) $order->get_id(),
        'order_number' => (string) $order->get_order_number(),
        'amount' => (string) $order->get_total(),
        'currency' => $order->get_currency(),
        'paid_at' => $date->getTimestamp(),
    ]);
    if (!$payload) {
        return false;
    }
    $table = ddll_table();
    return false !== $wpdb->query($wpdb->prepare(
        "INSERT IGNORE INTO $table (order_id,payload) VALUES (%d,%s)", $order->get_id(), $payload
    ));
}
add_action('woocommerce_payment_complete', 'ddll_capture');

function ddll_flush() {
    global $wpdb;
    $table = ddll_table();
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT order_id,payload,attempts FROM $table WHERE next_attempt <= %d ORDER BY next_attempt,order_id LIMIT 20", time()
    ));
    $deadline = microtime(true) + 12;
    foreach ((array) $rows as $row) {
        if (microtime(true) >= $deadline) {
            break;
        }
        $event = json_decode($row->payload, true);
        $path = isset($event['order_status']) ? '/v1/events/status' : '/v1/events/paid';
        $result = ddll_request($path, $event);
        if (is_wp_error($result) || !in_array($result['status'] ?? null, ['accepted', 'duplicate'], true)) {
            $retry = time() + min(3600, 30 * (2 ** min((int) $row->attempts, 7)));
            $wpdb->query($wpdb->prepare("UPDATE $table SET attempts=attempts+1,next_attempt=%d WHERE order_id=%s", $retry, $row->order_id));
        } else {
            $wpdb->query($wpdb->prepare("DELETE FROM $table WHERE order_id=%s", $row->order_id));
        }
    }
}

function ddll_scan() {
    if (!function_exists('wc_get_orders')) {
        return;
    }
    $statuses = get_option('ddll_statuses', false);
    $pending = $statuses !== false;
    if ($pending && (!in_array('pending', $statuses, true) || !ddll_configured())) {
        return;
    }
    if ($pending) {
        // Start at installation or re-enablement. Each selection period has its own cursor.
        add_option('ddll_pending_since', time(), '', false);
        $enabled = (int) get_option('ddll_pending_since');
        $cursor_key = 'ddll_pending_cursor';
    } else {
        $enabled = (int) get_option('ddll_enabled_at');
        $cursor_key = 'ddll_scan_cursor';
    }
    if (!$enabled) {
        return;
    }
    $initial = ['start' => $enabled, 'end' => 0, 'page' => 1];
    $cursor = get_option($cursor_key, $initial);
    if ($cursor['start'] < $enabled) {
        $cursor = $initial;
    }
    $end = $cursor['end'] ?: min(time() - 60, $cursor['start'] + 6 * 3600 - 1);
    if ($end < $cursor['start']) {
        return;
    }
    $limit = 50;
    $ids = wc_get_orders([
        'type' => 'shop_order', ($pending ? 'date_created' : 'date_paid') => $cursor['start'] . '...' . $end,
        'return' => 'ids', 'limit' => $limit, 'paged' => $cursor['page'], 'orderby' => 'ID', 'order' => 'ASC',
    ]);
    if (!is_array($ids)) {
        return;
    }
    foreach ($ids as $id) {
        if (false === ($pending ? ddll_checkout_pending(wc_get_order($id)) : ddll_capture($id))) {
            return;
        }
    }
    $next = count($ids) === $limit
        ? ['start' => $cursor['start'], 'end' => $end, 'page' => $cursor['page'] + 1]
        : ['start' => $end + 1, 'end' => 0, 'page' => 1];
    update_option($cursor_key, $next, false);
}

add_action('ddll_tick', function () {
    global $wpdb;
    if (ddll_copied_connection()) {
        return;
    }
    // Connection-scoped lock is released by MySQL even if a worker terminates early.
    $lock = 'ddll_' . md5(DB_NAME . ':' . $wpdb->prefix);
    if ('1' !== (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $lock))) {
        return;
    }
    try {
        ddll_scan();
        ddll_flush();
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
});

function ddll_order_redirect() {
    $id = isset($_GET['order_id']) ? absint($_GET['order_id']) : 0;
    if (!$id || !current_user_can('edit_shop_order', $id) || !function_exists('wc_get_order')) {
        wp_die('无权查看此订单。', '', ['response' => 403]);
    }
    $order = wc_get_order($id);
    if (!$order || $order->get_type() !== 'shop_order') {
        wp_die('订单不存在。', '', ['response' => 404]);
    }
    wp_safe_redirect($order->get_edit_order_url());
    exit;
}
add_action('admin_post_ddll_order', 'ddll_order_redirect');
add_action('admin_post_nopriv_ddll_order', 'auth_redirect');

require_once __DIR__ . '/admin.php';
require_once __DIR__ . '/orders.php';

/** Exact server-to-server endpoints. Both handlers authenticate every request. */
function ddll_handle_site_callback() {
    $path = $_SERVER['REQUEST_URI'] ?? '';
    $prefix = wp_parse_url(site_url('/ddll/v1/'), PHP_URL_PATH);
    if ($path !== $prefix . 'enroll-proof' && $path !== $prefix . 'read-orders') {
        return;
    }
    nocache_headers();
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        wp_send_json(['error' => 'method_not_allowed'], 405);
    }
    if ($path === $prefix . 'enroll-proof') {
        ddll_enroll_proof();
    } else {
        ddll_read_orders();
    }
}
add_action('wp_loaded', 'ddll_handle_site_callback');
