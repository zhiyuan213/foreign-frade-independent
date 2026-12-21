<?php
defined('ABSPATH') || exit;

function ddll_order_summary($order, $statuses) {
    $labels = [
        'pending' => '待付款', 'processing' => '已付款', 'shipped' => '已发货', 'on-hold' => '保留中',
        'completed' => '已完成', 'cancelled' => '已取消', 'refunded' => '已退款', 'failed' => '失败',
    ];
    $status = $order->get_status('edit');
    $created = $order->get_date_created();
    // Older Woo orders can synthesize a payment date in view context.
    $paid = $order->get_date_paid('edit');
    return [
        'id' => (string) $order->get_id(),
        'number' => (string) $order->get_order_number(),
        'recipient' => trim($order->get_formatted_shipping_full_name()),
        'status' => $labels[$status] ?? $statuses['wc-' . $status],
        'created_at' => $created ? $created->getTimestamp() : null,
        'paid_at' => $paid ? $paid->getTimestamp() : null,
        'amount' => (string) $order->get_total(),
        'currency' => $order->get_currency(),
    ];
}

function ddll_order_variation($item) {
    $metadata = $item->get_meta_data();
    if (!$metadata) {
        return '';
    }
    $product = $item->get_product();
    if (!$product && $item->get_variation_id()) {
        $product = wc_get_product($item->get_product_id());
    }
    $attributes = [];
    if ($product && $product->is_type('variation')) {
        $attributes = $product->get_variation_attributes();
    } elseif ($product && $product->is_type('variable')) {
        // Woo clears the line's variation ID on deletion, but its parent can
        // still identify custom attribute keys saved on the original line.
        foreach ($product->get_attributes() as $name => $attribute) {
            if ($attribute->get_variation()) {
                $attributes['attribute_' . $name] = true;
            }
        }
    }
    $parts = [];
    foreach ($metadata as $meta) {
        // Only variation attributes may leave the store. Other public order-item meta
        // may contain personalisation text, contact details, or fulfillment notes.
        $key = preg_replace('/^attribute_/', '', $meta->key);
        $taxonomy = strpos($key, 'pa_') === 0 && taxonomy_exists($key);
        if ((!array_key_exists('attribute_' . $key, $attributes) && !$taxonomy) || !is_scalar($meta->value)) {
            continue;
        }
        $value = (string) $meta->value;
        if ($taxonomy) {
            $term = get_term_by('slug', $value, $key);
            if ($term && !is_wp_error($term)) {
                $value = $term->name;
            }
        }
        $parts[] = wp_strip_all_tags(wc_attribute_label($key, $product ?: null)) . '：' . wp_strip_all_tags($value);
    }
    return implode('，', $parts);
}

function ddll_order_contact($order) {
    $shipping = $order->get_address('shipping');
    $billing = $order->get_address('billing');
    $has_shipping = !empty($shipping['address_1']) || !empty($shipping['address_2']);
    $address = $has_shipping ? $shipping : $billing;
    $country = $address['country'] ?? '';
    $state = $address['state'] ?? '';
    $countries = WC()->countries;
    $address_lines = [
        $address['company'] ?? '', $address['address_1'] ?? '', $address['address_2'] ?? '',
        implode(' ', array_filter([$address['city'] ?? '', $countries->get_states($country)[$state] ?? $state, $address['postcode'] ?? ''], 'strlen')),
        $countries->get_countries()[$country] ?? $country,
    ];
    return [
        'name' => trim($order->get_formatted_shipping_full_name()) ?: trim($order->get_formatted_billing_full_name()),
        'email' => trim((string) ($billing['email'] ?? '')),
        'phone' => trim($shipping['phone'] ?? '') ?: trim($billing['phone'] ?? ''),
        'address' => array_values(array_filter(array_map('trim', $address_lines), 'strlen')),
        'postcode' => trim((string) ($address['postcode'] ?? '')),
        'address_type' => $has_shipping ? 'shipping' : 'billing',
    ];
}

