<?php
/**
 * KA recent-purchase tip: settings, mock pool, cron, real+mock merge, enqueue.
 */
namespace OzStore\RecentPurchases;

defined('ABSPATH') || exit;

require_once __DIR__ . '/recent-purchases-lib.php';

const OPTION = 'oz_ka_recent_purchases';
const CRON_HOOK = 'oz_ka_recent_purchases_daily_roll';
const DISPLAY_LIMIT = 10;
const REAL_LOOKBACK_DAYS = 5;
const MOCK_KEEP_DAYS = 7;
const MOCK_POOL_SIZE = 30;

function settings(): array {
    $raw = get_option(OPTION, []);
    if (!is_array($raw)) {
        $raw = [];
    }
    return [
        'enabled' => !empty($raw['enabled']),
        'mocks' => isset($raw['mocks']) && is_array($raw['mocks']) ? $raw['mocks'] : [],
        'rolled_on' => isset($raw['rolled_on']) ? (string) $raw['rolled_on'] : '',
    ];
}

function enabled(): bool {
    return settings()['enabled'];
}

function mock_path(): string {
    return get_template_directory() . '/assets/data/recent-purchases-mock.json';
}

function save_state(array $state): void {
    update_option(OPTION, [
        'enabled' => !empty($state['enabled']),
        'mocks' => isset($state['mocks']) && is_array($state['mocks']) ? array_values($state['mocks']) : [],
        'rolled_on' => isset($state['rolled_on']) ? (string) $state['rolled_on'] : '',
    ], false);
}

function mock_pool_needs_reseed(array $mocks): bool {
    if (count($mocks) < MOCK_POOL_SIZE) {
        return true;
    }
    foreach ($mocks as $row) {
        if (!is_array($row) || !isset($row['boxes']) || !is_numeric($row['boxes'])) {
            return true;
        }
    }
    return false;
}

/** Ensure 30 dated mocks exist; roll stale dates once the Sydney morning cutoff is reached. */
function ensure_mock_pool(): array {
    $state = settings();
    $now = new \DateTimeImmutable('now', new \DateTimeZone('Australia/Sydney'));
    $today = $now->format('Y/m/d');
    $mocks = $state['mocks'];

    if (mock_pool_needs_reseed($mocks)) {
        $templates = array_slice(load_mock_rows_from_file(mock_path()), 0, MOCK_POOL_SIZE);
        $mocks = distribute_mock_dates($templates, $today);
        $state['mocks'] = $mocks;
        $state['rolled_on'] = $today;
        save_state($state);
        return $mocks;
    }

    if ($now >= mock_roll_today($now) && $state['rolled_on'] !== $today) {
        $mocks = roll_stale_mock_dates($mocks, $today, MOCK_KEEP_DAYS);
        $state['mocks'] = $mocks;
        $state['rolled_on'] = $today;
        save_state($state);
    }

    return $mocks;
}

/** Map Woo product ID → pack box count from oz_pack_products. */
function product_boxes_map(): array {
    $map = [];
    foreach ((array) get_option('oz_pack_products', []) as $boxes => $id) {
        $id = (int) $id;
        $boxes = (int) $boxes;
        if ($id > 0 && $boxes > 0) {
            $map[$id] = $boxes;
        }
    }
    return $map;
}

function order_box_count(\WC_Order $order): int {
    $map = product_boxes_map();
    $total = 0;
    foreach ($order->get_items() as $item) {
        if (!$item instanceof \WC_Order_Item_Product) {
            continue;
        }
        $pid = (int) $item->get_product_id();
        $qty = max(1, (int) $item->get_quantity());
        $per = $map[$pid] ?? 1;
        $total += $per * $qty;
    }
    return max(1, $total);
}

/**
 * Real purchases from the last REAL_LOOKBACK_DAYS (site timezone), newest first.
 *
 * @return list<array{region:string,flag:string,maskedName:string,date:string}>
 */
function real_purchase_records(): array {
    if (!function_exists('wc_get_orders')) {
        return [];
    }
    $tz = wp_timezone();
    $end = new \DateTimeImmutable('now', $tz);
    $start = $end->modify('-' . REAL_LOOKBACK_DAYS . ' days')->setTime(0, 0, 0);

    $orders = wc_get_orders([
        'type' => 'shop_order',
        'status' => ['processing', 'completed', 'shipped'],
        'limit' => 50,
        'orderby' => 'date',
        'order' => 'DESC',
        'date_created' => $start->getTimestamp() . '...' . $end->getTimestamp(),
        'return' => 'objects',
    ]);

    $out = [];
    foreach ($orders as $order) {
        if (!$order instanceof \WC_Order) {
            continue;
        }
        $first = trim((string) $order->get_billing_first_name());
        $last = trim((string) $order->get_billing_last_name());
        $name = $first !== '' ? $first : $last;
        if ($name === '') {
            continue;
        }
        $created = $order->get_date_created();
        if (!$created) {
            continue;
        }
        $date = $created->setTimezone($tz)->format('Y/m/d');
        $geo = region_from_country((string) $order->get_billing_country());
        $out[] = to_display_record($geo['region'], $geo['flag'], $name, $date, order_box_count($order));
        if (count($out) >= DISPLAY_LIMIT) {
            break;
        }
    }
    return $out;
}

