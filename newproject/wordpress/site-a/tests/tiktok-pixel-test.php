<?php
function add_action(...$args) {}
function add_filter(...$args) {}
function wp_parse_url($url, $component) { return parse_url($url, $component); }
function home_url($path) { return 'http://localhost'.$path; }
function is_admin() { return false; }
function wp_json_encode($value, $flags = 0) { return json_encode($value, $flags); }
function sanitize_text_field($value) { return $value; }
function wp_unslash($value) { return $value; }
function is_product() { return false; }
function is_checkout() { return false; }
$GLOBALS['tiktok_test_consents'] = [];
function get_option($key) { return $GLOBALS['tiktok_test_consents'][$key] ?? false; }
function wp_salt($scheme) { return 'test-salt'; }
$raw_token = str_repeat('a', 64);
$_COOKIE['oz_tiktok_consent_id'] = $raw_token.'.'.hash_hmac('sha256', $raw_token, wp_salt('auth'));
$GLOBALS['tiktok_test_consents']['oz_tt_consent_'.hash('sha256', $raw_token)] = 'yes:'.(time()+3600);
define('OZ_TIKTOK_ENABLED', true);
define('OZ_TIKTOK_PIXEL_ID', 'DC4P8BRC77U205ON87TG');
define('OZ_TIKTOK_ALLOWED_HOSTS', 'localhost');
define('OZ_TIKTOK_CONSENT_MODE', 'grant');
define("OZ_TIKTOK_TEST", true);
require __DIR__.'/../mu-plugins/oz-tiktok-pixel.php';
function check($ok, $message) { if (!$ok) { fwrite(STDERR, "FAIL: $message\n"); exit(1); } }
$item = new class {
 function get_variation_id(){return 12;} function get_product_id(){return 5;}
 function get_quantity(){return 2;} function get_total(){return 18;}
};
$contents = Oz_TikTok_Pixel::order_contents([$item]);
check($contents === [['content_id'=>'12','quantity'=>2,'price'=>9.0]], 'order payload uses variation ID and excludes name');
check(Oz_TikTok_Pixel::event_id('CompletePayment', 123) === 'oz-CompletePayment-123', 'stable event ID');
check(Oz_TikTok_Pixel::response_ok(200, '{"code":0}') === true, 'API success');
check(Oz_TikTok_Pixel::response_ok(200, '{"code":400}') === false, 'API rejection');
check(Oz_TikTok_Pixel::response_ok(500, '{"code":0}') === false, 'HTTP failure');
ob_start(); Oz_TikTok_Pixel::base(); $script = ob_get_clean();
check(strpos($script, 'ttq._i') !== false && strpos($script, 'ttq._t') !== false && strpos($script, 'ttq._o') !== false, 'official loader initializes pixel state');
check(strpos($script, 'DC4P8BRC77U205ON87TG') !== false, 'loader uses configured pixel ID');
$_COOKIE['oz_tiktok_cart'] = json_encode([['contents'=>[['content_id'=>'11','content_name'=>'sensitive' ]], 'value'=>1, 'currency'=>'AUD']]);
ob_start(); Oz_TikTok_Pixel::pages(); $html = ob_get_clean();
check(strpos($html, 'content_name') === false && strpos($html, 'sensitive') === false, 'cart event never emits product name');
$order = new class { function get_meta($key){return '';}};
check(Oz_TikTok_Pixel::order_consent($order), 'default reporting permits orders without consent record');
unset($_COOKIE['oz_tiktok_consent_id']);
$_COOKIE['oz_tiktok_consent'] = 'no';
ob_start(); Oz_TikTok_Pixel::base(); $html = ob_get_clean();
check(strpos($html, 'DC4P8BRC77U205ON87TG') !== false, 'default reporting loads without consent even when an old cookie exists');
ob_start(); Oz_TikTok_Pixel::consent_ui(); $ui=ob_get_clean();
check($ui === '', 'default reporting does not display consent UI');
echo "TikTok tests passed\n";
