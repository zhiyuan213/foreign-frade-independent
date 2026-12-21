<?php
/** Plugin Name: OZKAMA 店铺分析 */
namespace OzStore\Analytics;

defined('ABSPATH') || exit;

// WooCommerce's thank-you page can be opened before the gateway confirms payment.
// Keep native cart/product tracking; send purchases only from the payment event below.
define('MATOMO_WOOCOMMERCE_IGNORED_ORDER_STATUS', ['pending','on-hold','processing','shipped','completed','cancelled','failed','refunded','checkout-draft']);

add_filter('matomo_tracking_code_script', static function ($script) {
    $before = <<<'JS'
_paq.push(['setDoNotTrack',true]);
(function(){
  var page = new URL(location.href), clean = new URL(page.pathname, page.origin);
  ['utm_source','utm_medium','utm_campaign','utm_content','utm_term','mtm_source','mtm_medium','mtm_campaign'].forEach(function(key){
    if(page.searchParams.has(key)) clean.searchParams.set(key,page.searchParams.get(key));
  });
  clean.pathname=clean.pathname.replace(/\/(order-pay|order-received)\/[^/]+/,'/$1');
  _paq.push(['setCustomUrl', clean.href]);
  if(document.referrer) {
    var ref=new URL(document.referrer); _paq.push(['setReferrerUrl',ref.origin+'/']);
  }
})();
JS;
    $pageview = \WpMatomo\TrackingCode\TrackingCodeGenerator::TRACKPAGEVIEW;
    return str_replace($pageview, $before . "\n" . $pageview, $script);
});

require_once __DIR__.'/oz-analytics/attribution.php';

function remember_visit($order, $request = null) {
    if ($order->get_meta('_oz_a_ref') || $order->get_meta('_oz_a_matomo_visitor')) {
        $order->delete_meta_data('_oz_a_ref');
        $order->delete_meta_data('_oz_a_matomo_visitor');
    }
    if (!class_exists('WpMatomo\Site') || isset($_COOKIE['mtm_consent_removed']) || isset($_COOKIE['piwik_ignore'])
        || ($_SERVER['HTTP_DNT'] ?? '') === '1') { return; }
    $token = $request instanceof \WP_REST_Request ? ($request['extensions']['oz-analytics']['ref'] ?? '') : ($_POST['oz_checkout_ref'] ?? '');
    if ($ref = reference($token)) {
        $order->update_meta_data('_oz_a_ref', $ref);
        return;
    }
    $prefix = '_pk_id_' . (new \WpMatomo\Site())->get_current_matomo_site_id() . '_';
    foreach ($_COOKIE as $name => $value) {
        if (strpos($name, $prefix) === 0 && is_string($value) && preg_match('/^([0-9a-f]{16})\./i', $value, $m)) {
            $order->update_meta_data('_oz_a_matomo_visitor', strtolower($m[1]));
            return;
        }
    }
}
add_action('woocommerce_checkout_create_order', __NAMESPACE__.'\\remember_visit');
add_action('woocommerce_store_api_checkout_update_order_from_request', __NAMESPACE__.'\\remember_visit',10,2);

add_action('woocommerce_payment_complete', static function ($id) {
    $order = wc_get_order($id);
    if ($order && $order->is_paid() && ($order->get_meta('_oz_a_ref') || $order->get_meta('_oz_a_matomo_visitor')) && $order->get_meta('_ozpb_receiver') !== 'yes') {
        if ($order->get_meta('_oz_a_matomo_recorded') || $order->get_meta('_oz_a_attribution') === 'mismatch') return;
        $queued = as_enqueue_async_action('oz_a_record_matomo_purchase', [(int)$id, 0], 'oz-store-analytics', true);
        if ($queued && $order->get_meta('_oz_a_ref')) attribution_state($order,'queued');
    }
});

