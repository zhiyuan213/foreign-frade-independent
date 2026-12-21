<?php
namespace OZPB;
defined('ABSPATH') || exit;

/** Catalog access is separate from order/payment operations. No credentials leave PHP. */
final class Catalog {
    public static function boot(): void {
        add_action('wp_ajax_ozpb_catalog', [self::class, 'ajax']);
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
    }

    public static function enqueue(string $hook): void {
        if (($_GET['page'] ?? '') !== 'ozpb' || Settings::role() !== 'receiver' || !current_user_can('manage_woocommerce')) return;
        wp_enqueue_script('selectWoo');
        wp_enqueue_style('select2', plugins_url('assets/css/select2.css', WC_PLUGIN_FILE), [], WC_VERSION);
        wp_enqueue_script('ozpb-admin-catalog', plugins_url('../assets/admin-catalog.js', __FILE__), ['jquery', 'selectWoo'], '1.4.1', true);
        wp_localize_script('ozpb-admin-catalog', 'OZPBCatalog', ['url' => admin_url('admin-ajax.php'), 'nonce' => wp_create_nonce('ozpb_catalog')]);
    }

    private static function product(\WC_Product $product): ?array {
        if ($product->get_status() !== 'publish' || !$product->is_type(['simple', 'variation'])) return null;
        $parent = $product->is_type('variation') ? wc_get_product($product->get_parent_id()) : null;
        if ($product->is_type('variation') && (!$parent || $parent->get_status() !== 'publish')) return null;
        $id = $parent ? $parent->get_id() : $product->get_id();
        $variation = $parent ? $product->get_id() : 0;
        $name = wp_strip_all_tags($product->get_name());
        if ($parent) {
            $attributes = wc_get_formatted_variation($product, true, false, true);
            if ($attributes) $name .= ' · ' . wp_strip_all_tags($attributes);
        }
        $sku = $product->get_sku();
        $currency = get_woocommerce_currency();
        $price = $product->get_price() !== '' ? wc_format_decimal($product->get_price(), 2) . ' ' . $currency : '未设置价格';
        return ['id' => $id . ':' . $variation, 'product_id' => $id, 'variation_id' => $variation,
            'name' => $name, 'sku' => $sku, 'price' => $product->get_price(), 'currency' => $currency,
            'text' => $name . ($sku ? ' [' . $sku . ']' : '') . ' — ' . $price];
    }

    public static function listing(array $request): array {
        $page = $request['page'] ?? 1;
        $query = $request['query'] ?? '';
        if (!is_int($page) || $page < 1 || $page > 1000 || !is_string($query) || strlen($query) > 200) throw new \InvalidArgumentException('商品搜索或页码无效。');
        $query = sanitize_text_field($query);
        $args = ['type' => ['simple', 'variation'], 'status' => 'publish', 'limit' => 20, 'page' => $page,
            'paginate' => true, 'orderby' => 'ID', 'order' => 'ASC'];
        if ($query !== '') {
            $skuId = wc_get_product_id_by_sku($query);
            if ($skuId) $args['include'] = [$skuId];
            else $args['s'] = $query;
        }
        $result = wc_get_products($args);
        $items = [];
        foreach ($result->products as $product) {
            $item = self::product($product);
            if ($item) $items[] = $item;
        }
        return ['source' => Settings::get('source'), 'items' => $items, 'page' => $page,
            'has_more' => $page < (int) $result->max_num_pages];
    }

    private static function identity(string $value): array {
        if (!preg_match('/^([1-9][0-9]{0,11}):(0|[1-9][0-9]{0,11})$/D', $value, $match)) throw new \InvalidArgumentException('商品选择无效，请从下拉框重新选择。');
        return [(int) $match[1], (int) $match[2]];
    }

