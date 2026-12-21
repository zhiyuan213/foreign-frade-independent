<?php
/** Site A /sk helpers for the optional secondary storefront. */
defined('ABSPATH') || exit;

function oz_smoke_display_brand(): string {
    return function_exists('oz_site_brand') ? oz_site_brand() : get_bloginfo('name');
}

function oz_smoke_catalog(): array {
    static $data = null;
    if ($data !== null) {
        return $data;
    }
    $path = get_template_directory() . '/assets/smoke-catalog.json';
    if (!is_readable($path)) {
        $data = array('brand' => oz_smoke_display_brand(), 'categories' => array(), 'products' => array());
        return $data;
    }
    $decoded = json_decode((string) file_get_contents($path), true);
    $data = is_array($decoded) ? $decoded : array('brand' => oz_smoke_display_brand(), 'categories' => array(), 'products' => array());
    $data['brand'] = oz_smoke_display_brand();
    return $data;
}

/**
 * @param array<int, array<string, mixed>> $products
 * @param string $tab bestsellers|cigarettes|tobacco
 * @return array<int, array<string, mixed>>
 */
function oz_smoke_filter_catalog_products(array $products, string $tab): array {
    $out = array();
    foreach ($products as $product) {
        if (!is_array($product)) {
            continue;
        }
        $categories = isset($product['categories']) && is_array($product['categories'])
            ? $product['categories']
            : array();
        if ($tab === 'bestsellers') {
            if (!empty($product['bestSeller'])) {
                $out[] = $product;
            }
            continue;
        }
        if ($tab === 'cigarettes') {
            if (in_array('Cigarette', $categories, true)) {
                $out[] = $product;
            }
            continue;
        }
        if ($tab === 'tobacco') {
            if (in_array('Tobacco', $categories, true)) {
                $out[] = $product;
            }
            continue;
        }
    }
    return $out;
}

function oz_is_ka_page(): bool {
    return function_exists('is_page') && is_page('ka');
}

function oz_is_sk_page(): bool {
    return function_exists('is_page') && is_page('sk');
}

/** True when viewing a Woo product in the smoke category (or aus-* SKU). */
function oz_is_smoke_product(): bool {
    if (!function_exists('is_singular') || !is_singular('product')) {
        return false;
    }
    $id = (int) get_queried_object_id();
    if ($id <= 0 && function_exists('get_the_ID')) {
        $id = (int) get_the_ID();
    }
    if ($id <= 0) {
        return false;
    }
    if (has_term('smoke', 'product_cat', $id) || has_term('Smoke', 'product_cat', $id)) {
        return true;
    }
    if (!function_exists('wc_get_product')) {
        return false;
    }
    $obj = wc_get_product($id);
    if (!$obj) {
        return false;
    }
    $sku = (string) $obj->get_sku();
    return str_starts_with($sku, 'aus-');
}

/** OZKAMA surfaces: /sk landing or smoke PDP. */
function oz_is_sk_surface(): bool {
    return oz_is_sk_page() || oz_is_smoke_product();
}

const OZ_STOREFRONT_COOKIE = 'oz_storefront';

/** Remember last storefront entry so shared pages keep the matching chrome. */
function oz_remember_storefront_cookie(): void {
    if (headers_sent()) {
        return;
    }
    $ttl = time() + WEEK_IN_SECONDS;
    $path = COOKIEPATH ? COOKIEPATH : '/';
    $domain = COOKIE_DOMAIN ? COOKIE_DOMAIN : '';
    if (oz_is_sk_surface()) {
        setcookie(OZ_STOREFRONT_COOKIE, 'sk', $ttl, $path, $domain, is_ssl(), true);
        $_COOKIE[OZ_STOREFRONT_COOKIE] = 'sk';
        return;
    }
    if (oz_is_ka_page()) {
        setcookie(OZ_STOREFRONT_COOKIE, 'ka', $ttl, $path, $domain, is_ssl(), true);
        $_COOKIE[OZ_STOREFRONT_COOKIE] = 'ka';
    }
}

/**
 * Use OZKAMA shell on shared secondary pages after visiting /sk
 * (shipping, contact, cart, checkout, etc.). Never on /ka.
 */
function oz_use_sk_chrome(): bool {
    if (oz_is_ka_page()) {
        return false;
    }
    if (oz_is_sk_surface()) {
        return true;
    }
    $entry = isset($_COOKIE[OZ_STOREFRONT_COOKIE]) ? (string) $_COOKIE[OZ_STOREFRONT_COOKIE] : '';
    return $entry === 'sk';
}

/** True when the request path is the site root and must 301 to /ka/. */
function oz_home_path_should_redirect_to_ka(string $request_path): bool {
    $path = rtrim($request_path, '/');
    return $path === '' || $path === '/';
}