function purchase_recorded($site, $id) {
    global $wpdb;
    $table = $wpdb->prefix.'matomo_log_conversion';
    return (bool)$wpdb->get_var($wpdb->prepare("SELECT 1 FROM {$table} WHERE idsite=%d AND idgoal=0 AND idorder=%s LIMIT 1", $site, (string)$id));
}
add_action('oz_a_record_matomo_purchase', static function ($id, $attempt) {
    $order = wc_get_order($id);
    if (!$order || !$order->is_paid() || !class_exists('WpMatomo\Site')) { return; }
    $ref = $order->get_meta('_oz_a_ref');
    if ($order->get_meta('_ozpb_receiver') === 'yes') return;
    if ($ref) {
        $site = (new \WpMatomo\Site())->get_current_matomo_site_id();
        if (!$site) return retry_reference($order,$id,$attempt,'failed');
        if (confirm_reference($order,$site,$id)) return;
        $matches = matched_visits($site,$ref);
        if (!$matches) return retry_reference($order,$id,$attempt,'missing');
        if (count($matches) !== 1) return attribution_state($order,'ambiguous');
        // Avoid creating a new visit after the usual 30-minute inactivity timeout.
        if ($matches[0]->idle >= 1740) return attribution_state($order,'expired');
        $order->update_meta_data('_oz_a_visit',(int)$matches[0]->visit);
        $order->update_meta_data('_oz_a_matomo_visitor',$matches[0]->visitor);
        $order->save_meta_data();
    }
    $visitor = $order->get_meta('_oz_a_matomo_visitor');
    if (!preg_match('/^[a-f0-9]{16}$/D', $visitor) || $order->get_meta('_ozpb_receiver') === 'yes') { return; }
    $site = (new \WpMatomo\Site())->get_current_matomo_site_id();
    if (!$site) { return; }
    if (!$ref && purchase_recorded($site, $id)) {
        if (!$order->get_meta('_oz_a_matomo_recorded')) { $order->update_meta_data('_oz_a_matomo_recorded', 'yes'); $order->save_meta_data(); }
        return;
    }
    $items = [];
    foreach ($order->get_items() as $item) {
        $product = $item->get_product();
        $sku = $product && $product->get_sku() ? $product->get_sku() : (string)($item->get_variation_id() ?: $item->get_product_id());
        $items[] = [$sku,$item->get_name(),'',(float)$order->get_item_total($item),(int)$item->get_quantity()];
    }
    $data = ['idsite'=>$site,'rec'=>1,'apiv'=>1,'idgoal'=>0,'_id'=>$visitor,'bots'=>1,
        'url'=>home_url('/checkout/'),'ec_id'=>(string)$id,'revenue'=>$order->get_total(),
        'ec_st'=>$order->get_subtotal(),'ec_sh'=>$order->get_shipping_total(),'ec_tx'=>$order->get_total_tax(),
        'ec_dt'=>$order->get_discount_total(),'ec_items'=>wp_json_encode($items)];
    // The loopback listener reaches A directly; the public hostname routes server traffic to B.
    if ($ref) {
        unset($data['_id']);
        $data['cid'] = $visitor;
    }
    $endpoint = 'http://127.0.0.1:8091/wp-content/plugins/matomo/app/matomo.php';
    if (function_exists('wp_get_environment_type') && wp_get_environment_type() === 'local') {
        $endpoint = 'http://127.0.0.1/wp-content/plugins/matomo/app/matomo.php';
    }
    $response = wp_remote_post($endpoint,
        ['body'=>$data,'timeout'=>10,'redirection'=>0,'headers'=>['Host'=>wp_parse_url(home_url(),PHP_URL_HOST)]]);
    if ($ref) {
        if (!confirm_reference($order,$site,$id)) retry_reference($order,$id,$attempt,'failed');
        return;
    }
    if (!is_wp_error($response) && wp_remote_retrieve_response_code($response) === 200
        && str_starts_with(wp_remote_retrieve_body($response), 'GIF') && purchase_recorded($site, $id)) {
        $order->update_meta_data('_oz_a_matomo_recorded', 'yes');
        $order->save_meta_data();
    } elseif ($attempt < 5) {
        as_schedule_single_action(time()+60*(2**$attempt),'oz_a_record_matomo_purchase',[(int)$id,$attempt+1],'oz-store-analytics',true);
    } else {
        wc_get_logger()->error('Matomo purchase tracking failed for order '.(int)$id, ['source'=>'oz-store-analytics']);
    }
},10,2);

