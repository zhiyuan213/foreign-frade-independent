<?php
namespace WpMatomo { class Site { function get_current_matomo_site_id(){return 1;} } }
namespace {
define('ABSPATH',__DIR__); define('MATOMO_ANALYTICS_FILE','matomo.php');
$GLOBALS['hooks']=[]; $GLOBALS['exists']=false; $GLOBALS['retries']=[]; $GLOBALS['http']=[];
function add_action($h,$cb,...$a){$GLOBALS['hooks'][$h][]=$cb;} function add_filter(...$a){}
function wc_get_order($id){return $GLOBALS['order'];} function is_wp_error($v){return false;} function wp_remote_retrieve_response_code($v){return $v['status'];} function wp_remote_retrieve_body($v){return $v['body'];}
function wp_remote_post($url,$args){$GLOBALS['http'][]=[$url,$args];return ['status'=>200,'body'=>'GIF89a'];}
function plugins_url($x,$y){return 'https://example.test/'.$x;} function home_url($x=''){return 'https://public-a.example.com'.$x;} function wp_parse_url($x,$y){return parse_url($x,$y);} function wp_json_encode($v){return json_encode($v);}
function as_schedule_single_action(...$a){$GLOBALS['retries'][]=$a;} function wc_get_logger(){return new class{function error(...$x){}};}
class DB {public $prefix='wp_'; function prepare($q,...$args){return $q;} function get_var($q){return $GLOBALS['exists'] ? '1' : null;}}
$GLOBALS['wpdb']=new DB();
class Order {public $meta=['_oz_a_matomo_visitor'=>'0123456789abcdef'];function is_paid(){return true;} function get_meta($k){return $this->meta[$k]??'';} function update_meta_data($k,$v){$this->meta[$k]=$v;} function save_meta_data(){} function get_items(){return [];} function get_total(){return 10;} function get_subtotal(){return 10;} function get_shipping_total(){return 0;}function get_total_tax(){return 0;}function get_discount_total(){return 0;}}
$GLOBALS['order']=new Order();
require __DIR__.'/../mu-plugins/oz-store-analytics.php';
function check($x,$msg){if(!$x){fwrite(STDERR,"FAIL $msg\n");exit(1);}}
$cb=$GLOBALS['hooks']['oz_a_record_matomo_purchase'][0];$cb(1,0);
check(($GLOBALS['http'][0][0]??'')==='http://127.0.0.1:8091/wp-content/plugins/matomo/app/matomo.php','投递到 A 站内部追踪器');
check(empty($GLOBALS['order']->meta['_oz_a_matomo_recorded']) && count($GLOBALS['retries'])===1,'仅返回 GIF 不能标记成功');
$GLOBALS['exists']=true;$GLOBALS['http']=[];$GLOBALS['retries']=[];$cb(1,1);
check(($GLOBALS['order']->meta['_oz_a_matomo_recorded']??'')==='yes' && !$GLOBALS['http'],'已入库事件直接确认，避免重复上报');
echo "PASS Matomo 付款投递确认\n";
}
