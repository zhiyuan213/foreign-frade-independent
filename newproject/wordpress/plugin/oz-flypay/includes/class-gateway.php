<?php
namespace OzFly;

defined( 'ABSPATH' ) || exit;

final class Gateway extends \WC_Payment_Gateway {
	public const ID = 'oz_flypay';

	public function __construct() {
		$live = \OZPB\Settings::get( 'mode' ) === 'live';
		$this->id                 = self::ID;
		$this->method_title       = '跨站 FlyPay';
		$this->method_description = 'A 站下单、B 站 FlyPay 收银台收款（商品按跨站绑定映射）。';
		$this->title              = $live ? 'FlyPay' : 'FlyPay (TEST)';
		$this->description        = $live ? __('Pay securely with FlyPay.', 'ozfly') : __('FlyPay test checkout. No live payments.', 'ozfly');
		$this->has_fields         = false;
		$this->supports           = array( 'products' );
		$this->enabled            = ( \OZPB\Settings::role() === 'source' && \OZPB\Settings::ready()
			&& \OZPB\Settings::get( 'enabled' ) === 'yes' ) ? 'yes' : 'no';
	}

	public function process_payment( $order_id ) {
		try {
			return Source::pay( (int) $order_id );
		} catch ( \Throwable $e ) {
			wc_get_logger()->error( 'FlyPay 支付发起失败（订单 #' . (int) $order_id . '）：' . $e->getMessage(), array( 'source' => 'ozfly' ) );
			$msg = $e->getMessage();
			if ( str_contains( $msg, '不能切换支付方式' ) || str_contains( $msg, 'cannot switch' ) ) {
				wc_add_notice( __( 'This order already started another payment method. Please place a new order to pay with FlyPay, or continue with the original method.', 'ozfly' ), 'error' );
			} else {
				wc_add_notice( __( 'We could not confirm this payment. Please check your order or contact the store before paying again.', 'ozfly' ), 'error' );
			}
			return array( 'result' => 'failure' );
		}
	}

	public function is_available() {
		return parent::is_available() && in_array( get_woocommerce_currency(), \OZPB\Protocol::CURRENCIES, true );
	}
}
