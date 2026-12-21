<?php
namespace OzStore\Bogo;
defined('ABSPATH') || exit;

const OPTION = 'oz_bogo_offer';
const PRICES = [1 => 50, 2 => 100, 3 => 150];

function settings() {
    return (array)get_option(OPTION, []) + ['enabled'=>false, 'end'=>0, 'products'=>[], 'prices'=>PRICES];
}
function active() {
    $s = settings();
    return $s['enabled'] && $s['end'] > time() && count($s['products']) === 3;
}
function title($n) {
    return sprintf('Buy %d Get %d Free', $n, $n);
}

add_action('admin_menu', static function () {
    add_submenu_page('woocommerce', '买一送一活动', '买一送一活动', 'manage_woocommerce', 'oz-bogo', __NAMESPACE__.'\\admin_page');
});
function admin_page() {
    $s = settings();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_admin_referer('oz_bogo_save');
        $enabled = isset($_POST['enabled']);
        $raw = sanitize_text_field(wp_unslash($_POST['end'] ?? ''));
        $date = $raw ? \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $raw, wp_timezone()) : false;
        $end = $date ? $date->getTimestamp() : 0;
        $prices = [];
        foreach (PRICES as $n=>$default) {
            $input = sanitize_text_field(wp_unslash($_POST['price_'.$n] ?? ''));
            if (!preg_match('/^\d+(\.\d{1,2})?$/D', $input) || (float)$input <= 0) {
                wp_die('套餐价格必须大于零，最多可有两位小数。', '', ['back_link'=>true]);
            }
            $prices[$n] = wc_format_decimal($input, 2);
        }
        if (($raw && (!$date || $date->format('Y-m-d\TH:i') !== $raw)) || ($enabled && $end <= time())) {
            wp_die('开启活动时，请填写未来的有效截止时间。', '', ['back_link'=>true]);
        }
        if ($enabled) {
            try { $s['products'] = prepare_products($prices); }
            catch (\Throwable $e) { wp_die(esc_html($e->getMessage()), '', ['back_link'=>true]); }
        }
        $s = compact('enabled','end','prices') + $s;
        update_option(OPTION,$s);
        \WC_Cache_Helper::get_transient_version('shipping', true);
        echo '<div class="notice notice-success"><p>活动设置已保存。</p></div>';
    }
    ?>
    <div class="wrap"><h1>买一送一活动</h1><form method="post">
    <?php wp_nonce_field('oz_bogo_save'); ?>
    <p><label><input type="checkbox" name="enabled" value="1" <?php checked($s['enabled']); ?>> 开启活动</label></p>
    <p><label>截止时间（<?php echo esc_html(wp_timezone_string()); ?>）
    <input type="datetime-local" name="end" value="<?php echo esc_attr($s['end'] ? wp_date('Y-m-d\TH:i',$s['end']) : ''); ?>"></label></p>
    <?php foreach (PRICES as $n=>$default): ?>
    <p><label><?php echo esc_html("买{$n}送{$n}".($n>1?' · 包邮':'').'（AUD）'); ?>
    <input type="number" required min="0.01" step="0.01" name="price_<?php echo (int)$n; ?>" value="<?php echo esc_attr($s['prices'][$n] ?? $default); ?>"></label></p>
    <?php endforeach; submit_button('保存设置'); ?></form></div>
    <?php
}

function prepare_products($prices) {
    $regular = (array)get_option('oz_pack_products', []);
    $base = wc_get_product($regular[1] ?? 0);
    if (!$base) { throw new \RuntimeException('找不到常规单盒商品。'); }
    $ids = [];
    foreach ($prices as $n=>$price) {
        $sku = 'OZ-KOJ-BOGO-'.$n;
        $id = wc_get_product_id_by_sku($sku);
        $p = $id ? wc_get_product($id) : new \WC_Product_Simple();
        if ($id && (int)$p->get_meta('_oz_bogo_boxes') !== $n) { throw new \RuntimeException('活动 SKU 已被其他商品使用。'); }
        $p->set_sku($sku);
        $p->set_name('Kamagra Oral Jelly — '.title($n).' ('.(2*$n).' Boxes)');
        $p->set_catalog_visibility('hidden');
        $p->set_status('publish');
        $p->set_image_id($base->get_image_id());
        $p->set_tax_status($base->get_tax_status());
        $p->set_tax_class($base->get_tax_class());
        $p->set_shipping_class_id($base->get_shipping_class_id());
        $p->set_regular_price($price);
        $p->set_price($price);
        $p->update_meta_data('_oz_bogo_boxes',$n);
        $ids[$n] = $p->save();
    }
    return $ids;
}

function packs() {
    $offers = [];
    foreach (settings()['products'] as $n=>$id) {
        $p = wc_get_product($id);
        if (!$p) { continue; }
        $total = 2*$n;
        $offers[] = [
            'id'=>(string)$n,'productId'=>$id,'boxes'=>$total,'label'=>title($n),'sublabel'=>'',
            'price'=>(float)wc_get_price_to_display($p),'compareAt'=>null,
            'badge'=>$n===2?'MOST POPULAR':($n===3?'BEST VALUE':''),
            'note'=>sprintf(__('%1$d boxes / %2$d sachets', 'ozkamagra'), $total, $total * 7), 'shippingBadge'=>$n>1 ? __('Free Shipping', 'ozkamagra') : '',
            'available'=>$p->is_purchasable() && $p->is_in_stock(),
        ];
    }
    return $offers;
}

add_filter('woocommerce_is_purchasable', static function ($ok,$product) {
    return $product->get_meta('_oz_bogo_boxes') ? $ok && active() : $ok;
},10,2);
add_filter('woocommerce_shipping_free_shipping_is_available', static function ($available,$package) {
    foreach ($package['contents'] as $line) {
        if ((int)$line['data']->get_meta('_oz_bogo_boxes') >= 2 && active()) { return true; }
    }
    return $available;
},10,2);
add_action('woocommerce_checkout_create_order_line_item', static function ($item,$key,$line) {
    $n = (int)$line['data']->get_meta('_oz_bogo_boxes');
    if ($n) {
        if (!active()) { throw new \Exception('This offer has ended. Please select a regular pack.'); }
        $item->add_meta_data('Free boxes included', $n * $line['quantity'], true);
    }
},10,3);
add_action('wp_enqueue_scripts', static function () {
    if (!oz_is_ka_page() || !active()) { return; }
    foreach (['css','js'] as $ext) {
        $path='/assets/'.$ext.'/bogo.'.$ext;
        $url=get_template_directory_uri().$path;
        $version=filemtime(get_template_directory().$path);
        if ($ext==='css') { wp_enqueue_style('oz-bogo',$url,[],$version); }
        else { wp_enqueue_script('oz-bogo',$url,[],$version,true); }
    }
},150);
