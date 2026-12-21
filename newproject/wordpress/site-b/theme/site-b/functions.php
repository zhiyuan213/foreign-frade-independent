<?php
if (!defined('ABSPATH')) { exit; }
add_action('after_setup_theme', function () {
    add_theme_support('title-tag');
    add_theme_support('post-thumbnails');
    add_theme_support('woocommerce');
    add_theme_support('wc-product-gallery-zoom');
    add_theme_support('wc-product-gallery-lightbox');
    add_theme_support('wc-product-gallery-slider');
    add_theme_support('html5', array('search-form','gallery','caption','style','script'));
});
function ah_store_config() {
    $id = absint(get_theme_mod('ah_product_id', 0));
    $p = function_exists('wc_get_product') && $id ? wc_get_product($id) : false;
    $product = null;
    if ($p && $p->get_status() === 'publish' && $p->is_type('simple')) {
        $max = $p->get_max_purchase_quantity();
        $product = array('id'=>$p->get_id(), 'url'=>get_permalink($p->get_id()),
            'price'=>$p->get_price(), 'priceHtml'=>wp_kses_post($p->get_price_html()),
            'available'=>$p->is_purchasable() && $p->is_in_stock(),
            'maxQuantity'=>$max > 0 ? $max : 99);
    }
    $contact = get_page_by_path('contact');
    return array('brand'=>html_entity_decode(get_bloginfo('name'), ENT_QUOTES, 'UTF-8'), 'home'=>home_url('/'),
        'images'=>ah_static_images(), 'categories'=>ah_category_links(), 'collection'=>ah_collection(), 'shopUrl'=>function_exists('wc_get_page_permalink')?wc_get_page_permalink('shop'):home_url('/shop/'), 'assetUrl'=>get_template_directory_uri().'/build/assets/', 'product'=>$product,
        'cartUrl'=>function_exists('wc_get_cart_url') ? wc_get_cart_url() : null,
        'cartCount'=>function_exists('WC') && WC()->cart ? WC()->cart->get_cart_contents_count() : 0,
        'privacyUrl'=>get_privacy_policy_url(), 'contactUrl'=>$contact ? get_permalink($contact) : null,
        'specifications'=>get_theme_mod('ah_specifications',''), 'shippingText'=>get_theme_mod('ah_shipping_text',''));
}
add_action('wp_enqueue_scripts', function () {
    wp_enqueue_style('ah-fonts','https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600&family=Libre+Caslon+Display&display=swap',array(),null);
    $path = get_template_directory().'/build/.vite/manifest.json';
    if (file_exists($path)) {
        $manifest = json_decode(file_get_contents($path), true);
        $entry = $manifest['index.html'] ?? null;
        if ($entry) {
            foreach ($entry['css'] ?? array() as $i=>$file) {
                wp_enqueue_style('ah-app-'.$i,get_template_directory_uri().'/build/'.$file,array(),null);
            }
            if (is_front_page()) {
                wp_enqueue_script_module('ah-home',get_template_directory_uri().'/build/'.$entry['file'],array(),null);
            }
        }
    }
    wp_enqueue_style('ah-theme',get_stylesheet_uri(),array(),filemtime(get_stylesheet_directory().'/style.css'));
});
add_action('wp_head', function () {
    if (is_front_page()) {
        $description = trim((string) get_bloginfo('description'));
        if ($description !== '') {
            echo '<meta name="description" content="' . esc_attr($description) . '">';
        }
        echo '<script>window.alderStore='.wp_json_encode(ah_store_config(),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT).';</script>';
    }
});
add_action('customize_register', function ($c) {
    $c->add_section('ah_store',array('title'=>'Storefront settings','priority'=>30));
    $fields = array('ah_product_id'=>array('Featured WooCommerce product ID','absint','number'), 'ah_specifications'=>array('Confirmed product specifications','sanitize_textarea_field','textarea'), 'ah_shipping_text'=>array('Delivery and returns summary','sanitize_textarea_field','textarea'));
    foreach ($fields as $key=>$field) {
        $c->add_setting($key,array('default'=>'','sanitize_callback'=>$field[1]));
        $c->add_control($key,array('label'=>$field[0],'section'=>'ah_store','type'=>$field[2]));
    }
});