function ddll_order_detail($order, $statuses) {
    $items = [];
    foreach ($order->get_items('line_item') as $item) {
        $items[] = [
            'name' => $item->get_name(),
            'quantity' => $item->get_quantity(),
            'total' => (string) $item->get_total(),
            'variation' => ddll_order_variation($item),
        ];
    }
    $detail = ddll_order_summary($order, $statuses);
    if ($order->get_payment_method() === 'oz_paypal_whatsapp') {
        $detail['can_mark_paid'] = $order->get_status('edit') === 'pending';
        $amount = $order->get_meta('_ddll_manual_paid_amount');
        if ($amount !== '') $detail['manual_paid_amount'] = (string) $amount;
    }
    if (function_exists('OzStore\\OrderMail\\process_shipment') && $order->get_status('edit') === 'processing'
        && $order->get_meta('_ozpb_receiver') !== 'yes') {
        $detail['can_ship'] = true;
    }
    if (in_array($order->get_status('edit'), ['shipped', 'completed'], true)) {
        foreach (['_oz_a_shipment', '_ah_shipment'] as $key) {
            $record = $order->get_meta($key);
            if (is_array($record) && ($record['state'] ?? 'sent') === 'sent') {
                $detail['shipment'] = [
                    'carrier' => (string) ($record['carrier'] ?? ''),
                    'number' => (string) ($record['number'] ?? ''),
                ];
                break;
            }
        }
    }
    return $detail + [
        'payment_method' => $order->get_payment_method() === 'oz_paypal_whatsapp' ? 'PayPal by Link' : (trim(wp_strip_all_tags((string) $order->get_payment_method_title())) ?: (string) $order->get_payment_method()),
        'contact' => ddll_order_contact($order),
        'items' => $items,
        'subtotal' => (string) $order->get_subtotal(),
        'discount' => (string) $order->get_discount_total(),
        'shipping' => (string) $order->get_shipping_total(),
        'fees' => (string) $order->get_total_fees(),
        'tax' => (string) $order->get_total_tax(),
        'refunded' => (string) $order->get_total_refunded(),
    ];
}

