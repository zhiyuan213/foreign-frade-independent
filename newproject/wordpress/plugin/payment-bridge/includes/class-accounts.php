<?php
namespace OZPB;
defined('ABSPATH') || exit;

/** Stable merchant identities; credential versions are immutable. */
final class Accounts {
    public static function table(string $suffix='accounts'): string {global $wpdb;return $wpdb->prefix.'ozpb_'.$suffix;}
    public static function all(): array {global $wpdb;return $wpdb->get_results('SELECT * FROM '.self::table().' ORDER BY priority,id');}
    public static function row(string $id): ?object {global $wpdb;return $wpdb->get_row($wpdb->prepare('SELECT * FROM '.self::table().' WHERE id=%s',$id));}
    private static function key(): string {
        $key=defined('OZPB_ACCOUNTS_KEY')?base64_decode(OZPB_ACCOUNTS_KEY,true):false;
        if(!function_exists('sodium_crypto_secretbox') || $key===false || strlen($key)!==32)throw new \RuntimeException('请在服务器配置有效的 OZPB_ACCOUNTS_KEY（32 字节随机值的 Base64）及 sodium 扩展，并备份密钥。');
        return $key;
    }
    private static function encrypt(array $data): string {
        $key=self::key();$nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return base64_encode($nonce.sodium_crypto_secretbox(wp_json_encode($data),$nonce,$key));
    }
    private static function decrypt(string $value): array {
        $key=self::key();$raw=base64_decode($value,true);
        if($raw===false || strlen($raw)<40)throw new \RuntimeException('账户凭据损坏，请恢复加密密钥和备份。');
        $plain=sodium_crypto_secretbox_open(substr($raw,24),substr($raw,0,24),$key);
        if($plain===false || !is_array($data=json_decode($plain,true)))throw new \RuntimeException('账户凭据无法解密，请核对服务器密钥。');
        return $data;
    }
    public static function context(string $id,int $version): AccountContext {
        global $wpdb;$a=self::row($id);
        $v=$wpdb->get_row($wpdb->prepare('SELECT * FROM '.self::table('account_versions').' WHERE account_id=%s AND version=%d',$id,$version));
        if(!$a || !$v)throw new \RuntimeException('原收款账户配置不存在，请人工恢复。');
        $data=self::decrypt($v->credentials);
        if(($a->type??'api')==='email')return new AccountContext($id,$version,$a->mode,'','','','','email',$data['email'],$data['pdt_token']??'');
        if($version<(int)$a->version){
            $newer=$wpdb->get_results($wpdb->prepare('SELECT credentials FROM '.self::table('account_versions').' WHERE account_id=%s AND version>%d AND verified=1 ORDER BY version DESC',$id,$version));
            foreach($newer as $candidate){$replacement=self::decrypt($candidate->credentials);if($replacement['client_id']===$data['client_id']){$data['client_secret']=$replacement['client_secret'];break;}}
        }
        return new AccountContext($id,$version,$a->mode,$a->merchant_id,$data['client_id'],$data['client_secret'],$data['webhook_id']);
    }
    public static function save(array $input): AccountContext {
        $id=(string)($input['id']??'');if($id==='')$id=bin2hex(random_bytes(12));
        if(!preg_match('/^[a-z0-9_-]{1,40}$/D',$id))throw new \InvalidArgumentException('账户标识无效。');
        return Storage::locked('account-'.$id,static function()use($input,$id){
            global $wpdb;$old=self::row($id);$mode=$input['mode']??'sandbox';
            if(!in_array($mode,['sandbox','live'],true) || ($mode==='live' && !Settings::production()))throw new \InvalidArgumentException('当前环境禁止此 PayPal 环境。');
            $type=$input['type']??($old->type??'api');
            if(!in_array($type,['api','email'],true) || ($old && $old->type!==$type))throw new \InvalidArgumentException('账户类型不可修改。');
            $merchant=$type==='email'?'':trim((string)($input['merchant_id']??''));
            if($old && ($old->mode!==$mode || $old->merchant_id!==$merchant))throw new \InvalidArgumentException('账户商户及环境不可修改，请新增账户。');
            $previous=$old?self::context($id,(int)$old->version):null;
            $credentials=['client_id'=>trim((string)($input['client_id']??'')),'client_secret'=>trim((string)($input['client_secret']??'')),'webhook_id'=>trim((string)($input['webhook_id']??''))];
            if($credentials['client_secret']==='' && $previous)$credentials['client_secret']=$previous->clientSecret;
            if($type==='api' && (!$merchant || in_array('',$credentials,true)))throw new \InvalidArgumentException('PayPal 账户配置不完整。');
            $changed=!$previous || $credentials!==['client_id'=>$previous->clientId,'client_secret'=>$previous->clientSecret,'webhook_id'=>$previous->webhookId];
            if($type==='email'){
                $email=strtolower(trim((string)($input['email']??'')));
                if(strlen($email)>254 || !is_email($email))throw new \InvalidArgumentException('请填写有效的 PayPal 主收款邮箱。');
                $pdt=trim((string)($input['pdt_token']??''));
                if($pdt==='' && $previous && $previous->email===$email)$pdt=$previous->pdtToken;
                if($pdt!=='' && !preg_match('/^[A-Za-z0-9_-]{16,512}$/D',$pdt))throw new \InvalidArgumentException('PDT 身份令牌格式无效。');
                $credentials=['email'=>$email,'pdt_token'=>$pdt];$changed=!$previous || $previous->email!==$email || $previous->pdtToken!==$pdt;
            }
            $version=$old?(int)$old->version:0;if($changed)$version++;
            foreach(['priority'=>[0,100000,$old->priority??10],'weight'=>[1,10000,$old->weight??1]] as $field=>[$min,$max,$default]){
                $value=array_key_exists($field,$input)?$input[$field]:$default;
                if((!is_int($value) && !is_string($value)) || !preg_match('/^[0-9]+$/D',(string)$value) || (float)$value<$min || (float)$value>$max)throw new \InvalidArgumentException($field.' 必须是 '.$min.' 至 '.$max.' 的整数。');
                $input[$field]=(int)$value;
            }
            $values=['type'=>$type,'name'=>sanitize_text_field($input['name']??$id),'mode'=>$mode,'merchant_id'=>$merchant,'version'=>$version,'priority'=>$input['priority'],'weight'=>$input['weight']];
            $wpdb->query('START TRANSACTION');
            try {
                if($changed && !$wpdb->insert(self::table('account_versions'),['account_id'=>$id,'version'=>$version,'credentials'=>self::encrypt($credentials),'check_body'=>'','created'=>time()]))throw new \RuntimeException('账户版本保存失败。');
                if($changed)$values+=['verified'=>0,'enabled'=>0,'payment_verified'=>0];
                if($old){if($wpdb->update(self::table(),$values,['id'=>$id])===false)throw new \RuntimeException('账户保存失败。');}
                else {if(!$wpdb->insert(self::table(),['id'=>$id]+$values+['last_error'=>'']))throw new \RuntimeException('账户保存失败。');}
                $wpdb->query('COMMIT');
            }catch(\Throwable $e){$wpdb->query('ROLLBACK');throw $e;}
            return self::context($id,$version);
        });
    }
    public static function setEnabled(string $id,bool $enabled): void {
        Storage::locked('account-'.$id,static function()use($id,$enabled){
            global $wpdb;$a=self::row($id);if(!$a)throw new \InvalidArgumentException('账户不存在。');
            if($enabled && !$a->verified)throw new \RuntimeException('先验证账户连接及商户身份。');
            if($wpdb->update(self::table(),['enabled'=>$enabled?1:0,'generation'=>(int)$a->generation+1,'probe_until'=>0],['id'=>$id])===false)throw new \RuntimeException('账户状态保存失败。');
        });
    }
    public static function select(string $mode,array $excluded,int $now): ?AccountContext {
        self::requireReady();
        $eligible=static function($a)use($mode,$excluded,$now){
            return $a && $a->mode===$mode && !in_array($a->id,$excluded,true)
                && (get_option('ozpb_failover_enabled','yes')==='yes' || $a->id===get_option('ozpb_primary_account','legacy'))
                && $a->enabled && $a->verified && (int)$a->cooldown_until<=$now && (int)$a->probe_until<=$now;
        };
        $pool=array_values(array_filter(self::all(),$eligible));
        while($pool){
            $priority=min(array_map(static fn($a)=>(int)$a->priority,$pool));
            $group=array_filter($pool,static fn($a)=>(int)$a->priority===$priority);
            $ticket=random_int(1,array_sum(array_map(static fn($a)=>max(1,(int)$a->weight),$group)));
            foreach($group as $index=>$candidate){$ticket-=max(1,(int)$candidate->weight);if($ticket<=0)break;}
            unset($pool[$index]);
            $chosen=Storage::locked('account-'.$candidate->id,static function()use($candidate,$now,$eligible){
                global $wpdb;$a=self::row($candidate->id);
                if(!$eligible($a))return null;
                if($a->cooldown_until && $wpdb->update(self::table(),['probe_until'=>$now+120],['id'=>$a->id])===false)throw new \RuntimeException('账户探测状态保存失败。');
                return self::context($a->id,(int)$a->version);
            });
            if($chosen)return $chosen;
        }
        return null;
    }

