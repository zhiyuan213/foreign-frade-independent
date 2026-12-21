<?php
namespace OzFly;

defined( 'ABSPATH' ) || exit;

final class Blocks extends \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType {
	protected $name = 'oz_flypay';

	public function initialize(): void {}

	public function is_active() {
		if ( \OZPB\Settings::role() !== 'source' || ! \OZPB\Settings::ready() || \OZPB\Settings::get( 'enabled' ) !== 'yes' ) {
			return false;
		}
		return in_array( get_woocommerce_currency(), \OZPB\Protocol::CURRENCIES, true );
	}

	public function get_payment_method_script_handles() {
		$handle = 'oz-flypay-blocks';
		wp_register_script(
			$handle,
			plugins_url( 'assets/blocks.js', dirname( __FILE__ ) ),
			array( 'wc-blocks-registry', 'wc-settings', 'wp-element' ),
			'1.0.0',
			true
		);
		wp_add_inline_script( $handle, 'window.ozflyMode=' . wp_json_encode( \OZPB\Settings::get( 'mode', 'sandbox' ) ) . ';', 'before' );
		return array( $handle );
	}

	public function get_payment_method_data() {
		return array(
			'title'       => \OZPB\Settings::get( 'mode' ) === 'live' ? 'FlyPay' : 'FlyPay (TEST)',
			'description' => \OZPB\Settings::get( 'mode' ) === 'live' ? '通过 FlyPay 安全付款。' : 'FlyPay 测试收银台，仅用于联调验证。',
			'supports'    => array( 'products' ),
		);
	}
}
