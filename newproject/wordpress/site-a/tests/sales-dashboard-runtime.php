<?php
// Run only with WordPress loaded; all fixtures use connection-local TEMPORARY tables.
use function OzStore\SalesDashboard\sales;
use function OzStore\SalesDashboard\analytics;
use function OzStore\SalesDashboard\trend;
use function OzStore\SalesDashboard\window;
if(!defined('ABSPATH'))exit(1);
function ozdash_assert($yes,$message){if(!$yes)throw new RuntimeException($message);}
global $wpdb;$original=$wpdb->prefix;$fixture='ozdash_test_';$site=(int)(new \WpMatomo\Site())->get_current_matomo_site_id();$tables=[];
try {
 $schemas=[
 'wc_orders'=>'id bigint, parent_order_id bigint, type varchar(30), status varchar(30), currency varchar(10), total_amount decimal(26,8), date_created_gmt datetime',
 'wc_order_operational_data'=>'order_id bigint,date_paid_gmt datetime',
 'wc_orders_meta'=>'order_id bigint,meta_key varchar(100),meta_value varchar(100)',
 'matomo_log_link_visit_action'=>'idvisit bigint,idvisitor binary(8),idsite int,server_time datetime,idaction_event_action int,idaction_event_category int',
 'matomo_log_conversion'=>'idvisit bigint,idvisitor binary(8),idsite int,server_time datetime,idgoal int,idorder varchar(100)',
 'matomo_log_action'=>'idaction int,name varchar(200)',
 'matomo_log_visit'=>'idvisit bigint,idsite int,referer_type int,referer_name varchar(100),idvisitor binary(8),visit_last_action_time datetime',
 ];
 foreach($schemas as $name=>$schema){$table=$fixture.$name;$tables[]=$table;ozdash_assert($wpdb->query("CREATE TEMPORARY TABLE $table ($schema)")!==false,'create fixture');}
 $wpdb->query("INSERT INTO {$fixture}wc_orders VALUES (1,0,'shop_order','wc-processing','AUD',100,'2026-11-12 22:00:00'),(2,0,'shop_order','wc-pending','AUD',200,'2026-11-12 22:00:00'),(3,0,'shop_order','trash','AUD',300,'2026-11-12 22:00:00'),(4,0,'shop_order','wc-completed','AUD',400,'2026-11-12 22:00:00'),(5,0,'shop_order','wc-completed','AUD',500,'2026-11-12 22:00:00'),(6,0,'shop_order','wc-completed','USD',600,'2026-11-12 22:00:00'),(7,1,'shop_order_refund','wc-completed','AUD',-10,'2026-11-12 23:00:00'),(8,0,'shop_order','wc-refunded','AUD',80,'2026-11-12 22:00:00'),(9,0,'shop_order','wc-processing','AUD',900,'2026-11-13 04:00:00')");
 foreach(range(1,9) as $id)$wpdb->query("INSERT INTO {$fixture}wc_order_operational_data VALUES ($id,'".($id===9?'2026-11-13 04:00:00':'2026-11-12 22:00:00')."')");
 $wpdb->query("INSERT INTO {$fixture}wc_orders_meta VALUES(4,'_ozpb_receiver','yes'),(5,'_ozpb_paid_config_environment','sandbox')");
 $wpdb->query("INSERT INTO {$fixture}matomo_log_action VALUES (1,'Shop'),(2,'Cart with items'),(3,'Begin checkout')");
 $wpdb->query("INSERT INTO {$fixture}matomo_log_visit VALUES(1,$site,1,'','visitor1','2026-11-13 03:59:59'),(2,$site,2,'Google','visitor1','2026-11-13 03:55:00'),(4,$site,1,'','visitor2','2026-11-13 03:54:59'),(5,$site,1,'','visitor3','2026-11-13 04:00:01'),(6,99999,1,'','visitor4','2026-11-13 03:59:59')");
 // Session 1 straddles midnight, with repeated cart events; visitors are not counted twice.
 $wpdb->query("INSERT INTO {$fixture}matomo_log_link_visit_action VALUES(1,'visitor1',$site,'2026-11-12 12:59:59',2,1),(1,'visitor1',$site,'2026-11-12 13:00:00',2,1),(1,'visitor1',$site,'2026-11-12 14:00:00',2,1),(1,'visitor1',$site,'2026-11-12 15:00:00',3,1),(2,'visitor2',$site,'2026-11-13 04:00:00',3,1),(3,'visitor3',99999,'2026-11-12 15:00:00',2,1)");
 $wpdb->query("INSERT INTO {$fixture}matomo_log_conversion VALUES(1,'visitor1',$site,'2026-11-12 16:00:00',0,'1'),(1,'visitor1',$site,'2026-11-12 16:01:00',0,'1'),(1,'visitor1',$site,'2026-11-12 16:02:00',1,NULL)");
 $originalUser=get_current_user_id();$admin=get_users(['role'=>'administrator','number'=>1])[0];wp_set_current_user($admin->ID);
 $wpdb->prefix=$fixture;
 $w=window([],new DateTimeImmutable('2026-11-13 15:00:00',new DateTimeZone('Australia/Sydney')));
 $s=sales($w['start'],$w['end'],'AUD');ozdash_assert($s['amount']===180.0&&$s['orders']===2,'paid/refunded parents, pending/trash/sandbox/receiver excluded');ozdash_assert($s['refunds']===10.0&&$s['net']===170.0&&$s['aov']===90.0,'refund and net math');ozdash_assert($s['other_currencies']===['USD'],'currency isolation');
 $t=trend($w,'AUD');ozdash_assert(array_sum(array_column($t,'amount'))===180.0,'trend matches sales');
 $a=analytics($w['start'],$w['end'],true);ozdash_assert($a['visitors']===1&&$a['visits']===1,'event boundary and site isolation');ozdash_assert($a['carts']===1&&$a['checkouts']===1,'deduplicate events');ozdash_assert($a['tracked_orders']===1&&$a['paid_visits']===1&&abs($a['rate']-100.0)<0.00001,'deduplicate orders and goals');ozdash_assert((int)$a['sources'][0]['orders']===1,'source conversion not multiplied by actions');
 try{$live=\OzStore\SalesDashboard\live_visitors($w['end']->getTimestamp());ozdash_assert($live['visitors']===1,'live 5 minute boundary, visitor deduplication, future and other site exclusion');wp_set_current_user(0);try{\OzStore\SalesDashboard\live_visitors();throw new LogicException('live permission missing');}catch(RuntimeException $e){}}finally{wp_set_current_user($originalUser);}
 echo "PASS isolated SQL fixtures: sales/refunds/currencies/exclusions, chart, time boundaries, visitor/source/conversion deduplication\n";
} finally {$wpdb->prefix=$original;foreach($tables as $t)$wpdb->query("DROP TEMPORARY TABLE IF EXISTS $t");}
