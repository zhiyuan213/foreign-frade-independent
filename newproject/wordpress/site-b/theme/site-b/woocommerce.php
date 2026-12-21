<?php defined('ABSPATH') || exit; get_header(); ?>
<main id="main" class="commerce-main <?php echo is_shop()?'shop-main':''; ?>">
<?php if (is_shop()) : ?>
<section class="shop-intro"><span class="eyebrow">JELLY BAG / THE COLLECTION</span><h1>Find your<br><em>favourite.</em></h1><p>Explore playful jelly bags and more distinctive styles for every day.</p><p class="currency-note">All prices in Australian dollars (AUD).</p></section>
<?php $featured=ah_collection(); if ($featured): ?>
<section class="shop-featured"><div class="shop-featured-heading"><div><span class="eyebrow">A LITTLE COLOUR, A LOT OF CHARACTER</span><h2>New jelly arrivals</h2></div><a href="<?php echo esc_url(home_url('/#collection')); ?>">Explore the collection ↗</a></div><div class="shop-featured-grid">
<?php foreach ($featured as $item): ?><article><a href="<?php echo esc_url($item['url']); ?>"><img src="<?php echo esc_url($item['image']); ?>" alt="<?php echo esc_attr($item['name']); ?>" loading="lazy"><h3><?php echo esc_html($item['name']); ?></h3></a><span><?php echo wp_kses_post($item['priceHtml']); ?></span></article><?php endforeach; ?>
</div></section><?php endif; ?>
<div class="shop-all-heading"><span class="eyebrow">EXPLORE MORE</span><h2>All bags</h2></div>
<?php ah_category_navigation(); ?>
<?php if (woocommerce_product_loop()) : ?>
<div class="shop-toolbar"><?php woocommerce_result_count(); woocommerce_catalog_ordering(); ?></div>
<?php woocommerce_product_loop_start(); while (have_posts()) : the_post(); wc_get_template_part('content','product'); endwhile; woocommerce_product_loop_end(); woocommerce_pagination(); ?>
<?php else : do_action('woocommerce_no_products_found'); endif; ?>
<?php else : woocommerce_content(); endif; ?></main>
<?php get_footer(); ?>
