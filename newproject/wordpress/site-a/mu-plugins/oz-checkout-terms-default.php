<?php
/**
 * Plugin Name: OZ Checkout Terms Default Checked
 * Description: Pre-check WooCommerce classic checkout terms checkbox.
 */

defined('ABSPATH') || exit;

add_filter('woocommerce_terms_is_checked_default', '__return_true');
