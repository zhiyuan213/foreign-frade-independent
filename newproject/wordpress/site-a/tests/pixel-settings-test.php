<?php
define('OZ_TIKTOK_TEST',true);
define('OZ_TIKTOK_ENABLED',true);
define('OZ_TIKTOK_PIXEL_ID','OLDPIXEL');
define('OZ_TIKTOK_ACCESS_TOKEN','server-secret');
define('OZ_TIKTOK_ALLOWED_HOSTS','example.com');
define('OZ_TIKTOK_CONSENT_MODE','grant');
define('OZ_TIKTOK_TEST_EVENT_CODE','SERVERTEST');
$GLOBALS['options']=[];
function add_action(...$args){}
function add_filter(...$args){}
function get_option($key,$default=false){return $GLOBALS['options'][$key]??$default;}
function add_settings_error(...$args){}
function sanitize_text_field($v){return trim((string)$v);}
require __DIR__.'/../mu-plugins/oz-tiktok-pixel.php';
require __DIR__.'/../mu-plugins/oz-pixel-settings.php';
function check($condition,$message){if(!$condition){fwrite(STDERR,"FAIL: $message\n");exit(1);}}
$method=new ReflectionMethod('Oz_TikTok_Pixel','config');$method->setAccessible(true);
check($method->invoke(null,'pixel_id')==='OLDPIXEL','默认沿用服务器配置');
$input=['enabled'=>'1','pixel_id'=>'NEWPIXEL','allowed_hosts'=>'shop.example.com','consent_mode'=>'denied','access_token'=>'','test_event_code'=>''];
$saved=oz_pixel_sanitize_tiktok($input);
$GLOBALS['options']['oz_tiktok_settings']=$saved;
check($method->invoke(null,'pixel_id')==='NEWPIXEL','后台像素 ID 覆盖服务器配置');
check($method->invoke(null,'access_token')==='server-secret','空令牌保留服务器令牌');
check($method->invoke(null,'consent_mode')==='denied','后台同意设置生效');
check($method->invoke(null,'test_event_code')==='', '空测试代码可覆盖服务器测试代码');
$GLOBALS['options']['oz_tiktok_settings']['access_token']='db-secret';
$saved=oz_pixel_sanitize_tiktok($input);check($saved['access_token']==='db-secret','空令牌保留原数据库令牌');
$bad=$input;$bad['allowed_hosts']='https://bad.example/path';check(oz_pixel_sanitize_tiktok($bad)===$GLOBALS['options']['oz_tiktok_settings'],'域名无效时保留原配置');
$bad=$input;$bad['pixel_id']='';check(oz_pixel_sanitize_tiktok($bad)===$GLOBALS['options']['oz_tiktok_settings'],'启用时必须填写像素 ID');
echo "PASS 统一像素设置与旧配置兼容\n";
