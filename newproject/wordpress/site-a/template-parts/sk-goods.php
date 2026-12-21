<?php
defined('ABSPATH') || exit;
$tabs = array(
    'bestsellers' => array('num' => '01', 'label' => 'Best Sellers'),
    'cigarettes' => array('num' => '02', 'label' => 'Cigarettes'),
);
$preview = 8;
?>
<section class="sk-goods" id="goods" aria-label="<?php echo esc_attr__('Browse products', 'ozkamagra'); ?>">
<div class="sk-wrap">
<div class="sk-goods-head">
<div>
<p class="sk-eyebrow"><?php esc_html_e('The collection', 'ozkamagra'); ?></p>
<h2><?php esc_html_e('Shop the range', 'ozkamagra'); ?></h2>
<p class="sk-lede"><?php esc_html_e('Cartons and tobacco listed with clear AUD pricing, discreet packaging and tracked Australian delivery.', 'ozkamagra'); ?></p>
</div>
</div>
<div class="sk-tabs" role="tablist" aria-label="<?php echo esc_attr__('Product collections', 'ozkamagra'); ?>">
<?php $i = 0; foreach ($tabs as $key => $tab) : ?>
<button type="button" class="sk-tab<?php echo $i === 0 ? ' is-active' : ''; ?>" role="tab" data-sk-tab="<?php echo esc_attr($key); ?>" aria-selected="<?php echo $i === 0 ? 'true' : 'false'; ?>" id="sk-tab-<?php echo esc_attr($key); ?>">
<span class="sk-tab-num"><?php echo esc_html($tab['num']); ?></span>
<span class="sk-tab-label"><?php echo esc_html($tab['label']); ?></span>
</button>
<?php $i++; endforeach; ?>
</div>
<?php $i = 0; foreach ($tabs as $key => $tab) :
    $query = function_exists('oz_smoke_query') ? oz_smoke_query($key) : null;
    ?>
<div class="sk-panel<?php echo $i === 0 ? ' is-active' : ''; ?>" role="tabpanel" data-sk-panel="<?php echo esc_attr($key); ?>" aria-labelledby="sk-tab-<?php echo esc_attr($key); ?>" <?php echo $i === 0 ? '' : 'hidden'; ?>>
<div class="sk-grid" data-sk-grid>
<?php
$n = 0;
$extra = 0;
if ($query && $query->have_posts()) :
    while ($query->have_posts()) :
        $query->the_post();
        $product = function_exists('wc_get_product') ? wc_get_product(get_the_ID()) : null;
        if (!$product) {
            continue;
        }
        $name = $product->get_name();
        $n++;
        $hidden = $n > $preview;
        if ($hidden) {
            $extra++;
        }
        ?>
<a class="sk-card<?php echo $hidden ? ' is-extra' : ''; ?>" href="<?php echo esc_url(get_permalink()); ?>" data-name="<?php echo esc_attr($name); ?>"<?php echo $hidden ? ' hidden' : ''; ?>>
<span class="sk-card-media"><?php echo $product->get_image('woocommerce_single', array('loading' => 'lazy')); ?></span>
<span class="sk-card-body">
<span class="sk-card-title"><?php echo esc_html($name); ?></span>
<span class="sk-card-price"><?php echo wp_kses_post($product->get_price_html()); ?></span>
</span>
</a>
        <?php
    endwhile;
    wp_reset_postdata();
else :
    ?>
<p class="sk-empty"><?php esc_html_e('No products in this collection yet.', 'ozkamagra'); ?></p>
<?php endif; ?>
</div>
<?php if ($extra > 0) : ?>
<p class="sk-view-all-wrap">
<button type="button" class="sk-view-all" data-sk-view-all><?php esc_html_e('View all', 'ozkamagra'); ?></button>
</p>
<?php endif; ?>
</div>
<?php $i++; endforeach; ?>
</div>
</section>
