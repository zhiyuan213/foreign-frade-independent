<?php
/**
 * Plugin Name: OZ WooCommerce Element Style
 * Description: Scoped Element-inspired appearance for store administration.
 * Version: 1.0.1
 */
namespace OzStore\AdminElement;
defined('ABSPATH') || exit;
function is_store_screen() {
    $screen = get_current_screen();
    if (!$screen) return false;
    return strpos($screen->id, 'woocommerce') !== false
        || in_array($screen->post_type, ['product', 'shop_order', 'shop_coupon'], true)
        || strpos((string) $screen->taxonomy, 'product_') === 0;
}
add_filter('admin_body_class', static function ($classes) {
    return $classes . (is_store_screen() ? ' oz-admin-element' : '');
});
add_action('admin_enqueue_scripts', static function () {
    if (!is_store_screen()) return;
    $file = __DIR__ . '/oz-admin-element/admin.css';
    wp_enqueue_style('oz-admin-element', plugins_url('oz-admin-element/admin.css', __FILE__), [], filemtime($file));
}, 999);

// Shared navigation must have its final colors before the body is painted,
// including mail settings and other non-WooCommerce admin destinations.
add_action('admin_head', static function () {
    $file = __DIR__ . '/oz-admin-element/navigation.css';
    if (is_readable($file)) {
        echo '<style id="oz-admin-navigation">' . file_get_contents($file) . '</style>';
    }
}, 0);
