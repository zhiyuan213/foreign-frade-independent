<?php
defined('ABSPATH') || exit;
$brand = oz_smoke_display_brand();
$catalog = oz_smoke_catalog();
$collage = array();
foreach ((array) ($catalog['products'] ?? array()) as $item) {
    if (empty($item['images'][0])) {
        continue;
    }
    $rel = (string) $item['images'][0];
    $abs = get_template_directory() . '/' . ltrim($rel, '/');
    if (!is_readable($abs)) {
        continue;
    }
    $collage[] = array(
        'src' => trailingslashit(get_template_directory_uri()) . ltrim($rel, '/'),
        'alt' => (string) ($item['name'] ?? $brand),
    );
    if (count($collage) >= 4) {
        break;
    }
}
?>
<section class="sk-intro" aria-label="<?php echo esc_attr__('Store introduction', 'ozkamagra'); ?>">
<div class="sk-wrap sk-intro-inner">
<h1><?php esc_html_e('Australian Cigarettes', 'ozkamagra'); ?></h1>
<p><?php esc_html_e('Product information, secure checkout and tracked Australian delivery for adult customers.', 'ozkamagra'); ?></p>
</div>
</section>
<section class="sk-banner" aria-label="<?php echo esc_attr($brand); ?>">
<div class="sk-wrap sk-banner-inner">
<div class="sk-banner-copy">
<p class="sk-banner-kicker"><?php esc_html_e('Real stock · Local dispatch', 'ozkamagra'); ?></p>
<p class="sk-banner-brand"><?php echo esc_html($brand); ?></p>
<p class="sk-banner-lede"><?php esc_html_e('Cigarette cartons and tobacco, listed in AUD with discreet packaging and tracked delivery across Australia.', 'ozkamagra'); ?></p>
<ul class="sk-banner-points">
<li><?php esc_html_e('Tracked AU delivery', 'ozkamagra'); ?></li>
<li><?php esc_html_e('Free delivery nationwide', 'ozkamagra'); ?></li>
<li><?php esc_html_e('Wise · Bank · PayPal · USDT', 'ozkamagra'); ?></li>
<li><?php esc_html_e('Adults 18+ only', 'ozkamagra'); ?></li>
</ul>
<a class="sk-banner-shop" href="#goods"><?php esc_html_e('Browse the collection', 'ozkamagra'); ?></a>
</div>
<?php if ($collage) : ?>
<div class="sk-banner-collage" aria-hidden="true">
<?php foreach ($collage as $i => $shot) : ?>
<figure class="sk-banner-shot sk-banner-shot-<?php echo (int) ($i + 1); ?>">
<img src="<?php echo esc_url($shot['src']); ?>" alt="" loading="lazy" width="320" height="320">
</figure>
<?php endforeach; ?>
</div>
<?php endif; ?>
</div>
</section>
