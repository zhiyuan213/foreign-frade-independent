<?php

namespace Inst\Gateways;

use Exception;
use WC_Payment_Gateway;
use InstPaymentController;

if (!defined('ABSPATH')) {
    exit;
}

class Inst_Mastercard_Gateway extends WC_Payment_Gateway
{
    public $environment;
    public $domain;
    public $merchant_id;
    public $api_key;
    public $api_secret;
    public $api_password;
    public $api_webhook;
    public $iframe;
    public $return_url;
    public $controller;
    public $tick_time;

    public function __construct()
    {
        $this->id = 'camelpay_mastercard'; // 支付网关的唯一ID，如 ‘your_gateway’
        $this->icon = 'https://kamelnet-prod-oss-public.oss-cn-beijing.aliyuncs.com/common/1750669096879_20250623-165757.png'; // 如果要在前端的网关名称旁边显示图像，请输入图像的 URL
        $this->has_fields = true; // 如果希望付款字段显示在结账时（如果进行直接集成），可以设置为 true
        $this->method_title = 'FlyPay'; // 管理页面支付方法列表中显示的支付网关名称
        $this->method_description = 'Support Visa, MasterCard, and Bank Transfer.'; // 管理页面支付方法列表中显示的支付网关描述

        // 网关可以支持订阅，退款，保存付款方式，
        // 这里仅支持支付功能
        $this->supports = array(
            'products'
        );

        // 具有所有选项字段的方法
        $this->init_form_fields();

        // 加载设置。
        $this->init_settings();
        $this->enabled = $this->get_option('enabled');
        $this->environment = $this->get_option('environment');
        $this->title = $this->get_option('title');
        $this->description = $this->get_option('description');
        $this->domain = $this->get_option('domain');
        $this->merchant_id = $this->get_option('merchant_id');
        $this->api_key = $this->get_option('api_key');
        $this->api_secret = $this->get_option('api_secret');
        $this->api_password = $this->get_option('api_password');
        $this->api_webhook = $this->get_option('api_webhook');
        $this->iframe = $this->get_option('iframe');
        $this->return_url = $this->get_option('return_url');
        $this->tick_time = $this->get_option('tick_time');

        // 这个action hook保存设置
        add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));
        add_action('woocommerce_receipt_' . $this->id, [$this, 'receipt_page']);

        $this->controller = new InstPaymentController;
    }

    /**
     * 插件设置选项
     */
    public function init_form_fields()
    {
        $this->form_fields = array(
            'enabled' => array(
                'title'       => 'Enable/Disable',
                'label'       => 'Enable FlyPay',
                'type'        => 'checkbox',
                'description' => '',
                'default'     => 'no'
            ),
            'environment' => array(
                'title'       => 'Environment',
                'type'        => 'select',
                'description' => 'Select the environment you want to use.',
                'default'     => 'TEST',
                'options'     => array(
                    'TEST' => 'TEST',
                    'PROD' => 'PROD'
                )
            ),
            'title' => array(
                'title'       => 'Title',
                'type'        => 'text',
                'description' => 'This controls the title which the user sees during checkout.',
                'default'     => 'FlyPay'
            ),
            'description' => array(
                'title'       => 'Description',
                'type'        => 'textarea',
                'description' => 'This controls the description which the user sees during checkout.',
                'default'     => 'Pay with Visa / MasterCard / Wire Transfer via FlyPay',
            ),
            'domain' => array(
                'title'       => 'Domain',
                'type'        => 'text',
                'description' => 'Your website domain address.',
                'default'     => ''
            ),
            'merchant_id' => array(
                'title'       => 'Merchant ID',
                'type'        => 'text',
                'description' => 'Merchant ID (Provided in doc).',
            ),
            'api_secret' => array(
                'title'       => 'API Secret',
                'type'        => 'text',
                'description' => 'API Secret (Provided in doc).',
            ),
            'return_url' => array(
                'title'       => 'Return URL',
                'type'        => 'text',
                'description' => 'Turn to the webpage after the payment is done.',
            ),
            'tick_time' => array(
                'title'       => 'Countdown',
                'type'        => 'text',
                'description' => 'The countdown duration for redirecting to the Return URL after a successful payment',
                'default'     => '5'
            ),
            'api_webhook' => array(
                'title'       => 'Webhook',
                'label'       => 'Enable FlyPay webhook',
                'type'        => 'checkbox',
                'description' => 'url : http(s)://{host}?wc-api=camelpay_visa_mastercard_webhook',
                'default'     => 'no',
            ),
            'iframe' => array(
                'title'       => 'Embedded Mode',
                'label'       => 'Embed FlyPay on the receipt page',
                'type'        => 'checkbox',
                'description' => 'If embedded mode is enabled, FlyPay will be displayed as an iframe on the receipt page, otherwise it will be a standalone page.',
                'default'     => 'no',
            ),
        );
    }

    /**
     * 字段验证
     */
    public function validate_fields()
    {
    }

    /**
     * 处理付款
     * @throws Exception
     */
    public function process_payment($order_id)
    {
        WC()->session->set('camelpay_order', $order_id);
        WC()->session->set('camelpay_network', 0);
        return $this->controller->payment($this);
    }

    // 支付成功后跳转的页面
    public function receipt_page($order_id)
    {
        $order = wc_get_order($order_id);
        $inst_url = $order ? $order->get_meta('inst_url', true) : '';
        $script_domain = 'https://kamelnet-cdn-oss-prod.inflyway.com/front-sdk/flypay.min.js';
?>
        <div id="paymentContainer"></div>
        <script src="<?php echo $script_domain; ?>"></script>
        <script>
        window.onload = function() {
            new FlyPay({
                id: 'paymentContainer',
                url: <?= wp_json_encode($inst_url, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?> // 地址来自创建支付单后返回的 payment_order_url
            });
        }
        </script>
<?php
    }
}
