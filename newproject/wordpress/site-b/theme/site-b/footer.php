<?php defined('ABSPATH') || exit; ?>
<footer class="store-footer">
  <div class="store-footer-grid">
    <div class="footer-brand">
      <a class="brand" href="<?php echo esc_url(home_url('/')); ?>">
        <img class="brand-logo" src="<?php echo esc_url(get_template_directory_uri().'/assets/jelly-bag-logo-transparent.png'); ?>" alt="<?php echo esc_attr(ah_site_brand()); ?>" width="168" height="115">
        <span class="visually-hidden"><?php bloginfo('name'); ?></span>
        <small><?php echo esc_html(trim((string) ah_site_config('tagline', get_bloginfo('description')))); ?></small>
      </a>
      <p><?php echo esc_html(trim((string) ah_site_config('tagline', get_bloginfo('description')))); ?></p>
      <span class="eyebrow"><?php esc_html_e('ONLINE STORE / AUD', 'alder-hide'); ?></span>
    </div>
    <?php foreach (ah_footer_groups() as $title => $links) : ?>
      <nav aria-label="<?php echo esc_attr($title); ?>">
        <h3><?php echo esc_html($title); ?></h3>
        <?php foreach ($links as $label => $url) : ?>
          <a href="<?php echo esc_url($url); ?>"><?php echo esc_html($label); ?></a>
        <?php endforeach; ?>
        <?php if ($title === 'Connect') : ?>
          <?php echo ah_company_contact_html(); ?>
          <?php if ($email = ah_contact_email()) : ?>
            <a href="<?php echo esc_url('mailto:' . $email); ?>"><?php echo esc_html($email); ?></a>
          <?php endif; ?>
        <?php endif; ?>
      </nav>
    <?php endforeach; ?>
  </div>
  <div class="footer-bottom">
    <span>© <?php echo esc_html(wp_date('Y') . ' ' . html_entity_decode(get_bloginfo('name'), ENT_QUOTES, 'UTF-8')); ?></span>
    <nav aria-label="<?php esc_attr_e('Policies', 'alder-hide'); ?>">
      <a href="<?php echo esc_url(home_url('/privacy-policy/')); ?>"><?php esc_html_e('Privacy policy', 'alder-hide'); ?></a> ·
      <a href="<?php echo esc_url(home_url('/terms/')); ?>"><?php esc_html_e('Terms & Conditions', 'alder-hide'); ?></a> ·
      <a href="<?php echo esc_url(home_url('/shipping/')); ?>"><?php esc_html_e('Shipping policy', 'alder-hide'); ?></a> ·
      <a href="<?php echo esc_url(home_url('/returns/')); ?>"><?php esc_html_e('Returns', 'alder-hide'); ?></a>
    </nav>
    <span><?php esc_html_e('Prices in AUD', 'alder-hide'); ?></span>
  </div>
</footer>
