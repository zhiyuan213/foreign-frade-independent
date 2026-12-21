<?php

/**
 * Plugin Name: FlyPay
 * Description: 飞来汇支付插件
 * Author: 驼驼数字科技(北京)有限公司
 * Version: 1.1.0
 */
if (!defined('ABSPATH')) {
    exit;
}

define('INST_PLUGIN_PATH', __DIR__ . '/');
define('INST_PLUGIN_NAME', 'camel-payments-gateway');

add_action('plugins_loaded', 'inst_init');

function inst_init()
{

    require_once INST_PLUGIN_PATH . 'includes/Main.php';
    foreach (glob(INST_PLUGIN_PATH . 'includes/*/*.php') as $includeFile) {
        require_once $includeFile;
    }

    $inst = \Inst\Main::getInstance(); // 调用Main类中的静态方法
    $inst->init();
}

add_action('woocommerce_blocks_loaded', static function () {
    if (!class_exists(\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType::class)) {
        return;
    }
    require_once __DIR__ . '/includes/FlyPayBlocks.php';
    add_action('woocommerce_blocks_payment_method_type_registration', static function ($registry) {
        $registry->register(new FlyPayBlocks());
    });
});
