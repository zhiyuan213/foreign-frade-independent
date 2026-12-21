<?php
define('ABSPATH', __DIR__);
class WooCommerce {}
$GLOBALS['hooks']=[];
function add_action($name,$callback,$priority=10){$GLOBALS['hooks'][$name][]=$callback;}
function add_filter($name,$callback,$priority=10){$GLOBALS['hooks'][$name][]=$callback;}
function esc_html($value){return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');}
function wc_get_order($id){return $GLOBALS['test_order'];}
function get_option($key,$default=''){return $GLOBALS['hpos']??$default;}
function current_user_can($cap){return true;}
require __DIR__.'/../mu-plugins/oz-orders-list.php';
function check($x,$message){if(!$x){fwrite(STDERR,"FAIL: $message\n");exit(1);}}
check(isset($GLOBALS['hooks']['admin_menu']), '订单应有一级菜单');
foreach (['yes'=>'admin.php?page=wc-orders','no'=>'edit.php?post_type=shop_order'] as $mode=>$url) {
 $GLOBALS['hpos']=$mode; $GLOBALS['menu']=[]; foreach($GLOBALS['hooks']['admin_menu'] as $cb) $cb();
 $entries=array_values(array_filter($GLOBALS['menu'],fn($entry)=>($entry[2]??'')===$url));
 check(count($entries)===1 && $entries[0][1]==='edit_shop_orders','订单入口指向当前 WooCommerce 订单页面并保留权限');
}
foreach (['manage_woocommerce_page_wc-orders_columns', 'manage_edit-shop_order_columns'] as $hook) {
 check(isset($GLOBALS['hooks'][$hook]), '订单列表应注册支付方式列');
 $columns = ['order_number'=>'订单', 'order_total'=>'总计', 'order_actions'=>'操作'];
 foreach ($GLOBALS['hooks'][$hook] as $cb) $columns = $cb($columns);
 check(($columns['oz_payment_method'] ?? '') === '支付方式', '支付方式列标题');
}
class TestOrder { function __construct(public $title, public $method) {} function get_payment_method_title(){return $this->title;} function get_payment_method(){return $this->method;} }
foreach (['woocommerce_shop_order_list_table_custom_column', 'manage_shop_order_posts_custom_column'] as $hook) {
 check(isset($GLOBALS['hooks'][$hook]), '订单列表应注册支付方式内容');
 foreach ([['PayPal & Card', 'paypal', 'PayPal &amp; Card'], ['', 'bacs', 'bacs'], ['', '', '—']] as [$title, $method, $expected]) {
  $GLOBALS['test_order'] = new TestOrder($title, $method);
  ob_start(); foreach ($GLOBALS['hooks'][$hook] as $cb) $cb('oz_payment_method', $hook === 'manage_shop_order_posts_custom_column' ? 12 : $GLOBALS['test_order']); $output = ob_get_clean();
  check($output === $expected, '支付方式内容应安全显示并处理空值');
 }
}
echo "PASS 订单一级菜单和支付方式\n";
