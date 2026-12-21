<?php
define('ABSPATH',__DIR__);
function add_action(...$args){} function add_filter(...$args){}
function wc_get_is_paid_statuses(){return ['processing','completed'];}
function wc_get_order_statuses(){return ['wc-pending'=>'Pending','wc-cancelled'=>'Cancelled','wc-processing'=>'Processing','wc-completed'=>'Completed'];}
function is_email($value){return filter_var($value,FILTER_VALIDATE_EMAIL)!==false;}
$GLOBALS['calls']=[]; $GLOBALS['answers']=[];
function wc_get_orders($args){$GLOBALS['calls'][]=$args;return array_shift($GLOBALS['answers']) ?: [];}
require __DIR__.'/../mu-plugins/oz-repeat-customer.php';
function check($ok,$msg){if(!$ok){fwrite(STDERR,"FAIL $msg\n");exit(1);}}
function order($id,$user,$email,$time){return new class($id,$user,$email,$time){private $id,$user,$email,$time;function __construct($i,$u,$e,$t){$this->id=$i;$this->user=$u;$this->email=$e;$this->time=$t;}function get_id(){return $this->id;}function get_customer_id(){return $this->user;}function get_billing_email(){return $this->email;}function get_date_created(){return $this->time ? new DateTimeImmutable('@'.$this->time) : null;}};}
$GLOBALS['answers']=[[11]];check(oz_is_repeat_order(order(21,0,'Client@example.com',100000)), '访客邮箱匹配');$q=$GLOBALS['calls'][0];check($q['billing_email']==='client@example.com' && $q['date_paid']==='<100000' && $q['exclude']===[21],'只查当前订单前的付款，排除当前订单');check(in_array('shipped',$q['status'],true) && !in_array('refunded',$q['status'],true),'状态口径');
$GLOBALS['calls']=[];$GLOBALS['answers']=[[],[12]];check(oz_is_repeat_order(order(22,7,'guest@example.com',200000)),'账号无历史时按邮箱查找');check($GLOBALS['calls'][0]['customer_id']===7 && $GLOBALS['calls'][1]['billing_email']==='guest@example.com','账号优先且兼容访客邮箱');
$GLOBALS['calls']=[];$GLOBALS['answers']=[[]];check(!oz_is_repeat_order(order(23,0,'new@example.com',300000)),'首次购买不标复购');
$GLOBALS['calls']=[];check(!oz_is_repeat_order(order(24,0,'',300000)) && !$GLOBALS['calls'],'无身份信息不匹配');
$GLOBALS['calls']=[];check(!oz_is_repeat_order(order(25,0,'a@example.com',null)) && !$GLOBALS['calls'],'无下单时间不匹配');
$GLOBALS['calls']=[];$GLOBALS['answers']=[[],[99]];check(oz_order_customer_label(order(31,0,'same@example.com',400000))==='多次下单','此前有取消或未付款订单标记多次下单');
$q=end($GLOBALS['calls']);check($q['date_created']==='<400000' && in_array('wc-cancelled',$q['status'],true) && !isset($q['date_paid']),'多次下单包括已取消且限定此前创建');
$GLOBALS['calls']=[];$GLOBALS['answers']=[[98]];check(oz_order_customer_label(order(32,0,'paid@example.com',500000))==='复购','此前已付款优先标复购');
$GLOBALS['calls']=[];$GLOBALS['answers']=[[],[]];check(oz_order_customer_label(order(33,0,'new@example.com',600000))==='', '首次下单无标签');
echo "PASS 复购与多次下单识别\n";
