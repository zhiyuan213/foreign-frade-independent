<?php
/** Plugin Name: Jelly Bag Local Demo Safeguards */
if (!defined('ABSPATH')) { exit; }
if (!in_array(wp_get_environment_type(), ['local', 'staging'], true)) { return; }
// Keep demo email isolated; permit only an explicitly connected Sandbox PayPal gateway.
add_filter('pre_wp_mail', '__return_true');
add_filter('woocommerce_available_payment_gateways', function ($gateways) {
    $allowed = isset($gateways['cod']) ? ['cod' => $gateways['cod']] : [];
    $connection = get_option('woocommerce-ppcp-data-common', []);
    if (($connection['sandbox_merchant'] ?? false) === true
        && ($connection['merchant_connected'] ?? false) === true
        && isset($gateways['ppcp-gateway'])) {
        $allowed = ['ppcp-gateway' => $gateways['ppcp-gateway']] + $allowed;
    }
    $flypay = $gateways['camelpay_mastercard'] ?? null;
    if ($flypay && $flypay->environment === 'TEST' && $flypay->merchant_id && $flypay->api_secret) {
        $allowed[$flypay->id] = $flypay;
    }
    return $allowed;
});
add_filter('woocommerce_email_enabled_customer_processing_order', '__return_false');
add_filter('woocommerce_email_enabled_new_order', '__return_false');
