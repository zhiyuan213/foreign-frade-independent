<?php
/**
 * Product template: smoke SKUs use OZKAMA / SparkSmoke-style PDP;
 * other products keep the OZKAMA commerce shell.
 */
defined('ABSPATH') || exit;

if (!oz_is_smoke_product()) {
    get_header();
    echo '<main id="content" class="container commerce-content">';
    woocommerce_content();
    echo '</main>';
    get_footer();
    return;
}

get_template_part('template-parts/sk', 'shell-open');

while (have_posts()) :
    the_post();
    $product = function_exists('wc_get_product') ? wc_get_product(get_the_ID()) : null;
    if (!$product instanceof WC_Product) {
        continue;
    }

    $main_id = (int) $product->get_image_id();
    $gallery_ids = array_map('intval', (array) $product->get_gallery_image_ids());
    $image_ids = array_values(array_unique(array_filter(array_merge($main_id ? array($main_id) : array(), $gallery_ids))));
    $has_gallery = count($image_ids) > 1;
    $add_url = $product->add_to_cart_url();
    $checkout_url = function_exists('wc_get_checkout_url') ? wc_get_checkout_url() : home_url('/checkout/');
    $price = (float) $product->get_price();
    $price_html = $product->get_price_html();
    $currency = function_exists('get_woocommerce_currency_symbol') ? get_woocommerce_currency_symbol() : '$';
    $min = max(1, (int) $product->get_min_purchase_quantity());
    $max = (int) $product->get_max_purchase_quantity();
    if ($max < 1) {
        $max = 99;
    }
    $terms = get_the_terms($product->get_id(), 'product_cat');
    $crumb_cat = '';
    $crumb_slug = '';
    if (is_array($terms)) {
        foreach ($terms as $term) {
            if ($term instanceof WP_Term && $term->slug !== 'smoke') {
                $crumb_cat = $term->name;
                $crumb_slug = $term->slug;
                break;
            }
        }
    }

    $packs_per_carton = 10;
    $bundles = array(
        array('qty' => 1, 'label' => '1 Carton', 'packs' => 10, 'save' => 0, 'note' => 'Current single-price rate', 'badge' => ''),
        array('qty' => 2, 'label' => '2 Cartons', 'packs' => 20, 'save' => 3, 'note' => 'Free AU delivery', 'badge' => ''),
        array('qty' => 3, 'label' => '3 Cartons', 'packs' => 30, 'save' => 5, 'note' => 'Free AU delivery', 'badge' => ''),
        array('qty' => 5, 'label' => '5 Cartons', 'packs' => 50, 'save' => 7, 'note' => 'Free AU delivery', 'badge' => 'Best value'),
    );

    $related = new WP_Query(array(
        'post_type' => 'product',
        'post_status' => 'publish',
        'posts_per_page' => 4,
        'post__not_in' => array($product->get_id()),
        'orderby' => 'rand',
        'tax_query' => array(
            array(
                'taxonomy' => 'product_cat',
                'field' => 'slug',
                'terms' => array('smoke'),
            ),
        ),
    ));
    ?>
<main id="content" class="sk-main sk-pdp">
<nav class="sk-breadcrumb sk-wrap" aria-label="<?php echo esc_attr__('Breadcrumb', 'ozkamagra'); ?>">
<a href="<?php echo esc_url(home_url('/sk/')); ?>"><?php esc_html_e('Home', 'ozkamagra'); ?></a>
<span>/</span>
<?php if ($crumb_cat) : ?>
<span><?php echo esc_html($crumb_cat); ?></span>
<span>/</span>
<?php endif; ?>
<span aria-current="page"><?php echo esc_html($product->get_name()); ?></span>
</nav>

