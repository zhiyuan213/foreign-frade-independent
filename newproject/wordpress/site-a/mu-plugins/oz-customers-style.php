<?php
/** Plugin Name: OZKAMA 客户列表样式 */
defined('ABSPATH') || exit;

// WooCommerce changes reports client-side. The body class scopes the stylesheet
// to the customers report even when the user navigates there from another report.
add_action('admin_head-woocommerce_page_wc-admin', static function () {
    echo '<style id="oz-customers-style">';
    readfile(__DIR__ . '/oz-customers-style/customers.css');
    echo '</style>';
});
