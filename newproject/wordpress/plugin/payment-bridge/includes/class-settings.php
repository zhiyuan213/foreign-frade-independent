<?php
namespace OZPB;
defined('ABSPATH') || exit;

final class Settings {
    public static function get(string $key, $default = '') {
        if (in_array($key,['peer','secret','source','mode'],true) && class_exists(Transport::class) && ($connection=Transport::connection()) && array_key_exists($key,$connection)) return $connection[$key];
        return get_option('ozpb_settings', [])[$key] ?? $default;
    }
    public static function role(): string { return self::get('role', 'disabled'); }
    public static function production(): bool { return wp_get_environment_type() === 'production'; }
    public static function ready(): bool {
        if (class_exists(Sites::class) && Sites::active()) return true;
        return in_array(self::role(), ['source','receiver'], true) && strlen(self::get('secret')) >= 32 && self::get('peer') && self::get('source');
    }
    public static function peer(string $path): string { return rtrim(self::get('peer'), '/') . '/wp-json/ozpb/v1' . $path; }
    public static function boot(): void { add_action('admin_enqueue_scripts',[self::class,'adminStyles']); add_action('admin_menu', [self::class, 'menu']); add_action('admin_post_ozpb_save', [self::class, 'save']); add_action('admin_post_ozpb_retry', [self::class, 'retry']); }
    public static function adminStyles(): void {
        $screen=get_current_screen();if(!$screen)return;
        $orders=($screen->id==='woocommerce_page_wc-orders' && sanitize_key($_GET['action']??'')==='edit') || ($screen->id==='shop_order' && $screen->base==='post');
        if($screen->id!=='woocommerce_page_ozpb' && !$orders)return;
        $file=dirname(__DIR__).'/assets/admin-layout.css';
        wp_enqueue_style('ozpb-admin-layout',plugins_url('assets/admin-layout.css',dirname(__DIR__).'/payment-bridge.php'),[],filemtime($file));
    }
    public static function menu(): void { add_submenu_page('woocommerce','跨站支付','跨站支付','manage_woocommerce','ozpb',[self::class,'page']); }
    public static function save(): void {
        if (!current_user_can('manage_woocommerce')) wp_die('无权限'); check_admin_referer('ozpb_save');
        $old=get_option('ozpb_settings',[]); $v=[];
        $v['role']=in_array($_POST['role']??'', ['disabled','source','receiver'], true) ? sanitize_key($_POST['role']) : 'disabled';
        $v['source']=sanitize_key(wp_unslash($_POST['source']??''));
        $v['peer']=untrailingslashit(esc_url_raw(wp_unslash($_POST['peer']??'')));
        $parts=wp_parse_url($v['peer']);
        if ($v['role']!=='disabled' && (empty($parts['host']) || !in_array($parts['scheme']??'', self::production()?['https']:['http','https'],true) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']))) wp_die('对端必须是固定的站点地址；生产环境要求 HTTPS。');
        foreach (Accounts::ready()?['secret']:['secret','client_secret'] as $key) { $input=trim(wp_unslash($_POST[$key]??''));$v[$key]=$input!=='' ? $input : ($old[$key]??''); }
        // 回跳签名密钥（A/B/RRS 共用）。留空保留旧值；不参与传输认证。
        $returnSecret=trim(wp_unslash($_POST['return_secret']??''));
        $v['return_secret']=$returnSecret!=='' ? $returnSecret : ($old['return_secret']??'');
        if($v['return_secret']!=='' && (strlen($v['return_secret'])<16 || strlen($v['return_secret'])>256))wp_die('回跳签名密钥须为 16–256 字节。');
        if ($v['role']!=='disabled' && (strlen($v['secret'])<32 || !preg_match('/^[a-z0-9_-]{1,40}$/D',$v['source']))) wp_die('来源标识须为 1–40 位字母数字；共享密钥至少 32 字节。');
        foreach (Accounts::ready()?[]:['client_id','merchant_id','webhook_id'] as $key) $v[$key]=sanitize_text_field(wp_unslash($_POST[$key]??''));
        $v['mode']=($_POST['mode']??'')==='live' ? 'live':'sandbox';
        if ($v['mode']==='live' && !self::production()) wp_die('只有 production 环境可以启用 Live。');
        $v['catalog_origin_ip']=trim(sanitize_text_field(wp_unslash($_POST['catalog_origin_ip']??($old['catalog_origin_ip']??''))));
        if($v['catalog_origin_ip']!=='' && !filter_var($v['catalog_origin_ip'],FILTER_VALIDATE_IP))wp_die('A 商品接口源站 IP 无效。');
        $v['enabled']=isset($_POST['enabled'])?'yes':'no'; $v['mappings']=$old['mappings']??[];
        if(isset($_POST['ozpb_mapping_editor']) || isset($_POST['a_choice']) || isset($_POST['b_choice'])) {
            try {
                $a=wp_unslash((array)($_POST['a_choice']??[]));$b=wp_unslash((array)($_POST['b_choice']??[]));
                $changedConnection=($v['peer']!==($old['peer']??'') || $v['secret']!==($old['secret']??'') || $v['source']!==($old['source']??'') || $v['catalog_origin_ip']!==($old['catalog_origin_ip']??''));
                $v['mappings']=Catalog::validateMappings($a,$b,$old['mappings']??[],$changedConnection);
            }catch(\Throwable $e){wp_die(esc_html($e->getMessage()));}
        } elseif(isset($_POST['a_product'])) {
            // A stale v1.0 form cannot bypass the new server-side catalog validation.
            $a=[];$b=[];
            foreach((array)$_POST['a_product'] as $i=>$id){
                $ap=absint($id);$bp=absint($_POST['b_product'][$i]??0);$av=absint($_POST['a_variation'][$i]??0);$bv=absint($_POST['b_variation'][$i]??0);
                $a[]=$ap?$ap.':'.$av:'';$b[]=$bp?$bp.':'.$bv:'';
            }
            try{$v['mappings']=Catalog::validateMappings($a,$b,$old['mappings']??[]);}catch(\Throwable $e){wp_die(esc_html($e->getMessage()));}
        }
        $posted = json_decode(wp_unslash((string)($_POST['ozpb_mapping_labels'] ?? '')), true);
        $v['mapping_labels'] = self::mappingLabels($v['mappings'], $old['mapping_labels'] ?? [], is_array($posted) ? $posted : []);
        if (Sites::active() || get_option('ozpb_paired_source')) {
            foreach (['role','source','peer','secret','mode'] as $field) {
                if (($v[$field]??'')!==($old[$field]??'')) wp_die('已绑定收款连接不可直接覆盖；请使用收款站管理添加新节点。');
            }
        }
        update_option('ozpb_settings',$v,false);
        wp_safe_redirect(admin_url('admin.php?page=ozpb&saved=1'));exit;
    }
    public static function retry(): void {
        if (!current_user_can('manage_woocommerce')) wp_die('无权限');$id=absint($_POST['id']??0);check_admin_referer('ozpb_retry_'.$id);
        if (self::role()==='receiver' && Storage::get($id)) { Storage::update($id,['sync_state'=>'pending','next_attempt'=>0]);Receiver::notify($id); }
        wp_safe_redirect(admin_url('admin.php?page=ozpb'));exit;
    }
    public static function page(): void {
        if (!current_user_can('manage_woocommerce')) return;
        echo '<div class="wrap ozpb-dashboard"><div class="ozpb-page-heading"><div><h1>跨站支付</h1><p class="description">管理两站连接、商品绑定与支付同步。</p></div><a class="button" href="'.esc_url(admin_url('admin.php?page=ozpb-accounts')).'">PayPal 账号管理</a></div>';
        echo '<div class="ozpb-overview"><div><span>本站角色</span><strong>'.esc_html(['source'=>'A · 来源订单站','receiver'=>'B · 收款站','disabled'=>'已禁用'][self::role()]??self::role()).'</strong></div><div><span>PayPal 环境</span><strong>'.(self::get('mode')==='live'?'Live 正式':'Sandbox 测试').'</strong></div><div><span>A 站结账网关</span><strong>'.(self::get('enabled')==='yes'?'已启用':'未启用').'</strong></div></div>';
        if(!empty($_GET['saved']))echo '<div class="notice notice-success inline"><p>配置已保存。</p></div>';
        if (!self::production()) echo '<p><strong>当前为 '.esc_html(wp_get_environment_type()).'：仅允许 PayPal Sandbox。</strong></p>';
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="ozpb_save">';wp_nonce_field('ozpb_save');
        echo '<details class="ozpb-panel"'.(!self::ready()?' open':'').'><summary>站点连接与支付配置</summary><div class="ozpb-panel-body"><p class="description">A 为来源订单站，B 为收款站；两站来源标识与共享密钥必须相同。PayPal 与顾客页面展示 A 的真实购买明细。</p><table class="form-table"><tr><th>角色</th><td><select name="role">';foreach(['disabled'=>'禁用','source'=>'A：来源站','receiver'=>'B：收款站'] as $k=>$label) echo '<option value="'.esc_attr($k).'" '.selected(self::role(),$k,false).'>'.esc_html($label).'</option>';echo '</select></td></tr>';
        foreach (['source'=>'来源标识（如 ozkamagra）','peer'=>'对端站点地址（A 填 B，B 填 A）','catalog_origin_ip'=>'A 商品接口源站 IP（B 可选，仅商品接口直连）','secret'=>'共享密钥（至少 32 字节）','return_secret'=>'回跳签名密钥（A/B/RRS 必须一致，至少 16 字节）','client_id'=>'PayPal Client ID（B）','client_secret'=>'PayPal Client Secret（B）','merchant_id'=>'PayPal Merchant ID（B）','webhook_id'=>'PayPal Webhook ID（B）'] as $key=>$label) {
            if(Accounts::ready() && in_array($key,['client_id','client_secret','merchant_id','webhook_id'],true))continue;
            $secret=in_array($key,['secret','client_secret','return_secret'],true);
            echo '<tr><th><label for="ozpb-'.esc_attr($key).'">'.esc_html($label).'</label></th><td><input class="regular-text" id="ozpb-'.esc_attr($key).'" name="'.esc_attr($key).'" type="'.($secret?'password':'text').'" autocomplete="off" value="'.($secret?'':esc_attr(self::get($key))).'">';
            if($secret)echo '<p class="description">留空保留已有值。'.(self::get($key)?'已配置。':'尚未配置。').'</p>';echo '</td></tr>';
        }
        echo '<tr><th>PayPal 环境</th><td><select name="mode"><option value="sandbox">Sandbox</option><option value="live" '.selected(self::get('mode'),'live',false).'>Live</option></select></td></tr><tr><th>A 结账付款</th><td><label><input type="checkbox" name="enabled" '.checked(self::get('enabled'),'yes',false).'>启用跨站 PayPal 网关</label></td></tr></table></div></details>';
        if(self::role()==='receiver') {
            echo '<section class="ozpb-panel ozpb-mapping-panel"><h2>B 站商品绑定</h2><div class="ozpb-panel-body"><p>从下拉框选择 A 与 B 商品，可搜索商品名称或完整 SKU；规格会单独列出。价格仍使用 A 订单成交金额。</p><p id="ozpb-catalog-status" aria-live="polite"></p><table class="widefat"><thead><tr><th style="width:43%">A 站商品</th><th style="width:43%">B 站商品</th><th>操作</th></tr></thead><tbody id="ozpb-mappings">';
            $labels = self::get('mapping_labels', []);
            foreach (self::get('mappings', []) as $key => $target) {
                [$a, $av] = array_pad(explode(':', $key), 2, 0);
                $saved = $labels[$key] ?? [];
                $bkey = $saved['b_key'] ?? self::targetKey((int)$target);
                [$b, $bv] = explode(':', $bkey);
                self::mappingRow((int)$a, (int)$av, (int)$b, (int)$bv, $saved);
            }
            echo '</tbody></table><input type="hidden" name="ozpb_mapping_labels" value=""><input type="hidden" name="ozpb_mapping_editor" value="1"><template id="ozpb-mapping-template">';self::mappingRow();echo '</template><p><button type="button" class="button" id="ozpb-add-mapping">增加绑定</button> <button type="button" class="button" id="ozpb-refresh-catalog">刷新商品列表</button></p></div></section>';
        }
        submit_button('保存配置');echo '</form>';
        echo '<details class="ozpb-panel"><summary>回调接入说明</summary><div class="ozpb-panel-body"><p>PayPal Webhook 地址：<code>'.esc_html(rest_url('ozpb/v1/paypal/webhook')).'</code></p><p>订阅：CHECKOUT.ORDER.APPROVED、PAYMENT.CAPTURE.COMPLETED、PAYMENT.CAPTURE.PENDING、PAYMENT.CAPTURE.DENIED、PAYMENT.CAPTURE.REFUNDED、PAYMENT.CAPTURE.REVERSED。</p></div></details>';
        if(self::role()==='receiver') {
            global $wpdb;$rows=$wpdb->get_results('SELECT * FROM '.Storage::table().' ORDER BY id DESC LIMIT 50');
            echo '<section class="ozpb-panel"><h2>最近 50 笔桥接支付</h2><div class="ozpb-payments-scroll"><table class="widefat"><tr><th>A / B 订单</th><th>支付</th><th>通知</th><th>最近错误</th><th>操作</th></tr>';
            foreach($rows as $row) {echo '<tr><td>'.esc_html($row->source_order.' / '.$row->wc_order).'</td><td>'.esc_html(($row->account_id?:'未绑定').' / '.$row->status.' / '.$row->capture_id).'</td><td>'.esc_html($row->sync_state.' ('.$row->attempts.')').'</td><td>'.esc_html($row->last_error).'</td><td><form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="ozpb_retry"><input type="hidden" name="id" value="'.(int)$row->id.'">';wp_nonce_field('ozpb_retry_'.$row->id);echo '<button class="button">重试通知</button></form>';
                if($row->email_invoice){echo '<p>'.($row->capture_id?'邮箱收款：请前往 PayPal 退款，验真 IPN 将同步退款。':'邮箱收款待确认；长时间未到账请核对 PayPal IPN。').'</p>';}
                if(!$row->email_invoice && $row->status==='paid' && $row->capture_id){echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="expected_refunded" value="'.(int)$row->refunded.'"><input type="hidden" name="action" value="ozpb_refund"><input type="hidden" name="id" value="'.(int)$row->id.'">';wp_nonce_field('ozpb_refund_'.$row->id);echo '<input name="amount" type="number" min="0.01" step="0.01" placeholder="退款金额" required><button class="button">PayPal 退款</button></form>';}
                echo '</td></tr>';}
            echo '</table></div></section>';
        }
        echo '</div>';
    }
    private static function targetKey(int $id): string {
        $product = wc_get_product($id);
        return $product && $product->is_type('variation') ? $product->get_parent_id().':'.$id : $id.':0';
    }

    // Keep labels alongside the ID mapping; payment processing reads only the original IDs.
    public static function mappingLabels(array $mappings, array $previous, array $posted): array {
        $result = [];
        foreach ($mappings as $source => $target) {
            $old = $previous[$source] ?? [];
            $bkey = $old['b_key'] ?? '';
            $parts = explode(':', $bkey);
            if (count($parts) !== 2 || (int)($parts[1] ?: $parts[0]) !== (int)$target) {
                $bkey = self::targetKey((int)$target);
            }
            $row = ['b_key'=>$bkey];
            foreach (['a'=>$source, 'b'=>$bkey] as $side=>$id) {
                $text = $posted[$side][$id] ?? '';
                if (is_string($text) && trim($text) !== '') {
                    $row[$side] = sanitize_text_field($text);
                } elseif ($side === 'a' || ($old['b_key'] ?? '') === $bkey) {
                    $row[$side] = $old[$side] ?? '';
                }
            }
            $result[$source] = $row;
        }
        return $result;
    }

    private static function mappingRow(int $a=0,int $av=0,int $b=0,int $bv=0,array $labels=[]): void {
        echo '<tr>';
        foreach(['a'=>[$a,$av],'b'=>[$b,$bv]] as $side=>$pair) {
            [$id,$variation]=$pair;$value=$id?$id.':'.$variation:'';
            echo '<td><select name="'.esc_attr($side).'_choice[]" class="ozpb-product-choice" data-side="'.esc_attr($side).'" aria-label="'.strtoupper($side).' 站商品" style="width:100%"><option value="">请选择商品</option>';
            if($value) {
                $label = $labels[$side] ?? '';
                $missing = $label === '';
                if ($missing) $label = strtoupper($side).' 商品 #'.($variation ?: $id).'（请刷新商品列表）';
                echo '<option value="'.esc_attr($value).'" selected'.($missing ? ' data-missing-label' : '').'>'.esc_html($label).'</option>';
            }
            echo '</select></td>';
        }
        echo '<td><button type="button" class="button ozpb-remove-mapping" aria-label="删除商品绑定">删除</button><p class="ozpb-row-status" role="status"></p></td></tr>';
    }
}
