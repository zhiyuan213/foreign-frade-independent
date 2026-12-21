<?php
namespace OzStore\Analytics;
defined('ABSPATH') || exit;

function signing_key() {
    // Bind to WooCommerce's existing checkout session without creating a tracking cookie.
    $session = function_exists('WC') ? WC()->session : null;
    return hash_hmac('sha256', (string)($session ? $session->get_customer_id() : ''), wp_salt('auth'));
}

function checkout_token() {
    $value = time().'.'.bin2hex(random_bytes(16));
    return $value.'.'.hash_hmac('sha256', $value, signing_key());
}

function reference($token) {
    if (!is_string($token) || !preg_match('/^(\d{10})\.([a-f0-9]{32})\.([a-f0-9]{64})$/D', $token, $m)) return '';
    $age = time() - (int)$m[1];
    if ($age < 0 || $age > 7200 || !hash_equals(hash_hmac('sha256', $m[1].'.'.$m[2], signing_key()), $m[3])) return '';
    return 'oz-'.substr(hash('sha256', $token), 0, 32);
}

function matched_visits($site, $ref) {
    global $wpdb;
    $p = $wpdb->prefix.'matomo_';
    return $wpdb->get_results($wpdb->prepare("SELECT DISTINCT l.idvisit AS visit, LOWER(HEX(v.idvisitor)) AS visitor, TIMESTAMPDIFF(SECOND,v.visit_last_action_time,UTC_TIMESTAMP()) AS idle
        FROM {$p}log_action n JOIN {$p}log_link_visit_action l ON l.idaction_name=n.idaction
        JOIN {$p}log_action a ON a.idaction=l.idaction_event_action
        JOIN {$p}log_action c ON c.idaction=l.idaction_event_category
        JOIN {$p}log_visit v ON v.idvisit=l.idvisit AND v.idsite=l.idsite
        WHERE l.idsite=%d AND n.type=12 AND n.hash=CRC32(%s) AND n.name=%s AND a.name='Begin checkout' AND c.name='Shop'
        AND l.server_time >= UTC_TIMESTAMP() - INTERVAL 24 HOUR LIMIT 2", $site, $ref, $ref));
}

function verify_conversion($row, $visit, $visitor, $total) {
    return (int)$row->visit === (int)$visit && $row->visitor === $visitor
        && round((float)$row->amount, 2) === round((float)$total, 2) ? 'verified' : 'mismatch';
}

function attribution_state($order, $state) {
    $order->update_meta_data('_oz_a_attribution', $state);
    if ($state === 'verified') $order->update_meta_data('_oz_a_matomo_recorded', 'yes');
    $order->save_meta_data();
}

function confirm_reference($order, $site, $id) {
    global $wpdb;
    $row = $wpdb->get_row($wpdb->prepare("SELECT idvisit AS visit, LOWER(HEX(idvisitor)) AS visitor, revenue AS amount
        FROM {$wpdb->prefix}matomo_log_conversion WHERE idsite=%d AND idgoal=0 AND idorder=%s LIMIT 1", $site, (string)$id));
    if (!$row) return false;
    attribution_state($order, verify_conversion($row, $order->get_meta('_oz_a_visit'), $order->get_meta('_oz_a_matomo_visitor'), $order->get_total()));
    return true;
}

function retry_reference($order, $id, $attempt, $reason) {
    if ($attempt < 5 && as_schedule_single_action(time()+60*(2**$attempt),'oz_a_record_matomo_purchase',[(int)$id,$attempt+1],'oz-store-analytics',true)) {
        attribution_state($order,'waiting');
    } else {
        attribution_state($order,$reason);
    }
}

function attribution_report($since, $until) {
    if (!function_exists('wc_get_orders')) return;
    $labels = ['verified'=>'已核验','legacy'=>'历史已上报','waiting'=>'等待重试','queued'=>'已排队','expired'=>'访问已超时','missing'=>'未匹配','ambiguous'=>'多个访问','mismatch'=>'转化不符','failed'=>'上报失败','unknown'=>'无归因记录'];
    $counts = array_fill_keys(array_keys($labels),0);
    $details = [];
    $page = 1;
    do {
        $batch = wc_get_orders(['type'=>'shop_order','date_paid'=>strtotime($since.' UTC').'...'.(strtotime($until.' UTC')-1),
            'limit'=>100,'page'=>$page++,'paginate'=>true,'orderby'=>'ID','order'=>'ASC']);
        foreach ($batch->orders as $order) {
            if ($order->get_meta('_ozpb_receiver') === 'yes') continue;
            $key = $order->get_meta('_oz_a_attribution') ?: ($order->get_meta('_oz_a_matomo_recorded') ? 'legacy' : 'unknown');
            if (!isset($labels[$key])) $key='unknown';
            $counts[$key]++;
            $details[] = '#'.$order->get_id().' '.$labels[$key];
        }
    } while ($page <= $batch->max_num_pages);
    $total = count($details);
    echo '<h3>付款归因核对（按付款时间，含历史付款）</h3><p>付款 '.$total.' 笔';
    foreach ($counts as $key=>$count) if ($count) echo ' · '.esc_html($labels[$key]).' '.$count;
    if ($total) echo ' · 严格核验覆盖率 '.round(100*$counts['verified']/$total,1).'%';
    echo '</p><details><summary>逐笔状态</summary>'.esc_html(implode(' ｜ ', $details)).'</details>';
}
