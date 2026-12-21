<?php
namespace OZPB;
defined('ABSPATH') || exit;

final class AccountAdmin {
    private static string $webhookBase='';
    private static string $ipnUrl='';
    public static function boot(): void {add_action('admin_menu',static function(){add_submenu_page('woocommerce','PayPal 账号管理','PayPal 账号管理','manage_woocommerce','ozpb-accounts',[self::class,'page']);});add_action('admin_post_ozpb_account',[self::class,'handle']);}
    public static function apply(array $input): void {
        if(!current_user_can('manage_woocommerce') || !wp_verify_nonce($input['_wpnonce']??'','ozpb_account'))throw new \RuntimeException('无权限或页面已过期。');
        AccountManagement::write($input);
    }
    public static function handle(): void {
        try{self::apply(wp_unslash($_POST));wp_safe_redirect(admin_url('admin.php?page=ozpb-accounts&account_saved=1&site_id='.sanitize_key($_POST['site_id']??'')));exit;}
        catch(\Throwable $e){wp_die('账户操作失败，请检查输入及 B 站配置。<p><a href="'.esc_url(admin_url('admin.php?page=ozpb-accounts')).'">返回账号管理</a></p>');}
    }
    private static function form(string $operation,string $id='',int $generation=0): void {
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="ozpb_account"><input type="hidden" name="operation" value="'.esc_attr($operation).'"><input type="hidden" name="id" value="'.esc_attr($id).'"><input type="hidden" name="generation" value="'.$generation.'">';wp_nonce_field('ozpb_account');
        if(Sites::active())echo '<input type="hidden" name="site_id" value="'.esc_attr(sanitize_key($_GET['site_id']??(Sites::routing()['default']??''))).'">';
    }
    public static function page(): void {
        if(!current_user_can('manage_woocommerce'))return;
        echo '<div class="wrap ozpb-admin"><h1>PayPal 账号管理</h1><p class="description">管理收款账户、启用状态和订单分配。</p>';
        if(Sites::active()){
            $selected=sanitize_key($_GET['site_id']??(Sites::routing()['default']??''));
            echo '<form method="get"><input type="hidden" name="page" value="ozpb-accounts"><label>当前收款站 <select name="site_id">';
            foreach(Sites::all() as $id=>$site)echo '<option value="'.esc_attr($id).'" '.selected($selected,$id,false).'>'.esc_html($site['name']).'</option>';
            echo '</select></label> <button class="button">切换查看</button> <a href="'.esc_url(admin_url('admin.php?page=ozpb-sites')).'">收款站管理</a></form>';
        }
        try{$snapshot=AccountManagement::read();}catch(\Throwable $e){echo '<p role="alert">无法读取 B 站账户，请检查跨站配置。</p></div>';return;}
        if(!empty($_GET['account_saved']))echo '<div class="notice notice-success inline"><p>账号配置已保存。</p></div>';
        if(!$snapshot['ready']){
            echo '<div class="notice notice-warning inline"><p>先备份数据库，并在服务器配置 OZPB_ACCOUNTS_KEY。迁移完成前暂停新的跨站 PayPal 付款，旧回调仍可持久接收。</p></div>';
            self::form('migrate');submit_button('迁移原账户 / 初始化账户池','secondary');echo '</form></div>';return;
        }
        $accounts=array_map(static fn($a)=>(object)$a,$snapshot['accounts']);
        self::$webhookBase=$snapshot['webhook_base'];self::$ipnUrl=$snapshot['ipn_url']??'';
        $primaryName='未选择';foreach($accounts as $a)if($a->id===$snapshot['primary'])$primaryName=$a->name;
        echo '<div class="ozpb-toolbar"><div><strong>收款账户</strong><span class="ozpb-muted">共 '.count($accounts).' 个 · '.count(array_filter($accounts,static fn($a)=>$a->enabled)).' 个已启用</span></div><button type="button" class="button button-primary" data-dialog="ozpb-new">新增账户</button></div>';
        echo '<div class="ozpb-table-scroll"><table class="widefat"><thead><tr><th>账户</th><th>状态</th><th>分配</th><th>操作</th></tr></thead><tbody>';
        if(!$accounts)echo '<tr><td colspan="4" class="ozpb-empty">暂无账户，点击“新增账户”开始配置。</td></tr>';
        foreach($accounts as $a){
            echo '<tr><td><strong>'.esc_html($a->name).'</strong>'.($a->id===$snapshot['primary']?'<span class="ozpb-badge">默认</span>':'').'<div class="ozpb-muted">'.($a->type==='email'?'邮箱收款':'API 收款').' · '.($a->mode==='sandbox'?'Sandbox 测试':'Live 正式').'</div><div class="ozpb-merchant">'.esc_html($a->type==='email'?$a->email:$a->merchant_id).'</div></td><td><span class="ozpb-status '.($a->enabled?'is-enabled':'').'">'.($a->enabled?'已启用':'已停用').'</span><div class="ozpb-muted">'.($a->type==='email'?($a->verified?'配置已检查':'待检查配置'):($a->verified?'已验证':'待验证')).'</div>';
            if($a->type==='email')echo '<div class="ozpb-muted">'.($a->payment_verified?'已收到验真付款':'尚未实付验证').' · PDT '.(!empty($a->pdt_configured)?'已配置':'未配置').'</div>';
            if($a->last_error)echo '<p class="ozpb-warning">'.esc_html($a->last_error).'</p>';
            if($a->cooldown_until)echo '<p class="ozpb-warning">冷却至 '.esc_html(wp_date('Y-m-d H:i:s',(int)$a->cooldown_until)).'</p>';
            echo '</td><td><div>优先级 '.(int)$a->priority.'</div><div class="ozpb-muted">权重 '.(int)$a->weight.'</div></td><td class="ozpb-actions"><div class="ozpb-main-actions"><button type="button" class="button" data-dialog="ozpb-edit-'.esc_attr($a->id).'">编辑</button>';
            self::form($a->enabled?'disable':'resume',$a->id,(int)$a->generation);echo '<button class="button">'.($a->enabled?'停用':($a->type==='email'?'检查并启用':'验证并恢复')).'</button></form></div><details class="ozpb-more"><summary>更多操作</summary><div>';
            self::form('check',$a->id,(int)$a->generation);echo '<button class="button">'.($a->type==='email'?'检查配置':'检查连接（不扣款）').'</button></form>';
            if($a->type==='email'){self::form('retry_ipn',$a->id);echo '<button class="button">重处理已验真 IPN</button></form>';}
            self::form('delete',$a->id,(int)$a->generation);echo '<button class="button ozpb-delete">删除未使用账户</button></form></div></details></td></tr>';
        }
        echo '</tbody></table></div><details class="ozpb-settings"><summary>订单分配设置 <span class="ozpb-muted">'.($snapshot['failover']==='yes'?'按优先级与权重分配':'仅使用默认账户').' · 默认：'.esc_html($primaryName).'</span></summary><div class="ozpb-settings-body"><p class="description">优先级数字越小越优先，同组按权重分配。关闭分组时，仅使用默认账户。</p>';
        self::form('routing');echo '<label>默认账户 <select name="id">';foreach($accounts as $a)echo '<option value="'.esc_attr($a->id).'" '.selected($snapshot['primary'],$a->id,false).'>'.esc_html($a->name).'</option>';echo '</select></label> <label class="ozpb-routing-toggle"><input type="checkbox" name="failover" '.checked($snapshot['failover'],'yes',false).'>启用优先级分组</label>';submit_button('保存分配设置','secondary');echo '</form></div></details>';
        echo '<details class="ozpb-settings"><summary>配置说明与回调地址</summary><div class="ozpb-settings-body"><p>API 检查会创建一笔 1.00 本站币种的未付款验证单，用于核对商户，不会授权或扣款。</p><p>邮箱收款使用 Standard 接口，检查配置不验证收款权限；到账需通过官方验真，不能仅凭浏览器返回确认。邮箱退款请前往 PayPal 操作。</p><p>邮箱 IPN 基础路径：<code>'.esc_html(self::$ipnUrl).'</code>。每个账号的完整地址由付款表单自动携带。</p><p>API 账户订阅：'.esc_html(implode('、',Accounts::events())).'。认证成功不代表保证可收款，需完成 Sandbox 付款、回调和退款验收。</p></div></details>';
        foreach($accounts as $a)self::edit($a,$a);
        self::edit(null,null);
        echo '<style>.ozpb-admin{max-width:1200px}.ozpb-toolbar{display:flex;align-items:center;justify-content:space-between;gap:16px;margin:20px 0 12px}.ozpb-toolbar strong{font-size:16px;margin-right:12px}.ozpb-muted{color:#646970;font-size:12px;line-height:1.6}.ozpb-admin table{border-radius:8px;border-spacing:0;overflow:hidden}.ozpb-admin table th{background:#f6f7f7;font-weight:600}.ozpb-admin table th,.ozpb-admin table td{padding:14px 16px}.ozpb-admin table td{border-bottom:1px solid #f0f0f1;vertical-align:top}.ozpb-merchant{max-width:320px;overflow-wrap:anywhere;color:#50575e;font-size:12px;margin-top:4px}.ozpb-badge{display:inline-block;background:#edf4fb;color:#1d5c88;border-radius:4px;padding:1px 6px;margin-left:8px;font-size:11px}.ozpb-status{display:inline-block;padding:2px 8px;border-radius:12px;background:#f0f0f1;color:#646970;font-size:12px}.ozpb-status.is-enabled{background:#e8f4ec;color:#21633b}.ozpb-warning{color:#996800;font-size:12px;margin:6px 0}.ozpb-main-actions{display:flex;align-items:center;gap:6px}.ozpb-more{margin-top:8px}.ozpb-more summary{cursor:pointer;color:#2271b1;font-size:12px}.ozpb-more>div{display:grid;justify-items:start;gap:4px;padding-top:8px}.ozpb-admin .ozpb-delete{color:#b32d2e;border-color:#d9b6b6}.ozpb-settings{background:#fff;border:1px solid #dcdcde;border-radius:8px;margin-top:14px}.ozpb-settings>summary{cursor:pointer;padding:14px 16px;font-weight:600}.ozpb-settings summary .ozpb-muted{font-weight:400;margin-left:12px}.ozpb-settings-body{padding:0 16px 16px}.ozpb-settings-body .submit{margin:12px 0 0;padding:0}.ozpb-routing-toggle{margin-left:16px}.ozpb-admin .ozpb-empty{text-align:center;padding:30px}.ozpb-admin code{overflow-wrap:anywhere}.ozpb-admin .ozpb-actions form{margin:0}.ozpb-admin .ozpb-dialog p{font-size:13px;line-height:1.6}.ozpb-admin .ozpb-dialog .form-table th,.ozpb-admin .ozpb-dialog .form-table td{padding:10px 8px;border:0}.ozpb-admin .ozpb-dialog h2{margin-top:0}.ozpb-admin details>summary:focus-visible{outline:2px solid #2271b1;outline-offset:2px}@media(max-width:782px){.ozpb-toolbar{align-items:flex-start}.ozpb-toolbar .ozpb-muted{display:block}.ozpb-settings summary .ozpb-muted{display:block;margin:4px 0 0}.ozpb-routing-toggle{display:block;margin:12px 0 0}.ozpb-admin .ozpb-table-scroll table{min-width:720px}.ozpb-admin .ozpb-dialog .form-table th{width:auto}.ozpb-admin .ozpb-dialog{padding:18px}.ozpb-admin .ozpb-settings select{max-width:100%}}.ozpb-table-scroll{overflow-x:auto}.ozpb-table-scroll table{min-width:850px}.ozpb-table-scroll code{overflow-wrap:anywhere}.ozpb-actions{min-width:165px}.ozpb-actions form{display:inline-block;margin:3px 2px}dialog.ozpb-dialog{box-sizing:border-box;width:720px;max-width:calc(100vw - 32px);max-height:85vh;overflow:auto;border:1px solid #c3c4c7;border-radius:8px;padding:24px}dialog.ozpb-dialog::backdrop{background:rgba(0,0,0,.45)}.ozpb-dialog code{overflow-wrap:anywhere}.ozpb-dialog input.regular-text{width:100%;max-width:100%}.ozpb-dialog .form-table th{width:150px}.ozpb-dialog .submit{display:inline-block;margin-right:12px}</style>';
        echo '<script>function ozpbFields(dialog){var email=dialog.querySelector("select[name=type]").value==="email";dialog.querySelectorAll("[data-api]").forEach(function(el){el.hidden=email;el.querySelectorAll("input").forEach(function(i){i.disabled=email;});});dialog.querySelectorAll("[data-email]").forEach(function(el){el.hidden=!email;el.querySelectorAll("input").forEach(function(i){i.disabled=!email;});});}document.querySelectorAll(".ozpb-dialog").forEach(function(d){ozpbFields(d);d.querySelector("select[name=type]").addEventListener("change",function(){ozpbFields(d);});});document.querySelectorAll("[data-dialog]").forEach(function(button){button.addEventListener("click",function(){var dialog=document.getElementById(button.dataset.dialog);dialog._opener=button;dialog.showModal();});});document.querySelectorAll(".ozpb-dialog").forEach(function(dialog){dialog.querySelector("[data-close]").addEventListener("click",function(){dialog.close();});dialog.addEventListener("close",function(){dialog.querySelector("form").reset();ozpbFields(dialog);if(dialog._opener)dialog._opener.focus();});});</script>';
        echo '</div>';
    }
    private static function edit(?object $a,?object $c): void {
        $id=$a?$a->id:bin2hex(random_bytes(12));$next=$a?(int)$a->version+1:1;
        $dialogId=$a?'ozpb-edit-'.$a->id:'ozpb-new';
        echo '<dialog class="ozpb-dialog" id="'.esc_attr($dialogId).'" aria-labelledby="'.esc_attr($dialogId).'-title"><h2 id="'.esc_attr($dialogId).'-title">'.($a?'编辑账户':'新增账户').'</h2><p>凭据变更会创建新版本并暂停新支付。</p><p data-api>API 收款：买家授权后由 B 站主动确认收款，再同步 A 站订单；Webhook 用于异步状态补偿。Client ID 和 Client Secret 必须来自同一个 App，Merchant ID 必须属于该 App 的收款商户。Sandbox 和 Live 凭据不可混用。</p><p data-api>先为新增/变更的 App 配置回调：<code>'.esc_html(self::$webhookBase.$id.'/'.$next).'</code></p>';
        if($a)echo '<p data-api>当前回调：<code>'.esc_html(self::$webhookBase.$a->id.'/'.$a->version).'</code></p>';
        if($id==='legacy')echo '<p>原回调地址继续保留并固定归属旧 App。</p>';
        self::form('save',$id);echo '<label>账号类型 <select name="type"'.($a?' disabled':'').'>';foreach(['api'=>'API 收款（Client ID / Secret）','email'=>'邮箱收款（Standard）'] as $type=>$label)echo '<option value="'.$type.'" '.selected($a->type??'api',$type,false).'>'.$label.'</option>';echo '</select></label>';if($a)echo '<input type="hidden" name="type" value="'.esc_attr($a->type).'">';echo '<p data-email>填写 PayPal 主收款邮箱。邮箱变更会暂停新支付；旧订单继续使用旧邮箱。可配置 PayPal 网站付款偏好中的 PDT 身份令牌，开启自动返回及付款数据传输，以便付款返回时主动核验。IPN：<code>'.esc_html(self::$ipnUrl.'/'.$id.'/'.($a?$a->version:1)).'</code></p><table class="form-table">';
        foreach(['name'=>'账户名称','email'=>'PayPal 主收款邮箱','pdt_token'=>'PDT 身份令牌（选填，留空保留）','priority'=>'优先级','weight'=>'权重（1–10000）','merchant_id'=>'Merchant ID','client_id'=>'Client ID','client_secret'=>$a?'Client Secret（留空保留）':'Client Secret（必填）','webhook_id'=>'Webhook ID'] as $key=>$label){
            $value=match($key){'name'=>$a->name??'','email'=>$a->email??'','priority'=>$a->priority??10,'weight'=>$a->weight??1,'merchant_id'=>$c?->merchant_id??'','client_id'=>$c?->client_id??'','webhook_id'=>$c?->webhook_id??'',default=>''};
            echo '<tr'.(in_array($key,['email','pdt_token'],true)?' data-email':(in_array($key,['merchant_id','client_id','client_secret','webhook_id'],true)?' data-api':'')).'><th><label for="'.esc_attr($dialogId.'-'.$key).'">'.esc_html($label).'</label></th><td><input id="'.esc_attr($dialogId.'-'.$key).'" class="regular-text" name="'.esc_attr($key).'" type="'.(in_array($key,['client_secret','pdt_token'],true)?'password':(in_array($key,['priority','weight'],true)?'number':'text')).'" value="'.esc_attr((string)$value).'" autocomplete="off"'.($a && $key==='merchant_id'?' readonly':'').'></td></tr>';
        }
        echo '<tr><th><label for="'.esc_attr($dialogId).'-mode">环境</label></th><td><select id="'.esc_attr($dialogId).'-mode" name="mode">';foreach(['sandbox','live'] as $mode)echo '<option value="'.$mode.'" '.selected($c?->mode??'sandbox',$mode,false).'>'.$mode.'</option>';echo '</select></td></tr></table>';echo '<p data-api>保存后点击“验证并恢复”启用，再在路由中选择该账户。编辑密钥留空会保留原值；切换 App 时，请使用上方新版本回调地址及对应 Webhook ID。历史订单继续绑定原账户版本。</p>';submit_button('保存账户','secondary');echo '<button type="button" class="button" data-close>取消</button></form></dialog>';
    }
}