    public static function resolve(array $ids): array {
        if (count($ids) > 200) throw new \InvalidArgumentException('一次最多解析 200 个商品。');
        foreach($ids as $id)if(!is_string($id))throw new \InvalidArgumentException('商品选择无效。');
        $items = [];
        foreach (array_unique($ids) as $key) {
            if (!is_string($key)) throw new \InvalidArgumentException('商品选择无效。');
            [$id, $variation] = self::identity($key);
            $product = wc_get_product($variation ?: $id);
            if (!$product) continue;
            $item = self::product($product);
            if ($item && $item['id'] === $key) $items[] = $item;
        }
        return ['source' => Settings::get('source'), 'items' => $items];
    }

    public static function remote(string $path, array $request): array {
        $response = Transport::request('POST', $path, $request, Settings::get('catalog_origin_ip'));
        if (($response['source'] ?? '') !== Settings::get('source') || !isset($response['items']) || !is_array($response['items'])) throw new \RuntimeException('A 站商品接口返回了其他站点或不完整的数据，请检查接口连接。');
        foreach ($response['items'] as $item) {
            if (!is_array($item) || !isset($item['id'], $item['text']) || !is_string($item['id']) || !is_string($item['text'])) throw new \RuntimeException('A 站商品数据格式无效。');
            self::identity($item['id']);
        }
        return $response;
    }

    public static function ajax(): void {
        if (!current_user_can('manage_woocommerce') || Settings::role() !== 'receiver') wp_send_json_error(['message' => '无权读取商品绑定列表。'], 403);
        if (!check_ajax_referer('ozpb_catalog', 'nonce', false)) wp_send_json_error(['message' => '页面已过期，请刷新后重试。'], 403);
        try {
            $side = sanitize_key($_POST['side'] ?? '');
            if (!in_array($side, ['a', 'b'], true)) throw new \InvalidArgumentException('站点选择无效。');
            $resolve = ($_POST['operation'] ?? '') === 'resolve';
            $data = $resolve ? ['ids' => array_map('sanitize_text_field', wp_unslash((array) ($_POST['ids'] ?? [])))] :
                ['query' => sanitize_text_field(wp_unslash($_POST['query'] ?? '')), 'page' => max(1, absint($_POST['page'] ?? 1))];
            $result = $side === 'a' ? self::remote($resolve ? '/catalog/resolve' : '/catalog', $data) :
                ($resolve ? self::resolve($data['ids']) : self::listing($data));
            wp_send_json_success($result);
        } catch (\Throwable $error) {
            wp_send_json_error(['message' => $error->getMessage()], 503);
        }
    }

    /** Preserve the v1.0 storage format; revalidate only when bindings actually change. */
    public static function validateMappings(array $sourceChoices, array $targetChoices, array $existing, bool $changedConnection = false): array {
        if (count($sourceChoices) !== count($targetChoices) || count($sourceChoices) > 200) throw new \InvalidArgumentException('商品绑定行无效，一次最多保存 200 行。');
        $mapping = []; $changed = [];
        foreach (array_values($sourceChoices) as $i => $source) {
            $target = array_values($targetChoices)[$i];
            if (!is_string($source) || !is_string($target) || !$source || !$target) throw new \InvalidArgumentException('第 '.($i+1).' 行需同时选择 A 商品和 B 商品，或删除整行。');
            self::identity($source); [$id, $variation] = self::identity($target);
            if (isset($mapping[$source])) throw new \InvalidArgumentException('同一个 A 商品或规格不能重复绑定。');
            $mapping[$source] = $variation ?: $id;
            if (isset($existing[$source]) && (int) $existing[$source] === $mapping[$source]) continue;
            $valid = self::resolve([$target]);
            if (!$valid['items']) throw new \InvalidArgumentException('所选 B 商品已下架、删除或规格不匹配，请重新选择。');
            $changed[] = $source;
        }
        if ($changed) {
            if($changedConnection)throw new \InvalidArgumentException('请先单独保存接口连接设置，再调整商品绑定。');
            $resolved = self::remote('/catalog/resolve', ['ids' => $changed]);
            $valid = array_column($resolved['items'], null, 'id');
            foreach ($changed as $source) if (!isset($valid[$source])) throw new \InvalidArgumentException('所选 A 商品已下架、删除或规格不匹配，请重新选择。');
        }
        return $mapping;
    }
}