function ah_collection() {
    if (!function_exists('wc_get_product')) { return array(); }
    $items=array();
    foreach ((array)get_option('jelly_collection_ids',array()) as $id) {
        if (count($items)>=6) break;
        $p=wc_get_product($id);
        if (!$p || $p->get_status()!=='publish' || !$p->is_visible()) { continue; }
        $items[]=array('id'=>$p->get_id(),'name'=>$p->get_name(),'url'=>get_permalink($id),'image'=>wp_get_attachment_image_url($p->get_image_id(),'full'),'imageSrcset'=>wp_get_attachment_image_srcset($p->get_image_id(),'full'),'imageWidth'=>(wp_get_attachment_image_src($p->get_image_id(),'full')[1] ?? 0),'imageHeight'=>(wp_get_attachment_image_src($p->get_image_id(),'full')[2] ?? 0),'subtitle'=>$p->get_meta('_ah_subtitle'),'priceHtml'=>wp_kses_post($p->get_price_html()));
    }
    return $items;
}
function ah_category_links() {
    $terms=get_terms(array('taxonomy'=>'product_cat','hide_empty'=>true,'exclude'=>array((int)get_option('default_product_cat'))));
    if (is_wp_error($terms)) { return array(); }
    $links=array();
    foreach ($terms as $term) {
        $url=get_term_link($term);
        if (!is_wp_error($url)) { $links[]=array('id'=>$term->term_id,'name'=>html_entity_decode($term->name,ENT_QUOTES,'UTF-8'),'url'=>$url); }
    }
    return $links;
}
function ah_category_navigation() {
    $shop=function_exists('wc_get_page_permalink')?wc_get_page_permalink('shop'):home_url('/shop/');
    echo '<nav class="shop-categories" aria-label="Bag categories"><a href="'.esc_url($shop).'"'.(is_shop()?' aria-current="page"':'').'>All bags</a>';
    foreach (ah_category_links() as $category) {
        echo '<a href="'.esc_url($category['url']).'"'.(is_product_category($category['id'])?' aria-current="page"':'').'>'.esc_html($category['name']).'</a>';
    }
    echo '</nav>';
}
add_action('woocommerce_before_shop_loop',function(){if(is_product_category()){ah_category_navigation();}},5);
add_action('woocommerce_no_products_found',function(){if(is_product_category()){ah_category_navigation();}},5);
function ah_footer_groups() {
    $shop=function_exists('wc_get_page_permalink')?wc_get_page_permalink('shop'):home_url('/shop/');
    $shop_links=array('All bags'=>$shop);
    foreach (ah_category_links() as $category) { $shop_links[$category['name']]=$category['url']; }
    return array(
        'Shop'=>$shop_links,
        'Company'=>array('About us'=>home_url('/about/'),'Shipping policy'=>home_url('/shipping/'),'Returns'=>home_url('/returns/'),'FAQs'=>home_url('/faqs/'),'Terms & Conditions'=>home_url('/terms/'),'Privacy policy'=>home_url('/privacy-policy/')),
        'Connect'=>array('Contact us'=>home_url('/contact/'),'Track your order'=>home_url('/order-tracking/'),'My account'=>function_exists('wc_get_page_permalink')?wc_get_page_permalink('myaccount'):home_url('/my-account/'))
    );
}
function ah_contact_email() {
    $email = sanitize_email(get_theme_mod('ah_contact_email', ''));
    if (!$email && function_exists('ah_site_company')) {
        $email = sanitize_email(ah_site_company('email'));
    }
    return $email;
}
function ah_company_contact_html() {
    if (!function_exists('ah_site_company')) { return ''; }
    $name = ah_site_company('name');
    $address = ah_site_company('address');
    $phone = ah_site_company('phone');
    if ($name === '' && $address === '' && $phone === '') { return ''; }
    $html = '<div class="company-contact">';
    if ($name !== '') { $html .= '<strong>' . esc_html($name) . '</strong>'; }
    if ($address !== '') { $html .= '<address>' . nl2br(esc_html($address)) . '</address>'; }
    if ($phone !== '') {
        $digits = preg_replace('/[^0-9+]/', '', $phone);
        $html .= '<a href="' . esc_url('tel:' . $digits) . '">' . esc_html($phone) . '</a>';
    }
    return $html . '</div>';
}
add_filter('woocommerce_currency_symbol',function($symbol,$currency){return $currency==='AUD'?'A$':$symbol;},10,2);
add_shortcode('ah_contact',function(){
    $email = ah_contact_email();
    $phone = function_exists('ah_site_company') ? ah_site_company('phone') : '';
    $html = '';
    if ($email) {
        $html .= '<h2>' . esc_html__('Email us', 'alder-hide') . '</h2><p><a href="' . esc_url('mailto:' . $email) . '">' . esc_html($email) . '</a></p>';
    }
    if ($phone) {
        $digits = preg_replace('/[^0-9+]/', '', $phone);
        $html .= '<p>' . esc_html__('Call or message us', 'alder-hide') . ': <a href="' . esc_url('tel:' . $digits) . '">' . esc_html($phone) . '</a></p>';
    }
    return $html !== '' ? $html : '<p>' . esc_html__('Contact details will be published here before launch.', 'alder-hide') . '</p>';
});
add_action('customize_register',function($c){
    $c->add_setting('ah_contact_email',array('default'=>'','sanitize_callback'=>'sanitize_email'));
    $c->add_control('ah_contact_email',array('label'=>'Customer service email','section'=>'ah_store','type'=>'email'));
});

