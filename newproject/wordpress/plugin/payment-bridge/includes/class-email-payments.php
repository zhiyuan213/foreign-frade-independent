<?php
namespace OZPB;
defined('ABSPATH') || exit;

/** Standard checkout. A browser return is never evidence of settlement. */
final class EmailPayments {
    public static function ipnUrl(string $account,int $version): string {
        $base=trim((string)get_option('ozpb_ipn_base_url',''));
        if($base==='')return rest_url('ozpb/v1/paypal/ipn/'.$account.'/'.$version);
        $parts=wp_parse_url($base);
        if(!filter_var($base,FILTER_VALIDATE_URL) || !$parts || ($parts['scheme']??'')!=='https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || (isset($parts['port']) && $parts['port']!==443) || !in_array($parts['path']??'',['','/'],true))
            throw new \InvalidArgumentException('IPN 独立入口必须是 HTTPS 主机地址。');
        return rtrim($base,'/').'/wp-json/ozpb/v1/paypal/ipn/'.$account.'/'.$version;
    }
    public static function endpoint(string $mode,bool $verify=false): string {
        if(!in_array($mode,['sandbox','live'],true))throw new \InvalidArgumentException('PayPal 环境无效。');
        return 'https://'.($verify?'ipnpb':'www').($mode==='sandbox'?'.sandbox':'').'.paypal.com/cgi-bin/webscr';
    }
    public static function fields(object $row,AccountContext $c): array {
        if($c->type!=='email')throw new \InvalidArgumentException('非邮箱账号。');
        $p=json_decode($row->payload,true);$base=add_query_arg(PaymentSignature::payArgs((string)$row->token),home_url('/'));
        $names=[];foreach($p['items'] as $line)$names[]=$line['name'].' × '.$line['quantity'];
        return ['cmd'=>'_xclick','business'=>$c->email,'amount'=>Protocol::decimal($p['total']),'currency_code'=>$p['currency'],
            'item_name'=>mb_substr(implode('; ',$names),0,127),'invoice'=>'OZPB-'.bin2hex(random_bytes(20)),'custom'=>bin2hex(random_bytes(32)),
            'notify_url'=>self::ipnUrl($c->id,$c->version),
            'return'=>add_query_arg('ozpb_action','return',$base),'cancel_return'=>add_query_arg('ozpb_action','cancel',$base),
            'rm'=>'1','no_shipping'=>'1','charset'=>'utf-8','paymentaction'=>'sale'];
    }
    public static function render(array $data): void {
        if(!in_array($data['action']??'',[self::endpoint('sandbox'),self::endpoint('live')],true))throw new \RuntimeException('PayPal 付款地址无效。');
        CheckoutPage::start('Continue with PayPal');
        if($data['action']===self::endpoint('sandbox'))echo '<p class="badge">Sandbox · Test payment only</p>';
        echo '<p class="total"><span>Total</span><strong>'.esc_html($data['fields']['amount'].' '.$data['fields']['currency_code']).'</strong></p><p class="support">Payment collected by '.esc_html($data['fields']['business']).' via PayPal.</p><p id="ozpb-status" class="status" role="status">Connecting to PayPal. Please wait…</p><form id="ozpb-forward" method="post" action="'.esc_url($data['action']).'">';
        foreach($data['fields'] as $key=>$value)echo '<input type="hidden" name="'.esc_attr($key).'" value="'.esc_attr($value).'">';
        echo '<button type="submit">Continue to PayPal</button></form><noscript><p>Select Continue to PayPal to complete payment.</p></noscript><p class="support">You will review and approve payment on PayPal. Your order updates after PayPal confirms payment.</p>';
        if(!empty($data['fields']['cancel_return']))echo '<p class="back"><a href="'.esc_url($data['fields']['cancel_return']).'">Return to your order</a></p>';
        CheckoutPage::forward(hash('sha256',$data['fields']['invoice']),true);CheckoutPage::end();
    }
    /** Store only a candidate; a browser-supplied transaction ID is never payment evidence. */
    public static function rememberPdt(object $row,string $txn): void {
        $c=Accounts::forPayment($row);
        if($c->type!=='email' || $c->pdtToken==='')return;
        if(!preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$txn))throw new \InvalidArgumentException('PDT 交易号格式无效。');
        Storage::locked('payment-'.$row->id,static function()use($row,$txn){
            $current=Storage::get($row->id);if($current->capture_id)return;
            $p=json_decode($current->payload,true);
            $p['_pdt_candidates']=array_slice(array_values(array_unique(array_merge([$txn],$p['_pdt_candidates']??(!empty($p['_pdt_tx'])?[$p['_pdt_tx']]:[])))),0,3);
            $p['_pdt_tx']=$txn;Storage::update($current->id,['payload'=>wp_json_encode($p),'next_attempt'=>0]);
        });
    }
    /** Retrieve authoritative data from PayPal; never trust st/amt/custom from the return URL. */
    public static function pdt(AccountContext $c,string $txn,?object $expected=null): object {
        if($c->type!=='email' || $c->pdtToken==='')throw new \RuntimeException('此邮箱账号未配置 PDT 身份令牌。');
        if(!preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$txn))throw new \InvalidArgumentException('PDT 交易号格式无效。');
        $response=wp_remote_post(self::endpoint($c->mode),['timeout'=>15,'redirection'=>0,'sslverify'=>true,'httpversion'=>'1.1',
            'headers'=>['Content-Type'=>'application/x-www-form-urlencoded'],'body'=>http_build_query(['cmd'=>'_notify-synch','tx'=>$txn,'at'=>$c->pdtToken],'','&',PHP_QUERY_RFC3986)]);
        if(is_wp_error($response) || wp_remote_retrieve_response_code($response)!==200)throw new \RuntimeException('PDT 核验暂不可用，将继续核对。');
        $raw=trim(wp_remote_retrieve_body($response));
        if(strlen($raw)>65536)throw new \RuntimeException('PDT 响应无效。');
        $lines=preg_split('/\r?\n/',$raw);if(array_shift($lines)!=='SUCCESS')throw new \RuntimeException('PayPal 尚未确认此 PDT 交易。');
        $e=self::parse(implode('&',$lines));
        if(!hash_equals($txn,$e['txn_id']??'') || !in_array($e['payment_status']??'',['Completed','Pending'],true))throw new \InvalidArgumentException('PDT 交易或状态不匹配。');
        // PDT may omit the IPN-only markers; environment is established by the fixed TLS endpoint.
        $e+=['test_ipn'=>$c->mode==='sandbox'?'1':'0','txn_type'=>'web_accept'];
        $row=self::row($e,$c);self::validate($e,$c,$row);
        if($expected && (int)$expected->id!==(int)$row->id)throw new \InvalidArgumentException('PDT 返回订单不匹配。');
        Storage::locked('payment-'.$row->id,static function()use($row,$txn){
            $current=Storage::get($row->id);$p=json_decode($current->payload,true);$p['_pdt_verified']=$txn;
            Storage::update($row->id,['payload'=>wp_json_encode($p)]);
        });
        self::enqueue($e,$c);return $row;
    }
    private static function parse(string $raw): array {
        if($raw==='' || strlen($raw)>65536)throw new \InvalidArgumentException('IPN 大小无效。');
        $out=[];foreach(explode('&',$raw) as $part){
            $pair=explode('=',$part,2);$key=urldecode($pair[0]);$value=urldecode($pair[1]??'');
            if(!preg_match('/^[a-zA-Z0-9_]{1,80}$/D',$key) || array_key_exists($key,$out) || strlen($value)>4096)throw new \InvalidArgumentException('IPN 格式无效。');
            $out[$key]=$value;if(count($out)>200)throw new \InvalidArgumentException('IPN 字段过多。');
        }
        return $out;
    }
    private static function adjustment(array $e): bool {return in_array($e['payment_status']??'',['Refunded','Reversed','Canceled_Reversal'],true);}
    private static function row(array $e,AccountContext $c): ?object {
        global $wpdb;$row=null;
        if(!empty($e['custom']))$row=$wpdb->get_row($wpdb->prepare('SELECT * FROM '.Storage::table().' WHERE email_custom=%s',$e['custom']));
        if(!$row && self::adjustment($e) && !empty($e['parent_txn_id']))$row=$wpdb->get_row($wpdb->prepare('SELECT p.* FROM '.Storage::table().' p JOIN '.Accounts::table('accounts')." a ON a.id=p.account_id WHERE p.capture_id=%s AND a.mode=%s AND a.type='email'",$e['parent_txn_id'],$c->mode));
        if($row && ($row->account_id!==$c->id || (int)$row->account_version!==$c->version))throw new \InvalidArgumentException('IPN 账号版本不匹配。');
        return $row;
    }
    private static function validate(array $e,AccountContext $c,?object $row): void {
        if($c->type!=='email' || strtolower(trim($e['receiver_email']??''))!==$c->email)throw new \InvalidArgumentException('IPN 收款邮箱不匹配。');
        if(($c->mode==='sandbox' && ($e['test_ipn']??'')!=='1') || ($c->mode==='live' && !in_array($e['test_ipn']??'',['','0'],true)))throw new \InvalidArgumentException('IPN 环境不匹配。');
        if(!preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$e['txn_id']??'') || !preg_match('/^[A-Za-z_]{1,32}$/D',$e['payment_status']??''))throw new \InvalidArgumentException('IPN 交易格式无效。');
        $adjustment=self::adjustment($e);
        if($adjustment && !preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$e['parent_txn_id']??''))throw new \InvalidArgumentException('IPN 缺少原交易。');
        if(!$row){if($adjustment)return;throw new \InvalidArgumentException('IPN 找不到付款关联。');}
        $p=json_decode($row->payload,true);
        if(($e['mc_currency']??'')!==$p['currency'])throw new \InvalidArgumentException('IPN 币种不匹配。');
        foreach(['custom'=>'email_custom','invoice'=>'email_invoice'] as $field=>$column){
            if((!$adjustment || !empty($e[$field])) && !hash_equals((string)$row->$column,$e[$field]??''))throw new \InvalidArgumentException('IPN 订单关联不匹配。');
        }
        $gross=$e['mc_gross']??'';
        if(!preg_match('/^-?[0-9]+(?:\.[0-9]{1,2})?$/D',$gross))throw new \InvalidArgumentException('IPN 金额格式无效。');
        if($adjustment){
            if($e['payment_status']!=='Canceled_Reversal' && !str_starts_with($gross,'-'))throw new \InvalidArgumentException('IPN 退款方向无效。');
            $amount=Protocol::minor(ltrim($gross,'-'));
            if($amount<1 || $amount>$p['total'])throw new \InvalidArgumentException('IPN 退款金额无效。');
        }elseif(Protocol::minor($gross)!==$p['total'])throw new \InvalidArgumentException('IPN 金额不匹配。');
    }
    public static function receive(\WP_REST_Request $request): array {
        $params=$request->get_url_params();$c=Accounts::context((string)($params['account']??''),(int)($params['version']??0));
        $raw=$request->get_body();$e=self::parse($raw);
        if($c->type!=='email')throw new \InvalidArgumentException('非邮箱通知入口。');
        $response=wp_remote_post(self::endpoint($c->mode,true),['timeout'=>15,'redirection'=>0,'sslverify'=>true,'httpversion'=>'1.1',
            'headers'=>['Content-Type'=>'application/x-www-form-urlencoded','Connection'=>'close'],'body'=>'cmd=_notify-validate&'.$raw]);
        if(is_wp_error($response) || wp_remote_retrieve_response_code($response)!==200)throw new \RuntimeException('IPN 验真暂不可用，请重试。');
        if(trim(wp_remote_retrieve_body($response))!=='VERIFIED')throw new \InvalidArgumentException('IPN 验真失败。');
        self::enqueue($e,$c);return ['ok'=>true];
    }
    private static function enqueue(array $e,AccountContext $c): void {
        // Keep only evidence required for accounting, never payer addresses or provider signatures.
        $e=array_intersect_key($e,array_flip(['txn_id','parent_txn_id','txn_type','payment_status','receiver_email','mc_gross','mc_currency','invoice','custom','test_ipn']));
        self::validate($e,$c,self::row($e,$c));ksort($e);
        Inbox::enqueue(['id'=>'ipn-'.hash('sha256',wp_json_encode($e)),'event_type'=>'OZPB.EMAIL.IPN','resource'=>$e],$c);
    }
    public static function process(array $e,AccountContext $c): void {
        $row=self::row($e,$c);self::validate($e,$c,$row);
        if(!$row)throw new \RuntimeException('原交易尚未到账，IPN 保留等待重试。');
        // Global transaction claim serializes competing orders, including two accounts for one mailbox.
        Storage::locked('email-txn-'.hash('sha256',$c->mode.':'.$e['txn_id']),static function()use($e,$c,$row){
            Storage::locked('payment-'.$row->id,static function()use($e,$c,$row){
                global $wpdb;$row=Storage::get($row->id);self::validate($e,$c,$row);
                $status=$e['payment_status'];$adjustment=self::adjustment($e);
                if($adjustment && (!$row->capture_id || $row->capture_id!==$e['parent_txn_id']))throw new \RuntimeException('退款/撤销等待匹配原收款交易。');
                if(!$adjustment && (!in_array($e['txn_type']??'',['web_accept','cart'],true) || !in_array($status,['Completed','Pending','Failed','Denied','Expired'],true))){Storage::update($row->id,['last_error'=>'未知 IPN 交易类型，请人工核对。']);return;}
                $amount=Protocol::minor(ltrim($e['mc_gross'],'-'));$table=Accounts::table('email_txns');
                $wpdb->query('START TRANSACTION');
                try {
                    $claim=$wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE mode=%s AND txn_id=%s",$c->mode,$e['txn_id']));
                    $kind=$adjustment?'adjustment':'sale';
                    if($claim && ((int)$claim->bridge_id!==(int)$row->id || $claim->kind!==$kind || (int)$claim->amount!==$amount))throw new \RuntimeException('PayPal 交易重复关联，已暂停自动处理。');
                    if(!$claim && !$wpdb->insert($table,['mode'=>$c->mode,'txn_id'=>$e['txn_id'],'bridge_id'=>$row->id,'kind'=>$kind,'amount'=>$amount]))throw new \RuntimeException('交易凭证保存失败。');
                    if($status==='Completed'){
                        if($row->capture_id && $row->capture_id!==$e['txn_id']){
                            Storage::update($row->id,['status'=>'reversed','capture_state'=>'MANUAL_REVIEW','sync_state'=>'pending','wc_state'=>'pending','next_attempt'=>0,'last_error'=>'同一订单出现第二笔到账，请在 PayPal 人工核对。']);
                        }elseif(!$row->capture_id){
                            Storage::update($row->id,['capture_id'=>$e['txn_id'],'capture_state'=>'COMPLETED','status'=>'paid','sync_state'=>'pending','wc_state'=>'pending','next_attempt'=>0,'attempts'=>0,'last_error'=>'']);
                            if($wpdb->update(Accounts::table(),['payment_verified'=>time()],['id'=>$c->id,'version'=>$c->version])===false)throw new \RuntimeException('实付验证记录保存失败。');
                        }
                    }elseif($status==='Refunded'){
                        Refunds::saveLedger($row,['id'=>$e['txn_id'],'status'=>'COMPLETED','amount'=>['currency_code'=>$e['mc_currency'],'value'=>Protocol::decimal($amount)]]);
                    }elseif(in_array($status,['Reversed','Canceled_Reversal'],true)){
                        Storage::update($row->id,['status'=>'reversed','capture_state'=>'MANUAL_REVIEW','sync_state'=>'pending','wc_state'=>'pending','next_attempt'=>0,'last_error'=>'PayPal 撤销或撤销恢复，请人工核对后决定履约。']);
                    }
                    if($wpdb->query('COMMIT')===false)throw new \RuntimeException('交易提交失败。');
                }catch(\Throwable $ex){$wpdb->query('ROLLBACK');throw $ex;}
                Receiver::repairOrder(Storage::get($row->id));
            });
        });
        Receiver::scheduleNotify((int)$row->id);
    }
}
