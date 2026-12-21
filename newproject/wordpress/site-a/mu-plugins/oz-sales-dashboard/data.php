<?php
namespace OzStore\SalesDashboard;
defined('ABSPATH') || exit;

function rows(string $sql): array {
    global $wpdb;
    $old=$wpdb->suppress_errors(true);
    try {$data=$wpdb->get_results($sql,ARRAY_A);if($wpdb->last_error)throw new \RuntimeException('统计查询暂时不可用，请稍后重试。');return $data??[];}
    finally {$wpdb->suppress_errors($old);}
}
function query(string $sql, ...$args): array {global $wpdb;return rows($wpdb->prepare($sql,...$args));}

// Only aggregate this store's original paid orders; receiver copies and explicit sandbox payments are excluded.
function paid_source(): array {
    global $wpdb;$p=$wpdb->prefix;
    if (!class_exists('Automattic\WooCommerce\Utilities\OrderUtil') || !\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()) throw new \RuntimeException('当前订单存储模式不受此报表支持，请联系管理员。');
    $exclude="NOT EXISTS (SELECT 1 FROM {$p}wc_orders_meta m WHERE m.order_id=o.id AND ((m.meta_key='_ozpb_receiver' AND m.meta_value='yes') OR (m.meta_key='_ozpb_paid_config_environment' AND m.meta_value='sandbox')))";
    return ["{$p}wc_orders o JOIN {$p}wc_order_operational_data d ON d.order_id=o.id", "o.type='shop_order' AND o.status IN ('wc-processing','wc-shipped','wc-completed','wc-refunded') AND $exclude",$exclude];
}
function sales(\DateTimeImmutable $start,\DateTimeImmutable $end,string $currency): array {
    global $wpdb;[$from,$where,$exclude]=paid_source();$p=$wpdb->prefix;
    $paid=query("SELECT o.currency,COUNT(*) orders,COALESCE(SUM(o.total_amount),0) amount FROM $from WHERE $where AND d.date_paid_gmt >= %s AND d.date_paid_gmt < %s GROUP BY o.currency",utc($start),utc($end));
    $refunds=query("SELECT o.currency,COALESCE(SUM(ABS(r.total_amount)),0) amount FROM {$p}wc_orders r JOIN {$p}wc_orders o ON o.id=r.parent_order_id WHERE r.type='shop_order_refund' AND r.status<>'trash' AND o.type='shop_order' AND o.status<>'trash' AND $exclude AND r.date_created_gmt >= %s AND r.date_created_gmt < %s GROUP BY o.currency",utc($start),utc($end));
    $pending=query("SELECT COUNT(*) orders FROM {$p}wc_orders o
        LEFT JOIN {$p}wc_order_operational_data d ON d.order_id=o.id
        WHERE o.type='shop_order' AND o.status='wc-pending' AND d.date_paid_gmt IS NULL
        AND o.date_created_gmt >= %s AND o.date_created_gmt < %s AND $exclude",utc($start),utc($end))[0];
    $result=['amount'=>0.0,'orders'=>0,'pending_orders'=>(int)$pending['orders'],'refunds'=>0.0,'aov'=>0.0,'net'=>0.0,'other_currencies'=>[]];
    foreach($paid as $row) {if($row['currency']!==$currency){$result['other_currencies'][]=$row['currency'];continue;}$result['amount']=(float)$row['amount'];$result['orders']=(int)$row['orders'];}
    foreach($refunds as $row) {if($row['currency']!==$currency){$result['other_currencies'][]=$row['currency'];continue;}$result['refunds']=(float)$row['amount'];}
    $result['aov']=$result['orders']?$result['amount']/$result['orders']:0.0;$result['net']=$result['amount']-$result['refunds'];
    $result['other_currencies']=array_values(array_unique($result['other_currencies']));return $result;
}
function trend(array $w,string $currency): array {
    global $wpdb;[$from,$where]=paid_source();$bins=buckets($w);if(!$bins)return [];
    $case='CASE';$args=[];
    foreach($bins as $i=>$bin){$case.=" WHEN d.date_paid_gmt < %s THEN $i";$args[]=utc($bin['end']);}
    $case.=' END';$args[]=utc($w['start']);$args[]=utc($w['end']);$args[]=$currency;
    foreach(query("SELECT $case bucket,COUNT(*) orders,SUM(o.total_amount) amount FROM $from WHERE $where AND d.date_paid_gmt >= %s AND d.date_paid_gmt < %s AND o.currency=%s GROUP BY bucket",...$args) as $row) {
        $i=(int)$row['bucket'];if(isset($bins[$i])){$bins[$i]['amount']=(float)$row['amount'];$bins[$i]['orders']=(int)$row['orders'];}
    }
    return $bins;
}
function analytics(\DateTimeImmutable $start,\DateTimeImmutable $end,bool $sources=false): array {
    global $wpdb;
    if(!class_exists('WpMatomo\Site'))throw new \RuntimeException('Matomo 尚未启用，销售统计不受影响。');
    $site=(int)(new \WpMatomo\Site())->get_current_matomo_site_id();if(!$site)throw new \RuntimeException('尚未找到站点的 Matomo 数据。');
    $p=$wpdb->prefix.'matomo_';$a=utc($start);$b=utc($end);
    // Event time, not mutable visit_last_action_time: cross-midnight sessions are counted in each active period.
    $active=$wpdb->prepare("SELECT idvisit,idvisitor FROM {$p}log_link_visit_action WHERE idsite=%d AND server_time >= %s AND server_time < %s UNION SELECT idvisit,idvisitor FROM {$p}log_conversion WHERE idsite=%d AND server_time >= %s AND server_time < %s",$site,$a,$b,$site,$a,$b);
    $visits=rows("SELECT COUNT(DISTINCT idvisit) visits,COUNT(DISTINCT idvisitor) visitors FROM ($active) active")[0];
    $events=query("SELECT COUNT(DISTINCT CASE WHEN a.name='Cart with items' THEN l.idvisit END) carts,COUNT(DISTINCT CASE WHEN a.name='Begin checkout' THEN l.idvisit END) checkouts FROM {$p}log_link_visit_action l JOIN {$p}log_action a ON a.idaction=l.idaction_event_action JOIN {$p}log_action cat ON cat.idaction=l.idaction_event_category AND cat.name='Shop' WHERE l.idsite=%d AND l.server_time >= %s AND l.server_time < %s AND a.name IN ('Cart with items','Begin checkout')",$site,$a,$b)[0];
    $conversion=query("SELECT COUNT(DISTINCT idorder) tracked_orders,COUNT(DISTINCT idvisit) paid_visits FROM {$p}log_conversion WHERE idsite=%d AND server_time >= %s AND server_time < %s AND idgoal=0 AND idorder IS NOT NULL AND idorder<>''",$site,$a,$b)[0];
    $r=array_map('intval',array_merge($visits,$events,$conversion));$r['rate']=$r['visits']?100*$r['paid_visits']/$r['visits']:null;$r['sources']=[];
    if($sources) {
        $paid=$wpdb->prepare("SELECT idvisit,COUNT(DISTINCT idorder) orders FROM {$p}log_conversion WHERE idsite=%d AND server_time >= %s AND server_time < %s AND idgoal=0 AND idorder IS NOT NULL AND idorder<>'' GROUP BY idvisit",$site,$a,$b);
        $r['sources']=rows("SELECT v.referer_type,v.referer_name,COUNT(*) visits,COUNT(DISTINCT active.idvisitor) visitors,SUM(COALESCE(c.orders,0)) orders,SUM(c.idvisit IS NOT NULL) paid_visits FROM ($active) active JOIN {$p}log_visit v ON v.idvisit=active.idvisit AND v.idsite=$site LEFT JOIN ($paid) c ON c.idvisit=active.idvisit GROUP BY v.referer_type,v.referer_name ORDER BY visits DESC LIMIT 10");
    }
    return $r;
}
function report(array $w): array {
    if(!current_user_can('manage_woocommerce'))throw new \RuntimeException('无权查看店铺经营数据。');
    $currency=get_woocommerce_currency();$key='oz_sales_v2_'.md5(implode('|',[$w['start']->format('c'),$w['end']->format('Y-m-d H:i'),$w['previous_start']->format('c'),$w['previous_end']->format('Y-m-d H:i'),$currency]));
    $cached=get_transient($key);if(is_array($cached))return $cached;
    $data=['currency'=>$currency,'updated_at'=>time(),'sales'=>null,'previous_sales'=>null,'analytics'=>null,'previous_analytics'=>null,'trend'=>[],'sales_error'=>'','analytics_error'=>''];
    try{$data['sales']=sales($w['start'],$w['end'],$currency);$data['previous_sales']=sales($w['previous_start'],$w['previous_end'],$currency);$data['trend']=trend($w,$currency);}
    catch(\Throwable $e){$data['sales_error']='订单统计暂时不可用，请稍后重试；未将异常显示为零销售。';}
    try{$data['analytics']=analytics($w['start'],$w['end'],true);$data['previous_analytics']=analytics($w['previous_start'],$w['previous_end']);}
    catch(\Throwable $e){$data['analytics_error']='访客数据暂时不可用，请检查 Matomo；销售数据仍以订单为准。';}
    if(!$data['sales_error']&&!$data['analytics_error'])set_transient($key,$data,30);
    return $data;
}

function live_visitors(?int $now=null): array {
    global $wpdb;
    if(!current_user_can('manage_woocommerce'))throw new \RuntimeException('无权查看实时访客。');
    if(!class_exists('WpMatomo\Site'))throw new \RuntimeException('访客数据暂时不可用。');
    $site=(int)(new \WpMatomo\Site())->get_current_matomo_site_id();
    if(!$site)throw new \RuntimeException('访客数据暂时不可用。');
    $now=$now??time();
    $row=query("SELECT COUNT(DISTINCT idvisitor) visitors FROM {$wpdb->prefix}matomo_log_visit WHERE idsite=%d AND visit_last_action_time >= %s AND visit_last_action_time <= %s",$site,gmdate('Y-m-d H:i:s',$now-300),gmdate('Y-m-d H:i:s',$now))[0];
    return ['visitors'=>(int)$row['visitors'],'updated_at'=>wp_date('H:i:s',$now),'timestamp'=>$now,'window_minutes'=>5];
}