add_action('wp_footer', static function () {
    if (!class_exists('WpMatomo') || !\WpMatomo::$settings->is_tracking_enabled() || !function_exists('WC')) { return; }
    $checkout = is_checkout() && !is_wc_endpoint_url() && WC()->cart && !WC()->cart->is_empty();
    $cart = is_cart() && WC()->cart && !WC()->cart->is_empty();
    ?>
    <script>
    (() => {
        const record = action => (window._paq = window._paq || []).push(['trackEvent','Shop',action]);
        <?php if ($checkout) {
            $token = checkout_token();
            ?>
        const token = <?php echo wp_json_encode($token); ?>;
        const form = document.querySelector('form.checkout');
        if (form) {
            const field = document.createElement('input');
            field.type = 'hidden';
            field.name = 'oz_checkout_ref';
            field.value = token;
            form.appendChild(field);
        } else {
            window.wp?.data?.dispatch('wc/store/checkout')?.setExtensionData?.('oz-analytics','ref',token);
        }
        (window._paq = window._paq || []).push(['trackEvent','Shop','Begin checkout',<?php echo wp_json_encode(reference($token)); ?>]);
        <?php } ?>
        <?php if ($cart) { ?>record('Cart with items');<?php } ?>
        document.body.addEventListener('wc-blocks_added_to_cart', () => record('Cart with items'));
        if (window.jQuery) jQuery(document.body).on('added_to_cart', () => record('Cart with items'));
    })();
    </script>
    <?php
}, 100);

add_action('admin_menu', static function () {
    if (class_exists('WpMatomo\Site')) {
        add_menu_page('访客与转化','访客与转化','manage_options','oz-store-analytics',__NAMESPACE__.'\\dashboard','dashicons-chart-area',4);
    }
});

