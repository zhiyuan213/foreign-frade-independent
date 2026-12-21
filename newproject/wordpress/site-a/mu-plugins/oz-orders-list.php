<?php
/**
 * Plugin Name: OZKAMA 后台订单列表样式
 */
defined('ABSPATH') || exit;

add_action('admin_menu', static function () {
    if (!class_exists('WooCommerce')) return;
    global $menu;
    $position = 4.3;
    while (isset($menu[(string)$position])) $position += 0.01;
    $url = get_option('woocommerce_custom_orders_table_enabled') === 'yes' ? 'admin.php?page=wc-orders' : 'edit.php?post_type=shop_order';
    $menu[(string)$position] = ['订单', 'edit_shop_orders', $url, '', 'menu-top', 'oz-orders-shortcut', 'dashicons-cart'];
}, 999);

add_action('admin_head-woocommerce_page_wc-orders', static function () {
    if (!current_user_can('edit_shop_orders')) return;
    echo '<style id="oz-orders-list-css">';
    readfile(__DIR__ . '/oz-orders-list/orders.css');
    echo '</style>';
});

/** Show the recorded payment method on both WooCommerce order list screens. */
function oz_orders_payment_column($columns) {
    $result = [];
    foreach ($columns as $key => $label) {
        if ($key === 'order_total') $result['oz_payment_method'] = '支付方式';
        $result[$key] = $label;
    }
    if (!isset($result['oz_payment_method'])) $result['oz_payment_method'] = '支付方式';
    return $result;
}
add_filter('manage_woocommerce_page_wc-orders_columns', 'oz_orders_payment_column');
add_filter('manage_edit-shop_order_columns', 'oz_orders_payment_column');

function oz_orders_payment_column_value($column, $order) {
    if ($column !== 'oz_payment_method') return;
    if (!is_object($order)) $order = wc_get_order($order);
    if (!$order) return;
    $title = trim((string) $order->get_payment_method_title());
    $method = trim((string) $order->get_payment_method());
    echo esc_html($title !== '' ? $title : ($method !== '' ? $method : '—'));
}
add_action('woocommerce_shop_order_list_table_custom_column', 'oz_orders_payment_column_value', 10, 2);
add_action('manage_shop_order_posts_custom_column', 'oz_orders_payment_column_value', 10, 2);
