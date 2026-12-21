<?php

namespace Inst;

// 从 namespace 中导入类，函数和变量
use Inst\Gateways\Inst_Gateway;
use Inst\Gateways\Inst_Mastercard_Gateway;
use Inst\Gateways\Inst_Visa_Gateway;

use InstPaymentController;

class Main
{
    const ROUTE_WEBHOOK = 'camelpay_webhook';
    const ROUTE_VISA_MASTERCARD_WEBHOOK = 'camelpay_visa_mastercard_webhook';
    const ROUTE_VISA_WEBHOOK = 'camelpay_visa_webhook';

    public static $instance;
    public static function getInstance()
    {
        // 检测 instance 变量是否已设置并且非 NULL 
        if (!isset(self::$instance)) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    public function init()
    {
        $this->registerEvents();
    }

    // 注册 woocommerce 事件
    public function registerEvents()
    {
        // woocommerce_payment_gateways, 将我们的支付网关注册到 WooCommerce下面
        add_filter('woocommerce_payment_gateways', [$this, 'addPaymentGateways']);
        add_action('woocommerce_api_' . self::ROUTE_VISA_MASTERCARD_WEBHOOK, [new InstPaymentController, 'webhook_visa_master']);
    }

    public function addPaymentGateways($gateways)
    {
        // $gateways 数组中添加元素
        // $gateways[] = Inst_Gateway::class; //! 这里注释后在woocommerce中无法看到此支付方式
        $gateways[] = Inst_Mastercard_Gateway::class;
        // $gateways[] = Inst_Visa_Gateway::class; //! 这里注释后在woocommerce中无法看到此支付方式

        return $gateways;
    }
}
