<?php
namespace WpMatomo { class Site { public function get_current_matomo_site_id(){return 1;} } }
namespace WpMatomo\Admin { class Menu { public static function get_matomo_reporting_url($a,$b){return 'https://example.test/';} } }
namespace {
define('ABSPATH', __DIR__);
$GLOBALS['hooks']=[];
function add_action($name,$callback,...$rest){$GLOBALS['hooks'][$name][]=$callback;}
function add_filter(...$args){}
function add_menu_page(...$args){$GLOBALS['menu']=$args;}
function add_submenu_page(...$args){$GLOBALS['submenu']=$args;}
function current_user_can($x){return true;}
function wp_timezone(){return new DateTimeZone('Australia/Sydney');}
function admin_url($x){return 'https://example.test/wp-admin/'.$x;}
function add_query_arg($args,$url){return $url.'?'.http_build_query($args);}
function esc_url($x){return $x;}
function esc_html($x){return htmlspecialchars((string)$x);}
function number_format_i18n($n,$d){return number_format($n,$d);}
class MockDb {public $prefix='wp_'; public $last_error=''; public $query; public $args; function prepare($q,...$args){$this->query=$q;$this->args=$args;return $q;} function get_results($q){return [];}}
$GLOBALS['wpdb']=new MockDb();
require __DIR__.'/../mu-plugins/oz-store-analytics.php';
foreach ($GLOBALS['hooks']['admin_menu'] as $cb) $cb();
function check($ok,$message){if(!$ok){fwrite(STDERR,"FAIL: $message\n");exit(1);}}
check(isset($GLOBALS['menu']) && $GLOBALS['menu'][2]==='manage_options' && $GLOBALS['menu'][3]==='oz-store-analytics' && $GLOBALS['menu'][6]<5,'一级菜单应位于文章前');
foreach (['today','yesterday'] as $period) {
 $_GET=['period'=>$period]; ob_start(); \OzStore\Analytics\dashboard(); $html=ob_get_clean();
 check(strpos($html,'今天')!==false && strpos($html,'昨天')!==false,'显示日期筛选');
 $args=$GLOBALS['wpdb']->args; check(count($args)===9,'所有统计均使用开始及结束时间');
 $tz=wp_timezone();$start=new DateTimeImmutable('today',$tz); if($period==='yesterday') $start=$start->modify('-1 day');
 $end=$start->modify('+1 day');$utc=new DateTimeZone('UTC');
 check($args[1]===$start->setTimezone($utc)->format('Y-m-d H:i:s') && $args[2]===$end->setTimezone($utc)->format('Y-m-d H:i:s'),'日期边界按站点时区转换 UTC');
 check($args[1]===$args[4] && $args[1]===$args[7] && $args[2]===$args[5] && $args[2]===$args[8],'所有统计时间范围一致');
}
echo "PASS 菜单位置与日期筛选\n";
}
