<?php
namespace OZPB;
defined('ABSPATH') || exit;

final class Gateway extends \WC_Payment_Gateway {
    public function __construct() {
        $this->id='ozpb';$this->method_title='跨站 PayPal';$this->method_description='跳转至配置的收款站完成 PayPal 付款。配置入口：WooCommerce → 跨站支付。';
        $this->title='PayPal';$this->description=__('Continue to securely pay with PayPal.', 'ozpb');$this->has_fields=false;
        $this->enabled=Settings::role()==='source' && Settings::ready() && Settings::get('enabled')==='yes'?'yes':'no';$this->supports=['products'];
    }
    public function process_payment($order_id) {
        try {
            return Source::pay((int) $order_id);
        } catch (\Throwable $e) {
            if (function_exists('wc_get_logger')) {
                wc_get_logger()->error('PayPal 支付发起失败（订单 #' . (int) $order_id . '）：' . $e->getMessage(), array('source' => 'ozpb'));
            }
            $msg = $e->getMessage();
            if (str_contains($msg, '不能切换支付方式') || str_contains($msg, 'cannot switch')) {
                wc_add_notice(__('This order already started another payment method. Please place a new order to pay with PayPal, or continue with the original method.', 'ozpb'), 'error');
            } else {
                wc_add_notice(__('We could not confirm this payment. Please check your order or contact the store before paying again.', 'ozpb'), 'error');
            }
            return ['result' => 'failure'];
        }
    }
    public function is_available() {
        return parent::is_available() && in_array(get_woocommerce_currency(),Protocol::CURRENCIES,true);
    }
}
