<?php
defined('ABSPATH') || exit;
$brand = oz_smoke_display_brand();
$sk_host = (string) wp_parse_url(home_url('/'), PHP_URL_HOST);
$wa = oz_sanitize_whatsapp_number(get_theme_mod('oz_whatsapp_number', ''));
$email = sanitize_email(get_theme_mod('oz_contact_email', get_option('admin_email')));
?>
<footer class="sk-footer">
<div class="sk-wrap sk-footer-grid">
<div>
<strong><?php echo esc_html($brand); ?></strong>
<p><?php esc_html_e('Australian online orders with tracked delivery, clear order updates and customer support. Adults 18+ only. Smoking harms your health.', 'ozkamagra'); ?></p>
</div>
<nav aria-label="<?php echo esc_attr__('Customer care', 'ozkamagra'); ?>">
<strong><?php esc_html_e('Customer care', 'ozkamagra'); ?></strong>
<a href="<?php echo esc_url(home_url('/track-your-order/')); ?>"><?php esc_html_e('Track Your Order', 'ozkamagra'); ?></a>
<a href="<?php echo esc_url(home_url('/shipping/')); ?>"><?php esc_html_e('Shipping policy', 'ozkamagra'); ?></a>
<a href="<?php echo esc_url(home_url('/returns/')); ?>"><?php esc_html_e('Return policy', 'ozkamagra'); ?></a>
<a href="<?php echo esc_url(home_url('/contact/')); ?>"><?php esc_html_e('Contact us', 'ozkamagra'); ?></a>
<?php if ($wa) : ?><a href="<?php echo esc_url('https://wa.me/' . $wa); ?>"><?php esc_html_e('WhatsApp', 'ozkamagra'); ?></a><?php endif; ?>
<?php if ($email) : ?><a href="<?php echo esc_url('mailto:' . $email); ?>"><?php esc_html_e('Email support', 'ozkamagra'); ?></a><?php endif; ?>
</nav>
<nav aria-label="<?php echo esc_attr__('About', 'ozkamagra'); ?>">
<strong><?php esc_html_e('About', 'ozkamagra'); ?></strong>
<a href="<?php echo esc_url(home_url('/sk/#story')); ?>"><?php esc_html_e('About us', 'ozkamagra'); ?></a>
<a href="<?php echo esc_url(home_url('/sk/#reviews')); ?>"><?php esc_html_e('Customer reviews', 'ozkamagra'); ?></a>
<a href="<?php echo esc_url(home_url('/sk/#goods')); ?>"><?php esc_html_e('Shop', 'ozkamagra'); ?></a>
<a href="<?php echo esc_url(home_url('/contact/')); ?>"><?php esc_html_e('FAQs', 'ozkamagra'); ?></a>
</nav>
<nav aria-label="<?php echo esc_attr__('Legal', 'ozkamagra'); ?>">
<strong><?php esc_html_e('Legal & policies', 'ozkamagra'); ?></strong>
<a href="<?php echo esc_url(home_url('/privacy-policy/')); ?>"><?php esc_html_e('Privacy policy', 'ozkamagra'); ?></a>
<a href="<?php echo esc_url(home_url('/terms/')); ?>"><?php esc_html_e('Terms of service', 'ozkamagra'); ?></a>
<a href="<?php echo esc_url(home_url('/terms/')); ?>"><?php esc_html_e('Age & legal notice', 'ozkamagra'); ?></a>
</nav>
<div class="sk-footer-subscribe">
<strong><?php esc_html_e('Subscribe to store updates', 'ozkamagra'); ?></strong>
<p><?php esc_html_e('Get availability notices, product updates and store news.', 'ozkamagra'); ?></p>
<form class="sk-subscribe" action="<?php echo esc_url(home_url('/contact/')); ?>" method="get">
<label class="screen-reader-text" for="sk-subscribe-email"><?php esc_html_e('Email address', 'ozkamagra'); ?></label>
<input type="email" id="sk-subscribe-email" name="email" placeholder="<?php echo esc_attr__('Email address', 'ozkamagra'); ?>" required>
<button type="submit" class="sk-search-btn"><?php esc_html_e('Subscribe', 'ozkamagra'); ?></button>
</form>
</div>
</div>
<p class="sk-footer-note">© <?php echo esc_html(wp_date('Y')); ?> <?php echo esc_html($brand); ?> · <?php echo esc_html($sk_host); ?>/sk</p>
</footer>
