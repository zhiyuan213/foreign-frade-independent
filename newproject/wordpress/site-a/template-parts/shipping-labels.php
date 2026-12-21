<?php
defined('ABSPATH') || exit;
$label_regions = array('Bundamba, QLD', 'Nambour, QLD', 'Russell Island, QLD', 'QLD 4575', 'Broken Hill, NSW', 'Leonora, WA', 'Fumina South, VIC', 'Fairy Meadow, NSW', 'Wagin, WA');
?>
<section id="shipping-labels" class="oz-label-gallery" aria-labelledby="oz-label-title" hidden>
 <div class="container">
  <div class="oz-label-heading"><div><span class="eyebrow"><?php esc_html_e('EXPRESS POST', 'ozkamagra'); ?></span><h2 id="oz-label-title"><?php esc_html_e('Shipping label gallery', 'ozkamagra'); ?></h2></div><p><?php esc_html_e('Personal details, parcel weights and surrounding products are obscured for privacy.', 'ozkamagra'); ?></p></div>
  <div class="oz-label-controls" aria-label="<?php echo esc_attr__('Browse shipping labels', 'ozkamagra'); ?>"><button type="button" class="oz-label-prev" aria-label="<?php echo esc_attr__('Previous shipping labels', 'ozkamagra'); ?>" aria-controls="oz-label-track" disabled>←</button><button type="button" class="oz-label-next" aria-label="<?php echo esc_attr__('Next shipping labels', 'ozkamagra'); ?>" aria-controls="oz-label-track">→</button></div>
  <div id="oz-label-track" class="oz-label-track" tabindex="0" aria-label="<?php echo esc_attr__('Shipping label photographs', 'ozkamagra'); ?>">
  <?php for ($i = 1; $i <= 9; $i++): $region = strtoupper(str_replace(',', '', $label_regions[$i - 1])); $src = get_template_directory_uri() . '/assets/shipping-labels/label-' . sprintf('%02d', $i) . '.jpg'; ?>
   <button class="oz-label-card" type="button" aria-label="<?php echo esc_attr('Enlarge shipping label: ' . $region); ?>" title="<?php echo esc_attr($region); ?>" data-label-number="<?php echo esc_attr($i); ?>">
    <img <?php echo ozio_static_attrs('shipping-labels/label-'.sprintf('%02d',$i).'.jpg','(max-width: 600px) 74vw, 224px'); ?> alt="<?php echo esc_attr('Express Post to ' . $region . ', with private information obscured'); ?>" width="900" height="900" loading="lazy" decoding="async">
    <span><?php echo esc_html($region); ?> <span aria-hidden="true">↗</span></span>
   </button>
  <?php endfor; ?>
  </div>
  <p class="oz-label-hint"><?php esc_html_e('Select a photo to enlarge. Use the arrows or swipe to browse more.', 'ozkamagra'); ?></p>
 </div>
</section>
<dialog class="oz-label-dialog" aria-label="<?php echo esc_attr__('Enlarged shipping label', 'ozkamagra'); ?>">
 <button class="oz-label-close" type="button" aria-label="<?php echo esc_attr__('Close enlarged image', 'ozkamagra'); ?>">×</button>
 <img alt="" width="900" height="900">
</dialog>
