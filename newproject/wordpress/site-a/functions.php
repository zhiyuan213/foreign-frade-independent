<?php
/** Oz Kamagra storefront. */
defined('ABSPATH') || exit;
require_once get_template_directory() . '/inc/smoke.php';
require_once get_template_directory() . '/inc/i18n.php';
add_filter('woocommerce_currency_symbol', static function ($symbol, $currency) {
    return $currency === 'AUD' ? 'A$' : $symbol;
}, 10, 2);
add_action('after_setup_theme', function () {
    add_theme_support('title-tag');
    add_theme_support('post-thumbnails');
    add_theme_support('woocommerce');
    add_theme_support('html5', array('search-form', 'gallery', 'caption', 'style', 'script'));
});
add_action('after_switch_theme', 'oz_smoke_ensure_entry_pages');
add_action('init', function () {
    // Idempotent: create /ka and /sk if missing so redirects do not 404 before seed.
    oz_smoke_ensure_entry_pages();
}, 20);
add_action('template_redirect', function () {
    if (is_admin() || wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST) || wp_doing_cron()) {
        return;
    }
    // Front page lives at `/`; keep legacy `/ka/` working by sending it home.
    $req_path = (string) (parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '');
    if ($req_path === '/ka' || $req_path === '/ka/') {
        $target = home_url('/');
        $qs = (string) ($_SERVER['QUERY_STRING'] ?? '');
        if ($qs !== '') {
            $target .= (str_contains($target, '?') ? '&' : '?') . $qs;
        }
        wp_safe_redirect($target, 301);
        exit;
    }
    // Bare `/` renders the static front page set in Settings→Reading (page_on_front).
    if (oz_is_ka_page() || oz_is_sk_page()) {
        oz_remember_storefront_cookie();
        return;
    }
    oz_remember_storefront_cookie();
}, 0);
require_once __DIR__ . '/inc/order-tracking.php';
require_once __DIR__ . '/inc/bogo.php';
require_once __DIR__ . '/inc/recent-purchases.php';
function oz_store_config() {
    $packs = array();
    $labels = array('1' => __('Try for the first time', 'ozkamagra'), '2' => __('Better value, stay ready', 'ozkamagra'), '4' => __('Lowest price per box', 'ozkamagra'));
    foreach ((array) get_option('oz_pack_products', array()) as $boxes => $id) {
        $product = wc_get_product((int) $id);
        if (!$product || $product->get_status() !== 'publish') { continue; }
        $packs[] = array(
            'id' => (string) $boxes, 'productId' => $product->get_id(), 'boxes' => (int) $boxes,
            'label' => (int) $boxes === 4 ? '4 boxes (3+1)' : sprintf(_n('%d box', '%d boxes', (int) $boxes, 'ozkamagra'), (int) $boxes),
            'sublabel' => $labels[(string) $boxes] ?? '',
            'price' => (float) wc_get_price_to_display($product),
            'compareAt' => $product->is_on_sale() ? (float) wc_get_price_to_display($product, array('price' => $product->get_regular_price())) : null,
            'badge' => (int) $boxes === 2 ? __('MOST POPULAR', 'ozkamagra') : ((int) $boxes === 4 ? __('BUY 3 GET 1 FREE', 'ozkamagra') : ''),
            'note' => sprintf(_n('%d sachet', '%d sachets', (int) $boxes * 7, 'ozkamagra'), (int) $boxes * 7),
            'shippingBadge' => in_array((int) $boxes, array(2, 4), true) ? __('Free Shipping', 'ozkamagra') : '',
            'available' => $product->is_purchasable() && $product->is_in_stock(),
        );
    }
    $campaign = \OzStore\Bogo\active();
    if ($campaign) { $packs = \OzStore\Bogo\packs(); }
    $gateways = WC()->payment_gateways()->get_available_payment_gateways();
    $payment_methods = array();
    foreach ($gateways as $gateway_id => $gateway) {
        $title = trim(wp_strip_all_tags($gateway->get_title()));
        if ($title !== '') {
            $brands = array();
            if ($gateway_id === 'ozpb') {
                $brands[] = array('name' => 'PayPal', 'image' => 'paypal.svg');
            } elseif (in_array($gateway_id, array('oz_flypay', 'camelpay_mastercard'), true)) {
                $brands[] = array('name' => 'Visa', 'image' => 'visa.svg');
                $brands[] = array('name' => 'Mastercard', 'image' => 'master.svg');
                // Additional supported card brands confirmed by the store owner.
                $brands[] = array('name' => 'American Express', 'image' => 'american_express.svg');
                $brands[] = array('name' => 'Diners Club', 'image' => 'diners_club.svg');
                $brands[] = array('name' => 'Bank transfer', 'image' => 'bank-transfer.svg');
            }
            $payment_methods[] = array('id' => (string) $gateway_id, 'label' => $title, 'brands' => $brands);
        }
    }
    // Local Compose has no card/PayPal gateways; show production brand logos for layout preview only.
    if (empty($payment_methods) && function_exists('wp_get_environment_type') && wp_get_environment_type() === 'local') {
        $payment_methods[] = array(
            'id' => 'local-preview-cards',
            'label' => 'Card',
            'brands' => array(
                array('name' => 'Visa', 'image' => 'visa.svg'),
                array('name' => 'Mastercard', 'image' => 'master.svg'),
                array('name' => 'American Express', 'image' => 'american_express.svg'),
                array('name' => 'Diners Club', 'image' => 'diners_club.svg'),
                array('name' => 'Bank transfer', 'image' => 'bank-transfer.svg'),
            ),
        );
        $payment_methods[] = array(
            'id' => 'local-preview-paypal',
            'label' => 'PayPal',
            'brands' => array(
                array('name' => 'PayPal', 'image' => 'paypal.svg'),
            ),
        );
    }

    $links = array();
    foreach (array('privacy' => 'privacy-policy', 'terms' => 'terms', 'shipping' => 'shipping', 'tracking' => 'track-your-order', 'returns' => 'returns', 'contact' => 'contact') as $key => $slug) {
        $links[$key] = home_url('/' . $slug . '/');
    }
    return array(
        'offerEnd' => $campaign ? \OzStore\Bogo\settings()['end'] : 0, 'offerNow' => time(),
        'cartApi' => rest_url('wc/store/v1/cart'), 'nonce' => wp_create_nonce('wc_store_api'),
        'cartUrl' => wc_get_cart_url(), 'checkoutUrl' => wc_get_checkout_url(),
        'assetUrl' => trailingslashit(get_template_directory_uri()) . 'assets/',
        'imageAssets' => ozio_theme_images(),
        'whatsappNumber' => oz_sanitize_whatsapp_number(get_theme_mod('oz_whatsapp_number', '')),
        'contactEmail' => sanitize_email(get_theme_mod('oz_contact_email', get_option('admin_email'))),
        'paymentReady' => !empty($gateways), 'paymentMethods' => $payment_methods, 'packs' => $packs, 'catalog' => function_exists('oz_jelly_catalog') ? oz_jelly_catalog($packs) : array('kamagra' => $packs), 'policyLinks' => $links,
        'headline' => get_theme_mod('oz_headline', ''), 'heroLead' => get_theme_mod('oz_hero_lead', ''),
        'productDescription' => get_theme_mod('oz_product_description', ''),
    );
}
add_action('wp_enqueue_scripts', function () {
    wp_enqueue_style('oz-fonts', 'https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Barlow+Condensed:wght@400;500;600;700;800&family=Fraunces:opsz,wght@9..144,400;9..144,500;9..144,600&display=swap', array(), null);
    $ver = wp_get_theme()->get('Version');
    if (oz_is_ka_page()) wp_enqueue_style('oz-jelly-catalog', get_template_directory_uri() . '/assets/css/jelly-catalog.css', array(), filemtime(get_template_directory() . '/assets/css/jelly-catalog.css'));
    $manifest_path = get_template_directory() . '/build/.vite/manifest.json';
    if (file_exists($manifest_path)) {
        $manifest = json_decode(file_get_contents($manifest_path), true);
        $entry = $manifest['src/wordpress.tsx'] ?? null;
        if ($entry && oz_is_ka_page()) {
            foreach ($entry['css'] ?? array() as $i => $file) {
                wp_enqueue_style('oz-app-' . $i, get_template_directory_uri() . '/build/' . $file, array(), null);
            }
            wp_enqueue_script_module('oz-home', get_template_directory_uri() . '/build/' . $entry['file'], array(), filemtime(get_template_directory() . '/build/' . $entry['file']));
        }
    }
    if (oz_use_sk_chrome()) {
        wp_enqueue_style('oz-sk', get_template_directory_uri() . '/assets/css/sk-storefront.css', array('oz-fonts'), $ver);
        wp_enqueue_script('oz-sk', get_template_directory_uri() . '/assets/js/sk-storefront.js', array(), $ver, true);
        // Shared Woo pages (cart/checkout/account) still need commerce layout helpers.
        if (!oz_is_sk_surface()) {
            wp_enqueue_style('oz-theme', get_stylesheet_uri(), array('oz-sk'), $ver);
        }
    } else {
        // Header/footer + CSS variables live in storefront.css; style.css alone is not enough.
        wp_enqueue_script('oz-anchor-navigation', get_template_directory_uri() . '/assets/js/anchor-navigation.js', array(), filemtime(get_template_directory() . '/assets/js/anchor-navigation.js'), true);
        wp_enqueue_style('oz-storefront', get_template_directory_uri() . '/assets/css/storefront.css', array('oz-fonts'), filemtime(get_template_directory() . '/assets/css/storefront.css'));
        wp_enqueue_style('oz-theme', get_stylesheet_uri(), array('oz-storefront'), $ver);
    }
});
// Allow checkout while WooCommerce keeps the other store pages in coming-soon mode.
add_filter('woocommerce_coming_soon_exclude', static function ($excluded) {
    return $excluded || is_checkout();
});
// Keep Australia preselected without copying the store's state into new addresses.
add_filter('woocommerce_customer_default_location_array', static function ($location) {
    if ('AU' === ($location['country'] ?? '')) {
        $location['state'] = '';
    }
    return $location;
});

