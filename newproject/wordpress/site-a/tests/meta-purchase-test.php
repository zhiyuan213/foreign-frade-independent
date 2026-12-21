<?php
define('ABSPATH', __DIR__);
define('DAY_IN_SECONDS',86400);
function add_action(...$args){}
function add_filter(...$args){}
function apply_filters($name,$v){return $v;}
function get_option($key,$default){return ['pixel_id'=>'123','capi_token'=>'test','enable_capi'=>'yes'];}
function absint($v){return abs((int)$v);}
function get_current_blog_id(){return 1;}
function get_post_meta($id,$key,$single){return $GLOBALS['meta'][$key]??'';}
function update_post_meta($id,$key,$val){$GLOBALS['meta'][$key]=$val;}
function current_time($t){return 'now';}
function wc_get_order($id){return $GLOBALS['order'];}
function wc_get_checkout_url(){return 'https://example.org/checkout/?key=secret';}
function is_email($v){return false;}
function wp_json_encode($v){return json_encode($v);}
function wp_remote_post($url,$args){
    if(str_contains($url,'test'))throw new Exception('Token in URL');
    $GLOBALS['events'][]=json_decode($args['body'],true)['data'][0];
    return [];
}
function is_wp_error($v){return false;}
function wp_remote_retrieve_response_code($v){return 200;}
function wp_remote_retrieve_body($v){return json_encode(['events_received'=>$GLOBALS['received']]);}
function as_schedule_single_action(...$args){$GLOBALS['retry']=$args;return 1;}
function is_admin(){return false;}
function is_order_received_page(){return true;}
function get_query_var(...$args){return 42;}
function check($ok){if(!$ok)throw new Exception('Failed at '.debug_backtrace()[0]['line']);}
$wpdb=new class {
    function prepare(...$args){return '';}
    function get_var($sql){return 1;}
};
$order=new class {
    public $paid=false,$meta=[],$notes=[];
    function get_id(){return 42;}
    function get_order_key(){return 'private';}
    function get_meta($k){return $this->meta[$k]??'';}
    function update_meta_data($k,$v){$this->meta[$k]=$v;}
    function is_paid(){return $this->paid;}
    function get_date_paid(){return $GLOBALS['paidAt'];}
    function get_items(){return [];}
    function get_currency(){return 'AUD';}
    function get_total(){return 75;}
    function add_order_note($msg){$this->notes[]=$msg;}
    function __call($name,$args){return '';}
};
require __DIR__.'/../mu-plugins/meta-pixel-privacy.php';
$m=Meta_Pixel_Privacy::instance();
$paidAt=new DateTime('-1 hour');
$events=[];$received=0;
$m->deliver_purchase(42);
$order->paid=true;
$order->meta['_ozpb_receiver']='yes';
$m->deliver_purchase(42);
$order->meta=[];
check(!$events);
$_COOKIE['_fbp']='fb.1.1234567890123.123';
$m->stamp_order_entry_from_order($order);
$m->deliver_purchase(42);
check(!isset($meta['_meta_pixel_purchase_sent']) && $retry[2]===[42,1]);
$e=$events[0];
check($e['event_time']===$paidAt->getTimestamp() && $e['event_id']==='purchase_42');
check($e['user_data']['fbp']===$_COOKIE['_fbp'] && !str_contains($e['event_source_url'],'key'));
$received=1;
$m->deliver_purchase(42,1);
$m->deliver_purchase(42);
check(count($events)===2 && isset($meta['_meta_pixel_purchase_sent']));
ob_start();$m->output_page_events();check(ob_get_clean()==='');
$_GET['key']='private';
ob_start();$m->output_page_events();$js=ob_get_clean();
check(str_contains($js,'purchase_42') && str_contains($js,"'track','Purchase'"));
echo "PASS\n";