add_action('after_setup_theme', function () {
    remove_action('wp_head', 'wp_site_icon', 99);
});
add_action('wp_head', function () {
    $icon = get_template_directory_uri() . '/assets/brand-mark.svg?v=20261126';
    echo '<link rel="icon" type="image/svg+xml" href="' . esc_url($icon) . '">';
}, 99);

// Shared with React so the browser reuses the same responsive image after mounting.
function ah_static_images() {
    static $images;
    if ($images === null) {
        $path=get_template_directory().'/build/assets/images.json';
        $images=is_readable($path)?json_decode(file_get_contents($path),true):array();
    }
    return $images ?: array();
}
function ah_static_image_attrs($file,$sizes) {
    $base=get_template_directory_uri().'/build/assets/';
    $entry=ah_static_images()[$file] ?? null;
    if (!$entry) return 'src="'.esc_url($base.$file).'"';
    $variants=$entry['variants']; $chosen=end($variants); $srcset=array();
    foreach ($variants as $variant) {
        $srcset[]=$base.$variant['file'].' '.$variant['width'].'w';
        if ($chosen['width']>=800 && $variant['width']>=800 && $variant['width']<$chosen['width']) $chosen=$variant;
    }
    return 'src="'.esc_url($base.$chosen['file']).'" srcset="'.esc_attr(implode(', ',$srcset)).'" sizes="'.esc_attr($sizes).'" width="'.(int)$entry['width'].'" height="'.(int)$entry['height'].'"';
}
add_filter('wp_resource_hints',function($urls,$relation) {
    if ($relation==='preconnect') {
        $urls[]='https://fonts.googleapis.com';
        $urls[]=array('href'=>'https://fonts.gstatic.com','crossorigin'=>'anonymous');
    }
    return $urls;
},10,2);
add_filter('wp_get_attachment_image_attributes',function($attr,$attachment,$size) {
    if (is_admin() || !function_exists('is_shop')) return $attr;
    if ($size==='woocommerce_thumbnail' && (is_shop() || is_product_taxonomy())) {
        $attr['sizes']='(max-width: 600px) 86vw, 29vw';
    } elseif ($size==='woocommerce_single' && is_product()) {
        $attr['sizes']='(max-width: 768px) 86vw, 43vw';
    }
    return $attr;
},20,3);
