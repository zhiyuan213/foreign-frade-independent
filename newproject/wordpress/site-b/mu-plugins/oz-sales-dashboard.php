<?php
/** Plugin Name: Jelly Bag 店铺经营总览
 * Description: B1 本站订单销售、昨日同期比较与第一方访客转化总览。
 * Version: 1.0.0
 */
namespace OzStore\SalesDashboard;
defined('ABSPATH') || exit;
require_once __DIR__.'/oz-sales-dashboard/domain.php';
require_once __DIR__.'/oz-sales-dashboard/data.php';
require_once __DIR__.'/oz-sales-dashboard/view.php';
add_action('wp_dashboard_setup',static function(){
    if(!current_user_can('manage_woocommerce')||!function_exists('WC'))return;
    global $wp_meta_boxes;
    $wp_meta_boxes['dashboard']=[];
    remove_action('welcome_panel','wp_welcome_panel');
    wp_add_dashboard_widget('oz_sales_dashboard','店铺经营总览',__NAMESPACE__.'\\render');
},999);
add_action('admin_head-index.php', static function () {
    if (!current_user_can('manage_woocommerce') || !function_exists('WC')) return;
    echo '<style id="oz-sales-dashboard-css">';
    readfile(__DIR__.'/oz-sales-dashboard/dashboard.css');
    echo '</style>';
});

// Keep Matomo reporting routes and tracking intact; navigation is consolidated in the store dashboard.
add_action('admin_menu', static function () {
    remove_menu_page('matomo');
}, 9999);

add_action('admin_enqueue_scripts',static function($hook){
    if($hook!=='index.php'||!current_user_can('manage_woocommerce'))return;
    $file=__DIR__.'/oz-sales-dashboard/live.js';
    wp_enqueue_script('oz-sales-live',plugins_url('oz-sales-dashboard/live.js',__FILE__),[],filemtime($file),true);
    wp_localize_script('oz-sales-live','OZSalesLive',['url'=>admin_url('admin-ajax.php'),'nonce'=>wp_create_nonce('oz_sales_live')]);
});
add_action('wp_ajax_oz_sales_live_visitors',static function(){
    if(!current_user_can('manage_woocommerce')||!check_ajax_referer('oz_sales_live','nonce',false))wp_send_json_error(['message'=>'无权访问或会话已过期。'],403);
    nocache_headers();
    try{wp_send_json_success(live_visitors());}
    catch(\Throwable $e){wp_send_json_error(['message'=>'实时访客数据暂时不可用。'],503);}
});

add_action('admin_menu',static function(){
    if(!current_user_can('manage_woocommerce'))return;
    global $menu,$submenu;
    foreach($menu as &$item){if(($item[2]??'')==='index.php'){$item[0]='店铺经营总览';$item[3]='店铺经营总览';break;}}unset($item);
    unset($submenu['index.php']);
},10000);
add_filter('gettext',static function($translated,$original,$domain){
    global $pagenow;
    if($domain==='default'&&$original==='Dashboard'&&$pagenow==='index.php'&&is_admin()&&current_user_can('manage_woocommerce'))return '店铺经营总览';
    return $translated;
},10,3);