function oz_smoke_sku(array $item): string {
    return 'aus-' . (int) ($item['id'] ?? 0);
}

/**
 * Ensure a product_cat term exists; return term_id or 0.
 */
function oz_smoke_ensure_term(string $name, int $parent = 0): int {
    $existing = $parent > 0
        ? term_exists($name, 'product_cat', $parent)
        : term_exists($name, 'product_cat');
    if ($existing) {
        return (int) (is_array($existing) ? $existing['term_id'] : $existing);
    }
    $args = $parent > 0 ? array('parent' => $parent) : array();
    $created = wp_insert_term($name, 'product_cat', $args);
    if (is_wp_error($created)) {
        // Race or duplicate slug — resolve by name.
        $by_name = get_term_by('name', $name, 'product_cat');
        return ($by_name && !is_wp_error($by_name)) ? (int) $by_name->term_id : 0;
    }
    return (int) $created['term_id'];
}

/**
 * Query smoke products for a /sk tab.
 *
 * @param string $tab bestsellers|cigarettes|tobacco
 */
function oz_smoke_query(string $tab): WP_Query {
    $tax_query = array(
        'relation' => 'AND',
        array(
            'taxonomy' => 'product_cat',
            'field' => 'slug',
            'terms' => array('smoke'),
        ),
    );
    $meta_query = array();
    if ($tab === 'bestsellers') {
        $meta_query[] = array(
            'key' => '_oz_smoke_bestseller',
            'value' => '1',
        );
    } elseif ($tab === 'cigarettes') {
        $tax_query[] = array(
            'taxonomy' => 'product_cat',
            'field' => 'slug',
            'terms' => array('cigarette'),
        );
    } elseif ($tab === 'tobacco') {
        $tax_query[] = array(
            'taxonomy' => 'product_cat',
            'field' => 'slug',
            'terms' => array('tobacco'),
        );
    }
    $args = array(
        'post_type' => 'product',
        'post_status' => 'publish',
        'posts_per_page' => -1,
        'orderby' => 'menu_order',
        'order' => 'ASC',
        'tax_query' => $tax_query,
    );
    if ($meta_query) {
        $args['meta_query'] = $meta_query;
    }
    return new WP_Query($args);
}

function oz_smoke_ensure_entry_pages(): void {
    foreach (array(
        'ka' => 'OZKAMA',
        'track-your-order' => 'Track Your Order',
    ) as $slug => $title) {
        $page = get_page_by_path($slug);
        if ($page) {
            continue;
        }
        wp_insert_post(array(
            'post_type' => 'page',
            'post_status' => 'publish',
            'post_title' => $title,
            'post_name' => $slug,
            'post_content' => '',
        ));
    }
}

/** Multi-carton discount rates matching SparkSmoke-style bundle UI. */
function oz_smoke_bundle_rate(int $qty): float {
    if ($qty >= 5) {
        return 0.93;
    }
    if ($qty >= 3) {
        return 0.95;
    }
    if ($qty >= 2) {
        return 0.97;
    }
    return 1.0;
}

function oz_is_smoke_product_id(int $product_id): bool {
    if ($product_id <= 0) {
        return false;
    }
    if (has_term('smoke', 'product_cat', $product_id) || has_term('Smoke', 'product_cat', $product_id)) {
        return true;
    }
    if (!function_exists('wc_get_product')) {
        return false;
    }
    $obj = wc_get_product($product_id);
    if (!$obj) {
        return false;
    }
    return str_starts_with((string) $obj->get_sku(), 'aus-');
}

add_action('woocommerce_before_calculate_totals', function ($cart): void {
    if (!is_object($cart) || (is_admin() && !defined('DOING_AJAX'))) {
        return;
    }
    if (did_action('woocommerce_before_calculate_totals') > 1) {
        return;
    }
    foreach ($cart->get_cart() as $item) {
        $pid = (int) ($item['product_id'] ?? 0);
        if (!oz_is_smoke_product_id($pid) || empty($item['data']) || !is_object($item['data'])) {
            continue;
        }
        $qty = (int) ($item['quantity'] ?? 1);
        $base = (float) $item['data']->get_regular_price();
        if ($base <= 0) {
            $base = (float) $item['data']->get_price();
        }
        if ($base <= 0) {
            continue;
        }
        $item['data']->set_price(round($base * oz_smoke_bundle_rate($qty), 2));
    }
}, 20);

add_filter('woocommerce_add_to_cart_redirect', function ($url) {
    if (empty($_REQUEST['sk_buy_now'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        return $url;
    }
    return function_exists('wc_get_checkout_url') ? wc_get_checkout_url() : $url;
});