<article class="sk-wrap sk-pdp-layout" data-sk-pdp
  data-unit-price="<?php echo esc_attr((string) $price); ?>"
  data-currency="<?php echo esc_attr($currency); ?>">
  <div class="sk-pdp-gallery" data-gallery>
    <div class="sk-pdp-stage">
      <?php if (!empty($image_ids)) : ?>
        <?php echo wp_get_attachment_image($image_ids[0], 'large', false, array(
            'class' => 'sk-pdp-main',
            'data-gallery-main' => '1',
            'alt' => esc_attr($product->get_name()),
        )); ?>
      <?php else : ?>
        <?php echo $product->get_image('large', array('class' => 'sk-pdp-main', 'data-gallery-main' => '1')); ?>
      <?php endif; ?>
      <button class="sk-pdp-nav prev" type="button" data-gallery-prev aria-label="<?php echo esc_attr__('Previous image', 'ozkamagra'); ?>"<?php echo $has_gallery ? '' : ' hidden'; ?>><?php esc_html_e('‹', 'ozkamagra'); ?></button>
      <button class="sk-pdp-nav next" type="button" data-gallery-next aria-label="<?php echo esc_attr__('Next image', 'ozkamagra'); ?>"<?php echo $has_gallery ? '' : ' hidden'; ?>><?php esc_html_e('›', 'ozkamagra'); ?></button>
    </div>
    <div class="sk-pdp-thumbs" data-gallery-thumbs<?php echo $has_gallery ? '' : ' hidden'; ?>>
      <?php foreach ($image_ids as $index => $image_id) : ?>
        <button
          class="sk-pdp-thumb<?php echo $index === 0 ? ' is-active' : ''; ?>"
          type="button"
          data-gallery-thumb
          data-full="<?php echo esc_url((string) wp_get_attachment_image_url($image_id, 'large')); ?>"
          aria-label="<?php echo esc_attr(sprintf('View image %d', $index + 1)); ?>"
          aria-pressed="<?php echo $index === 0 ? 'true' : 'false'; ?>"
        >
          <?php echo wp_get_attachment_image($image_id, 'thumbnail'); ?>
        </button>
      <?php endforeach; ?>
    </div>
  </div>

  <div class="sk-pdp-summary">
    <h1><?php the_title(); ?></h1>
    <div class="sk-pdp-short"><?php echo wp_kses_post(wpautop($product->get_short_description())); ?></div>
    <p class="sk-pdp-price" data-pdp-price><?php echo wp_kses_post($price_html); ?></p>
    <p class="sk-pdp-stock<?php echo $product->is_in_stock() ? ' is-in' : ''; ?>">
      <?php echo $product->is_in_stock() ? 'In stock — ready for Australian tracked delivery' : 'Currently unavailable'; ?>
    </p>

    <?php if ($product->is_purchasable() && $product->is_in_stock()) : ?>
    <section class="sk-pdp-bundles" aria-label="<?php echo esc_attr__('Choose a bundle', 'ozkamagra'); ?>">
      <h3><?php esc_html_e('Choose your carton bundle', 'ozkamagra'); ?></h3>
      <p class="sk-pdp-bundles-note"><?php esc_html_e('Multi-buy prices based on the current single-carton price.', 'ozkamagra'); ?></p>
      <div class="sk-bundle-grid" data-bundle-grid role="radiogroup" aria-label="<?php echo esc_attr__('Carton bundles', 'ozkamagra'); ?>">
        <?php foreach ($bundles as $i => $bundle) :
            $unit = $price * (1 - ($bundle['save'] / 100));
            $total = $unit * $bundle['qty'];
            $save_amt = ($price * $bundle['qty']) - $total;
            $selected = $i === 0;
            ?>
        <button
          type="button"
          class="sk-bundle<?php echo $selected ? ' is-selected' : ''; ?><?php echo $bundle['badge'] ? ' is-best' : ''; ?>"
          role="radio"
          aria-checked="<?php echo $selected ? 'true' : 'false'; ?>"
          data-bundle
          data-qty="<?php echo esc_attr((string) $bundle['qty']); ?>"
          data-save="<?php echo esc_attr((string) $bundle['save']); ?>"
          data-total="<?php echo esc_attr(number_format($total, 2, '.', '')); ?>"
        >
          <?php if ($bundle['badge']) : ?><span class="sk-bundle-badge"><?php echo esc_html($bundle['badge']); ?></span><?php endif; ?>
          <?php if ($selected) : ?><span class="sk-bundle-selected"><?php esc_html_e('Selected', 'ozkamagra'); ?></span><?php endif; ?>
          <strong class="sk-bundle-label"><?php echo esc_html($bundle['label']); ?></strong>
          <span class="sk-bundle-packs"><?php echo esc_html((string) $bundle['packs']); ?> packs</span>
          <span class="sk-bundle-price"><?php echo esc_html($currency . number_format($total, 2)); ?></span>
          <span class="sk-bundle-meta">
            <?php
            if ($bundle['save'] > 0) {
                echo esc_html(sprintf('Save %d%% (%s%.2f) · %s', $bundle['save'], $currency, $save_amt, $bundle['note']));
            } else {
                echo esc_html($bundle['note']);
            }
            ?>
          </span>
        </button>
        <?php endforeach; ?>
      </div>
    </section>

    <form class="sk-pdp-cart" method="post" enctype="multipart/form-data" action="<?php echo esc_url($add_url); ?>" data-pdp-form>
      <div class="sk-qty" data-qty>
        <button type="button" data-qty-minus aria-label="<?php echo esc_attr__('Decrease quantity', 'ozkamagra'); ?>">−</button>
        <input
          type="number"
          class="qty"
          name="quantity"
          value="<?php echo esc_attr((string) $min); ?>"
          min="<?php echo esc_attr((string) $min); ?>"
          max="<?php echo esc_attr((string) $max); ?>"
          step="1"
          inputmode="numeric"
          aria-label="<?php echo esc_attr__('Quantity', 'ozkamagra'); ?>"
          data-qty-input
        >
        <button type="button" data-qty-plus aria-label="<?php echo esc_attr__('Increase quantity', 'ozkamagra'); ?>">+</button>
      </div>
      <div class="sk-pdp-actions">
        <button type="submit" name="add-to-cart" value="<?php echo esc_attr((string) $product->get_id()); ?>" class="sk-cta sk-pdp-add sk-pdp-add-ghost">
          <?php esc_html_e('Add to basket', 'ozkamagra'); ?>
        </button>
        <button type="submit" name="add-to-cart" value="<?php echo esc_attr((string) $product->get_id()); ?>" class="sk-cta sk-pdp-add" formaction="<?php echo esc_url(add_query_arg('sk_buy_now', '1', $add_url)); ?>">
          <?php esc_html_e('Buy now', 'ozkamagra'); ?>
        </button>
      </div>
    </form>
    <?php endif; ?>

    <section class="sk-pdp-confidence" aria-label="<?php echo esc_attr__('Order information', 'ozkamagra'); ?>">
      <h3 class="screen-reader-text"><?php esc_html_e('Order with confidence', 'ozkamagra'); ?></h3>
      <ul class="sk-pdp-confidence-grid">
        <li><strong><?php esc_html_e('AU tracked delivery', 'ozkamagra'); ?></strong><span><?php esc_html_e('Typically 2–5 working days after dispatch.', 'ozkamagra'); ?></span></li>
        <li><strong><?php esc_html_e('Free delivery', 'ozkamagra'); ?></strong><span><?php esc_html_e('Free tracked delivery across Australia.', 'ozkamagra'); ?></span></li>
        <li><strong><?php esc_html_e('Secure payment', 'ozkamagra'); ?></strong><span><?php esc_html_e('Wise · Bank · PayPal · USDT at checkout.', 'ozkamagra'); ?></span></li>
        <li><strong><?php esc_html_e('Discreet packaging', 'ozkamagra'); ?></strong><span><?php esc_html_e('Plain outer carton — no product names outside.', 'ozkamagra'); ?></span></li>
      </ul>
      <p class="sk-pdp-safe"><?php esc_html_e('Guaranteed safe checkout', 'ozkamagra'); ?></p>
    </section>

    <a class="sk-pdp-trustpilot" href="<?php echo esc_url(home_url('/sk/#reviews')); ?>">
      <span class="sk-pdp-stars" aria-hidden="true">★★★★☆</span>
      <span class="sk-pdp-trust-body">
        <strong><?php esc_html_e('4.2 out of 5', 'ozkamagra'); ?></strong>
        <span><?php esc_html_e('Independent customer feedback', 'ozkamagra'); ?></span>
      </span>
      <span class="sk-pdp-trust-cta"><?php esc_html_e('Read reviews →', 'ozkamagra'); ?></span>
    </a>

  </div>
