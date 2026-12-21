<?php
/** Public theme strings use the current WordPress locale and English source text. */
defined('ABSPATH') || exit;
add_action('after_setup_theme', static function () {
    load_theme_textdomain('ozkamagra', get_template_directory() . '/languages');
});
function oz_frontend_messages(): array {
    return [
        'This field' => __('This field', 'ozkamagra'),
        'Please read and accept the terms and conditions before placing your order.' => __('Please read and accept the terms and conditions before placing your order.', 'ozkamagra'),
        '%s: please complete this required field.' => __('%s: please complete this required field.', 'ozkamagra'),
        '%s: please check the information entered.' => __('%s: please check the information entered.', 'ozkamagra'),
        'Selected order' => __('Selected order', 'ozkamagra'),
        'Order total' => __('Order total', 'ozkamagra'),
        'Buy now' => __('Buy now', 'ozkamagra'),
        'Please wait…' => __('Please wait…', 'ozkamagra'),
        'Selected' => __('Selected', 'ozkamagra'),
        'Quantity must be between 1 and 20.' => __('Quantity must be between 1 and 20.', 'ozkamagra'),
        'Unable to read your cart. Please refresh and try again.' => __('Unable to read your cart. Please refresh and try again.', 'ozkamagra'),
        'Could not update your cart. Please try again.' => __('Could not update your cart. Please try again.', 'ozkamagra'),
        'Please try again.' => __('Please try again.', 'ozkamagra'),
        'Open cart' => __('Open cart', 'ozkamagra'),
        'Available payment methods' => __('Available payment methods', 'ozkamagra'),
        'Online payments are not available yet. Please contact our team.' => __('Online payments are not available yet. Please contact our team.', 'ozkamagra'),
        'Quantity' => __('Quantity', 'ozkamagra'),
        'Decrease quantity' => __('Decrease quantity', 'ozkamagra'),
        'Increase quantity' => __('Increase quantity', 'ozkamagra'),
        'Add to cart · %s' => __('Add to cart · %s', 'ozkamagra'),
        'Shopping cart' => __('Shopping cart', 'ozkamagra'),
        'Your cart' => __('Your cart', 'ozkamagra'),
        'Close cart' => __('Close cart', 'ozkamagra'),
        'Your cart is empty. Add a pack to get started.' => __('Your cart is empty. Add a pack to get started.', 'ozkamagra'),
        'Remove' => __('Remove', 'ozkamagra'),
        'Online payments are not yet available. Your cart is saved for this browser.' => __('Online payments are not yet available. Your cart is saved for this browser.', 'ozkamagra'),
        'View cart · ' => __('View cart · ', 'ozkamagra'),
        'Added to cart' => __('Added to cart', 'ozkamagra'),
        'Checkout' => __('Checkout', 'ozkamagra'),
        'Subtotal' => __('Subtotal', 'ozkamagra'),
        'Continue shopping' => __('Continue shopping', 'ozkamagra'),
    ];
}
// The legacy React bundle and plain scripts share server-translated strings.
add_action('wp_head', static function () {
    $messages = wp_json_encode(oz_frontend_messages(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    echo '<script id="oz-i18n">window.OZ_I18N=' . $messages . ';window.ozTranslate=function(s){return Object.prototype.hasOwnProperty.call(window.OZ_I18N,s)?window.OZ_I18N[s]:s;};</script>';
}, 1);