function dashboard() {
    global $wpdb;
    if (!current_user_can('manage_options')) { return; }
    $site = (new \WpMatomo\Site())->get_current_matomo_site_id();
    $period = isset($_GET['period']) && is_string($_GET['period']) ? $_GET['period'] : (isset($_GET['days']) && $_GET['days'] === '30' ? '30d' : '7d');
    if (!in_array($period, ['today','yesterday','7d','30d'], true)) { $period = '7d'; }
    $labels = ['today'=>'今天','yesterday'=>'昨天','7d'=>'近 7 天','30d'=>'近 30 天'];
    $utc = new \DateTimeZone('UTC');
    if ($period === 'today' || $period === 'yesterday') {
        $start = new \DateTimeImmutable('today', wp_timezone());
        if ($period === 'yesterday') { $start = $start->modify('-1 day'); }
        $end = $start->modify('+1 day');
        $since = $start->setTimezone($utc)->format('Y-m-d H:i:s');
        $until = $end->setTimezone($utc)->format('Y-m-d H:i:s');
    } else {
        $now = time();
        $since = gmdate('Y-m-d H:i:s', $now - ($period === '30d' ? 30 : 7) * 86400);
        $until = gmdate('Y-m-d H:i:s', $now + 1);
    }
    $live = \WpMatomo\Admin\Menu::get_matomo_reporting_url('General_Visitors','General_RealTime');
    $log = \WpMatomo\Admin\Menu::get_matomo_reporting_url('General_Visitors','Live_VisitorLog');
    echo '<div class="wrap oz-analytics"><style>
        .oz-analytics{max-width:1500px;margin:24px 24px 40px 4px;color:#15262e;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif}
        .oz-analytics *{box-sizing:border-box}.oz-analytics .oz-analytics-header{display:flex;align-items:center;justify-content:space-between;gap:24px;padding:24px 28px;border-radius:10px;background:#192e37;color:#fff}
        .oz-analytics .oz-analytics-header h1{padding:0;color:#fff;font-size:24px;font-weight:600;line-height:1.3}.oz-analytics .oz-analytics-header p{margin:8px 0 0;color:#cbd8d9;font-size:13px}
        .oz-analytics .oz-analytics-actions{display:flex;gap:8px;flex-wrap:wrap}.oz-analytics .oz-analytics-actions a{display:inline-flex;align-items:center;min-height:36px;padding:0 14px;border:1px solid #81979b;border-radius:6px;color:#fff;text-decoration:none;white-space:nowrap}.oz-analytics .oz-analytics-actions a:hover{background:#2c444a;color:#fff}
        .oz-analytics .oz-analytics-panel{margin-top:20px;background:#fff;border:1px solid #e1e7ea;border-radius:9px;overflow:hidden}.oz-analytics .oz-analytics-heading{padding:24px 24px 16px}.oz-analytics .oz-analytics-heading h2{margin:0;font-size:16px;font-weight:600;color:#15262e}.oz-analytics .oz-analytics-heading p{margin:8px 0 0;color:#60737b;font-size:13px;line-height:1.6}
        .oz-analytics .oz-analytics-toolbar{padding:0 24px 20px}.oz-analytics .oz-analytics-periods{display:inline-flex;flex-wrap:wrap;gap:4px;padding:4px;background:#edf1f2;border-radius:8px}.oz-analytics .oz-analytics-periods a{display:inline-flex;align-items:center;justify-content:center;min-height:36px;padding:0 16px;border-radius:5px;color:#40565d;text-decoration:none}.oz-analytics .oz-analytics-periods a:hover{background:#e0e9e7;color:#175b4c}.oz-analytics .oz-analytics-periods a[aria-current=page]{background:#fff;color:#176d5b;font-weight:600;box-shadow:0 1px 4px #102b3614}
        .oz-analytics a:focus-visible{outline:2px solid #176d5b;outline-offset:3px}.oz-analytics .oz-analytics-table-wrap{overflow-x:auto;border-top:1px solid #e5ebed}.oz-analytics table{width:100%;min-width:880px;border-collapse:collapse;text-align:right;font-variant-numeric:tabular-nums}.oz-analytics th{padding:12px 16px;background:#f6f8f9;color:#60737b;font-size:12px;font-weight:600;white-space:nowrap}.oz-analytics td{padding:16px;border-top:1px solid #edf1f2;color:#243a42;font-size:13px}.oz-analytics th:first-child,.oz-analytics td:first-child{text-align:left}.oz-analytics td:first-child{font-weight:600;min-width:180px;overflow-wrap:anywhere}.oz-analytics tbody tr:hover{background:#f8faf9}.oz-analytics .oz-analytics-empty{text-align:center!important;padding:32px;color:#667b81;font-weight:400!important}
        @media(max-width:782px){.oz-analytics{margin:16px 12px 32px 0}.oz-analytics .oz-analytics-header{align-items:flex-start;flex-direction:column;padding:20px}.oz-analytics .oz-analytics-heading{padding:20px 16px 12px}.oz-analytics .oz-analytics-toolbar{padding:0 16px 16px}.oz-analytics .oz-analytics-periods a{padding:0 12px}}
    </style><header class="oz-analytics-header"><div><h1>访客与转化</h1><p>查看流量来源与付款表现</p></div><div class="oz-analytics-actions"><a href="'.esc_url($live).'">实时访客</a><a href="'.esc_url($log).'">访问明细</a></div></header><section class="oz-analytics-panel"><div class="oz-analytics-heading"><h2>来源与付款</h2><p>按访问来源统计'.esc_html($labels[$period]).'（站点时区）。购物车与结账按发生相应操作的访问计数；付款按已记录的独立订单计数。</p></div><nav class="oz-analytics-toolbar" aria-label="选择统计时间"><div class="oz-analytics-periods">';
    foreach ($labels as $key => $label) {
        echo '<a'.($period === $key ? ' aria-current="page"' : '').' href="'.esc_url(add_query_arg(['page'=>'oz-store-analytics','period'=>$key],admin_url('admin.php'))).'">'.esc_html($label).'</a>';
    }
    echo '</div></nav>';
    attribution_report($since,$until);
    $p = $wpdb->prefix.'matomo_';
    $rows = $wpdb->get_results($wpdb->prepare("SELECT v.referer_type, v.referer_name,
        COUNT(*) AS visits, COUNT(DISTINCT v.idvisitor) AS visitors, SUM(v.visitor_returning>0) AS returning_visits,
        SUM(COALESCE(e.cart,0)) AS carts, SUM(COALESCE(e.checkout,0)) AS checkouts,
        SUM(COALESCE(c.orders,0)) AS orders, SUM(COALESCE(c.revenue,0)) AS revenue
        FROM {$p}log_visit v
        LEFT JOIN (SELECT l.idvisit, MAX(a.name='Cart with items') AS cart, MAX(a.name='Begin checkout') AS checkout
          FROM {$p}log_link_visit_action l JOIN {$p}log_action a ON a.idaction=l.idaction_event_action
          WHERE l.idsite=%d AND l.server_time >= %s AND l.server_time < %s AND a.name IN ('Cart with items','Begin checkout') GROUP BY l.idvisit) e ON e.idvisit=v.idvisit
        LEFT JOIN (SELECT idvisit, COUNT(DISTINCT idorder) AS orders, SUM(revenue) AS revenue FROM {$p}log_conversion
          WHERE idsite=%d AND server_time >= %s AND server_time < %s AND idgoal=0 GROUP BY idvisit) c ON c.idvisit=v.idvisit
        WHERE v.idsite=%d AND v.visit_last_action_time >= %s AND v.visit_last_action_time < %s GROUP BY v.referer_type, v.referer_name ORDER BY visits DESC",
        $site,$since,$until,$site,$since,$until,$site,$since,$until));
    echo '<div class="oz-analytics-table-wrap"><table><thead><tr>';
    foreach (['来源 / 活动','访客','访问','回访次数','有商品的购物车','开始结账','已付款订单','销售额（AUD）'] as $heading) {
        echo '<th>'.esc_html($heading).'</th>';
    }
    echo '</tr></thead><tbody>';
    $channels = [1=>'直接访问',2=>'搜索',3=>'推荐网站',6=>'推广活动',7=>'社交'];
    foreach ($rows as $row) {
        $source = ($channels[$row->referer_type] ?? '其他').' '.$row->referer_name;
        echo '<tr>';
        foreach ([$source,$row->visitors,$row->visits,$row->returning_visits,$row->carts,$row->checkouts,$row->orders,number_format_i18n($row->revenue,2)] as $v) {
            echo '<td>'.esc_html($v).'</td>';
        }
        echo '</tr>';
    }
    if (!$rows) { echo '<tr><td class="oz-analytics-empty" colspan="8">'.($wpdb->last_error?'报表查询失败':'此期间暂无访问').'</td></tr>'; }
    echo '</tbody></table></div></section></div>';
}

add_filter('the_content', static function ($html) {
    if (is_page('privacy-policy') && is_main_query() && in_the_loop() && shortcode_exists('matomo_opt_out_form')) {
        $html .= '<h2>Site analytics</h2><p>We use self-hosted Matomo and first-party cookies to measure visits, referrals, approximate location and shopping activity. You can change your tracking preference below.</p>'.do_shortcode('[matomo_opt_out_form language=en]');
    }
    return $html;
}, 20);