</article>

<section class="sk-wrap sk-pdp-detail" aria-label="<?php echo esc_attr__('Product information', 'ozkamagra'); ?>">
    <details class="sk-pdp-accordion" open>
      <summary><?php esc_html_e('Detail', 'ozkamagra'); ?></summary>
      <div class="sk-pdp-accordion-body">
        <h2><?php echo esc_html($product->get_name()); ?> product information</h2>
        <?php
        $content = get_the_content();
        if (trim(wp_strip_all_tags((string) $content)) !== '') {
            echo wp_kses_post(apply_filters('the_content', $content));
        } else {
            echo '<p>' . esc_html(sprintf(
                'This is the %s listing. Use the gallery and carton selector on this page as the final reference before checkout.',
                $product->get_name()
            )) . '</p>';
        }
        ?>
        <h3><?php esc_html_e('Pack and carton format', 'ozkamagra'); ?></h3>
        <p><?php esc_html_e('Sold as listed cartons. Multi-carton quantities are shown in the bundle selector and should be checked before checkout. Prices are in AUD and include applicable taxes.', 'ozkamagra'); ?></p>
        <h3><?php esc_html_e('Delivery and order support', 'ozkamagra'); ?></h3>
        <p><?php esc_html_e('Tracked Australian delivery and payment options are listed in the', 'ozkamagra'); ?> <a href="<?php echo esc_url(home_url('/shipping/')); ?>"><?php esc_html_e('shipping policy', 'ozkamagra'); ?></a> <?php esc_html_e('and at checkout. Adults 18+ only. Smoking harms your health.', 'ozkamagra'); ?></p>
        <h3><?php esc_html_e('Frequently asked questions', 'ozkamagra'); ?></h3>
        <h4><?php esc_html_e('How many packs are in one carton?', 'ozkamagra'); ?></h4>
        <p><?php esc_html_e('One carton is listed as', 'ozkamagra'); ?> <?php echo esc_html((string) $packs_per_carton); ?> packs unless the product title or gallery states otherwise.</p>
        <h4><?php esc_html_e('Where can I confirm the version before ordering?', 'ozkamagra'); ?></h4>
        <p><?php esc_html_e('Check the product title, main image and selected carton quantity on this page before checkout.', 'ozkamagra'); ?></p>
      </div>
    </details>
