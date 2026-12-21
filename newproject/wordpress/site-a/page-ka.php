<?php
/** OZKAMA entry — React storefront. */
defined('ABSPATH') || exit;
get_header();
?>
<div id="root"><div class="container oz-loading"><h1><?php echo esc_html(strtoupper(get_bloginfo('name'))); ?></h1><p><?php esc_html_e('Loading our store…', 'ozkamagra'); ?></p><noscript><p><?php esc_html_e('Please enable JavaScript to browse our interactive homepage, or', 'ozkamagra'); ?> <a href="<?php echo esc_url(home_url('/shop/')); ?>"><?php esc_html_e('view our products', 'ozkamagra'); ?></a>.</p></noscript></div></div>
<?php get_footer(); ?>