add_filter('woocommerce_get_country_locale', static function ($locale) {
    $locale['AU']['state']['required'] = true;
    return $locale;
});

// Keep the initial markup and WooCommerce's country-change refresh in the same order.
function oz_checkout_billing_layout() {
    return array(
        'email' => 'Email', 'country' => 'Country/Region', 'state' => 'State / Province',
        'last_name' => 'Last name', 'first_name' => 'First name', 'address_1' => 'Address1',
        'address_2' => 'Address2', 'postcode' => 'Postcode', 'phone' => 'Phone Number', 'city' => 'City',
    );
}

add_filter('woocommerce_checkout_fields', static function ($fields) {
    $priority = 0;
    foreach (oz_checkout_billing_layout() as $name => $caption) {
        $key = 'billing_' . $name;
        if (!isset($fields['billing'][$key])) {
            continue;
        }
        $field = &$fields['billing'][$key];
        $field['priority'] = $priority += 10;
        $field['placeholder'] = strpos(determine_locale(), 'en_') === 0 ? $caption : $field['label'];
        if ('country' === $name) {
            $field['label'] = $field['placeholder'];
        } else {
            $field['label_class'][] = 'screen-reader-text';
        }
        unset($field);
    }
    return $fields;
}, 100);

add_filter('woocommerce_get_script_data', static function ($data, $handle) {
    if ('wc-address-i18n' !== $handle || !is_checkout() || empty($data['locale'])) {
        return $data;
    }
    $locale = json_decode($data['locale'], true);
    if (!is_array($locale)) {
        return $data;
    }
    foreach ($locale as &$rules) {
        $priority = 0;
        foreach (oz_checkout_billing_layout() as $name => $caption) {
            $priority += 10;
            if (isset($rules[$name])) {
                $rules[$name]['priority'] = $priority;
                if (strpos(determine_locale(), 'en_') === 0) {
                    $rules[$name]['placeholder'] = $caption;
                    if ('country' === $name) {
                        $rules[$name]['label'] = $caption;
                    }
                }
            }
        }
    }
    unset($rules);
    $data['locale'] = wp_json_encode($locale);
    return $data;
}, 20, 2);