</section>

<?php get_template_part('template-parts/sk', 'dispatches'); ?>

<?php if ($related->have_posts()) : ?>
<section class="sk-wrap sk-pdp-related" aria-label="<?php echo esc_attr__('More from this store', 'ozkamagra'); ?>">
  <div class="sk-pdp-related-head">
    <h2><?php esc_html_e('Continue shopping', 'ozkamagra'); ?></h2>
    <a class="sk-view-all" href="<?php echo esc_url(home_url('/sk/#goods')); ?>"><?php esc_html_e('View all', 'ozkamagra'); ?></a>
  </div>
  <div class="sk-grid">
    <?php
    while ($related->have_posts()) :
        $related->the_post();
        $rel = wc_get_product(get_the_ID());
        if (!$rel) {
            continue;
        }
        ?>
    <a class="sk-card" href="<?php echo esc_url(get_permalink()); ?>" data-name="<?php echo esc_attr($rel->get_name()); ?>">
      <span class="sk-card-media"><?php echo $rel->get_image('woocommerce_single', array('loading' => 'lazy')); ?></span>
      <span class="sk-card-body">
        <span class="sk-card-title"><?php echo esc_html($rel->get_name()); ?></span>
        <span class="sk-card-price"><?php echo wp_kses_post($rel->get_price_html()); ?></span>
      </span>
    </a>
    <?php endwhile;
    wp_reset_postdata(); ?>
  </div>
</section>
<?php else : ?>
<section class="sk-wrap sk-pdp-more" aria-label="<?php echo esc_attr__('More from this store', 'ozkamagra'); ?>">
  <h2><?php esc_html_e('Continue shopping', 'ozkamagra'); ?></h2>
  <p><a class="sk-cta" href="<?php echo esc_url(home_url('/sk/#goods')); ?>"><?php esc_html_e('Back to Best Sellers', 'ozkamagra'); ?></a></p>
</section>
<?php endif; ?>
</main>
<?php
endwhile;

get_template_part('template-parts/sk', 'shell-close');
