<?php
namespace OZPB;
defined('ABSPATH') || exit;

/** All bridge refunds originate here; WooCommerce refund records never move money themselves. */
final class Refunds {
    private static function table(): string { global $wpdb;return $wpdb->prefix.'ozpb_refunds'; }
    public static function boot(): void { add_action('admin_post_ozpb_refund',[self::class,'admin']); }
    public static function admin(): void {
        if(!current_user_can('manage_woocommerce'))wp_die('无权限');$id=absint($_POST['id']??0);check_admin_referer('ozpb_refund_'.$id);
        if(Settings::role()!=='receiver')wp_die('只能在 B 收款站退款。');
        try{self::request($id,Protocol::minor(trim(wp_unslash($_POST['amount']??''))),absint($_POST['expected_refunded']??0));wp_safe_redirect(admin_url('admin.php?page=ozpb'));exit;}
        catch(\Throwable $e){wp_die(esc_html($e->getMessage()).'<p><a href="'.esc_url(admin_url('admin.php?page=ozpb')).'">返回跨站支付</a></p>');}
    }
    public static function request(int $id,int $amount,?int $expected=null): void {
        Storage::locked('payment-'.$id,static function()use($id,$amount,$expected){
            global $wpdb;$row=Storage::get($id);$p=$row?json_decode($row->payload,true):[];
            if(!$row || $row->status!=='paid' || !$row->capture_id || $amount<1 || $amount>$p['total']-(int)$row->refunded)throw new \InvalidArgumentException('退款金额或支付状态无效。');
            if($expected!==null && $expected!==(int)$row->refunded)throw new \RuntimeException('退款记录已变化，请刷新页面核对，避免重复退款。');
            PayPal::assertContext($row);
            $pending=$wpdb->get_row($wpdb->prepare('SELECT * FROM '.self::table()." WHERE bridge_id=%d AND status IN ('requested','PENDING') LIMIT 1",$id));
            if($pending) {
                if((int)$pending->amount!==$amount)throw new \RuntimeException('已有退款正在处理，请先核对其结果。');
                self::execute($row,$pending);return;
            }
            $key=bin2hex(random_bytes(20));
            if(!$wpdb->insert(self::table(),['request_id'=>$key,'bridge_id'=>$id,'amount'=>$amount,'status'=>'requested','created'=>time()]))throw new \RuntimeException('退款请求保存失败。');
            self::execute($row,(object)['request_id'=>$key,'bridge_id'=>$id,'amount'=>$amount,'status'=>'requested','created'=>time(),'paypal_id'=>null]);
        });
        Receiver::scheduleNotify($id);
    }
    private static function execute(object $row,object $refund): void {
        global $wpdb;PayPal::assertContext($row);
        if($refund->paypal_id)$data=PayPal::api(Accounts::forPayment($row),'GET','/v2/payments/refunds/'.rawurlencode($refund->paypal_id));
        else {
            if(time()-(int)$refund->created>5*3600)throw new \RuntimeException('退款结果未知且超过自动重试窗口，请在 PayPal 核对后人工处理。');
            $p=json_decode($row->payload,true);
            $data=PayPal::api(Accounts::forPayment($row),'POST','/v2/payments/captures/'.rawurlencode($row->capture_id).'/refund',['invoice_id'=>'ozpb-refund-'.$refund->request_id,'amount'=>['currency_code'=>$p['currency'],'value'=>Protocol::decimal((int)$refund->amount)]],$refund->request_id);
        }
        self::save($row,$data,$refund->request_id);
    }
    private static function save(object $row,array $data,string $request=''): void {
        global $wpdb;
        $wpdb->query('START TRANSACTION');
        try { self::saveLedger($row,$data,$request);$wpdb->query('COMMIT'); }
        catch(\Throwable $e){$wpdb->query('ROLLBACK');throw $e;}
        // Woo hooks run after the financial ledger and repair marker commit together.
        Receiver::repairOrder(Storage::get($row->id));
    }
    public static function saveLedger(object $row,array $data,string $request=''): void {
        global $wpdb;$p=json_decode($row->payload,true);
        if(empty($data['id']) || ($data['amount']['currency_code']??'')!==$p['currency'])throw new \RuntimeException('退款凭证或币种无效。');
        $amount=Protocol::minor($data['amount']['value']??'');$status=$data['status']??'';
        if(!in_array($status,['COMPLETED','PENDING','FAILED','CANCELLED'],true) || $amount<1 || $amount>$p['total'])throw new \RuntimeException('退款状态或金额无效。');
        if(!$request && preg_match('/^ozpb-refund-([a-f0-9]{40})$/D',$data['invoice_id']??'',$match)) {
            $candidate=$wpdb->get_row($wpdb->prepare('SELECT * FROM '.self::table().' WHERE request_id=%s',$match[1]));
            if($candidate && (int)$candidate->bridge_id===(int)$row->id)$request=$candidate->request_id;
        }
        if($request) {
            $original=$wpdb->get_row($wpdb->prepare('SELECT * FROM '.self::table().' WHERE request_id=%s',$request));
            if(!$original || (int)$original->bridge_id!==(int)$row->id || (int)$original->amount!==$amount || ($original->paypal_id && $original->paypal_id!==$data['id']))throw new \RuntimeException('退款关联不一致。');
            $duplicate=$wpdb->get_row($wpdb->prepare('SELECT * FROM '.self::table().' WHERE paypal_id=%s AND bridge_id=%d AND request_id<>%s',$data['id'],$row->id,$request));
            if($duplicate) {
                if((int)$duplicate->bridge_id!==(int)$row->id || (int)$duplicate->amount!==$amount)throw new \RuntimeException('退款凭证关联冲突。');
                if($duplicate->status==='COMPLETED')$status='COMPLETED';
                // Keep the original request key; merge an earlier webhook record atomically.
                $wpdb->delete(self::table(),['request_id'=>$duplicate->request_id]);
            }
            if($original->status==='COMPLETED')$status='COMPLETED';
            if($wpdb->update(self::table(),['paypal_id'=>$data['id'],'status'=>$status],['request_id'=>$request])===false){throw new \RuntimeException('退款保存失败。');}
        }else {
            $original=$wpdb->get_row($wpdb->prepare('SELECT * FROM '.self::table().' WHERE paypal_id=%s AND bridge_id=%d',$data['id'],$row->id));
            if($original){
                if((int)$original->bridge_id!==(int)$row->id || (int)$original->amount!==$amount)throw new \RuntimeException('退款关联不一致。');
                // A stale webhook cannot regress a completed refund.
                if($original->status!=='COMPLETED')$wpdb->update(self::table(),['status'=>$status],['paypal_id'=>$data['id']]);
            }else{
                if(!$wpdb->insert(self::table(),['request_id'=>'external-'.$data['id'],'bridge_id'=>$row->id,'paypal_id'=>$data['id'],'amount'=>$amount,'status'=>$status,'created'=>time()]))throw new \RuntimeException('外部退款保存失败。');
            }
        }
        $total=(int)$wpdb->get_var($wpdb->prepare('SELECT COALESCE(SUM(amount),0) FROM '.self::table()." WHERE bridge_id=%d AND status='COMPLETED'",$row->id));
        if($total>$p['total'])throw new \RuntimeException('累计退款超过原扣款，已暂停同步，请人工复核。');
        if($total>(int)$row->refunded)Storage::update($row->id,['refunded'=>$total,'sync_state'=>'pending','wc_state'=>'pending','next_attempt'=>0,'attempts'=>0]);
        $row=Storage::get($row->id);
        if($row->capture_id && $row->status==='pending' && ($row->capture_state==='PARTIALLY_REFUNDED' && $total>0 || $row->capture_state==='REFUNDED' && $total===$p['total']))Storage::update($row->id,['status'=>'paid','sync_state'=>'pending','wc_state'=>'pending','next_attempt'=>0]);
    }
    public static function mirror(object $row): void {
        $order=wc_get_order($row->wc_order);if(!$order)throw new \RuntimeException('B 订单已删除，退款记录需人工处理。');
        $local=Protocol::minor(wc_format_decimal($order->get_total_refunded(),2));
        if((int)$row->refunded>$local){$result=wc_create_refund(['order_id'=>$order->get_id(),'amount'=>Protocol::decimal((int)$row->refunded-$local),'reason'=>'PayPal 跨站收款退款','refund_payment'=>false,'restock_items'=>false]);if(is_wp_error($result))throw new \RuntimeException($result->get_error_message());}
    }
    public static function webhook(array $resource,AccountContext $account): void {
        if(empty($resource['id']))throw new \InvalidArgumentException('缺少退款 ID。');
        $data=PayPal::api($account,'GET','/v2/payments/refunds/'.rawurlencode($resource['id']));$capture='';
        foreach($data['links']??[] as $link) {
            $path=wp_parse_url($link['href']??'',PHP_URL_PATH);
            if(($link['rel']??'')==='up' && preg_match('~/v2/payments/captures/([A-Za-z0-9_-]+)$~',$path??'',$m))$capture=$m[1];
        }
        if(!$capture)throw new \RuntimeException('退款缺少原扣款关联。');
        global $wpdb;$row=$wpdb->get_row($wpdb->prepare('SELECT * FROM '.Storage::table().' WHERE capture_id=%s AND account_id=%s',$capture,$account->id));
        if(!$row)throw new \RuntimeException('原扣款尚未入库，退款事件保留等待重试。');
        Storage::locked('payment-'.$row->id,static function()use($row,$data){PayPal::assertContext($row);self::save(Storage::get($row->id),$data);});Receiver::scheduleNotify((int)$row->id);
    }
    public static function tick(): void {
        global $wpdb;$items=$wpdb->get_results('SELECT * FROM '.self::table()." WHERE status IN ('requested','PENDING') AND next_attempt <= UNIX_TIMESTAMP() ORDER BY next_attempt,created LIMIT 10");
        foreach($items as $item){
            try{Storage::locked('payment-'.$item->bridge_id,static function()use($item){$row=Storage::get($item->bridge_id);if($row)self::execute($row,$item);});Receiver::scheduleNotify((int)$item->bridge_id);}
            catch(\Throwable $e){Storage::update((int)$item->bridge_id,['last_error'=>sanitize_text_field($e->getMessage())]);}
            $wpdb->update(self::table(),['next_attempt'=>time()+300],['request_id'=>$item->request_id]);
        }
    }
}
