<?php
namespace OzStore\Analytics;
if (PHP_SAPI !== 'cli' || getenv('WORDPRESS_DB_HOST') !== 'db') exit(1);
$_SERVER['HTTP_HOST']='localhost:8092';
require '/var/www/html/wp-load.php';
if (wp_get_environment_type() !== 'local' || home_url() !== 'http://localhost:8092') exit('local only');
function wc_get_order($id){return $GLOBALS['fixture'];}
class Fixture extends \WC_Order {
    public function is_paid(){return true;}
    public function save_meta_data(){}
}
$fixture = new Fixture();
$fixture->set_total(110);
$token = checkout_token();
$_POST['oz_checkout_ref']=$token;
remember_visit($fixture);
$ref = reference($token);
$id=random_int(100000000,999999999);
$base=['idsite'=>1,'rec'=>1,'apiv'=>1,'bots'=>1,'url'=>home_url('/checkout/')];
foreach ([['new_visit'=>1,'idgoal'=>0,'revenue'=>110,'ec_items'=>'[["demo","Demo","",110,1]]'],['e_c'=>'Shop','e_a'=>'Begin checkout','e_n'=>$ref]] as $action) {
    wp_remote_post('http://127.0.0.1/wp-content/plugins/matomo/app/matomo.php',['body'=>$base+$action,'headers'=>['Host'=>'localhost','User-Agent'=>'Mozilla/5.0 local-test/'.$id]]);
}
global $wpdb;
$matches=matched_visits(1,$ref);
if (count($matches)!==1) throw new \Exception('checkout event missing');
$visit=(int)$matches[0]->visit;
function conversions($visit){
    global $wpdb;
    return $wpdb->get_results("SELECT idvisit,idgoal,idorder,revenue FROM wp_matomo_log_conversion WHERE idvisit=$visit");
}
$before=conversions($visit);
do_action('oz_a_record_matomo_purchase',$id,0);
do_action('oz_a_record_matomo_purchase',$id,1);
$after=conversions($visit);
echo json_encode([$before,$after,$fixture->get_meta('_oz_a_attribution'),$wpdb->last_error]).PHP_EOL;
if (count($before)!==1 || $before[0]->idgoal!=-1 || count($after)!==1 || $after[0]->idorder!=$id || $fixture->get_meta('_oz_a_attribution')!=='verified') exit(1);
$fixture=new Fixture();
$fixture->set_total(110);
remember_visit($fixture);
$wpdb->query("UPDATE wp_matomo_log_visit SET visit_last_action_time=UTC_TIMESTAMP()-INTERVAL 1 HOUR WHERE idvisit=$visit");
do_action('oz_a_record_matomo_purchase',$id+1,0);
if ($fixture->get_meta('_oz_a_attribution')!=='expired') throw new \Exception('expired visit');
wp_remote_post('http://127.0.0.1/wp-content/plugins/matomo/app/matomo.php',['body'=>$base+$action+['new_visit'=>1,'cid'=>bin2hex(random_bytes(8))],'headers'=>['Host'=>'localhost']]);
do_action('oz_a_record_matomo_purchase',$id+1,0);
if ($fixture->get_meta('_oz_a_attribution')!=='ambiguous' || purchase_recorded(1,$id+1)) throw new \Exception('ambiguous visit');
echo "PASS expired and ambiguous visits\n";
