<?php
$events = [];
$fail_next = false;
add_filter('pre_http_request', function($pre, $args, $url) use (&$events, &$fail_next) {
    if (strpos($url, 'https://business-api.tiktok.com/') !== 0) return $pre;
    $events[] = json_decode($args['body'], true);
    if ($fail_next) { $fail_next = false; return ['headers'=>[], 'body'=>'{"code":500}', 'response'=>['code'=>500,'message'=>'Error'], 'cookies'=>[], 'filename'=>null]; }
    return ['headers'=>[], 'body'=>'{"code":0}', 'response'=>['code'=>200,'message'=>'OK'], 'cookies'=>[], 'filename'=>null];
}, 10, 3);
add_filter('woocommerce_email_enabled_customer_processing_order', '__return_false');
add_filter('woocommerce_email_enabled_new_order', '__return_false');
$product = new WC_Product_Simple();
$product->set_name('TEST PRIVATE PRODUCT NAME');
$product->set_regular_price('20');
$product->save();
$order = wc_create_order();
try {
    $order->add_product($product, 2);
    $order->set_currency('AUD');
    $order->set_billing_email('Test.User@Example.test');
    $order->calculate_totals();
    Oz_TikTok_Pixel::remember_order($order);
    $order->save();
    Oz_TikTok_Pixel::send_order($order->get_id());
    Oz_TikTok_Pixel::send_payment($order->get_id());
    if (count($events) !== 1 || $events[0]['data'][0]['event'] !== 'PlaceAnOrder') throw new Exception('unpaid order event behavior');
    $order->payment_complete('LOCAL-TEST');
    $fail_next = true;
    Oz_TikTok_Pixel::send_payment($order->get_id());
    if (!as_has_scheduled_action('oz_tiktok_send_payment', [$order->get_id(), 1], 'oz-tiktok')) throw new Exception('retry not scheduled');
    Oz_TikTok_Pixel::send_payment($order->get_id(), 1);
    Oz_TikTok_Pixel::send_payment($order->get_id());
    if (count($events) !== 3 || $events[1]['data'][0]['event'] !== 'CompletePayment' || $events[2]['data'][0]['event_id'] !== $events[1]['data'][0]['event_id']) throw new Exception('paid event or idempotency');
    foreach ($events as $event) {
        $json = wp_json_encode($event);
        if (($event['data'][0]['user']['email'] ?? '') !== hash('sha256','test.user@example.test')) throw new Exception('missing normalized hashed email');
        if (stripos($json, 'test.user@example.test') !== false) throw new Exception('plaintext email leaked');
        if (strpos($json, 'TEST PRIVATE PRODUCT NAME') !== false || strpos($json, 'content_name') !== false) throw new Exception('product name leaked');
        if ($event['data'][0]['properties']['contents'][0]['content_id'] !== (string)$product->get_id()) throw new Exception('wrong product id');
    }
    echo "WooCommerce TikTok local integration passed\n";
} finally {
    if (function_exists('as_unschedule_all_actions')) {
        as_unschedule_all_actions('oz_tiktok_send_payment', [$order->get_id(), 0], 'oz-tiktok');
        as_unschedule_all_actions('oz_tiktok_send_payment', [$order->get_id(), 1], 'oz-tiktok');
        as_unschedule_all_actions('oz_tiktok_send_order', [$order->get_id(), 0], 'oz-tiktok');
    }
    if (!empty($consent_key)) delete_option('oz_tt_consent_'.$consent_key);
    $order->delete(true);
    $product->delete(true);
}
