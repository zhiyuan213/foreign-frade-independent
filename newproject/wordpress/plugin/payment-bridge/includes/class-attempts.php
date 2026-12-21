<?php
namespace OZPB;
defined('ABSPATH') || exit;

/** The payment lock covers selection, durable write-ahead state and remote creation. */
final class Attempts {
    public static function get(int $id): ?object {global $wpdb;return $wpdb->get_row($wpdb->prepare('SELECT * FROM '.Accounts::table('attempts').' WHERE id=%d',$id));}
    private static function update(int $id,array $values): void {global $wpdb;if($wpdb->update(Accounts::table('attempts'),$values,['id'=>$id])===false)throw new \RuntimeException('创建尝试保存失败，请等待核对。');}
    public static function checkout(int $bridgeId): array {
        Accounts::requireReady();
        return Storage::locked('payment-'.$bridgeId,static function()use($bridgeId){
            global $wpdb;$row=Storage::get($bridgeId);if(!$row)throw new \InvalidArgumentException('支付不存在。');
            if($row->paypal_id)return PayPal::get($row);
            if($row->active_attempt_id){$a=self::get((int)$row->active_attempt_id);if(!$a)throw new \RuntimeException('支付尝试缺失，请人工核对。');if($a->state!=='definitive_failed')return self::execute($row,$a);}
            // Adopt in-flight legacy requests without replacing their idempotency key.
            if($row->pp_started && !$row->active_attempt_id){
                $c=Accounts::forPayment($row);$a=self::prepare($row,$c,PayPal::reference($row).'-create',(int)$row->pp_started);return self::execute(Storage::get($bridgeId),$a);
            }
            if($row->last_error==='迁移无法匹配原商户，请人工核对。')throw new \RuntimeException($row->last_error);
            $excluded=$wpdb->get_col($wpdb->prepare('SELECT a.account_id FROM '.Accounts::table('attempts').' a JOIN '.Accounts::table()." c ON c.id=a.account_id WHERE a.bridge_id=%d AND a.state='definitive_failed' AND a.account_version=c.version AND a.generation=c.generation",$bridgeId));
            for($i=0;$i<2;$i++){
                $c=Accounts::select(Settings::get('mode','sandbox'),$excluded,time());
                if(!$c)throw new \RuntimeException('PayPal 暂不可用，请稍后重试或联系商户。');
                $a=self::prepare($row,$c,'ozpb-'.$bridgeId.'-'.$c->id.'-'.bin2hex(random_bytes(12)),0);
                try{return self::execute(Storage::get($bridgeId),$a);}
                catch(PayPalError $e){if(!$e->definitiveNoCreate || self::get((int)$a->id)->state!=='definitive_failed')throw $e;$excluded[]=$c->id;$row=Storage::get($bridgeId);}
            }
            throw new \RuntimeException('本次支付通道暂不可用，请稍后重试。');
        });
    }
    private static function prepare(object $row,AccountContext $c,string $key,int $legacyStarted): object {
        global $wpdb;$body=$c->type==='email'?EmailPayments::fields($row,$c):PayPal::buildCreate($row,$c);$account=Accounts::row($c->id);
        $wpdb->query('START TRANSACTION');
        try {
            if(!$wpdb->insert(Accounts::table('attempts'),['bridge_id'=>$row->id,'account_id'=>$c->id,'account_version'=>$c->version,'generation'=>$account->generation,'request_key'=>$key,'request_body'=>wp_json_encode($body),'state'=>$legacyStarted?'unknown':'prepared','started'=>$legacyStarted,'response'=>'','last_error'=>'']))throw new \RuntimeException('无法保存创建尝试。');
            $id=(int)$wpdb->insert_id;
            $p=json_decode($row->payload,true);
            $p['_payment_config']=['id'=>$c->id,'version'=>$c->version,'name'=>(string)$account->name,'type'=>$c->type,'mode'=>$c->mode];
            if(!$legacyStarted){unset($p['_receiver_mode'],$p['_receiver_merchant']);}
            Storage::update($row->id,['account_id'=>$c->id,'account_version'=>$c->version,'active_attempt_id'=>$id,'payload'=>wp_json_encode($p)]+($c->type==='email'?['email_invoice'=>$body['invoice'],'email_custom'=>$body['custom']]:['email_invoice'=>null,'email_custom'=>null]));
            $wpdb->query('COMMIT');return self::get($id);
        }catch(\Throwable $e){$wpdb->query('ROLLBACK');throw $e;}
    }
    private static function execute(object $row,object $a): array {
        $c=Accounts::forPayment($row);
        if($c->type==='email'){
            if($a->state!=='email_ready'){
                $account=Accounts::row($c->id);
                if(!$account->enabled || (int)$account->version!==$c->version){self::update($a->id,['state'=>'definitive_failed']);throw new PayPalError('credentials','auth',0,'ACCOUNT_DISABLED','',0,true);}
                self::update($a->id,['state'=>'email_ready','started'=>time()]);
            }
            return ['type'=>'email','action'=>EmailPayments::endpoint($c->mode),'fields'=>json_decode($a->request_body,true)];
        }
        if($a->state==='created'){
            if(!$a->paypal_id)throw new \RuntimeException('已创建支付缺少订单号。');
            Storage::update($row->id,['paypal_id'=>$a->paypal_id]);return json_decode($a->response,true);
        }
        if($a->state==='manual_review' || $a->started && time()-(int)$a->started>18000){self::update($a->id,['state'=>'manual_review']);throw new \RuntimeException('创建结果未知已超过自动恢复窗口，请人工核对原账户。');}
        if((int)$a->next_attempt>time())throw new \RuntimeException('原支付正在等待补查，请稍后重试。');
        if($a->state==='prepared'){
            $account=Accounts::row($c->id);
            if(!$account->enabled || (int)$account->version!==$c->version){self::update($a->id,['state'=>'definitive_failed']);throw new PayPalError('credentials','auth',0,'ACCOUNT_DISABLED','',0,true);}
            try {PayPal::authenticate($c);}
            catch(PayPalError $e){
                self::update($a->id,['state'=>$e->definitiveNoCreate?'definitive_failed':'prepared','next_attempt'=>time()+300,'last_error'=>$e->getMessage()]);
                Accounts::recordResult($c->id,'auth-'.$a->id,$e,time(),(int)$a->generation);throw $e;
            }
        }
        // Durable marker precedes the external request. Any interruption after this is unknown.
        self::update($a->id,['state'=>'sending','started'=>$a->started?:time()]);
        if(!$row->pp_started)Storage::update($row->id,['pp_started'=>time()]);
        try {
            $data=PayPal::create($row,$c,json_decode($a->request_body,true),$a->request_key);
            if(empty($data['id']) || !is_string($data['id']))throw new PayPalError('transient','api',200,'MISSING_ORDER_ID');
            self::update($a->id,['state'=>'created','paypal_id'=>$data['id'],'response'=>wp_json_encode($data),'last_error'=>'']);
            Storage::update($row->id,['paypal_id'=>$data['id'],'last_error'=>'']);
        }catch(\Throwable $e){
            // Keep a committed created response available if the second ledger write failed.
            if(self::get($a->id)->state!=='created')self::update($a->id,['state'=>'unknown','next_attempt'=>time()+max(300,$e instanceof PayPalError?$e->retryAfter:0),'last_error'=>$e instanceof PayPalError?$e->getMessage():'创建结果待核对。']);
            if($e instanceof PayPalError)Accounts::recordResult($c->id,'create-'.$a->id,$e,time(),(int)$a->generation);
            throw $e;
        }
        Accounts::recordResult($c->id,'success-'.$a->id,null,time(),(int)$a->generation);
        return $data;
    }
    public static function recover(int $attemptId): void {
        $a=self::get($attemptId);if(!$a)return;
        Storage::locked('payment-'.$a->bridge_id,static function()use($a){
            $row=Storage::get((int)$a->bridge_id);if(!$row || (int)$row->active_attempt_id!==(int)$a->id)return;
            if($row->paypal_id)return;
            self::execute($row,self::get((int)$a->id));
        });
    }
    public static function tick(): void {
        if(!Accounts::ready())return;
        global $wpdb;
        $legacy=$wpdb->get_results($wpdb->prepare('SELECT id FROM '.Storage::table()." WHERE pp_started>0 AND active_attempt_id=0 AND paypal_id='' AND capture_id='' AND account_id<>'' AND status='pending' AND next_attempt<=%d ORDER BY id LIMIT 20",time()));
        foreach($legacy as $row){try{self::checkout((int)$row->id);}catch(\Throwable $e){Storage::update((int)$row->id,['next_attempt'=>time()+300,'last_error'=>sanitize_text_field($e->getMessage())]);}}
        $rows=$wpdb->get_results($wpdb->prepare('SELECT a.id FROM '.Accounts::table('attempts').' a JOIN '.Storage::table()." p ON p.active_attempt_id=a.id WHERE a.state IN ('sending','unknown','created','prepared') AND p.paypal_id='' AND a.next_attempt<=%d ORDER BY a.next_attempt,a.id LIMIT 20",time()));
        foreach($rows as $row){try{self::recover((int)$row->id);}catch(\Throwable $e){$current=self::get((int)$row->id);if((int)$current->next_attempt<=time())self::update((int)$row->id,['next_attempt'=>time()+300]);}}
    }
}
