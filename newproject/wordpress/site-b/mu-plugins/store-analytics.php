<?php
/** Plugin Name: Jelly Bag 店铺分析 */
namespace AlderHide\Analytics;

defined('ABSPATH') || exit;

// WooCommerce's thank-you page can be opened before the gateway confirms payment.
// Keep native cart/product tracking; send purchases only from the payment event below.
define('MATOMO_WOOCOMMERCE_IGNORED_ORDER_STATUS', ['pending','on-hold','processing','completed','cancelled','failed','refunded','checkout-draft']);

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

function remember_visit($order) {
    if (!class_exists('WpMatomo\Site') || isset($_COOKIE['mtm_consent_removed']) || isset($_COOKIE['piwik_ignore'])
        || ($_SERVER['HTTP_DNT'] ?? '') === '1') { return; }
    $prefix = '_pk_id_' . (new \WpMatomo\Site())->get_current_matomo_site_id() . '_';
    foreach ($_COOKIE as $name => $value) {
        if (strpos($name, $prefix) === 0 && is_string($value) && preg_match('/^([0-9a-f]{16})\./i', $value, $m)) {
            $order->update_meta_data('_ah_matomo_visitor', strtolower($m[1]));
            return;
        }
    }
}
add_action('woocommerce_checkout_create_order', __NAMESPACE__.'\\remember_visit');
add_action('woocommerce_store_api_checkout_update_order_from_request', __NAMESPACE__.'\\remember_visit');

add_action('woocommerce_payment_complete', static function ($id) {
    $order = wc_get_order($id);
    if ($order && $order->is_paid() && $order->get_meta('_ah_matomo_visitor') && $order->get_meta('_ozpb_receiver') !== 'yes') {
        as_enqueue_async_action('ah_record_matomo_purchase', [(int)$id, 0], 'ah-analytics', true);
    }
});

add_action('ah_record_matomo_purchase', static function ($id, $attempt) {
    $order = wc_get_order($id);
    if (!$order || !$order->is_paid() || $order->get_meta('_ah_matomo_recorded') || !class_exists('WpMatomo\Site')) { return; }
    $visitor = $order->get_meta('_ah_matomo_visitor');
    if (!preg_match('/^[a-f0-9]{16}$/D', $visitor) || $order->get_meta('_ozpb_receiver') === 'yes') { return; }
    $items = [];
    foreach ($order->get_items() as $item) {
        $product = $item->get_product();
        $sku = $product && $product->get_sku() ? $product->get_sku() : (string)($item->get_variation_id() ?: $item->get_product_id());
        $items[] = [$sku,$item->get_name(),'',(float)$order->get_item_total($item),(int)$item->get_quantity()];
    }
    $site = (new \WpMatomo\Site())->get_current_matomo_site_id();
    $data = ['idsite'=>$site,'rec'=>1,'apiv'=>1,'idgoal'=>0,'_id'=>$visitor,'bots'=>1,
        'url'=>home_url('/checkout/'),'ec_id'=>(string)$id,'revenue'=>$order->get_total(),
        'ec_st'=>$order->get_subtotal(),'ec_sh'=>$order->get_shipping_total(),'ec_tx'=>$order->get_total_tax(),
        'ec_dt'=>$order->get_discount_total(),'ec_items'=>wp_json_encode($items)];
    // WordPress, cron and the tracker share this private Docker network.
    $response = wp_remote_post('http://wordpress/wp-content/plugins/matomo/app/matomo.php',
        ['body'=>$data,'timeout'=>10,'redirection'=>0,'headers'=>['Host'=>wp_parse_url(home_url(),PHP_URL_HOST)]]);
    if (!is_wp_error($response) && wp_remote_retrieve_response_code($response) === 200
        && str_starts_with(wp_remote_retrieve_body($response), 'GIF')) {
        $order->update_meta_data('_ah_matomo_recorded', 'yes');
        $order->save_meta_data();
    } elseif ($attempt < 5) {
        as_schedule_single_action(time()+60*(2**$attempt),'ah_record_matomo_purchase',[(int)$id,$attempt+1],'ah-analytics',true);
    } else {
        wc_get_logger()->error('Matomo purchase tracking failed for order '.(int)$id, ['source'=>'ah-analytics']);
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
        <?php if ($checkout) { ?>record('Begin checkout');<?php } ?>
        <?php if ($cart) { ?>record('Cart with items');<?php } ?>
        document.body.addEventListener('wc-blocks_added_to_cart', () => record('Cart with items'));
        if (window.jQuery) jQuery(document.body).on('added_to_cart', () => record('Cart with items'));
    })();
    </script>
    <?php
}, 100);

