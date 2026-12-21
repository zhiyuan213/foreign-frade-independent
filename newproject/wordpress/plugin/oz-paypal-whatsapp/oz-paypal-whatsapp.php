<?php
/**
 * Plugin Name: PayPal via WhatsApp
 * Description: Manual PayPal payment links requested through WhatsApp.
 * Version: 1.0.14
 * Requires Plugins: woocommerce
 * WC requires at least: 8.0
 */
defined('ABSPATH') || exit;

add_action('before_woocommerce_init', static function () {
    if (class_exists('Automattic\\WooCommerce\\Utilities\\FeaturesUtil')) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
    }
});

add_action('wp_head', static function () {
    if (function_exists('is_checkout') && is_checkout() && !is_wc_endpoint_url()) {
        echo '<style>.woocommerce form.checkout #payment .payment_method_oz_paypal_whatsapp > label{font-size:15px;font-weight:600;line-height:24px}.woocommerce form.checkout #payment .payment_method_oz_paypal_whatsapp > .payment_box{display:block!important}</style>';
    }
});

add_action('template_redirect', static function () {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || wp_doing_ajax() || !function_exists('is_checkout') || !is_checkout() || is_wc_endpoint_url()) return;
    if (!function_exists('WC') || !WC()->session || !WC()->payment_gateways()) return;
    $gateways = WC()->payment_gateways()->get_available_payment_gateways();
    if (isset($gateways['oz_flypay'])) WC()->session->set('chosen_payment_method', 'oz_flypay');
}, 20);

