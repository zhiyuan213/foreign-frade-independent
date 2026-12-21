<?php
defined('ABSPATH') || exit;

// WooCommerce refreshes payment and review independently as the address changes.
add_action('wp', static function () {
    if (!function_exists('is_checkout') || !is_checkout() || is_wc_endpoint_url()) {
        return;
    }
    add_action('woocommerce_checkout_before_customer_details', static function () {
        echo '<div class="oz-checkout-left">';
    }, 1);
    add_action('woocommerce_checkout_after_customer_details', static function () {
        echo '</div>';
    }, 100);
    remove_action('woocommerce_checkout_order_review', 'woocommerce_checkout_payment', 20);
    add_action('woocommerce_checkout_after_customer_details', 'woocommerce_checkout_payment', 20);
    add_action('woocommerce_checkout_order_review', 'oz_checkout_submit_panel', 20);
});
function oz_checkout_submit_panel() {
    get_template_part('template-parts/checkout-submit');
}
add_filter('woocommerce_update_order_review_fragments', static function ($fragments) {
    ob_start();
    oz_checkout_submit_panel();
    $fragments['.oz-checkout-submit'] = ob_get_clean();
    return $fragments;
});

add_filter('woocommerce_checkout_cart_item_quantity', static function ($html, $item, $key) {
    $product = $item['data'];
    $qty = (int) $item['quantity'];
    $max = $product->get_max_purchase_quantity();
    $controls = sprintf(
        '<span class="oz-quantity" data-key="%s"><button type="button" data-quantity="%d" aria-label="%s" %s>−</button><span>%d</span><button type="button" data-quantity="%d" aria-label="%s" %s>+</button></span>',
        esc_attr($key), $qty - 1, esc_attr__('Decrease quantity', 'woocommerce'), disabled($qty <= 1, true, false),
        $qty, $qty + 1, esc_attr__('Increase quantity', 'woocommerce'), disabled($max >= 0 && $qty >= $max, true, false)
    );
    $controls .= sprintf(
        '<a class="oz-remove-item" data-key="%s" href="%s" aria-label="%s">%s</a>',
        esc_attr($key), esc_url(wc_get_cart_remove_url($key)),
        esc_attr(sprintf(__('Remove %s from cart', 'woocommerce'), $product->get_name())),
        esc_html__('Remove', 'woocommerce')
    );
    return $product->get_image(array(52, 52), array('class' => 'oz-item-photo')) . $controls;
}, 10, 3);
add_action('woocommerce_review_order_before_cart_contents', static function () {
    echo '<tr class="oz-cart-heading"><th colspan="2">' . esc_html__('Total items in the shopping cart', 'ozkamagra') .
        '<span>' . (int) WC()->cart->get_cart_contents_count() . '</span></th></tr>';
});
add_action('woocommerce_review_order_after_cart_contents', static function () {
    if (wc_coupons_enabled()) {
        echo '<tr><td colspan="2"><div class="oz-discount"><input aria-label="Discount code" placeholder="Please enter the discount code" type="text"><button type="button">Apply</button></div></td></tr>';
    }
});
add_action('wp_enqueue_scripts', static function () {
    if (!function_exists('is_checkout') || !is_checkout() || is_wc_endpoint_url()) {
        return;
    }
    $file = '/assets/js/checkout-layout.js';
    wp_enqueue_script('oz-checkout-layout', get_template_directory_uri() . $file, array('wc-checkout'), filemtime(get_template_directory() . $file), true);
    wp_localize_script('oz-checkout-layout', 'ozCheckoutLayout', array(
        'cartPage' => wc_get_cart_url(), 'cart' => rest_url('wc/store/v1/cart/'), 'nonce' => wp_create_nonce('wc_store_api'),
    ));
});