/**
 * @return list<array{region:string,flag:string,maskedName:string,date:string}>
 */
function records(?int $now = null): array {
    unset($now); // kept for call-site compat; pool uses site "today".
    $mocks = ensure_mock_pool();
    // Mix pool order before fill so mocks aren't time-sorted into the 10.
    shuffle($mocks);
    $merged = merge_display_records(real_purchase_records(), mocks_to_display($mocks), DISPLAY_LIMIT);
    // Newest of the 10 first; the other nine random each page load.
    return order_for_display($merged);
}

function load_mock_rows(): array {
    return load_mock_rows_from_file(mock_path());
}

function schedule_cron(): void {
    $event = wp_get_scheduled_event(CRON_HOOK);
    if ($event && !$event->schedule) {
        return;
    }
    if ($event && !wp_clear_scheduled_hook(CRON_HOOK)) {
        return;
    }
    $now = new \DateTimeImmutable('now', new \DateTimeZone('Australia/Sydney'));
    wp_schedule_single_event(next_mock_roll($now)->getTimestamp(), CRON_HOOK);
}

add_action('init', static function () {
    schedule_cron();
}, 20);

add_action(CRON_HOOK, static function () {
    schedule_cron();
    ensure_mock_pool();
});

add_action('admin_menu', static function () {
    add_submenu_page(
        'woocommerce',
        '近期购买提示',
        '近期购买提示',
        'manage_woocommerce',
        'oz-ka-recent-purchases',
        __NAMESPACE__ . '\\admin_page'
    );
});

function should_enqueue(): bool {
    if (!enabled()) {
        return false;
    }
    return is_front_page() || (function_exists('oz_is_ka_page') && oz_is_ka_page());
}

add_action('wp_enqueue_scripts', static function () {
    if (!should_enqueue()) {
        return;
    }
    $css = '/assets/css/recent-purchases.css';
    $js = '/assets/js/recent-purchases.js';
    $theme = get_template_directory();
    $uri = get_template_directory_uri();
    wp_enqueue_style(
        'oz-recent-purchases',
        $uri . $css,
        ['oz-purchase-first'],
        filemtime($theme . $css)
    );
    wp_enqueue_script(
        'oz-recent-purchases',
        $uri . $js,
        [],
        filemtime($theme . $js),
        true
    );
    wp_add_inline_script(
        'oz-recent-purchases',
        'window.OZ_RECENT_PURCHASES=' . wp_json_encode([
            'intervalMs' => 5000,
            'records' => records(),
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';',
        'before'
    );
}, 145);

function admin_page(): void {
    if (!current_user_can('manage_woocommerce')) {
        return;
    }
    $state = settings();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_admin_referer('oz_ka_recent_purchases_save');
        $state['enabled'] = isset($_POST['enabled']);
        if (isset($_POST['reseed_mocks'])) {
            $state['mocks'] = [];
            $state['rolled_on'] = '';
        }
        save_state($state);
        ensure_mock_pool();
        $state = settings();
        echo '<div class="notice notice-success"><p>设置已保存。</p></div>';
    } else {
        ensure_mock_pool();
        $state = settings();
    }
    $mock_count = count($state['mocks']);
    ?>
    <div class="wrap">
        <h1>近期购买提示</h1>
        <p>后台维护 <?php echo (int) MOCK_POOL_SIZE; ?> 条模拟购买（日期均摊近 <?php echo (int) MOCK_KEEP_DAYS; ?> 天；超过 <?php echo (int) MOCK_KEEP_DAYS; ?> 天的记录于悉尼时间每天早上 08:30 起更新为当天）。前台展示：近 <?php echo (int) REAL_LOOKBACK_DAYS; ?> 天真实订单优先，不足用模拟补满，合计 <?php echo (int) DISPLAY_LIMIT; ?> 条轮播。</p>
        <form method="post">
            <?php wp_nonce_field('oz_ka_recent_purchases_save'); ?>
            <p>
                <label>
                    <input type="checkbox" name="enabled" value="1" <?php checked($state['enabled']); ?>>
                    在 /ka 显示近期购买提示
                </label>
            </p>
            <p>当前模拟池：<strong><?php echo (int) $mock_count; ?></strong> 条；上次滚动日：<code><?php echo esc_html($state['rolled_on'] ?: '—'); ?></code></p>
            <p>
                <label>
                    <input type="checkbox" name="reseed_mocks" value="1">
                    重新生成 30 条模拟数据（打乱日期分布）
                </label>
            </p>
            <?php submit_button('保存设置'); ?>
        </form>
    </div>
    <?php
}
