<?php
defined('ABSPATH') || exit;
if (!oz_is_sk_surface()) :
    $brand = function_exists('oz_site_brand') ? oz_site_brand() : get_bloginfo('name');
    $tagline = function_exists('oz_site_config') ? trim((string) oz_site_config('tagline', get_bloginfo('description'))) : get_bloginfo('description');
    $email = sanitize_email(get_theme_mod('oz_contact_email', get_option('admin_email')));
    if (!$email && function_exists('oz_site_company')) {
        $email = sanitize_email(oz_site_company('email'));
    }
    $phone = function_exists('oz_site_company') ? oz_site_company('phone') : '';
    $location = function_exists('oz_site_company') ? oz_site_company('location') : '';
    $disclaimer = function_exists('oz_site_config') ? trim((string) oz_site_config('footer_disclaimer', '')) : '';
    $policies = [
        'privacy-policy' => __('Privacy', 'ozkamagra'),
        'terms' => __('Terms', 'ozkamagra'),
        'shipping' => __('Shipping', 'ozkamagra'),
        'track-your-order' => __('Track Your Order', 'ozkamagra'),
        'returns' => __('Returns', 'ozkamagra'),
    ];
?>
<footer class="site-footer">
    <div class="container footer-grid">
        <div class="footer-brand">
            <a class="logo" href="<?php echo esc_url(home_url('/')); ?>"><span class="logo-mark"><?php echo esc_html($brand); ?></span><?php if ($tagline !== '') : ?><span class="logo-sub"><?php echo esc_html($tagline); ?></span><?php endif; ?></a>
            <p><?php echo esc_html($tagline !== '' ? $tagline : __('Shop online with secure checkout and order support.', 'ozkamagra')); ?></p>
        </div>
        <div>
            <h4><?php esc_html_e('Shop', 'ozkamagra'); ?></h4>
            <ul>
                <li><a href="<?php echo esc_url(function_exists('wc_get_page_permalink') ? wc_get_page_permalink('shop') : home_url('/shop/')); ?>"><?php esc_html_e('All products', 'ozkamagra'); ?></a></li>
                <li><a href="<?php echo esc_url(home_url('/#product')); ?>"><?php esc_html_e('Featured products', 'ozkamagra'); ?></a></li>
            </ul>
        </div>
        <div>
            <h4><?php esc_html_e('Company', 'ozkamagra'); ?></h4>
            <ul>
                <li><a href="<?php echo esc_url(home_url('/#shipping')); ?>"><?php esc_html_e('Delivery', 'ozkamagra'); ?></a></li>
                <li><a href="<?php echo esc_url(home_url('/shipping/')); ?>"><?php esc_html_e('Shipping', 'ozkamagra'); ?></a></li>
                <li><a href="<?php echo esc_url(home_url('/#buy')); ?>"><?php esc_html_e('Order', 'ozkamagra'); ?></a></li>
            </ul>
        </div>
        <div>
            <h4><?php esc_html_e('Connect', 'ozkamagra'); ?></h4>
            <ul>
                <li><a href="<?php echo esc_url(home_url('/contact/')); ?>"><?php esc_html_e('Contact us', 'ozkamagra'); ?></a></li>
                <?php if ($email) : ?><li><a href="<?php echo esc_url('mailto:' . $email); ?>"><?php echo esc_html($email); ?></a></li><?php endif; ?>
                <?php if ($phone !== '') : ?><li><a href="<?php echo esc_url('tel:' . preg_replace('/[^0-9+]/', '', $phone)); ?>"><?php echo esc_html($phone); ?></a></li><?php endif; ?>
                <?php if ($location !== '') : ?><li><?php echo esc_html($location); ?></li><?php endif; ?>
            </ul>
        </div>
    </div>
    <div class="container footer-bottom">
        <span>© <?php echo esc_html(wp_date('Y') . ' ' . $brand); ?></span>
        <span class="policy-links">
            <?php foreach ($policies as $slug => $label) : ?>
                <?php if ($slug !== 'privacy-policy') : ?> · <?php endif; ?>
                <a href="<?php echo esc_url(home_url('/' . $slug . '/')); ?>"><?php echo esc_html($label); ?></a>
            <?php endforeach; ?>
        </span>
    </div>
    <?php if ($disclaimer !== '') : ?><div class="container"><p class="disclaimer"><?php echo esc_html($disclaimer); ?></p></div><?php endif; ?>
</footer>
<?php endif; ?>
<?php wp_footer(); ?></body></html>
