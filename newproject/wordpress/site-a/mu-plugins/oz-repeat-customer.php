<?php
/** Plugin Name: OZ 订单复购标记 */
defined('ABSPATH') || exit;

/** A previous order counts only when paid before this order was created. */
function oz_is_repeat_order($order) {
    static $cache = [];
    if (!is_object($order) || !is_callable([$order,'get_id']) || !is_callable([$order,'get_date_created'])) return false;
    $id = (int)$order->get_id();
    if (isset($cache[$id])) return $cache[$id];
    $created = $order->get_date_created();
    if (!$id || !$created) return false;
    $statuses = array_values(array_unique(array_merge(wc_get_is_paid_statuses(), ['shipped'])));
    $query = ['type'=>'shop_order','status'=>$statuses,'date_paid'=>'<'.$created->getTimestamp(),'exclude'=>[$id],'limit'=>1,'return'=>'ids'];
    $customer_id = (int)$order->get_customer_id();
    if ($customer_id && wc_get_orders($query + ['customer_id'=>$customer_id])) return $cache[$id] = true;
    $email = strtolower(trim((string)$order->get_billing_email()));
    if ($email !== '' && is_email($email) && wc_get_orders($query + ['billing_email'=>$email])) return $cache[$id] = true;
    return $cache[$id] = false;
}
function oz_order_customer_label($order) {
    static $cache = [];
    if (!is_object($order) || !is_callable([$order,'get_id']) || !is_callable([$order,'get_date_created'])) return '';
    $id = (int)$order->get_id();
    if (array_key_exists($id, $cache)) return $cache[$id];
    $created = $order->get_date_created();
    if (!$id || !$created) return '';
    if (oz_is_repeat_order($order)) return $cache[$id] = '复购';
    $query = ['type'=>'shop_order','status'=>array_keys(wc_get_order_statuses()),'date_created'=>'<'.$created->getTimestamp(),'exclude'=>[$id],'limit'=>1,'return'=>'ids'];
    $customer_id = (int)$order->get_customer_id();
    if ($customer_id && wc_get_orders($query + ['customer_id'=>$customer_id])) return $cache[$id] = '多次下单';
    $email = strtolower(trim((string)$order->get_billing_email()));
    if ($email !== '' && is_email($email) && wc_get_orders($query + ['billing_email'=>$email])) return $cache[$id] = '多次下单';
    return $cache[$id] = '';
}
function oz_repeat_order_column($column, $order) {
    if ($column !== 'order_number' || !current_user_can('edit_shop_orders')) return;
    if (!is_object($order)) $order = wc_get_order($order);
    $label = $order ? oz_order_customer_label($order) : '';
    if ($label !== '') {
        $title = $label === '复购' ? '此客户此前已有已付款订单' : '此客户此前已下过订单，未发现已付款订单';
        echo '<span class="oz-repeat-customer" title="'.esc_attr($title).'">'.esc_html($label).'</span>';
    }
}
add_action('manage_woocommerce_page_wc-orders_custom_column', 'oz_repeat_order_column', 20, 2);
add_action('manage_admin_page_wc-orders_custom_column', 'oz_repeat_order_column', 20, 2);
add_action('manage_shop_order_posts_custom_column', 'oz_repeat_order_column', 20, 2);
add_action('admin_head', static function () {
    $screen = function_exists('get_current_screen') ? get_current_screen() : null;
    if (!$screen || !in_array($screen->id, ['woocommerce_page_wc-orders','admin_page_wc-orders','edit-shop_order'], true)) return;
    echo '<style>.column-order_number .oz-repeat-customer{display:inline-block;vertical-align:middle;margin-left:8px;padding:2px 7px;border-radius:4px;background:#e4f2eb;color:#145640;font-size:11px;font-weight:600;line-height:1.6;white-space:nowrap}</style>';
});