function ddll_orders_response($method, $headers, $body) {
    if ($method !== 'POST') {
        return [405, ['error' => 'method_not_allowed']];
    }
    $credentials = ddll_site_credentials();
    $site = $headers['HTTP_X_DD_SITE'] ?? '';
    $stamp = $headers['HTTP_X_DD_TIME'] ?? '';
    $signature = $headers['HTTP_X_DD_SIGNATURE'] ?? '';
    if (($credentials['secret'] ?? '') === '' || ($credentials['site'] ?? '') === '' || $site !== $credentials['site']
        || !preg_match('/\A[0-9]{1,11}\z/', $stamp) || abs(time() - (int) $stamp) > 300
        || !hash_equals(hash_hmac('sha256', "$site\n$stamp\n/v1/read/orders\n$body", $credentials['secret']), $signature)) {
        return [403, ['error' => 'forbidden']];
    }
    $query = json_decode($body);
    if (!is_object($query) || count(get_object_vars($query)) !== 1) {
        return [400, ['error' => 'invalid_request']];
    }
    if (isset($query->report)) {
        $report = $query->report;
        if (!is_object($report) || !in_array($report->period ?? '', ['today','yesterday','7d','30d'], true)
            || !ctype_digit((string) ($report->actor ?? ''))) {
            return [400, ['error'=>'invalid_report']];
        }
        if (!user_can((int)$report->actor, 'manage_woocommerce')) {
            return [403, ['error'=>'forbidden']];
        }
        if (!function_exists('OzStore\SalesDashboard\sales')) {
            return [503, ['error'=>'report_unavailable']];
        }
        $now = new DateTimeImmutable('now', wp_timezone());
        $range = \OzStore\SalesDashboard\window(['period'=>$report->period], $now);
        $currency = get_woocommerce_currency();
        $sales = \OzStore\SalesDashboard\sales($range['start'], $range['end'], $currency);
        try {
            $analytics = \OzStore\SalesDashboard\analytics($range['start'], $range['end']);
            $visitors = $analytics['visitors'];
        } catch (Throwable $e) {
            $visitors = null;
        }
        return [200, ['report'=>['sales'=>$sales, 'currency'=>$currency, 'visitors'=>$visitors,
            'start'=>$range['start']->format('Y-m-d'), 'last'=>$range['last']->format('Y-m-d'),
            'as_of'=>$now->format('Y-m-d H:i T')]]];
    }
    $id = $query->order_id ?? null;
    $page = $query->page ?? null;
    if ($id !== null) {
        if (!is_string($id) || !preg_match('/\A[1-9][0-9]{0,18}\z/', $id) || (string) (int) $id !== $id) {
            return [400, ['error' => 'invalid_request']];
        }
    } elseif (!is_int($page) || $page < 1 || $page > 1000000) {
        return [400, ['error' => 'invalid_request']];
    }
    if (!function_exists('wc_get_orders')) {
        return [503, ['error' => 'unavailable']];
    }
    $statuses = wc_get_order_statuses();
    unset($statuses['wc-checkout-draft'], $statuses['wc-trash'], $statuses['wc-draft'], $statuses['wc-auto-draft']);
    if ($id !== null) {
        $order = wc_get_order((int) $id);
        if (!$order || $order->get_type() !== 'shop_order' || !isset($statuses['wc-' . $order->get_status('edit')])) {
            return [404, ['error' => 'not_found']];
        }
        return [200, ['order' => ddll_order_detail($order, $statuses)]];
    }
    $result = wc_get_orders([
        'type' => 'shop_order', 'status' => array_keys($statuses), 'limit' => 20, 'paged' => $page,
        'paginate' => true, 'orderby' => ['date' => 'DESC', 'ID' => 'DESC'],
    ]);
    if (!is_object($result) || !isset($result->orders, $result->max_num_pages)) {
        return [503, ['error' => 'unavailable']];
    }
    $items = [];
    foreach ($result->orders as $order) {
        if ($order && $order->get_type() === 'shop_order' && isset($statuses['wc-' . $order->get_status('edit')])) {
            $items[] = ddll_order_summary($order, $statuses);
        }
    }
    $list = ['items' => $items, 'page' => $page, 'pages' => (int) $result->max_num_pages];
    if (function_exists('OzStore\SalesDashboard\sales')) {
        $list['can_report'] = true;
    }
    return [200, $list];
}

function ddll_ship_response($headers, $body) {
    $credentials = ddll_site_credentials();
    $site = $headers['HTTP_X_DD_SITE'] ?? '';
    $ts = $headers['HTTP_X_DD_TIME'] ?? '';
    if (!$credentials || $site !== $credentials['site'] || !ctype_digit($ts) || abs(time() - (int)$ts) > 60
        || !hash_equals(hash_hmac('sha256', "$site\n$ts\n/v1/ship/order\n$body", $credentials['secret']), $headers['HTTP_X_DD_SIGNATURE'] ?? '')) {
        return [403, ['error'=>'forbidden']];
    }
    $request = json_decode($body, true);
    foreach (['order_id','actor','carrier','number'] as $key) {
        if (!is_string($request[$key] ?? null) || trim($request[$key]) === '') { return [400, ['error'=>'invalid']]; }
    }
    if (!ctype_digit($request['actor']) || !ctype_digit($request['order_id']) || strlen($request['number']) > 128
        || strlen($request['carrier']) > 240 || !function_exists('OzStore\\OrderMail\\process_shipment')) {
        return [400, ['error'=>'invalid']];
    }
    $id = (int)$request['order_id'];
    wp_set_current_user((int)$request['actor']);
    if (!current_user_can('edit_shop_orders') || !current_user_can('edit_shop_order', $id)) {
        return [403, ['error'=>'forbidden']];
    }
    $carrier = sanitize_text_field($request['carrier']);
    $number = sanitize_text_field($request['number']);
    if (!$carrier || !$number) { return [400, ['error'=>'invalid']]; }
    $result = \OzStore\OrderMail\process_shipment($id, $carrier, $number, '', true, true);
    return [200, ['shipment'=>$result]];
}

