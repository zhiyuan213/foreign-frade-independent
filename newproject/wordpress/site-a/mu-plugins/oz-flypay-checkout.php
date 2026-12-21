<?php
/** Plugin Name: Oz Kamagra FlyPay 跳转结账 */
defined('ABSPATH') || exit;

// Keep hosted checkout and its notifications tied to orders in this store.
function oz_flypay_hosted_settings($settings) {
    if (!is_array($settings)) { return $settings; }
    $settings['domain'] = untrailingslashit(home_url());
    $settings['return_url'] = wc_get_endpoint_url('order-received', '{ORDER_ID}', wc_get_checkout_url()) . '?key={ORDER_KEY}';
    $settings['iframe'] = 'no';
    $settings['api_webhook'] = 'yes';
    return $settings;
}

add_filter('woocommerce_settings_api_sanitized_fields_camelpay_mastercard', static function ($settings) {
    if (($settings['enabled'] ?? 'no') === 'yes' &&
        (empty(trim($settings['merchant_id'] ?? '')) || empty(trim($settings['api_secret'] ?? '')))) {
        $settings['enabled'] = 'no';
        WC_Admin_Settings::add_error('请先填写适用于本站及所选环境的 FlyPay 商户 ID 和密钥。');
    }
    return oz_flypay_hosted_settings($settings);
});
add_filter('woocommerce_available_payment_gateways', static function ($gateways) {
    $gateway = $gateways['camelpay_mastercard'] ?? null;
    if ($gateway && (!$gateway->merchant_id || !$gateway->api_secret)) {
        unset($gateways['camelpay_mastercard']);
    }
    return $gateways;
});
