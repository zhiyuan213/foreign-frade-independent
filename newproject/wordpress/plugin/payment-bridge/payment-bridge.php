<?php
/**
 * Plugin Name: WooCommerce Cross-site Payment Bridge
 * Description: A 站订单、B 站商品映射及 PayPal 收款，可靠同步支付与退款。
 * Version: 1.5.1
 * Requires at least: 6.5
 * Requires PHP: 8.1
 * Requires Plugins: woocommerce
 * Author: Store Engineering
 * Text Domain: ozpb
 */
namespace OZPB;
defined('ABSPATH') || exit;

foreach(['protocol','storage','account-context','accounts','account-admin','account-management','settings','payment-signature','sites','site-pairing','site-admin','transport','paypal-error','paypal','checkout-page','email-payments','attempts','return-host','source','receiver','refunds','inbox','catalog'] as $file)require_once __DIR__.'/includes/class-'.$file.'.php';
register_activation_hook(__FILE__,[Storage::class,'install']);
add_action('before_woocommerce_init',static function(){if(class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class))\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables',__FILE__,true);});
add_action('plugins_loaded',static function(){
    if(!class_exists('WooCommerce'))return;
    if(get_option('ozpb_db_version')!=='9')Storage::install();
    Settings::boot();SiteAdmin::boot();AccountAdmin::boot();Refunds::boot();Catalog::boot();
    require_once __DIR__.'/includes/class-gateway.php';
    add_filter('woocommerce_payment_gateways',static function($gateways){$gateways[]=Gateway::class;return $gateways;});
    add_action('rest_api_init',static function(){SitePairing::routes();AccountManagement::routes();if(Settings::role()==='source')Source::routes();elseif(Settings::role()==='receiver')Receiver::routes();});
    add_action('template_redirect',static function(){if(Settings::role()==='source')Source::resultPage();elseif(Settings::role()==='receiver')Receiver::page();},1);
    add_action('ozpb_notify',[Receiver::class,'notify']);
    add_action('ozpb_tick',static function(){Storage::maintain();if(Settings::ready()){if(Settings::role()==='source')Source::tick();elseif(Settings::role()==='receiver')Receiver::tick();}});
    add_action('action_scheduler_init',static function(){if(!as_has_scheduled_action('ozpb_tick',[],'ozpb'))as_schedule_recurring_action(time()+60,60,'ozpb_tick',[],'ozpb',true);});
    add_filter('woocommerce_can_reduce_order_stock',static function($allowed,$order){return ($order->get_meta('_ozpb_receiver')==='yes' || $order->get_meta('_ozpb_needs_review')==='yes')?false:$allowed;},999,2);
    add_filter('woocommerce_can_restore_order_stock',static function($allowed,$order){return $order->get_meta('_ozpb_receiver')==='yes'?false:$allowed;},999,2);
    foreach(['new_order','cancelled_order','failed_order','customer_on_hold_order','customer_processing_order','customer_completed_order','customer_refunded_order','customer_invoice','customer_note'] as $email) {
        add_filter('woocommerce_email_enabled_'.$email,static function($enabled,$order){return $order instanceof \WC_Order && $order->get_meta('_ozpb_receiver')==='yes'?false:$enabled;},999,2);
    }
    // Receiver bridge orders are paid and refunded only by the bridge, never by WC order-pay/COD.
    add_filter('woocommerce_order_needs_payment',static function($needs,$order){return $order->get_meta('_ozpb_receiver')==='yes'?false:$needs;},999,2);
    add_filter('woocommerce_order_actions',static function($actions,$order){if($order->get_meta('_ozpb_receiver')==='yes')unset($actions['send_order_details']);return $actions;},999,2);
});
add_action('woocommerce_blocks_loaded',static function(){
    if(!class_exists(\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType::class))return;
    require_once __DIR__.'/includes/class-blocks.php';
    add_action('woocommerce_blocks_payment_method_type_registration',static function($registry){$registry->register(new Blocks());});
});

add_action('init', static function () { load_plugin_textdomain('ozpb', false, dirname(plugin_basename(__FILE__)).'/languages'); });

// Admin-only payment attribution; metadata remains available to order exports and reports.
add_action('woocommerce_admin_order_data_after_order_details', static function ($order) {
    $id = $order->get_meta('_ozpb_paid_site_id');
    if (!$id) return;
    echo '<p><strong>' . esc_html__('Payment receiver site', 'ozpb') . '</strong><br>'
        . esc_html($order->get_meta('_ozpb_paid_site_name')) . ' (' . esc_html($id) . ')<br>'
        . esc_html($order->get_meta('_ozpb_paid_site_url')) . '<br>'
        . esc_html($order->get_meta('_ozpb_paid_site_gateway')) . '</p>';
    if ($order->get_meta('_ozpb_paid_config_label')) {
        echo '<p><strong>' . esc_html__('PayPal configuration', 'ozpb') . '</strong><br>'
            . esc_html($order->get_meta('_ozpb_paid_config_name')) . '<br><code>'
            . esc_html($order->get_meta('_ozpb_paid_config_label')) . '</code></p>';
    }
});
add_filter('manage_woocommerce_page_wc-orders_columns', static function ($columns) {
    $columns['ozpb_paid_site'] = __('Payment receiver site', 'ozpb'); return $columns;
});
add_filter('manage_edit-shop_order_columns', static function ($columns) {
    $columns['ozpb_paid_site'] = __('Payment receiver site', 'ozpb'); return $columns;
});
$ozpb_site_column = static function ($column, $value) {
    if ($column !== 'ozpb_paid_site') return;
    $order = $value instanceof \WC_Order ? $value : wc_get_order($value);
    if (!$order || !$order->get_meta('_ozpb_paid_site_id')) { echo '—'; return; }
    echo esc_html($order->get_meta('_ozpb_paid_site_name')) . '<br><small>'
        . esc_html($order->get_meta('_ozpb_paid_site_url')) . '</small>';
    if ($order->get_meta('_ozpb_paid_config_label')) echo '<br><small>' . esc_html($order->get_meta('_ozpb_paid_config_label')) . '</small>';
};
add_action('manage_woocommerce_page_wc-orders_custom_column', $ozpb_site_column, 10, 2);
add_action('manage_shop_order_posts_custom_column', $ozpb_site_column, 10, 2);
