<?php
/**
 * Plugin Name: OZ 日期订单号
 * Description: Display creation date followed by the existing WooCommerce order ID.
 * Version: 1.0.0
 */
namespace OzStore\OrderNumber;
defined('ABSPATH') || exit;

function display_number($number, $order) {
    if (!$order instanceof \WC_Order || !$order->get_id()) {
        return $number;
    }
    $created = $order->get_date_created();
    if (!$created) {
        return $number;
    }
    $date = clone $created;
    $date->setTimezone(wp_timezone());
    return $date->format('Ymd') . $order->get_id();
}
add_filter('woocommerce_order_number', __NAMESPACE__ . '\\display_number', 20, 2);

// Let the HPOS admin search resolve the full displayed number to its original ID.
add_filter('woocommerce_order_list_table_prepare_items_query_args', static function ($args) {
    $term = trim((string) ($args['s'] ?? ''));
    if (!preg_match('/^[0-9]{8}([1-9][0-9]*)$/D', $term, $match)) {
        return $args;
    }
    $order = wc_get_order((int) $match[1]);
    if (!$order || display_number((string) $order->get_id(), $order) !== $term) {
        return $args;
    }
    $args['id'] = isset($args['id'])
        ? (array_intersect((array) $args['id'], [$order->get_id()]) ?: [0])
        : [$order->get_id()];
    unset($args['s'], $args['search_filter']);
    return $args;
});
