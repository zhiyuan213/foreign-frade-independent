<?php
/**
 * Plugin Name: 跨站 FlyPay 桥
 * Description: A 站下单后跳转 B 站，用 B 站 FlyPay（camelpay_mastercard）收银台收款，付款后同步回 A 站。与跨站 PayPal 同架构，商品按 ozpb_settings.mappings 绑定到 B 站商品。
 * Version: 1.1.1
 * Requires at least: 6.5
 * Requires PHP: 8.1
 * Requires Plugins: woocommerce,payment-bridge
 * Author: Store Engineering
 * Text Domain: ozfly
 * Domain Path: /languages
 *
 * @package OzFly
 */

namespace OzFly;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/includes/class-storage.php';
require_once __DIR__ . '/includes/class-source.php';
require_once __DIR__ . '/includes/class-receiver.php';

register_activation_hook( __FILE__, array( Storage::class, 'install' ) );

add_action( 'plugins_loaded', static function () {
    if (!class_exists('\\OZPB\\Sites') || !method_exists('\\OZPB\\Transport','using')) {
        add_action('admin_notices',static function(){echo '<div class="notice notice-error"><p>跨站 FlyPay 1.1.0 需要先升级 payment-bridge 至 1.5.0 或以上。</p></div>';});
        return;
    }
	if ( ! class_exists( '\OZPB\Protocol' ) || ! class_exists( '\OZPB\Settings' ) || ! class_exists( '\OZPB\Transport' ) || ! class_exists( 'WC_Payment_Gateway' ) ) {
		return;
	}
	if ( get_option( 'ozfly_db_version' ) !== Storage::DB_VERSION ) {
		Storage::install();
	}
	if ( \OZPB\Settings::role() === 'source' ) {
		require_once __DIR__ . '/includes/class-gateway.php';
        add_action('template_redirect', [Source::class, 'checkReturn'], 0);
		add_filter( 'woocommerce_payment_gateways', static function ( $list ) {
			$list[] = Gateway::class;
			return $list;
		} );
		add_action( 'rest_api_init', static function () { Source::routes(); } );
	} elseif ( \OZPB\Settings::role() === 'receiver' ) {
		add_action( 'rest_api_init', static function () { Receiver::routes(); } );
	}
	Receiver::hooks();

	add_action( 'woocommerce_blocks_loaded', static function () {
		if ( ! class_exists( '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
			return;
		}
		require_once __DIR__ . '/includes/class-blocks.php';
		add_action( 'woocommerce_blocks_payment_method_type_registration', static function ( $registry ) {
			$registry->register( new Blocks() );
		} );
	} );
} );

add_action('init', static function () { load_plugin_textdomain('ozfly', false, dirname(plugin_basename(__FILE__)).'/languages'); });
