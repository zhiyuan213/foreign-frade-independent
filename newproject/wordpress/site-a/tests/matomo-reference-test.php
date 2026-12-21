<?php
require __DIR__.'/matomo-purchase-delivery-test.php';
use function OzStore\Analytics\{checkout_token,reference,remember_visit,verify_conversion};
function wp_salt($s){return 'test';}
$token=checkout_token();
check(reference($token) && !reference($token.'1') && !reference(''), '签名');
$_POST['oz_checkout_ref']=$token;
$o=new Order();$o->meta=[];
$_SERVER['HTTP_DNT']='1';
remember_visit($o);
check(!$o->meta,'DNT');
unset($_SERVER['HTTP_DNT']);
remember_visit($o);
check($o->get_meta('_oz_a_ref')===reference($token),'订单保存摘要');
$row=(object)['visit'=>35,'visitor'=>'0123456789abcdef','amount'=>'10.00'];
check(verify_conversion($row,35,$row->visitor,10)==='verified','正确归因');
check(verify_conversion($row,36,$row->visitor,10)==='mismatch','错误访问');
check(verify_conversion($row,35,$row->visitor,11)==='mismatch','错误金额');
echo "PASS 结账引用和转化校验\n";
