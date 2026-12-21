<?php
namespace OzStore\SalesDashboard;
defined('ABSPATH') || exit;
function amount($value): string {return number_format_i18n((float)$value,2);}
function number($value): string {return number_format_i18n((float)$value,0);}
function delta(float $now,float $before,bool $reverse=false): void {
    $d=change($now,$before);$tone=$d['direction'];if($reverse)$tone=['up'=>'down','down'=>'up','flat'=>'flat'][$tone];
    echo '<span class="ozs-delta '.esc_attr($tone).'">'.esc_html(($d['direction']==='up'?'↗ ':($d['direction']==='down'?'↘ ':'' )).$d['text']).'</span>';
}
function metric(string $label,$value,$before,string $type='number',string $note='',bool $reverse=false): void {
    $format=$type==='money'?__NAMESPACE__.'\\amount':__NAMESPACE__.'\\number';
    echo '<article class="ozs-card"><span class="ozs-card-label">'.esc_html($label).'</span><strong>'.$format($value).'</strong><div class="ozs-compare">';delta((float)$value,(float)$before,$reverse);
    echo '<span>对比期 '.$format($before).'</span></div><small>'.esc_html($note).'</small></article>';
}
function chart(array $bins,string $currency): void {
    if(!$bins){echo '<p class="ozs-empty">当前时段尚无趋势数据。</p>';return;}
    $max=max(array_column($bins,'amount'));$scale=$max>0?$max:1;$count=count($bins);$width=900/$count;
    echo '<div class="ozs-chart"><svg viewBox="0 0 1000 230" role="img" aria-label="所选时段已付款销售额趋势">';
    foreach([0,0.5,1] as $fraction){$y=180-145*$fraction;echo '<line x1="78" x2="978" y1="'.$y.'" y2="'.$y.'" class="ozs-gridline"/><text x="65" y="'.($y+4).'" text-anchor="end">'.esc_html(amount($scale*$fraction)).'</text>';}
    foreach($bins as $i=>$bin){$x=78+$i*$width+2;$h=145*$bin['amount']/$scale;$bar=max(2,$width-5);
        echo '<rect x="'.esc_attr($x).'" y="'.esc_attr(180-$h).'" width="'.esc_attr($bar).'" height="'.esc_attr($h).'" rx="3" class="ozs-bar"><title>'.esc_html($bin['label'].' · '.$currency.' '.amount($bin['amount']).' · '.$bin['orders'].' 单').'</title></rect>';
        if($i%max(1,(int)ceil($count/8))===0||$i===$count-1)echo '<text x="'.esc_attr($x+$bar/2).'" y="205" text-anchor="middle">'.esc_html($bin['label']).'</text>';
    }
    echo '</svg></div>';
    if(!$max)echo '<p class="ozs-empty">此时段暂无已付款订单。访客与结账数据仍可在下方查看。</p>';
    echo '<details class="ozs-details"><summary>查看趋势明细</summary><div class="ozs-table-wrap"><table class="ozs-table"><thead><tr><th>时段起点</th><th>已付款订单</th><th>销售额 '.esc_html($currency).'</th></tr></thead><tbody>';
    foreach($bins as $bin)echo '<tr><td>'.esc_html($bin['start']->format('m-d H:i')).'</td><td>'.number($bin['orders']).'</td><td>'.amount($bin['amount']).'</td></tr>';
    echo '</tbody></table></div></details>';
}
function render(): void {
    if(!current_user_can('manage_woocommerce'))return;
    $input=[];foreach(['period','start','end'] as $key)if(isset($_GET[$key]))$input[$key]=wp_unslash($_GET[$key]);
    try{$w=window($input,new \DateTimeImmutable('now',wp_timezone()));}
    catch(\InvalidArgumentException $e){echo '<div class="ozs-alert">'.esc_html($e->getMessage()).' <a href="'.esc_url(admin_url('index.php')).'">返回今天</a></div>';return;}
    $data=report($w);$currency=$data['currency'];$today=wp_date('Y-m-d');
    $displayEnd=$w['partial']?$w['end']:$w['end']->modify('-1 second');
    $displayPreviousEnd=$w['partial']?$w['previous_end']:$w['previous_end']->modify('-1 second');
    $range=$w['start']->format('m月d日 H:i').' — '.$displayEnd->format('m月d日 H:i');
    $prior=$w['previous_start']->format('m月d日 H:i').' — '.$displayPreviousEnd->format('m月d日 H:i');
    ?>
    <div class="ozs-dashboard">
      <header class="ozs-header"><div><span class="ozs-eyebrow">Jelly Bag · BUSINESS OVERVIEW</span><h2>店铺经营总览</h2><p>销售表现与访客行为，一处掌握。</p></div><div class="ozs-update"><span class="ozs-live-dot"></span>更新于 <?php echo esc_html(wp_date('H:i:s',$data['updated_at'])); ?><small><?php echo esc_html(wp_timezone_string()); ?> · 最多缓存 30 秒</small></div></header>
      <section class="ozs-toolbar" aria-label="日期筛选"><nav aria-label="快捷日期">
      <?php foreach(['today'=>'今天','yesterday'=>'昨天','7d'=>'近 7 天','30d'=>'近 30 天'] as $key=>$label)echo '<a class="'.($w['period']===$key?'is-active':'').'" '.($w['period']===$key?'aria-current="page"':'').' href="'.esc_url(add_query_arg('period',$key,admin_url('index.php'))).'">'.esc_html($label).'</a>'; ?>
      </nav><form method="get" action="<?php echo esc_url(admin_url('index.php')); ?>"><input type="hidden" name="period" value="custom"><label><span class="screen-reader-text">开始日期</span><input aria-label="开始日期" type="date" name="start" required max="<?php echo esc_attr($today); ?>" value="<?php echo esc_attr($w['start']->format('Y-m-d')); ?>"></label><span>至</span><label><span class="screen-reader-text">结束日期</span><input aria-label="结束日期" type="date" name="end" required max="<?php echo esc_attr($today); ?>" value="<?php echo esc_attr($w['last']->format('Y-m-d')); ?>"></label><button class="button" type="submit">查询</button></form></section>
      <div class="ozs-period"><strong><?php echo esc_html($range); ?></strong><span>对比 <?php echo esc_html($prior); ?><?php echo $w['partial']?' · 同期比较':' · 上一等长时段'; ?></span></div>
      <?php if($data['sales_error']): ?><p class="ozs-alert" role="alert"><?php echo esc_html($data['sales_error']); ?></p><?php else: $s=$data['sales'];$p=$data['previous_sales']; ?>
      <div class="ozs-section-title"><h3>销售概览</h3><span>WooCommerce 订单 · <?php echo esc_html($currency); ?></span></div>
      <div class="ozs-sales-grid">
        <?php metric('已付款销售额 · '.$currency,$s['amount'],$p['amount'],'money','含税及运费，按付款时间统计');metric('已付款订单',$s['orders'],$p['orders'],'number','不计待支付、失败或取消订单');metric('未支付订单',$s['pending_orders'],$p['pending_orders'],'number','所选时段创建、目前仍待付款的订单',true);metric('平均客单价 · '.$currency,$s['aov'],$p['aov'],'money','销售额 ÷ 已付款订单数');metric('退款金额 · '.$currency,$s['refunds'],$p['refunds'],'money','按退款发生时间统计',true); ?>
      </div>
      <div class="ozs-net"><span>本时段收款减退款</span><strong><?php echo esc_html($currency).' '.amount($s['net']); ?></strong><span>不等于扣除手续费后的银行入账或利润</span></div>
      <?php if($s['other_currencies']||$p['other_currencies']): ?><p class="ozs-alert">另有 <?php echo esc_html(implode('、',array_unique(array_merge($s['other_currencies'],$p['other_currencies'])))); ?> 币种订单，未换算或混入上述金额。</p><?php endif; ?>
      <section class="ozs-panel"><div class="ozs-section-title"><h3>销售趋势</h3><span><?php echo $w['days']===1?'按小时':($w['days']<=31?'按天':'按 7 天'); ?> · <?php echo esc_html($currency); ?></span></div><?php chart($data['trend'],$currency); ?></section>
      <?php endif; ?>
      <div class="ozs-section-title"><h3>访客与转化</h3><?php if(current_user_can('manage_options') && class_exists('WpMatomo\Site')): ?><a href="<?php echo esc_url(admin_url('admin.php?page=ah-analytics')); ?>">打开访客明细 ↗</a><?php endif; ?></div>
      <div class="ozs-traffic-grid">
      <article class="ozs-card ozs-realtime" data-live-visitors data-state="loading" aria-label="实时访客">
        <?php $liveUrl=class_exists('WpMatomo\Admin\Menu')?\WpMatomo\Admin\Menu::get_matomo_reporting_url('General_Visitors','General_RealTime'):''; ?>
        <?php if($liveUrl): ?><a class="ozs-realtime-entry" aria-label="打开 Matomo 实时访客" href="<?php echo esc_url($liveUrl); ?>"><?php else: ?><div><?php endif; ?>
          <span class="ozs-realtime-label">实时访客<?php echo $liveUrl?' ↗':''; ?></span><strong data-live-count>—</strong><span class="ozs-realtime-unit">人</span>
        <?php echo $liveUrl?'</a>':'</div>'; ?>
        <div class="ozs-realtime-meta"><span data-live-status role="status">正在连接实时数据</span><small data-live-updated>等待首次更新</small></div>
        <small>最近 5 分钟去重 · 独立于日期筛选</small>
      </article>
      <?php if(!$data['analytics_error']):
        $a=$data['analytics'];$b=$data['previous_analytics'];
        metric('访客 UV',$a['visitors'],$b['visitors'],'number','此时段去重访客');metric('访问次数',$a['visits'],$b['visits'],'number','此时段有活动的访问会话');metric('有商品的购物车',$a['carts'],$b['carts'],'number','发生相应行为的去重会话');metric('开始结账',$a['checkouts'],$b['checkouts'],'number','到达结账的去重会话'); endif; ?>
      </div>
      <?php if($data['analytics_error']): ?><p class="ozs-alert" role="alert"><?php echo esc_html($data['analytics_error']); ?></p><?php else: ?>
      <div class="ozs-conversion"><div><span>已追踪付款订单</span><strong><?php echo number($a['tracked_orders']); ?></strong><?php delta($a['tracked_orders'],$b['tracked_orders']); ?></div><div><span>付款会话转化率</span><strong><?php echo $a['rate']===null?'—':amount($a['rate']).'%'; ?></strong><small><?php if($a['rate']!==null&&$b['rate']!==null){$diff=$a['rate']-$b['rate'];echo esc_html(($diff>0?'增长 ':($diff<0?'下降 ':'持平 ')).amount(abs($diff)).' 个百分点');}else echo '暂无可比较的访问基数'; ?></small></div><p>转化率 = 有付款的访问会话 ÷ 访问次数。<br>以上行为按时段独立统计，不代表同一批访客的完整顺序漏斗。</p></div>
      <?php if(!$data['sales_error'] && $a['tracked_orders'] !== $data['sales']['orders']): ?><p class="ozs-tracking-note">此时段 Matomo 追踪付款 <?php echo number($a['tracked_orders']); ?> 单，订单系统有效付款 <?php echo number($data['sales']['orders']); ?> 单。追踪遗漏、付款记录时间差，以及已删除或测试订单留下的历史追踪记录，都可能造成差异；销售对账请以上方订单数据为准。</p><?php endif; ?>
      <section class="ozs-panel"><div class="ozs-section-title"><h3>流量来源</h3><span>按访问次数排序 · 前 10 项</span></div><div class="ozs-table-wrap"><table class="ozs-table"><thead><tr><th>来源</th><th>访客</th><th>访问</th><th>追踪付款订单</th><th>付款会话转化率</th></tr></thead><tbody>
      <?php $channels=[1=>'直接访问',2=>'搜索引擎',3=>'引荐网站',6=>'推广活动',7=>'社交媒体'];foreach($a['sources'] as $row): ?><tr><td><strong><?php echo esc_html($channels[(int)$row['referer_type']]??'其他来源'); ?></strong><small><?php echo esc_html($row['referer_name']?:'—'); ?></small></td><td><?php echo number($row['visitors']); ?></td><td><?php echo number($row['visits']); ?></td><td><?php echo number($row['orders']); ?></td><td><?php echo (int)$row['visits']?amount(100*$row['paid_visits']/$row['visits']).'%':'—'; ?></td></tr><?php endforeach; ?>
      <?php if(!$a['sources']): ?><tr><td colspan="5" class="ozs-empty">此时段暂无已采集的访客数据。</td></tr><?php endif; ?>
      </tbody></table></div></section><?php endif; ?>
      <details class="ozs-notes"><summary>数据口径与说明</summary><ul><li>所有日期按 <?php echo esc_html(wp_timezone_string()); ?> 计算。包含今天时，仅统计至当前时刻，并与上一等日数区间的对应当地时刻比较。</li><li>销售以本站原始订单为准，排除回收站、接收站副本及明确标记的沙盒支付；已全额退款订单的原付款仍计入付款日，退款计入实际退款日。若历史订单没有付款时间，不猜测其付款日期。</li><li>销售额包含税和运费；退款不等于拒付或未同步到 WooCommerce 的平台退款。不同币种不直接相加。</li><li>Matomo 会受追踪同意、广告拦截及采集失败影响，追踪付款数可能与真实已付款订单不同。没有历史采集的数据无法补造；暂无访问不等于没有真实访客。</li><li>跨日会话在有活动的各时段分别计入；区间访客为整段去重数，不能直接将每日 UV 相加。上一时段为零时显示“新增”或“持平”。</li></ul></details>
    </div>
    <?php
}
