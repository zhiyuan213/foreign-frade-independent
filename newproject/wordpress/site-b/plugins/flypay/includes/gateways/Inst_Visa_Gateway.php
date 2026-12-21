<?php

namespace Inst\Gateways;

use Exception;
use WC_Payment_Gateway;
use InstPaymentController;

if (!defined('ABSPATH')) {
    exit;
}

class Inst_Visa_Gateway extends WC_Payment_Gateway
{

    public function __construct()
    {
        $this->id = 'camelpay_visa'; // 支付网关的唯一ID，如 ‘your_gateway’
        $this->icon = ''; // 如果要在前端的网关名称旁边显示图像，请输入图像的 URL
        $this->has_fields = true; // 如果希望付款字段显示在结账时（如果进行直接集成），可以设置为 true
        $this->method_title = 'Inst Visa Payments Gateway'; // 管理页面支付方法列表中显示的支付网关名称
        $this->method_description = 'Take Visa Card payments on your store.'; // 管理页面支付方法列表中显示的支付网关描述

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
                'label'       => 'Enable Inst Visa Payment Gateway',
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
                'default'     => 'Visa Card',
                //                'desc_tip'    => true,
            ),
            'description' => array(
                'title'       => 'Description',
                'type'        => 'textarea',
                'description' => 'This controls the description which the user sees during checkout.',
                'default'     => 'Pay with your visa card via our super-cool payment gateway.',
            ),
            'domain' => array(
                'title'       => 'Domain',
                'type'        => 'text',
                'default'     => 'https://kamelnet.com',
            ),
            'merchant_id' => array(
                'title'       => 'Merchant ID',
                'type'        => 'text',
                'description' => '商户编号',
            ),
            // 'api_key' => array(
            //     'title'       => 'API Key',
            //     'type'        => 'text',
            // ),
            'api_secret' => array(
                'title'       => 'API Secret',
                'type'        => 'text',
                'description' => '接口秘钥',
            ),
            // 'api_password' => array(
            //     'title'       => 'API Password',
            //     'type'        => 'text',
            // ),
            'api_webhook' => array(
                'title'       => 'Webhook',
                'label'       => 'Enable Inst Visa Payment Webhook',
                'type'        => 'checkbox',
                'description' => 'url : http(s)://{host}?wc-api=camelpay_visa_webhook',
                'default'     => 'no',
            ),
            'iframe' => array(
                'title'       => 'Iframe',
                'label'       => 'Enable Inst Payment Iframe',
                'type'        => 'checkbox',
                'description' => 'If use iframe, inst_pay page will be displayed as an iframe on the receipt_page of woo, otherwise it will jump directly to the inst_pay page.',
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
        WC()->session->set('camelpay_network', 1);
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
                url: '<?= $inst_url; ?>' // 地址来自创建支付单后返回的 payment_order_url
            });
        }
        </script>
<?php
    }
}