add_action('admin_menu', static function () {
    if (class_exists('WpMatomo\Site')) {
        add_submenu_page('woocommerce','访客与转化','访客与转化','manage_options','ah-analytics',__NAMESPACE__.'\\dashboard');
    }
});

function dashboard() {
    global $wpdb;
    if (!current_user_can('manage_options')) { return; }
    $site = (new \WpMatomo\Site())->get_current_matomo_site_id();
    $days = isset($_GET['days']) && $_GET['days'] === '30' ? 30 : 7;
    $live = \WpMatomo\Admin\Menu::get_matomo_reporting_url('General_Visitors','General_RealTime');
    $log = \WpMatomo\Admin\Menu::get_matomo_reporting_url('General_Visitors','Live_VisitorLog');
    echo '<div class="wrap"><h1>访客与转化</h1><p><a class="button" href="'.esc_url($live).'">实时访客</a> <a class="button" href="'.esc_url($log).'">访问明细</a></p><h2>来源与付款</h2><p>';
    foreach ([7,30] as $period) {
        echo '<a class="button" href="'.esc_url(add_query_arg(['page'=>'ah-analytics','days'=>$period],admin_url('admin.php'))).'">近 '.$period.' 天</a> ';
    }
    echo '</p><p>按访问来源统计最近 '.(int)$days.' 天。购物车与结账按发生相应操作的访问计数；付款按已记录的独立订单计数。</p>';
    $p = $wpdb->prefix.'matomo_';
    $since = gmdate('Y-m-d H:i:s', time()-$days*DAY_IN_SECONDS);
    $rows = $wpdb->get_results($wpdb->prepare("SELECT v.referer_type, v.referer_name,
        COUNT(*) AS visits, COUNT(DISTINCT v.idvisitor) AS visitors, SUM(v.visitor_returning>0) AS returning_visits,
        SUM(COALESCE(e.cart,0)) AS carts, SUM(COALESCE(e.checkout,0)) AS checkouts,
        SUM(COALESCE(c.orders,0)) AS orders, SUM(COALESCE(c.revenue,0)) AS revenue
        FROM {$p}log_visit v
        LEFT JOIN (SELECT l.idvisit, MAX(a.name='Cart with items') AS cart, MAX(a.name='Begin checkout') AS checkout
          FROM {$p}log_link_visit_action l JOIN {$p}log_action a ON a.idaction=l.idaction_event_action
          WHERE l.idsite=%d AND l.server_time >= %s AND a.name IN ('Cart with items','Begin checkout') GROUP BY l.idvisit) e ON e.idvisit=v.idvisit
        LEFT JOIN (SELECT idvisit, COUNT(DISTINCT idorder) AS orders, SUM(revenue) AS revenue FROM {$p}log_conversion
          WHERE idsite=%d AND server_time >= %s AND idgoal=0 GROUP BY idvisit) c ON c.idvisit=v.idvisit
        WHERE v.idsite=%d AND v.visit_last_action_time >= %s GROUP BY v.referer_type, v.referer_name ORDER BY visits DESC",
        $site,$since,$site,$since,$site,$since));
    echo '<table class="widefat striped"><thead><tr>';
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
    if (!$rows) { echo '<tr><td colspan="8">'.($wpdb->last_error?'报表查询失败':'此期间暂无访问').'</td></tr>'; }
    echo '</tbody></table></div>';
}

add_filter('the_content', static function ($html) {
    if (is_page('privacy-policy') && is_main_query() && in_the_loop() && shortcode_exists('matomo_opt_out_form')) {
        $html .= '<h2>Site analytics</h2><p>We use self-hosted Matomo and first-party cookies to measure visits, referrals, approximate location and shopping activity. You can change your tracking preference below.</p>'.do_shortcode('[matomo_opt_out_form language=en]');
    }
    return $html;
}, 20);
