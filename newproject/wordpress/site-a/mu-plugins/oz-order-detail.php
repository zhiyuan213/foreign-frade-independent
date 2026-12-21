<?php
/** Plugin Name: OZKAMA 订单详情 */
namespace OzStore\OrderDetail;

defined('ABSPATH') || exit;

add_action('admin_head-woocommerce_page_wc-orders', static function () {
    if (($_GET['action'] ?? '') !== 'edit' || !current_user_can('edit_shop_orders')) return;
    echo '<style id="oz-order-detail-css">';
    readfile(__DIR__ . '/oz-orders-list/detail.css');
    echo '</style>';
});

// Keep WooCommerce's thumbnail column, including when the items table reloads via AJAX.
add_filter('woocommerce_admin_order_item_thumbnail', static function ($html, $item_id, $item) {
    $product = $item->get_product();
    if (!$product || !$product->get_image_id() || !current_user_can('edit_shop_order', $item->get_order_id())) return $html;
    $src = add_query_arg(['action' => 'oz_order_thumbnail', 'item_id' => $item_id], admin_url('admin-ajax.php'));
    return '<img width="56" height="56" decoding="async" src="' . esc_url($src) . '" alt="' . esc_attr($item->get_name()) . '">';
}, 10, 3);

add_action('wp_ajax_oz_order_thumbnail', static function () {
    $id = absint($_GET['item_id'] ?? 0);
    $item = $id ? \WC_Order_Factory::get_order_item($id) : false;
    if (!$item instanceof \WC_Order_Item_Product || !current_user_can('edit_shop_order', $item->get_order_id())) {
        status_header(404);
        exit;
    }
    $product = $item->get_product();
    $image_id = $product ? $product->get_image_id() : 0;
    $thumbnail = $image_id ? image_get_intermediate_size($image_id, 'thumbnail') : false;
    $base = realpath(wp_get_upload_dir()['basedir']);
    $file = $base && !empty($thumbnail['path']) ? $base . '/' . $thumbnail['path'] : '';
    if (!$file || !is_file($file)) $file = $image_id ? get_attached_file($image_id) : '';
    $path = $file ? realpath($file) : false;
    if (!$base || !$path || !str_starts_with($path, $base . DIRECTORY_SEPARATOR) || !is_file($path) || !is_readable($path)) {
        status_header(404);
        exit;
    }
    $mime = wp_get_image_mime($path);
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/avif'], true)) {
        status_header(404);
        exit;
    }
    header('Content-Type: ' . $mime);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    readfile($path);
    exit;
});

// Use English geographical names in the address preview and in WooCommerce's address editor.
add_action('current_screen', static function ($screen) {
    $action = sanitize_key($_GET['action'] ?? '');
    if ($action !== 'edit' || !in_array($screen->id, ['woocommerce_page_wc-orders', 'shop_order'], true)) {
        return;
    }

    $switched = switch_to_locale('en_US');
    try {
        $countries = WC()->countries->get_countries();
        $states = WC()->countries->get_states();
    } finally {
        if ($switched) {
            restore_previous_locale();
        }
    }

    add_filter('woocommerce_formatted_address_replacements', static function ($values, $address) use ($countries, $states) {
        $country = $address['country'];
        foreach (['country' => $countries[$country] ?? null, 'state' => $states[$country][$address['state']] ?? null] as $key => $name) {
            if ($name !== null) {
                $values['{' . $key . '}'] = $name;
                $values['{' . $key . '_upper}'] = wc_strtoupper($name);
            }
        }
        return $values;
    }, 10, 2);

    $country_options = static function ($fields) use ($countries) {
        if (isset($fields['country']['options'])) {
            $options = $fields['country']['options'];
            $fields['country']['options'] = array_replace($options, array_intersect_key($countries, $options));
        }
        return $fields;
    };
    add_filter('woocommerce_admin_billing_fields', $country_options);
    add_filter('woocommerce_admin_shipping_fields', $country_options);

    add_action('admin_enqueue_scripts', static function () use ($states) {
        $available = array_merge(WC()->countries->get_allowed_country_states(), WC()->countries->get_shipping_country_states());
        foreach ($available as $code => &$options) {
            if (is_array($options) && isset($states[$code])) {
                $options = array_replace($options, array_intersect_key($states[$code], $options));
            }
        }
        unset($options);
        $json = wp_json_encode($available, JSON_HEX_TAG);
        wp_add_inline_script('wc-admin-order-meta-boxes', 'woocommerce_admin_meta_boxes_order.countries = ' . wp_json_encode($json, JSON_HEX_TAG) . ';', 'before');
    }, 99);
});

function tracking_url($order, $shipment) {
    $saved = esc_url_raw($shipment['url'] ?? '', ['https', 'http']);
    if ($saved) return $saved;
    $number = trim((string) ($shipment['number'] ?? ''));
    if (!$order->has_status(['shipped', 'completed']) || $number === '' || in_array($number, ['.', '..'], true)) return '';
    return 'https://auspost.com.au/mypost/track/details/' . rawurlencode($number);
}

function show_shipment($order, $admin = false) {
    if (!$order->has_status(['shipped', 'completed'])) return;
    $shipment = (array) $order->get_meta('_oz_a_shipment');
    if (empty($shipment['number'])) return;
    $url = tracking_url($order, $shipment);
    echo '<p><strong>' . ($admin ? '快递信息' : esc_html__('Shipment details', 'ozkamagra')) . '</strong><br>'
        . esc_html($shipment['carrier'] ?? '') . ' · ' . esc_html($shipment['number']) . '</p>';
    if ($url) {
        echo '<p><a class="button oz-track-button" href="' . esc_url($url) . '" target="_blank" rel="noopener noreferrer">'
            . ($admin ? '查看物流' : esc_html__('Track package', 'ozkamagra')) . '</a></p>';
    }
}
add_action('woocommerce_admin_order_data_after_shipping_address', static function ($order) {
    if (current_user_can('edit_shop_order', $order->get_id())) show_shipment($order, true);
});
add_action('woocommerce_order_details_after_order_table', __NAMESPACE__ . '\\show_shipment');