function ddll_manual_payment_response($headers, $body) {
    $credentials = ddll_site_credentials();
    $site = $headers['HTTP_X_DD_SITE'] ?? '';
    $ts = $headers['HTTP_X_DD_TIME'] ?? '';
    if (!$credentials || $site !== ($credentials['site'] ?? '') || !ctype_digit($ts) || abs(time() - (int)$ts) > 60
        || !hash_equals(hash_hmac('sha256', "$site\n$ts\n/v1/payment/manual\n$body", $credentials['secret']), $headers['HTTP_X_DD_SIGNATURE'] ?? '')) {
        return [403, ['error'=>'forbidden']];
    }
    $request = json_decode($body, true);
    if (!is_array($request) || count($request) !== 3 || !is_string($request['order_id'] ?? null)
        || !preg_match('/\A[1-9][0-9]{0,18}\z/', $request['order_id']) || (string)(int)$request['order_id'] !== $request['order_id']
        || !is_string($request['actor'] ?? null) || !preg_match('/\A[1-9][0-9]{0,18}\z/', $request['actor']) || (string)(int)$request['actor'] !== $request['actor']
        || !is_string($request['amount'] ?? null) || !preg_match('/\A(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,6})?\z/', $request['amount'])) {
        return [400, ['error'=>'invalid']];
    }
    $id = (int)$request['order_id'];
    wp_set_current_user((int)$request['actor']);
    if (!current_user_can('manage_woocommerce') || !current_user_can('edit_shop_order', $id)) return [403, ['error'=>'forbidden']];
    global $wpdb;
    $lock = 'ddll_paid_' . md5((string)$id . ':' . $site);
    if ((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 2)', $lock)) !== 1) return [409, ['error'=>'busy']];
    try {
        $order = wc_get_order($id);
        if (!$order || $order->get_type() !== 'shop_order' || $order->get_payment_method() !== 'oz_paypal_whatsapp' || $order->get_status('edit') !== 'pending') {
            return [409, ['error'=>'unavailable']];
        }
        $order->update_meta_data('_ddll_manual_paid_amount', $request['amount']);
        $order->update_meta_data('_ddll_manual_paid_currency', $order->get_currency());
        $order->update_meta_data('_ddll_manual_paid_actor', (int)$request['actor']);
        $order->add_order_note('Manual PayPal by Link payment confirmed: ' . $order->get_currency() . ' ' . $request['amount'] . '; administrator user ID ' . (int)$request['actor'] . '.');
        $order->save();
        $order->payment_complete();
        if ($order->get_status('edit') === 'pending') return [409, ['error'=>'unavailable']];
        return [200, ['payment'=>'paid']];
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
}

function ddll_read_orders() {
    nocache_headers();
    header('Cache-Control: private, no-store, max-age=0');
    $body = file_get_contents('php://input', false, null, 0, 1025);
    if ($body === false || strlen($body) > 1024) {
        wp_send_json(['error' => 'invalid_request'], 400);
    }
    try {
        if (($_SERVER['HTTP_X_DD_OPERATION'] ?? '') === 'ship' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            [$code, $response] = ddll_ship_response($_SERVER, $body);
        } elseif (($_SERVER['HTTP_X_DD_OPERATION'] ?? '') === 'payment' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            [$code, $response] = ddll_manual_payment_response($_SERVER, $body);
        } else {
            [$code, $response] = ddll_orders_response($_SERVER['REQUEST_METHOD'] ?? '', $_SERVER, $body);
        }
    } catch (Throwable $exception) {
        $code = 503;
        $response = ['error' => 'unavailable'];
    }
    wp_send_json($response, $code);
}
add_action('admin_post_ddll_read_orders', 'ddll_read_orders');
add_action('admin_post_nopriv_ddll_read_orders', 'ddll_read_orders');