require_once __DIR__ . '/inc/checkout-layout.php';

// Use the billing address for both checkout shipping quotes and order fulfillment.
add_filter('pre_option_woocommerce_ship_to_destination', static function () {
    return 'billing_only';
});
// Pre-check terms on classic checkout so place-order is not blocked by an empty #terms.
add_filter('woocommerce_terms_is_checked_default', '__return_true');
add_action('wp_enqueue_scripts', static function () {
    if (function_exists('is_checkout') && is_checkout() && !is_wc_endpoint_url()) {
        wp_enqueue_script('oz-checkout-validation', get_template_directory_uri() . '/assets/js/checkout-validation.js', array('jquery', 'wc-checkout'), filemtime(get_template_directory() . '/assets/js/checkout-validation.js'), true);
        $file = '/assets/css/checkout.css';
        wp_enqueue_style('oz-checkout', get_template_directory_uri() . $file, ['oz-theme'], filemtime(get_template_directory() . $file));
    }
}, 20);
add_filter('document_title_parts', function ($parts) {
    if (!function_exists('oz_is_ka_page')) {
        return $parts;
    }
    if (oz_is_ka_page()) {
        $parts['title'] = get_bloginfo('name');
        unset($parts['site'], $parts['tagline']);
    } elseif (oz_is_sk_page()) {
        $parts['title'] = get_bloginfo('name') . ' — Australian Cigarettes & Tobacco';
        unset($parts['site']);
    }
    return $parts;
}, 20);
add_action('wp_head', function () {
    $oz_brand = function_exists('oz_site_brand') ? oz_site_brand() : get_bloginfo('name');
    $oz_tagline = (string) get_bloginfo('description');
    if (oz_is_ka_page() && function_exists('WC')) {
        echo '<script id="oz-store-config">window.OZ_STORE=' . wp_json_encode(oz_store_config(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';</script>';
        echo '<meta name="description" content="' . esc_attr($oz_brand . ($oz_tagline !== '' ? ' — ' . $oz_tagline : '')) . '">';
    }
    if (oz_is_sk_page()) {
        echo '<meta name="description" content="' . esc_attr($oz_brand . ($oz_tagline !== '' ? ' — ' . $oz_tagline : '')) . '">';
    }
    if (oz_is_smoke_product()) {
        echo '<meta name="description" content="' . esc_attr(wp_strip_all_tags(get_the_title()) . ($oz_tagline !== '' ? ' — ' . $oz_tagline : '')) . '">';
    }
});
add_filter('body_class', function ($classes) {
    if (oz_use_sk_chrome()) {
        $classes[] = 'oz-sk';
    }
    return $classes;
});
// WooCommerce prefers theme woocommerce.php as a wrapper; force smoke PDPs onto single-product.php.
add_filter('template_include', function ($template) {
    if (!function_exists('oz_is_smoke_product') || !oz_is_smoke_product()) {
        return $template;
    }
    $custom = get_template_directory() . '/single-product.php';
    return is_readable($custom) ? $custom : $template;
}, 99);
add_action('send_headers', function () {
    if (!is_admin()) { nocache_headers(); }
});
/** Normalize international WhatsApp numbers; reject incomplete or invalid input. */
function oz_sanitize_whatsapp_number($value) {
    $number = preg_replace('/[\s()+.\-]/', '', (string) $value);
    return preg_match('/^[1-9][0-9]{6,14}$/', $number) ? $number : '';
}
add_action('customize_register', function ($wp_customize) {
    $wp_customize->add_section('oz_home', array('title' => 'Homepage & contact', 'priority' => 30));
    $wp_customize->add_setting('oz_whatsapp_number', array(
        'default' => '', 'sanitize_callback' => 'oz_sanitize_whatsapp_number',
    ));
    $wp_customize->add_control('oz_whatsapp_number', array(
        'section' => 'oz_home', 'label' => __('WhatsApp contact number', 'ozkamagra'), 'type' => 'tel',
        'description' => __('Enter the international dialling code, for example +61 4xx xxx xxx. Leave blank to hide WhatsApp.', 'ozkamagra'),
    ));
    foreach (array('headline' => 'Hero headline (blank uses original)', 'hero_lead' => 'Hero introduction', 'product_description' => 'Product introduction', 'contact_email' => 'Support email') as $key => $label) {
        $wp_customize->add_setting('oz_' . $key, array('default' => '', 'sanitize_callback' => $key === 'contact_email' ? 'sanitize_email' : 'sanitize_textarea_field'));
        $wp_customize->add_control('oz_' . $key, array('section' => 'oz_home', 'label' => $label, 'type' => $key === 'contact_email' ? 'email' : 'textarea'));
    }
});
/* Checkout: drop the stacked "added to cart" notices, show one complete summary instead */
add_action('wp', function () {
    if (!function_exists('wc_get_notices') || !function_exists('is_checkout') || !is_checkout()) {
        return;
    }
    $notices = wc_get_notices();
    if (!empty($notices['success'])) {
        unset($notices['success']);
        wc_set_notices($notices);
    }
}, 20);

add_action('woocommerce_before_checkout_form', function () {
    if (!function_exists('WC') || !WC()->cart || WC()->cart->is_empty()) {
        return;
    }
    $cart = WC()->cart;
    echo '<div class="sk-co-summary" aria-label="' . esc_attr__('Order summary', 'ozkamagra') . '">';
    echo '<ul class="sk-co-thumbs">';
    foreach ($cart->get_cart() as $item) {
        $product = isset($item['data']) ? $item['data'] : null;
        if (!$product || !$product->exists()) {
            continue;
        }
        echo '<li class="sk-co-thumb">' . $product->get_image('woocommerce_thumbnail');
        echo '<span class="sk-co-qty">&times;' . (int) $item['quantity'] . '</span></li>';
    }
    echo '</ul>';
    echo '<div class="sk-co-meta">';
    echo '<span class="sk-co-count">' . esc_html(sprintf(_n('%d item', '%d items', (int) $cart->get_cart_contents_count(), 'ozkamagra'), (int) $cart->get_cart_contents_count())) . '</span>';
    echo '<span class="sk-co-total">' . wp_kses_post($cart->get_cart_subtotal()) . '</span>';
    echo '<a class="sk-co-link" href="' . esc_url(wc_get_cart_url()) . '">' . esc_html__('View cart', 'ozkamagra') . '</a>';
    echo '</div>';
    echo '</div>';
}, 5);

add_action('woocommerce_before_checkout_form', function () {
    if (WC()->cart && WC()->cart->needs_payment() && !WC()->payment_gateways()->get_available_payment_gateways()) {
        wc_print_notice(esc_html(sprintf(__('Online payments are not yet available. Please contact %s before placing an order. Nothing has been charged.', 'ozkamagra'), sanitize_email(get_option('admin_email')))), 'notice');
    }
});
add_filter('woocommerce_order_button_html', function ($html) {
    if (WC()->cart && WC()->cart->needs_payment() && !WC()->payment_gateways()->get_available_payment_gateways()) {
        return '<button type="button" class="button alt" disabled aria-disabled="true">' . esc_html__('Online payments coming soon', 'ozkamagra') . '</button>';
    }
    return $html;
});
add_action('woocommerce_after_checkout_validation', function ($data, $errors) {
    if (WC()->cart && WC()->cart->needs_payment() && !WC()->payment_gateways()->get_available_payment_gateways()) {
        $errors->add('oz_payments_unavailable', __('Online payments are not available yet. Please contact our team.', 'ozkamagra'));
    }
}, 10, 2);

// The React /ka storefront renders its own dock; PHP surfaces share this one.
add_action('wp_enqueue_scripts', static function () {
    if (!oz_sanitize_whatsapp_number(get_theme_mod('oz_whatsapp_number', ''))) return;
    $css = '/assets/css/whatsapp-help.css';
    $js = '/assets/js/whatsapp-help.js';
    wp_enqueue_style('oz-whatsapp-help', get_template_directory_uri() . $css, array(), filemtime(get_template_directory() . $css));
    wp_enqueue_script('oz-whatsapp-help', get_template_directory_uri() . $js, array(), filemtime(get_template_directory() . $js), true);
}, 250);
add_action('wp_footer', static function () {
    $wa = oz_sanitize_whatsapp_number(get_theme_mod('oz_whatsapp_number', ''));
    if (!$wa) return;
    $url = 'https://wa.me/' . $wa . '?text=' . rawurlencode('Hi, I have a question about your products.');
    ?>
    <div class="oz-whatsapp-help" aria-label="WhatsApp support">
        <div class="oz-whatsapp-bubble" hidden>
            <button class="oz-whatsapp-close" type="button" aria-label="Close WhatsApp prompt">×</button>
            <a class="oz-whatsapp-message" href="<?php echo esc_url($url); ?>" target="_blank" rel="noopener noreferrer"><strong>Want more from your intimate moments?</strong><span>Chat with us — we’re here to help. →</span></a>
        </div>
        <a class="oz-whatsapp-button" href="<?php echo esc_url($url); ?>" target="_blank" rel="noopener noreferrer" aria-label="Chat with us on WhatsApp"><svg viewBox="0 0 32 32" aria-hidden="true"><path fill="currentColor" d="M16 3a12.5 12.5 0 0 0-10.7 19L3.5 29l7.2-1.9A12.5 12.5 0 1 0 16 3Zm0 22.7c-1.8 0-3.5-.5-5-1.4l-.4-.2-4.2 1.1 1.1-4.1-.3-.4A10.2 10.2 0 1 1 16 25.7Zm5.6-7.6c-.3-.2-1.8-.9-2.1-1-.3-.1-.5-.2-.7.2s-.8 1-1 1.2c-.2.2-.4.2-.7.1-1.9-.9-3.2-2-4.4-4-.3-.5.3-.5.9-1.7.1-.2.1-.4 0-.6l-1-2.3c-.3-.6-.5-.5-.7-.5h-.6c-.2 0-.6.1-.9.4-.3.4-1.2 1.2-1.2 2.8s1.2 3.2 1.4 3.4c.1.2 2.3 3.5 5.6 4.9 2.1.9 2.9 1 4 .8.6-.1 1.8-.8 2.1-1.5.3-.7.3-1.3.2-1.5-.1-.2-.3-.3-.6-.4Z"/></svg></a>
    </div>
    <?php
}, 5);
add_action('wp_footer', function () {
    if (oz_use_sk_chrome() || (function_exists('is_checkout') && is_checkout())) {
        get_template_part('template-parts/contact', 'dock');
    }
});

// One font family for every public storefront surface.
add_action('wp_enqueue_scripts', static function () {
    $file = '/assets/css/typography.css';
    wp_enqueue_style('oz-typography', get_template_directory_uri() . $file, array('oz-fonts'), filemtime(get_template_directory() . $file));
}, 100);

// Approved premium storefront presentation.
add_action('wp_enqueue_scripts', static function () {
    $file = '/assets/css/premium.css';
    wp_enqueue_style('oz-premium', get_template_directory_uri() . $file, array('oz-typography'), filemtime(get_template_directory() . $file));
}, 110);

// Purchase-first homepage, retaining the existing Woo cart client.
add_action('wp_enqueue_scripts', static function () {
    if (!is_front_page() && !oz_is_ka_page()) return;
    $css = '/assets/css/purchase-first.css';
    $js = '/assets/js/purchase-bar.js';
    wp_enqueue_style('oz-purchase-first', get_template_directory_uri() . $css, array('oz-premium'), filemtime(get_template_directory() . $css));
    wp_enqueue_script('oz-purchase-bar', get_template_directory_uri() . $js, array(), filemtime(get_template_directory() . $js), true);
    add_action('wp_head', static function () {
        foreach (array('mobile' => '(max-width: 600px)', 'desktop' => '(width > 600px)') as $device => $media) {
            $poster = get_template_directory_uri() . '/assets/videos/kamabrand-' . $device . '-v1.webp';
            printf('<link rel="preload" as="image" type="image/webp" href="%s" media="%s" fetchpriority="high">' . "\n", esc_url($poster), esc_attr($media));
        }
    }, 2);
    $hero_video = '/assets/videos/kamabrand-desktop-v2.mp4';
    if (is_readable(get_template_directory() . $hero_video)) {
        $mobile_video = '/assets/videos/kamabrand-mobile-v2.mp4';
        $hero_sources = array('desktop' => get_template_directory_uri() . $hero_video);
        if (is_readable(get_template_directory() . $mobile_video)) {
            $hero_sources['mobile'] = get_template_directory_uri() . $mobile_video;
        }
        wp_add_inline_script('oz-purchase-bar', 'window.ozHeroVideoSources = ' . wp_json_encode($hero_sources) . ';', 'before');
    }
    $fade = '/assets/css/feature-gallery-fade.css';
    wp_enqueue_style('oz-feature-gallery-fade', get_template_directory_uri() . $fade, array('oz-purchase-first'), filemtime(get_template_directory() . $fade));
}, 120);

// KA owns the default commerce shell. SK also uses the shared cart and checkout.
// Temporarily disabled: ka-storefront.css remaps the storefront to a blue skin that
// does not match production (premium forest/cream). Re-enable when that look is intentional.
add_action('wp_enqueue_scripts', static function () {
    if (oz_use_sk_chrome()) {
        return;
    }
    return;
    $file = '/assets/css/ka-storefront.css';
    wp_enqueue_style('oz-ka-storefront', get_template_directory_uri() . $file, array('oz-premium'), filemtime(get_template_directory() . $file));
}, 150);

// Masked source-photo shipping label gallery.
add_action('wp_enqueue_scripts', static function () {
    if (!is_front_page() && !oz_is_ka_page()) return;
    $css = '/assets/css/shipping-labels.css';
    wp_enqueue_style('oz-shipping-labels', get_template_directory_uri() . $css, array('oz-purchase-first'), filemtime(get_template_directory() . $css));
}, 130);
add_action('wp_footer', static function () {
    if (!is_front_page() && !oz_is_ka_page()) return;
    get_template_part('template-parts/shipping-labels');
    $js = '/assets/js/shipping-labels.js';
    echo '<script src="' . esc_url(get_template_directory_uri() . $js . '?ver=' . filemtime(get_template_directory() . $js)) . '" defer></script>';
}, 30);

// Customer reviews carousel on /ka (injected after #product).
add_action('wp_enqueue_scripts', static function () {
    if (!is_front_page() && !oz_is_ka_page()) return;
    $css = '/assets/css/community-experiences.css';
    wp_enqueue_style('oz-community-experiences', get_template_directory_uri() . $css, array('oz-purchase-first'), filemtime(get_template_directory() . $css));
}, 140);
add_action('wp_footer', static function () {
    if (!is_front_page() && !oz_is_ka_page()) return;
    get_template_part('template-parts/community-experiences');
    $js = '/assets/js/community-experiences.js';
    echo '<script src="' . esc_url(get_template_directory_uri() . $js . '?ver=' . filemtime(get_template_directory() . $js)) . '" defer></script>';
}, 31);

function ozio_theme_images() {
    static $manifest;
    if($manifest===null){$file=get_template_directory().'/assets/image-variants.json';$manifest=is_readable($file)?json_decode(file_get_contents($file),true):array();}
    return $manifest ?: array();
}
function ozio_static_attrs($key,$sizes) {
    $base=get_template_directory_uri().'/assets/';$entry=ozio_theme_images()[$key] ?? null;
    if(!$entry)return 'src="'.esc_url($base.$key).'"';
    $variants=$entry['variants'];$chosen=end($variants);$full=$chosen;$set=array();
    foreach($variants as $v){$set[]=$base.$v['file'].' '.$v['width'].'w';if($v['width']>=800 && $v['width']<$chosen['width'])$chosen=$v;}
    return 'src="'.esc_url($base.$chosen['file']).'" srcset="'.esc_attr(implode(', ',$set)).'" sizes="'.esc_attr($sizes).'" data-full-src="'.esc_url($base.$full['file']).'"';
}
add_filter('wp_resource_hints',function($urls,$relation){
    if($relation==='preconnect'){$urls[]='https://fonts.googleapis.com';$urls[]=array('href'=>'https://fonts.gstatic.com','crossorigin'=>'anonymous');}
    return $urls;
},10,2);
// Lovegra keeps a rose storefront across KA pages until another jelly is chosen.
add_action('wp_head', static function () {
    if (oz_use_sk_chrome()) {
        return;
    }
    echo "<script>try{var q=new URLSearchParams(location.search),map={ka:'kamagra',love:'lovegra',kamagra:'kamagra',lovegra:'lovegra',super:'super'},p=map[q.get('jelly')||q.get('guide')||''];if(p)sessionStorage.setItem('oz-product',p);var k=sessionStorage.getItem('oz-product');if(k==='lovegra'||k==='super')document.documentElement.dataset.ozProduct=k}catch(e){}</script>\n";
}, 0);
add_action('wp_enqueue_scripts', static function () {
    if (oz_use_sk_chrome()) {
        return;
    }
    $css = '/assets/css/lovegra-theme.css';
    wp_enqueue_style('oz-lovegra-theme', get_template_directory_uri() . $css, array('oz-premium'), filemtime(get_template_directory() . $css));
    if (!is_front_page() && !oz_is_ka_page()) {
        return;
    }
    $js = '/assets/js/lovegra-theme.js';
    wp_enqueue_script('oz-lovegra-theme', get_template_directory_uri() . $js, array(), filemtime(get_template_directory() . $js), true);
}, 220);

add_action('wp_head',function(){
    if(!oz_is_ka_page())return;
    $key='images/kamagra-pack.png';$entry=ozio_theme_images()[$key] ?? null;if(!$entry)return;
    $base=get_template_directory_uri().'/assets/';$set=array();$chosen=end($entry['variants']);
    foreach($entry['variants'] as $v){$set[]=$base.$v['file'].' '.$v['width'].'w';if($v['width']>=800&&$v['width']<$chosen['width'])$chosen=$v;}
    echo '<link rel="preload" as="image" href="'.esc_url($base.$chosen['file']).'" imagesrcset="'.esc_attr(implode(', ',$set)).'" imagesizes="(max-width: 960px) 90vw, 50vw" fetchpriority="high">';
},2);
