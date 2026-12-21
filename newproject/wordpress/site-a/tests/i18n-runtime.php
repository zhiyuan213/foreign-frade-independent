<?php
$_SERVER['HTTP_HOST']='a';require '/var/www/html/wp-load.php';
if(!defined('OZPB_TEST_MODE'))exit(1);
add_filter('template',static fn()=> 'ozkamagra');
add_filter('stylesheet',static fn()=> 'ozkamagra');
require '/var/www/html/wp-content/themes/ozkamagra/functions.php';
switch_to_locale('en_US');load_theme_textdomain('ozkamagra',get_template_directory().'/languages');
if(!WC()->cart)wc_load_cart();
WC()->cart->empty_cart();
function verifyEnglish($name,$html){
 $plain=html_entity_decode(strip_tags($html));
 if(preg_match('/\p{Han}/u',$plain))throw new RuntimeException('Chinese in '.$name);
 if(strlen(trim($plain))<5)throw new RuntimeException('Empty '.$name);
 echo 'PASS '.$name.' English rendering'.PHP_EOL;
}
$product=new WC_Product_Simple();$product->set_name('Internationalisation test');$product->set_regular_price('5');$product->set_status('publish');$product->set_virtual(true);$product->save();$order=null;$userId=0;
try{
 verifyEnglish('empty cart',do_shortcode('[woocommerce_cart]'));
 WC()->cart->add_to_cart($product->get_id(),2);WC()->cart->calculate_totals();
 verifyEnglish('populated cart',do_shortcode('[woocommerce_cart]'));
 ob_start();do_action('woocommerce_before_checkout_form',WC()->checkout());$summary=ob_get_clean();verifyEnglish('checkout summary',$summary);
 if(!str_contains($summary,'2 items')||!str_contains($summary,'View cart'))throw new RuntimeException('Summary regression');
 verifyEnglish('checkout form',do_shortcode('[woocommerce_checkout]'));
 verifyEnglish('customer account',do_shortcode('[woocommerce_my_account]'));
 $userId=wp_create_user('i18n-test-'.bin2hex(random_bytes(5)),wp_generate_password(32),'i18n-'.bin2hex(random_bytes(5)).'@example.test');
 if(is_wp_error($userId))throw new RuntimeException('Could not create test customer');
 wp_set_current_user($userId);
 verifyEnglish('account dashboard',do_shortcode('[woocommerce_my_account]'));
 foreach(['orders','edit-address','edit-account'] as $endpoint){
  $GLOBALS['wp']->query_vars[$endpoint]='';
  verifyEnglish('account '.$endpoint,do_shortcode('[woocommerce_my_account]'));
  unset($GLOBALS['wp']->query_vars[$endpoint]);
 }
 wp_set_current_user(0);
 $order=wc_create_order();$order->add_product($product,1);$order->calculate_totals();
 ob_start();woocommerce_order_details_table($order->get_id());$details=ob_get_clean();verifyEnglish('order details',$details);
 if(!load_textdomain('ozkamagra',get_template_directory().'/languages/zh_CN.mo','zh_CN'))throw new RuntimeException('Cannot load Chinese catalog');
 if(__('View cart','ozkamagra')!=='查看购物车')throw new RuntimeException('Chinese catalog not used');
 if(_n('%d item','%d items',2,'ozkamagra')!=='%d 件商品')throw new RuntimeException('Chinese plurals incorrect');
 echo 'PASS real WordPress gettext and plural translations'.PHP_EOL;
}finally{WC()->cart->empty_cart();if($order)$order->delete(true);$product->delete(true);wp_set_current_user(0);if($userId && !is_wp_error($userId)){require_once ABSPATH.'wp-admin/includes/user.php';wp_delete_user($userId);}restore_previous_locale();}
