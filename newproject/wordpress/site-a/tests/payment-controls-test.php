<?php
define('ABSPATH', __DIR__);
function add_action(...$a) {}
function add_filter($key,$cb,...$a) { $GLOBALS['callbacks'][$key]=$cb; }
function get_option($k,$d) { return $GLOBALS['options'][$k] ?? $d; }
function update_option($k,$v,...$args) { $GLOBALS['options'][$k]=$v; }
function current_user_can($cap) {return $cap==='manage_woocommerce';}
function check_admin_referer($key) {}
function admin_url($path) {return $path;}
function esc_url($url) {return $url;}
function wp_safe_redirect($url) {throw new RuntimeException('redirect');}
require __DIR__.'/../mu-plugins/oz-payment-controls.php';
use const OzPaymentControls\{LINK,LINK_SETTINGS,OPTION};
function verify($ok) {if (!$ok) throw new Exception('failed');}
verify(OzPaymentControls\settings()[LINK]==='no');
$options=[LINK_SETTINGS=>['enabled'=>'yes','phone'=>'test']];
foreach ([['oz_flypay'=>'yes'],['oz_flypay'=>'yes','has_link_control'=>'1'],['oz_flypay'=>'yes','has_link_control'=>'1',LINK=>'yes']] as $i=>$data) {
    $_POST=$data;
    try {OzPaymentControls\save();} catch(RuntimeException $e){verify($e->getMessage()==='redirect');}
    verify($options[LINK_SETTINGS]===['enabled'=>$i===1?'no':'yes','phone'=>'test']);
    verify($options[OPTION]===['oz_flypay'=>'yes','ozpb'=>'no']);
    verify(isset(OzPaymentControls\visible_gateways([LINK=>1])[LINK])===($i!==1));
}
$fields=$callbacks['woocommerce_settings_api_form_fields_'.LINK](['enabled'=>[],'phone'=>[]]);
verify(!isset($fields['enabled']) && isset($fields['phone']));
echo "PASS\n";
