<?php
// Standalone regression: execute the real checkout-summary hook.
define('ABSPATH', __DIR__);
$hooks=[];
function add_action($name,$callback,...$args){global $hooks;$hooks[$name][]=$callback;}
function add_filter(...$args){}
function get_template_directory(){return dirname(__DIR__);}
function __($s,$d=''){return $s;}
function _n($one,$many,$n,$d=''){return $n===1?$one:$many;}
function esc_html($s){return htmlspecialchars($s,ENT_QUOTES);}
function esc_attr($s){return esc_html($s);}
function esc_url($s){return esc_html($s);}
function esc_attr__($s,$d){return esc_attr(__($s,$d));}
function esc_html__($s,$d){return esc_html(__($s,$d));}
function wc_get_cart_url(){return '/cart/';}
function wp_kses_post($s){return $s;}
function WC(){return $GLOBALS['wc'];}
require dirname(__DIR__).'/functions.php';
$cart=new class {public $count=1;function is_empty(){return false;}function get_cart(){return [];}function get_cart_contents_count(){return $this->count;}function get_cart_subtotal(){return '$25.00';}};
$GLOBALS['wc']=(object)['cart'=>$cart];
foreach([1,2] as $n){$cart->count=$n;ob_start();$hooks['woocommerce_before_checkout_form'][0]();$html=ob_get_clean();
 if(preg_match('/\p{Han}/u',$html))throw new RuntimeException('Chinese hardcoded in English checkout summary');
 if(!str_contains($html,$n===1?'1 item':'2 items'))throw new RuntimeException('Incorrect item plural');
 if(!str_contains($html,'View cart'))throw new RuntimeException('Missing English cart action');
}
echo "PASS English checkout summary, cart action and item plurals\n";

// Reject Chinese source literals in public templates; translations belong in catalogs.
$files=array_merge(glob(dirname(__DIR__).'/*.php'),glob(dirname(__DIR__).'/inc/*.php'),glob(dirname(__DIR__).'/template-parts/*.php'));
foreach($files as $file){
 foreach(token_get_all(file_get_contents($file)) as $token){
  if(is_array($token) && in_array($token[0],[T_CONSTANT_ENCAPSED_STRING,T_INLINE_HTML],true) && preg_match('/\p{Han}/u',$token[1])){
   throw new RuntimeException('Hardcoded Chinese in '.basename($file).':'.$token[2]);
  }
 }
}
echo "PASS no Chinese literals in public PHP templates\n";
