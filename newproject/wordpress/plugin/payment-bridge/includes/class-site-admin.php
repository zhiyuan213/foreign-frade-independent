<?php
namespace OZPB;
defined('ABSPATH') || exit;

final class SiteAdmin {
    public static function boot(): void {
        add_action('admin_enqueue_scripts',[self::class,'assets']);
        add_action('admin_menu',static function(){add_submenu_page('woocommerce','收款站管理','收款站管理','manage_woocommerce','ozpb-sites',[self::class,'page']);});
        add_action('admin_post_ozpb_site',[self::class,'handle']);
        add_action('woocommerce_admin_order_data_after_order_details',[self::class,'orderInfo']);
    }
    public static function assets(): void {
        if (($_GET['page'] ?? '') !== 'ozpb-sites') return;
        foreach (['css','js'] as $ext) {
            $file = dirname(__DIR__).'/assets/sites-admin.'.$ext;
            $url = plugins_url('assets/sites-admin.'.$ext, dirname(__DIR__).'/payment-bridge.php');
            if ($ext === 'css') wp_enqueue_style('ozpb-sites', $url, [], filemtime($file));
            else wp_enqueue_script('ozpb-sites', $url, [], filemtime($file), true);
        }
    }
    private static function feedback(array $data): void {
        set_transient('ozpb_site_notice_'.get_current_user_id(), $data, 120);
    }
    public static function orderInfo($order): void {
        if(!current_user_can('manage_woocommerce') || !Sites::active() || !in_array($order->get_payment_method(),['ozpb','oz_flypay'],true))return;
        if(!$order->get_meta('_ozpb_site_id') && !$order->get_meta('_ozpb_bridge_id') && !$order->get_meta('_ozfly_bridge_id'))return;
        try{$c=Sites::forOrder($order);$site=Sites::all()[$c['id']];echo '<p><strong>收款站：</strong>'.esc_html($site['name']).' · '.esc_html($c['peer']).'<br><a target="_blank" rel="noopener noreferrer" href="'.esc_url($c['peer'].'/wp-admin/admin.php?page=ozpb').'">前往原收款站处理退款</a></p>';}catch(\Throwable $e){echo '<p>原收款站配置不可用，请恢复连接备份。</p>';}
    }
    public static function handle(): void {
        if(!current_user_can('manage_woocommerce'))wp_die('无权限');check_admin_referer('ozpb_site');
        $p=wp_unslash($_POST);$op=$p['operation']??'';$id=sanitize_key($p['site_id']??'');
        try{
            if($op==='pair-code'){
                $code=SitePairing::generate((string)($p['peer']??''),(string)($p['source']??''),(string)($p['mode']??'sandbox'));
                nocache_headers();header('Referrer-Policy: no-referrer');
                wp_die('<p>配对码（10 分钟有效，仅展示一次）：</p><p><code>'.esc_html($code).'</code></p><p>在 A 站收款站管理填写本站域名与此码。配对响应超时可在有效期内重试同一配对码。</p><p><a href="'.esc_url(admin_url('admin.php?page=ozpb-sites')).'">返回</a></p>','配对码',['response'=>200]);
            }
            if(Settings::role()!=='source')throw new \RuntimeException('仅 A 站可管理收款节点。');
            switch($op){
                case 'migrate':Sites::migrate();break;
                case 'add':Sites::add((string)($p['name']??''),(string)($p['peer']??''),trim((string)($p['code']??'')));break;
                case 'check':Sites::check($id);break;
                case 'save':
                    $weight=filter_var($p['weight']??null,FILTER_VALIDATE_INT);
                    if($weight===false)throw new \InvalidArgumentException('权重必须是整数。');
                    if(isset($p['enabled']))Sites::check($id);
                    Sites::update($id,(string)($p['name']??''),$weight,isset($p['enabled']));break;
                case 'routing':Sites::setRouting((string)($p['mode']??''),$id);break;
                default:throw new \InvalidArgumentException('操作无效。');
            }
            $messages=['migrate'=>'原收款站已迁移为 B1。','add'=>'收款站已添加，请检测连接并启用接单。','check'=>'连接检测完成，支付方式与商品映射已更新。','save'=>'站点设置已保存。','routing'=>'新订单分配设置已保存。'];
            self::feedback(['type'=>'success','message'=>$messages[$op]??'已保存。']);
            wp_safe_redirect(admin_url('admin.php?page=ozpb-sites&saved=1'));exit;
        }catch(\Throwable $e){
            $values=[];
            foreach(['name','peer','weight','enabled','mode','source'] as $field) if(isset($p[$field]) && is_scalar($p[$field]))$values[$field]=sanitize_text_field((string)$p[$field]);
            self::feedback(['type'=>'error','message'=>$e->getMessage(),'operation'=>$op,'site_id'=>$id,'values'=>$values]);
            wp_safe_redirect(admin_url('admin.php?page=ozpb-sites'));exit;
        }
    }
    private static function form(string $op,string $id=''): void {
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="ozpb_site"><input type="hidden" name="operation" value="'.esc_attr($op).'">';
        if($id!=='')echo '<input type="hidden" name="site_id" value="'.esc_attr($id).'">';
        wp_nonce_field('ozpb_site');
    }
    private static function badge(string $label, string $tone='neutral'): string {
        return '<span class="ozpb-site-badge ozpb-site-badge--'.esc_attr($tone).'">'.esc_html($label).'</span>';
    }
    public static function page(): void {
        if(!current_user_can('manage_woocommerce'))return;
        $notice=get_transient('ozpb_site_notice_'.get_current_user_id());
        delete_transient('ozpb_site_notice_'.get_current_user_id());
        $error=is_array($notice) && ($notice['type']??'')==='error';
        $values=$error ? ($notice['values']??[]) : [];
        ?>
        <div class="wrap ozpb-sites">
            <header class="ozpb-sites-heading"><div><h1>收款站管理</h1><p>管理收款站连接与新订单分配。</p></div><?php echo self::badge(Settings::get('mode','sandbox')==='live'?'Live 正式':'Sandbox 测试',Settings::get('mode','sandbox')==='live'?'success':'warning'); ?></header><hr class="wp-header-end">
            <?php if(is_array($notice)): ?><div class="notice notice-<?php echo $error?'error':'success'; ?> ozpb-sites-notice" role="<?php echo $error?'alert':'status'; ?>" tabindex="-1"><p><?php echo esc_html($notice['message']); ?></p></div><?php endif; ?>
            <?php if(in_array(Settings::role(),['receiver','disabled'],true)): ?>
                <section class="ozpb-sites-panel"><div class="ozpb-sites-panel-heading"><h2>与 A 站配对</h2><p>填写 A 站信息生成配对码，再到 A 站添加本站。</p></div><div class="ozpb-sites-panel-body">
                <?php if(get_option('ozpb_paired_source')): ?>
                    <p><?php echo self::badge('已配对','success'); ?> <?php echo esc_html(Settings::get('peer')); ?></p><p class="description">连接已锁定，历史订单继续使用原连接。</p>
                <?php else:
                    self::form('pair-code'); ?>
                    <div class="ozpb-sites-fields">
                        <label>A 站根地址<input name="peer" type="url" required value="<?php echo esc_attr($values['peer']??Settings::get('peer')); ?>" placeholder="https://shop.example.com"></label>
                        <label>A 站来源标识<input name="source" required value="<?php echo esc_attr($values['source']??Settings::get('source')); ?>"></label>
                        <label>支付环境<select name="mode"><?php foreach(['sandbox'=>'Sandbox 测试','live'=>'Live 正式'] as $v=>$label): ?><option value="<?php echo esc_attr($v); ?>" <?php selected($values['mode']??Settings::get('mode','sandbox'),$v); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?></select></label>
                    </div><p class="description">配对码 10 分钟有效。已产生交易的收款站应在 A 站迁移原连接。</p>
                    <?php submit_button('生成限时配对码'); ?></form>
                <?php endif; ?></div></section>
            <?php elseif(Settings::role()!=='source'): ?>
                <p>请先在跨站支付设置中选择站点角色。</p>
            <?php elseif(!Sites::active() && Settings::get('peer')): ?>
                <section class="ozpb-sites-panel"><div class="ozpb-sites-panel-heading"><h2>接入现有收款站</h2><p>将原连接保存为 B1，旧订单继续关联原站点。请先升级 B 站插件。</p></div><div class="ozpb-sites-panel-body"><?php self::form('migrate');submit_button('迁移现有连接为 B1'); ?></form></div></section>
            <?php else:
                $sites=Sites::all();$routing=Sites::routing();$enabled=count(array_filter($sites,static fn($s)=>!empty($s['enabled'])));
                ?>
                <div class="ozpb-sites-overview"><div><span>收款站</span><strong><?php echo count($sites); ?><small> 个站点</small></strong></div><div><span>接收新单</span><strong><?php echo $enabled; ?><small> 个已启用</small></strong></div><div><span>当前分配</span><strong><?php echo $routing['mode']==='auto'?'按权重自动分配':'手动指定默认站'; ?></strong></div></div>
                <?php if($sites): ?>
                <section class="ozpb-sites-panel"><div class="ozpb-sites-panel-heading"><h2>新订单分配</h2><p>设置仅影响新订单，已有订单继续使用原收款站。</p></div><div class="ozpb-sites-panel-body">
                    <?php self::form('routing'); ?>
                    <div class="ozpb-sites-routing">
                        <label>分配模式<select name="mode" data-routing-mode><?php foreach(['manual'=>'手动指定默认站','auto'=>'自动按权重分配'] as $v=>$label): ?><option value="<?php echo esc_attr($v); ?>" <?php selected($routing['mode'],$v); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?></select></label>
                        <label data-manual-field>默认收款站<select name="site_id"><?php foreach($sites as $id=>$site): ?><option value="<?php echo esc_attr($id); ?>" <?php selected($routing['default'],$id); ?>><?php echo esc_html($site['name'].(empty($site['enabled'])?'（已暂停）':'')); ?></option><?php endforeach; ?></select></label>
                    </div>
                    <p class="ozpb-sites-hint" data-auto-hint>自动模式按符合支付方式、币种及商品映射要求的可用站点权重分配。相同权重长期平均分配；没有符合条件的站点时暂停该次付款。</p>
                    <?php submit_button('保存分配设置'); ?></form>
                </div></section>
                <?php endif; ?>
                <section class="ozpb-sites-panel"><div class="ozpb-sites-panel-heading ozpb-sites-list-heading"><div><h2>收款站列表</h2><p>查看连接状态，管理接单设置。</p></div><a class="button button-primary" href="#ozpb-site-add" data-open-add>新增收款站</a></div>
                <?php if(!$sites): ?><div class="ozpb-sites-panel-body"><p>还没有收款站。先在 B 站生成配对码，再添加到这里。</p></div><?php else: ?>
                <table class="widefat ozpb-sites-table"><thead><tr><th>站点</th><th>连接与支付能力</th><th>接单设置</th><th>操作</th></tr></thead><tbody>
                <?php foreach($sites as $id=>$site):
                    try{$c=Sites::connection((string)$id);}catch(\Throwable $e){echo '<tr><td colspan="4">'.esc_html($site['name']).'：凭证不可读，请恢复备份。</td></tr>';continue;}
                    $editError=$error && ($notice['operation']??'')==='save' && ($notice['site_id']??'')===$id;
                    $edit=$editError?$values:[];
                    $healthy=!$site['last_error'] && $site['checked_at'];
                    ?>
                    <tr>
                        <td data-label="站点"><strong class="ozpb-sites-name"><?php echo esc_html($site['name']); ?></strong><span class="ozpb-sites-domain"><?php echo esc_html($c['peer']); ?></span><div class="ozpb-sites-badges"><?php echo self::badge($c['mode']==='live'?'Live':'Sandbox');if($routing['mode']==='manual' && $routing['default']===$id)echo self::badge('默认站','info'); ?></div></td>
                        <td data-label="连接与支付能力"><?php echo self::badge($site['last_error']?'检测失败':($healthy?'检测通过':'待检测'),$site['last_error']?'danger':($healthy?'success':'neutral')); ?>
                            <?php if($site['last_error']): ?><p class="ozpb-sites-error"><?php echo esc_html($site['last_error']); ?></p><?php endif; ?>
                            <p class="ozpb-sites-capabilities"><?php echo esc_html(implode(' · ',array_map(static fn($m)=>['ozpb'=>'PayPal','oz_flypay'=>'FlyPay'][$m]??$m,$site['capabilities']['methods']??[]))?:'暂无可用支付方式'); ?><br>有效商品映射 <?php echo count($site['capabilities']['products']??[]); ?> 个</p>
                            <span class="ozpb-sites-muted"><?php echo $site['checked_at']?'检测于 '.esc_html(wp_date('m-d H:i',$site['checked_at'])):'尚未检测连接'; ?></span>
                        </td>
                        <td data-label="接单设置"><?php echo self::badge($site['enabled']?'接收新单':'已暂停',$site['enabled']?'success':'neutral'); ?><p class="ozpb-sites-muted">自动分配权重 <?php echo (int)$site['weight']; ?></p>
                            <details class="ozpb-sites-edit" <?php echo $editError?'open':''; ?>><summary>编辑设置</summary><?php self::form('save',(string)$id); ?>
                                <label>站点名称<input name="name" required maxlength="100" value="<?php echo esc_attr($edit['name']??$site['name']); ?>"></label>
                                <label>分配权重<input name="weight" type="number" min="1" max="10000" required value="<?php echo esc_attr($edit['weight']??$site['weight']); ?>"></label>
                                <p class="description">仅自动模式使用，数值越大分配机会越多。</p>
                                <label class="ozpb-sites-checkbox"><input name="enabled" type="checkbox" <?php checked($editError?isset($edit['enabled']):$site['enabled']); ?>>接收新订单</label>
                                <?php submit_button('保存设置','secondary small'); ?></form>
                            </details>
                        </td>
                        <td data-label="操作"><div class="ozpb-sites-actions"><?php self::form('check',(string)$id);submit_button('检测连接','secondary small'); ?></form><a href="<?php echo esc_url(admin_url('admin.php?page=ozpb-accounts&site_id='.$id)); ?>">管理本站 PayPal 账户</a><a href="<?php echo esc_url($c['peer'].'/wp-admin/admin.php?page=ozpb'); ?>" target="_blank" rel="noopener noreferrer">商品映射 / 退款 ↗</a></div></td>
                    </tr>
                <?php endforeach; ?></tbody></table>
                <p class="ozpb-sites-footnote">暂停仅影响新订单。域名与凭证保留原连接，历史支付与退款可继续追溯。</p>
                <?php endif; ?></section>
                <details id="ozpb-site-add" class="ozpb-sites-panel ozpb-sites-add" <?php echo (!$sites || ($error && ($notice['operation']??'')==='add'))?'open':''; ?>><summary>新增收款站<span>使用 B 站域名与配对码接入</span></summary><div class="ozpb-sites-panel-body">
                    <ol class="ozpb-sites-steps"><li>在新 B 站生成配对码</li><li>填写信息并添加</li><li>检测连接后启用接单</li></ol>
                    <?php self::form('add');$add=($error && ($notice['operation']??'')==='add')?$values:[]; ?>
                    <div class="ozpb-sites-fields"><label>站点名称<input name="name" required maxlength="100" value="<?php echo esc_attr($add['name']??''); ?>" placeholder="例如：B2 收款站"></label><label>B 站根地址<input name="peer" type="url" required value="<?php echo esc_attr($add['peer']??''); ?>" placeholder="https://pay.example.com"></label><label>配对码<input name="code" type="password" required autocomplete="off" spellcheck="false"><span class="description">10 分钟有效，提交失败后需重新填写。</span></label></div>
                    <?php submit_button('配对并添加'); ?></form>
                </div></details>
                <p class="ozpb-sites-footer">A 站：<?php echo esc_html(home_url('/')); ?> · 来源标识：<?php echo esc_html(Settings::get('source')); ?></p>
            <?php endif; ?>
        </div>
        <?php
    }
}
