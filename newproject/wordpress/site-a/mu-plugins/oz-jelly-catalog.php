<?php
/** Plugin Name: OZ Jelly Catalog */
defined('ABSPATH') || exit;

function oz_jelly_ensure_products() {
    if (!function_exists('wc_get_product')) return;
    $bases = (array)get_option('oz_pack_products', []);
    $campaign = (array)get_option('oz_bogo_offer', []);
    $bases = array_unique(array_merge(array_values($bases), array_values((array)($campaign['products'] ?? []))));
    foreach (['super' => 'Super Kamagra Oral Jelly', 'lovegra' => 'Lovegra Oral Jelly'] as $kind => $name) {
        foreach ($bases as $base_id) {
            $base_id = (int)$base_id;
            $base = wc_get_product($base_id);
            if (!$base || !$base->is_type('simple')) continue;
            $sku = 'oz-jelly-' . $kind . '-' . $base_id;
            $id = wc_get_product_id_by_sku($sku);
            if ($id) continue;
            $p = new WC_Product_Simple();
            $p->set_name(str_replace('Kamagra Oral Jelly', $name, $base->get_name()));
            if (strpos($p->get_name(), $name) === false) $p->set_name($name . ' — ' . $base->get_name());
            $p->set_sku($sku); $p->set_status('publish'); $p->set_catalog_visibility('hidden');
            // Starting price only. Later edits stay on this SKU.
            $p->set_regular_price($base->get_regular_price()); $p->set_sale_price($base->get_sale_price());
            $p->set_tax_status($base->get_tax_status()); $p->set_tax_class($base->get_tax_class());
            $p->set_shipping_class_id($base->get_shipping_class_id()); $p->set_virtual($base->get_virtual());
            $p->set_stock_status($base->get_stock_status());
            $p->update_meta_data('_oz_jelly_base_id', $base_id);
            $p->update_meta_data('_oz_jelly_kind', $kind);
            $bogo = $base->get_meta('_oz_bogo_boxes');
            if ($bogo) $p->update_meta_data('_oz_bogo_boxes', $bogo);
            $p->save();
        }
    }
}
add_action('updated_option', static function ($option) {
    if (in_array($option, ['oz_pack_products', 'oz_bogo_offer'], true)) oz_jelly_ensure_products();
}, 10, 1);
// Stock still follows the Kamagra base. Price, regular price, and sale price do not.
add_filter('woocommerce_product_get_stock_status', static function ($value, $product) {
    $base_id = (int)$product->get_meta('_oz_jelly_base_id', true);
    if (!$base_id || $base_id === $product->get_id()) return $value;
    $base = wc_get_product($base_id);
    if (!$base || $base->get_meta('_oz_jelly_base_id', true)) return $value;
    return $base->get_stock_status();
}, 10, 2);
function oz_jelly_catalog($packs) {
    $catalog = ['kamagra' => $packs];
    foreach (['super', 'lovegra'] as $kind) {
        $catalog[$kind] = [];
        foreach ($packs as $pack) {
            $copy = $pack;
            $copy['productId'] = (int)wc_get_product_id_by_sku('oz-jelly-' . $kind . '-' . (int)$pack['productId']);
            $product = $copy['productId'] ? wc_get_product($copy['productId']) : false;
            $copy['available'] = !empty($pack['available']) && $product && $product->is_purchasable() && $product->is_in_stock();
            if ($product) {
                $copy['price'] = (float) wc_get_price_to_display($product);
                $copy['compareAt'] = $product->is_on_sale() ? (float) wc_get_price_to_display($product, array('price' => $product->get_regular_price())) : null;
            }
            $catalog[$kind][] = $copy;
        }
    }
    return $catalog;
}

// Never sell a new SKU until its receiver mapping has been verified.
add_filter('woocommerce_is_purchasable', static function ($purchasable, $product) {
    if (!$product->get_meta('_oz_jelly_base_id', true)) return $purchasable;
    if (function_exists('wp_get_environment_type') && wp_get_environment_type() === 'local') return $purchasable;
    return $purchasable && in_array((int)$product->get_id(), array_map('intval', (array)get_option('oz_jelly_payment_ready', [])), true);
}, 20, 2);
