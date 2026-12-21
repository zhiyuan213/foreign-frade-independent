<?php
defined('ABSPATH') || exit;
$catalog = oz_smoke_catalog();
$brand = oz_smoke_display_brand();
$cart_url = function_exists('wc_get_cart_url') ? wc_get_cart_url() : home_url('/cart/');
$count = (function_exists('WC') && WC()->cart) ? (int) WC()->cart->get_cart_contents_count() : 0;
$free_over = (float) ($catalog['freeShippingOver'] ?? 0);
$promo = $free_over <= 0
    ? 'Free delivery across Australia'
    : 'Free delivery over A$' . number_format($free_over, 0);
$home = home_url('/sk/');
?><!doctype html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo('charset'); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="icon" type="image/svg+xml" href="<?php echo esc_url(get_template_directory_uri() . '/assets/favicon.svg?ver=' . filemtime(get_template_directory() . '/assets/favicon.svg')); ?>">
<?php wp_head(); ?>
</head>
<body <?php body_class('oz-sk'); ?>>
<?php wp_body_open(); ?>
<a class="sk-skip" href="#content"><?php esc_html_e('Skip to content', 'ozkamagra'); ?></a>
<a class="sk-promo" href="<?php echo esc_url($home); ?>#goods"><?php echo esc_html($promo); ?></a>
<header class="sk-header">
<div class="sk-header-inner">
<a class="sk-logo" href="<?php echo esc_url($home); ?>">
<span class="sk-logo-mark" aria-hidden="true"></span>
<span class="sk-logo-text">
<span class="sk-logo-name"><?php echo esc_html($brand); ?></span>
<span class="sk-logo-tag"><?php esc_html_e('AU cigarettes & tobacco', 'ozkamagra'); ?></span>
</span>
</a>
<nav class="sk-nav" aria-label="<?php echo esc_attr__('Primary', 'ozkamagra'); ?>">
<a class="sk-nav-xlink" href="<?php echo esc_url(home_url('/')); ?>">Kamagra</a>
<a href="<?php echo esc_url($home); ?>" <?php echo oz_is_sk_page() ? 'aria-current="page"' : ''; ?>><?php esc_html_e('Home', 'ozkamagra'); ?></a>
<a href="<?php echo esc_url($home); ?>#goods"><?php esc_html_e('Shop', 'ozkamagra'); ?></a>
<details class="sk-more">
<summary><?php esc_html_e('More links', 'ozkamagra'); ?></summary>
<div class="sk-more-menu">
<a href="<?php echo esc_url($home); ?>#reviews"><?php esc_html_e('Customer reviews', 'ozkamagra'); ?></a>
<a href="<?php echo esc_url(home_url('/shipping/')); ?>"><?php esc_html_e('Delivery & payment', 'ozkamagra'); ?></a>
<a href="<?php echo esc_url($home); ?>#story"><?php esc_html_e('About us', 'ozkamagra'); ?></a>
<a href="<?php echo esc_url(home_url('/contact/')); ?>"><?php esc_html_e('Contact', 'ozkamagra'); ?></a>
</div>
</details>
</nav>
<div class="sk-tools">
<form class="sk-search" action="<?php echo esc_url($home); ?>#goods" method="get" role="search" onsubmit="return false;">
<label class="screen-reader-text" for="sk-product-search"><?php esc_html_e('Search', 'ozkamagra'); ?></label>
<input type="search" id="sk-product-search" name="q" placeholder="<?php echo esc_attr__('Search', 'ozkamagra'); ?>" autocomplete="off">
<button type="button" class="sk-search-btn" id="sk-search-btn"><?php esc_html_e('Search', 'ozkamagra'); ?></button>
</form>
<a class="sk-cart" href="<?php echo esc_url($cart_url); ?>" aria-label="<?php echo esc_attr__('Cart', 'ozkamagra'); ?>">
<span class="sk-cart-label"><?php esc_html_e('Cart', 'ozkamagra'); ?></span>
<?php if ($count) : ?><span class="sk-cart-count"><?php echo esc_html((string) $count); ?></span><?php endif; ?>
</a>
</div>
</div>
</header>