    public static function recordResult(string $id,string $requestId,?PayPalError $error,int $now,int $generation): void {
        Storage::locked('account-'.$id,static function()use($id,$requestId,$error,$now,$generation){
            global $wpdb;$a=self::row($id);if(!$a || (int)$a->generation!==$generation || !$a->enabled)return;
            $event=hash('sha256',$id.':'.$generation.':'.$requestId);
            if(!$wpdb->query($wpdb->prepare('INSERT IGNORE INTO '.self::table('account_events').' (id,created) VALUES (%s,%d)',$event,$now)))return;
            $values=[];
            if(!$error)$values=['failures'=>0,'failure_start'=>0,'cooldown_until'=>0,'probe_until'=>0,'last_error'=>''];
            elseif(in_array($error->category,['credentials','merchant'],true))$values=['enabled'=>0,'generation'=>$generation+1,'last_error'=>$error->getMessage(),'probe_until'=>0];
            elseif(in_array($error->category,['transient','rate_limit'],true)){
                $start=(int)$a->failure_start;$count=(int)$a->failures;
                if(!$start || $now-$start>300){$start=$now;$count=0;}$count++;
                $values=['failures'=>$count,'failure_start'=>$start,'last_error'=>$error->getMessage()];
                if($count>=3 || $error->category==='rate_limit' || $a->probe_until)$values+=['cooldown_until'=>$now+max(300,$error->retryAfter),'probe_until'=>0,'generation'=>$generation+1];
            }elseif($a->probe_until)$values=['probe_until'=>0,'cooldown_until'=>$now+300];
            if($values && $wpdb->update(self::table(),$values,['id'=>$id])===false)throw new \RuntimeException('账户健康状态保存失败。');
            if(($values['enabled']??1)===0 || isset($values['cooldown_until']) && (int)$values['cooldown_until']!== (int)$a->cooldown_until)wc_get_logger()->warning('PayPal 账户 '.$id.' 状态变化：'.($values['last_error']??'恢复'),['source'=>'ozpb']);
        });
    }
    public static function check(AccountContext $c): array {
        $before=self::row($c->id);if(!$before || (int)$before->version!==$c->version)throw new \RuntimeException('账户版本已变化，请刷新。');
        if($c->type==='email'){
            return Storage::locked('account-'.$c->id,static function()use($c){
                global $wpdb;$current=self::row($c->id);
                if((int)$current->version!==$c->version || !is_email($c->email))throw new \RuntimeException('邮箱配置已变化。');
                if($wpdb->update(self::table(),['verified'=>1],['id'=>$c->id])===false)throw new \RuntimeException('配置状态保存失败。');
                return ['configuration_valid'=>true,'merchant_verified'=>false];
            });
        }
        // App credentials can create an UNAPPROVED order. Omitting payee derives the default
        // merchant from PayPal rather than echoing a caller-supplied merchant ID. No payer,
        // payment_source, approval-link exposure or capture is part of this check.
        $probe=Storage::locked('account-'.$c->id,static function()use($c){
            global $wpdb;$table=self::table('account_versions');$where=['account_id'=>$c->id,'version'=>$c->version];
            $v=$wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE account_id=%s AND version=%d",$c->id,$c->version));
            if(!$v->check_key || time()-(int)$v->check_started>18000){
                $currency=get_woocommerce_currency();if(!in_array($currency,['AUD','USD','EUR','GBP','CAD','NZD'],true))throw new \RuntimeException('账户验证仅支持本站已支持的两位小数币种。');
                $body=['intent'=>'CAPTURE','purchase_units'=>[['reference_id'=>'account-check','custom_id'=>'ozpb-account-check-'.$c->id,'description'=>'Unapproved account verification - do not pay','amount'=>['currency_code'=>$currency,'value'=>'1.00']]]];
                $values=['check_key'=>bin2hex(random_bytes(20)),'check_started'=>time(),'check_body'=>wp_json_encode($body),'check_order'=>''];
                if($wpdb->update($table,$values,$where)===false)throw new \RuntimeException('账户验证请求保存失败。');
                foreach($values as $key=>$value)$v->$key=$value;
            }
            return $v;
        });
        $identity=PayPal::api($c,'POST','/v2/checkout/orders',json_decode($probe->check_body,true),'account-check-'.$probe->check_key);
        $units=$identity['purchase_units']??[];
        if(empty($identity['id']) || ($identity['status']??'')!=='CREATED' || count($units)!==1 || ($units[0]['payee']['merchant_id']??'')!==$c->merchantId || ($units[0]['custom_id']??'')!=='ozpb-account-check-'.$c->id)throw new \RuntimeException('未付款验证单未返回匹配的默认收款商户，账户保持未验证。');
        global $wpdb;if($wpdb->update(self::table('account_versions'),['check_order'=>$identity['id']],['account_id'=>$c->id,'version'=>$c->version])===false)throw new \RuntimeException('验证订单记录保存失败。');
        $hook=PayPal::api($c,'GET','/v1/notifications/webhooks/'.rawurlencode($c->webhookId));
        $expected=rest_url('ozpb/v1/paypal/webhook/'.$c->id.'/'.$c->version);
        $legacy=$c->id==='legacy' && $c->version===1 && ($hook['url']??'')===rest_url('ozpb/v1/paypal/webhook');
        if(($hook['id']??'')!==$c->webhookId || (!$legacy && ($hook['url']??'')!==$expected))throw new \RuntimeException('Webhook ID 或地址与该账户版本不匹配。');
        $events=array_column($hook['event_types']??[],'name');
        if(!in_array('*',$events,true) && array_diff(self::events(),$events))throw new \RuntimeException('Webhook 缺少必须订阅的事件。');
        Storage::locked('account-'.$c->id,static function()use($c,$before){global $wpdb;$current=self::row($c->id);if((int)$current->version!==$c->version || (int)$current->generation!==(int)$before->generation)throw new \RuntimeException('账户状态已变化，请重新检查。');if($wpdb->update(self::table(),['verified'=>1],['id'=>$c->id])===false)throw new \RuntimeException('验证状态保存失败。');if($wpdb->update(self::table('account_versions'),['verified'=>1],['account_id'=>$c->id,'version'=>$c->version])===false)throw new \RuntimeException('凭据版本验证状态保存失败。');});
        return ['authenticated'=>true,'merchant_verified'=>true,'webhook_verified'=>true];
    }
    public static function events(): array {return ['CHECKOUT.ORDER.APPROVED','PAYMENT.CAPTURE.COMPLETED','PAYMENT.CAPTURE.PENDING','PAYMENT.CAPTURE.DENIED','PAYMENT.CAPTURE.REFUNDED','PAYMENT.CAPTURE.REVERSED'];}
    public static function resume(string $id,int $expectedGeneration): void {
        $a=self::row($id);if(!$a)throw new \RuntimeException('账户不存在。');self::check(self::context($id,(int)$a->version));
        Storage::locked('account-'.$id,static function()use($id,$expectedGeneration){global $wpdb;$current=self::row($id);if((int)$current->generation!==$expectedGeneration)throw new \RuntimeException('账户状态已变化，请刷新页面。');if($wpdb->update(self::table(),['enabled'=>1,'generation'=>$expectedGeneration+1,'failures'=>0,'failure_start'=>0,'cooldown_until'=>0,'probe_until'=>0,'last_error'=>''],['id'=>$id])===false)throw new \RuntimeException('账户恢复失败。');});
    }
    public static function delete(string $id): void {
        Storage::locked('account-'.$id,static function()use($id){
            global $wpdb;if($id==='legacy')throw new \RuntimeException('原账户保留用于旧回调，不可删除。');
            foreach([Storage::table(),self::table('attempts'),self::table('inbox')] as $table)if($wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table WHERE account_id=%s",$id)))throw new \RuntimeException('账户有交易或回调记录，只能停用。');
            $wpdb->query('START TRANSACTION');try {if($wpdb->delete(self::table('account_versions'),['account_id'=>$id])===false || $wpdb->delete(self::table(),['id'=>$id])===false)throw new \RuntimeException('账户删除失败。');$wpdb->query('COMMIT');}catch(\Throwable $e){$wpdb->query('ROLLBACK');throw $e;}
        });
    }
    public static function ready(): bool {return (bool)get_option('ozpb_accounts_ready',false);}
    public static function requireReady(): void {if(!self::ready())throw new \RuntimeException('跨站 PayPal 账户尚未完成迁移，请联系商户。');}
    public static function forPayment(object $row): AccountContext {
        self::requireReady();
        if(empty($row->account_id))throw new \RuntimeException('支付尚未绑定收款账户或需要人工核对。');
        $context=self::context($row->account_id,(int)$row->account_version);
        $p=json_decode($row->payload,true);
        // Existing snapshots remain independent of current global defaults.
        if(isset($p['_receiver_merchant']) && ($p['_receiver_merchant']!==$context->merchantId || $p['_receiver_mode']!==$context->mode))throw new \RuntimeException('原交易商户或环境不匹配。');
        return $context;
    }
    public static function migrateLegacy(): void {
        if(Settings::role()!=='receiver')throw new \RuntimeException('仅 B 站迁移账户。');
        Storage::locked('account-migration',static function(){
            global $wpdb;self::key();if(self::ready())return;
            $settings=get_option('ozpb_settings',[]);$legacy=self::row('legacy');
            if(!$legacy && !empty($settings['merchant_id'])) {
                self::save(['id'=>'legacy','name'=>'原默认账户','mode'=>$settings['mode']??'sandbox','merchant_id'=>$settings['merchant_id'],'client_id'=>$settings['client_id']??'','client_secret'=>$settings['client_secret']??'','webhook_id'=>$settings['webhook_id']??'','priority'=>10]);
                // Existing configured account retains usability; identity still checked on every capture.
                $wpdb->update(self::table(),['enabled'=>1,'verified'=>1],['id'=>'legacy']);$legacy=self::row('legacy');
            }
            if($legacy){
                $original=self::context('legacy',1);
                if(!empty($settings['merchant_id']) && (($settings['mode']??'sandbox')!==$original->mode || $settings['merchant_id']!==$original->merchantId || ($settings['client_id']??'')!==$original->clientId || ($settings['client_secret']??'')!==$original->clientSecret || ($settings['webhook_id']??'')!==$original->webhookId))throw new \RuntimeException('迁移中的原账户与保存配置不一致，请恢复密钥及原配置后重试。');
            }
            $wpdb->query('START TRANSACTION');
            try {
                foreach($wpdb->get_results("SELECT * FROM ".Storage::table()." WHERE account_id='' AND active_attempt_id=0") as $row){
                    $p=json_decode($row->payload,true);
                    if($legacy && ($p['_receiver_merchant']??$legacy->merchant_id)===$legacy->merchant_id && ($p['_receiver_mode']??$legacy->mode)===$legacy->mode)Storage::update((int)$row->id,['account_id'=>'legacy','account_version'=>1]);
                    else Storage::update((int)$row->id,['last_error'=>'迁移无法匹配原商户，请人工核对。']);
                }
                if($legacy)$wpdb->query("UPDATE ".self::table('inbox')." SET account_id='legacy',account_version=1,mode='".esc_sql($legacy->mode)."' WHERE account_id=''");
                if($wpdb->last_error)throw new \RuntimeException('账户迁移数据库更新失败。');
                unset($settings['client_secret'],$settings['client_id'],$settings['merchant_id'],$settings['webhook_id']);
                update_option('ozpb_settings',$settings,false);update_option('ozpb_accounts_ready',true,false);
                $wpdb->query('COMMIT');
            }catch(\Throwable $e){$wpdb->query('ROLLBACK');wp_cache_delete('ozpb_settings','options');wp_cache_delete('ozpb_accounts_ready','options');throw $e;}
        });
    }
}
