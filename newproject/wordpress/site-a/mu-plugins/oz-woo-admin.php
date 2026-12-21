<?php
/**
 * Plugin Name: OZKAMA WooCommerce 后台样式
 * Description: 为 WooCommerce 菜单内的原生页面和店铺工具提供统一布局。
 */
defined('ABSPATH') || exit;

function oz_enqueue_woo_admin_style($hook) {
    global $parent_file;
    $screen = get_current_screen();
    if (!$screen || !class_exists('WooCommerce')) {
        return;
    }

    // The classic order editor uses post.php rather than a WooCommerce submenu hook.
    $is_order_screen = $screen->post_type === 'shop_order';
    $is_legacy_coupon_link = $screen->post_type === 'shop_coupon' && isset($_GET['legacy_coupon_menu']);
    if ($parent_file !== 'woocommerce' &&
        !str_starts_with($hook, 'woocommerce_page_') &&
        $hook !== 'toplevel_page_woocommerce' && !$is_order_screen && !$is_legacy_coupon_link) {
        return;
    }

    $file = 'oz-woo-admin/admin.css';
    wp_enqueue_style('oz-woo-admin', plugins_url($file, __FILE__), array(), filemtime(__DIR__ . '/' . $file));
}
add_action('admin_enqueue_scripts', 'oz_enqueue_woo_admin_style', 100);