add_action('plugins_loaded', static function () {
    if (!class_exists('WC_Payment_Gateway')) return;

    class OZ_PayPal_WhatsApp_Gateway extends WC_Payment_Gateway {
        public $phone;
        public function __construct() {
            $this->id = 'oz_paypal_whatsapp';
            $this->method_title = 'PayPal 线下支付';
            $this->method_description = '客户通过 WhatsApp 获取 PayPal 支付链接，管理员确认到账后手动更新订单。';
            $this->has_fields = true;
            $this->supports = array('products');
            $this->init_form_fields();
            $this->init_settings();
            $this->enabled = $this->get_option('enabled', 'no');
            $this->title = 'PayPal';
            $this->phone = $this->get_option('phone', '');
            add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));
        }
        public function init_form_fields() {
            $this->form_fields = array(
                'enabled' => array('title' => '启用/停用', 'type' => 'checkbox', 'label' => '启用 PayPal 线下支付', 'default' => 'no'),
                'phone' => array('title' => 'WhatsApp 号码', 'type' => 'text', 'description' => '请输入带国家代码的号码，例如 +61 4xx xxx xxx。', 'default' => '', 'desc_tip' => true),
            );
        }
        public function validate_phone_field($key, $value) {
            $value = trim((string) $value);
            $digits = preg_replace('/\D+/', '', $value);
            if (!preg_match('/^[1-9][0-9]{6,14}$/', $digits)) {
                \WC_Admin_Settings::add_error('请输入有效的 WhatsApp 国际号码（7 至 15 位数字，含国家代码）。');
                return $this->get_option('phone', '');
            }
            return $value;
        }
        public function contact_url($order_number = '') {
            $digits = preg_replace('/\D+/', '', (string) $this->phone);
            if (!preg_match('/^[1-9][0-9]{6,14}$/', $digits)) return '';
            $url = 'https://wa.me/' . $digits;
            if ($order_number !== '') {
                $url .= '?text=' . rawurlencode("Hello, I'd like to get the PayPal payment link for my order #" . $order_number . '.');
            }
            return $url;
        }
        public function is_available() {
            return parent::is_available() && $this->contact_url() !== '';
        }
        public function payment_fields() {
            $url = $this->contact_url();
            if ($url) echo '<p style="padding-inline-start:32px;font-weight:700">Tap "Buy now" below to get a PayPal link.</p>';
        }
        public function process_payment($order_id) {
            $order = wc_get_order($order_id);
            if (!$order || !$order->needs_payment() || !$this->contact_url()) {
                wc_add_notice(__('We could not start this payment. Please try again.', 'oz-paypal-whatsapp'), 'error');
                return array('result' => 'failure');
            }
            $order->set_payment_method_title('PayPal by Link');
            $order->add_order_note('PayPal payment link requested via WhatsApp. Awaiting manual payment confirmation.');
            $order->save();
            if (WC()->cart) WC()->cart->empty_cart();
            return array('result' => 'success', 'redirect' => $this->get_return_url($order));
        }
        public function thankyou_page($order_id) {
            $order = wc_get_order($order_id);
            if (!$order || $order->get_payment_method() !== $this->id || !$order->needs_payment()) return;
            $url = $this->contact_url((string) $order->get_order_number());
            if (!$url) return;
            $styles = file_get_contents(__DIR__ . '/assets/payment-page.css');
            if ($styles !== false) echo '<style>' . $styles . '</style>';
            echo '<section class="oz-paypal-whatsapp" aria-labelledby="oz-paypal-whatsapp-title">'
                . '<div class="oz-paypal-whatsapp__status">Payment awaiting confirmation</div>'
                . '<h2 id="oz-paypal-whatsapp-title">Get your PayPal payment link</h2>'
                . '<p class="oz-paypal-whatsapp__intro">Your order is placed. Contact us on WhatsApp and we’ll send you the link to pay.</p>'
                . '<div class="oz-paypal-whatsapp__order">Order number <strong>#' . esc_html($order->get_order_number()) . '</strong></div>'
                . '<a class="oz-paypal-whatsapp__action" href="' . esc_url($url) . '" target="_blank" rel="noopener noreferrer"><svg aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" fill="currentColor"><path d="M12 2a10 10 0 0 0-8.66 15l-1.3 4.76 4.88-1.28A10 10 0 1 0 12 2zm0 18.2a8.2 8.2 0 0 1-4.18-1.14l-.3-.18-2.9.76.77-2.82-.2-.3A8.2 8.2 0 1 1 12 20.2zm4.5-6.1c-.25-.13-1.46-.72-1.69-.8-.23-.08-.39-.12-.55.12-.16.25-.63.8-.77.96-.14.17-.29.19-.53.06-.25-.12-1.04-.38-1.97-1.22-.73-.65-1.22-1.45-1.36-1.7-.14-.24-.02-.37.11-.5.11-.11.25-.29.37-.43.12-.14.16-.24.24-.4.08-.16.04-.3-.02-.43-.06-.12-.55-1.34-.76-1.83-.2-.48-.4-.41-.55-.42h-.47c-.16 0-.42.06-.64.3-.22.25-.84.82-.84 2s.86 2.3.98 2.46c.12.16 1.69 2.58 4.08 3.62.57.24 1.02.39 1.37.5.57.18 1.09.15 1.5.09.46-.07 1.46-.6 1.66-1.17.2-.57.2-1.06.14-1.16-.06-.1-.22-.16-.47-.28z"/></svg><span>Get PayPal link on WhatsApp</span><span class="oz-paypal-whatsapp__arrow" aria-hidden="true">→</span></a>'
                . '<p class="oz-paypal-whatsapp__hint">Your order number will be included in your message. Please send the message to start the conversation.</p>'
                . '<p class="oz-paypal-whatsapp__phone">WhatsApp: ' . esc_html($this->phone) . '</p></section>';
            if (is_order_received_page()) {
                wp_enqueue_script(
                    'oz-paypal-whatsapp-auto-open',
                    plugins_url('assets/auto-open.js', __FILE__),
                    array(),
                    '1.0.14',
                    true
                );
            }
        }
    }
    add_filter('woocommerce_payment_gateways', static function ($gateways) { $gateways[] = 'OZ_PayPal_WhatsApp_Gateway'; return $gateways; });
    add_action('woocommerce_thankyou_oz_paypal_whatsapp', static function ($order_id) { (new OZ_PayPal_WhatsApp_Gateway())->thankyou_page($order_id); });
}, 20);

add_action('woocommerce_blocks_loaded', static function () {
    if (!class_exists('Automattic\\WooCommerce\\Blocks\\Payments\\Integrations\\AbstractPaymentMethodType')) return;
    class OZ_PayPal_WhatsApp_Blocks extends \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType {
        protected $name = 'oz_paypal_whatsapp';
        public function initialize() { $this->settings = get_option('woocommerce_oz_paypal_whatsapp_settings', array()); }
        public function is_active() {
            $gateway = new OZ_PayPal_WhatsApp_Gateway();
            return $gateway->enabled === 'yes' && $gateway->contact_url() !== '';
        }
        public function get_payment_method_script_handles() {
            wp_register_script('oz-paypal-whatsapp-blocks', plugins_url('assets/blocks.js', __FILE__), array('wc-blocks-registry', 'wc-settings', 'wp-element'), '1.0.8', true);
            return array('oz-paypal-whatsapp-blocks');
        }
        public function get_payment_method_data() {
            $gateway = new OZ_PayPal_WhatsApp_Gateway();
            return array('title' => 'PayPal', 'phone' => $gateway->phone, 'url' => $gateway->contact_url(), 'supports' => $gateway->supports);
        }
    }
    add_action('woocommerce_blocks_payment_method_type_registration', static function ($registry) { $registry->register(new OZ_PayPal_WhatsApp_Blocks()); });
});
