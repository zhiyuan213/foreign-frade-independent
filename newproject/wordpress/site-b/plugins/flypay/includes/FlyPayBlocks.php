<?php

defined('ABSPATH') || exit;

final class FlyPayBlocks extends \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType
{
    protected $name = 'camelpay_mastercard';

    public function initialize() {
        $this->settings = get_option('woocommerce_camelpay_mastercard_settings', []);
    }

    public function is_active() {
        return $this->get_setting('enabled') === 'yes'
            && $this->get_setting('merchant_id') && $this->get_setting('api_secret')
            && (wp_get_environment_type() === 'production' || $this->get_setting('environment') === 'TEST');
    }

    public function get_payment_method_script_handles() {
        wp_register_script('alder-flypay-blocks', plugins_url('../checkout.js', __FILE__),
            ['wc-blocks-registry', 'wc-settings', 'wp-element'], '1.0', true);
        return ['alder-flypay-blocks'];
    }

    public function get_payment_method_data() {
        return ['title' => $this->get_setting('title', 'FlyPay'),
            'description' => $this->get_setting('description', '')];
    }
}
