<?php
namespace OZPB;
defined('ABSPATH') || exit;

final class Source {
    public static function snapshot(\WC_Order $order): array {
        $p=['source'=>Settings::get('source'),'order_id'=>$order->get_id(),'currency'=>$order->get_currency(),
            'total'=>Protocol::minor($order->get_total()),'items'=>[],'shipping'=>[],'fees'=>[],
            'return_domain'=>self::currentDomain(),'billing'=>self::address($order->get_address('billing')),
            'shipping_address'=>self::address($order->get_address('shipping')),
            'return_state'=>$order->get_meta('_ozpb_return_state')];
        foreach($order->get_items() as $item) $p['items'][]=['product_id'=>$item->get_product_id(),'variation_id'=>$item->get_variation_id(),
            'name'=>$item->get_name(),'quantity'=>$item->get_quantity(),'subtotal'=>Protocol::minor($item->get_subtotal()),'subtotal_tax'=>Protocol::minor($item->get_subtotal_tax()),'total'=>Protocol::minor($item->get_total()),'tax'=>Protocol::minor($item->get_total_tax())];
        foreach(['shipping','fee'] as $type) foreach($order->get_items($type) as $item) $p[$type==='fee'?'fees':'shipping'][]=['name'=>$item->get_name()?:'Shipping','total'=>Protocol::minor($item->get_total()),'tax'=>Protocol::minor($item->get_total_tax())];
        Protocol::validate($p);return $p;
    }
    private static function address(array $address): array {
        return array_map('strval',array_intersect_key($address,array_flip(['first_name','last_name','company','address_1','address_2','city','state','postcode','country','email','phone'])));
    }
    /**
     * 记录用户发起支付时的公开访问域名，供 B 站付款成功后跳回。
     * 斗篷入口经 RRS 回源时 HTTP_Host 是技术域（例如 origin.example.com），必须优先
     * 白名单内的 X-Forwarded-Host（入口域）或 home_url，否则 return_url 会落到技术域。
     */
    private static function currentDomain(): string {
        return ReturnHost::fromRequest();
    }
    public static function pay(int $id): array {
        return Storage::locked('source-'.$id,static function()use($id) {
            $order=wc_get_order($id);
            if(!$order || !$order->needs_payment() || $order->get_payment_method()!=='ozpb')throw new \RuntimeException(__('This order cannot be paid.', 'ozpb'));
            $connection=Sites::bind($order);
            return Transport::using($connection,static function()use($order,$id) {
            if(!$order->get_meta('_ozpb_return_state')){$order->update_meta_data('_ozpb_return_state',bin2hex(random_bytes(32)));$order->save();}
            $p=$order->get_meta('_ozpb_payment_snapshot');
            if(!is_array($p) || !$p){$p=self::snapshot($order);$order->update_meta_data('_ozpb_payment_snapshot',$p);$order->save();}
            if(Protocol::minor($order->get_total())!==$p['total'] || $order->get_currency()!==$p['currency'])throw new \RuntimeException(__('The order total has changed. Please contact the store before paying again.', 'ozpb'));
            $result=Transport::request('POST','/payments',$p);
            $peer=wp_parse_url(Settings::get('peer'));$url=wp_parse_url($result['payment_url']??'');
            if(empty($result['bridge_id']) || ($url['host']??'')!==($peer['host']??'') || ($url['scheme']??'')!==($peer['scheme']??'') || ($url['port']??null)!==($peer['port']??null)) throw new \RuntimeException(__('The payment address is invalid.', 'ozpb'));
            $old=$order->get_meta('_ozpb_bridge_id');if($old && (int)$old!==(int)$result['bridge_id'])throw new \RuntimeException(__('The payment reference has changed. Please contact the store.', 'ozpb'));
            $order->update_meta_data('_ozpb_bridge_id',(int)$result['bridge_id']);$order->update_meta_data('_ozpb_snapshot_total',$p['total']);$order->save();
            return ['result'=>'success','redirect'=>$result['payment_url']];
            });
        });
    }
    public static function apply(array $event): array {
        $id=$event['order_id']??0;
        if(!is_int($id)||$id<1 || ($event['source']??'')!==Settings::get('source') || !in_array($event['status']??'',['pending','paid','reversed'],true) ||
            !is_int($event['refunded']??null) || $event['refunded']<0 || !is_int($event['total']??null) || $event['refunded']>$event['total']) throw new \InvalidArgumentException('通知格式无效。');
        return Storage::locked('source-'.$id,static function()use($id,$event) {
            $order=wc_get_order($id);
            if(!$order || $order->get_payment_method()!=='ozpb' || (int)$order->get_meta('_ozpb_bridge_id')!==(int)($event['bridge_id']??0) || empty($event['bridge_id']) ||
                $order->get_currency()!==($event['currency']??'') || Protocol::minor($order->get_total())!==$event['total']) throw new \InvalidArgumentException('订单关联或支付金额不一致。');
            Sites::assertOrder($order);
            if($event['status']==='pending') return ['ok'=>true,'event_id'=>$event['event_id']??''];
            $capture=$event['capture_id']??'';
            if(!is_string($capture) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$capture))throw new \InvalidArgumentException('缺少扣款凭证。');
            $stored=$order->get_meta('_ozpb_capture_id');
            if($stored && !hash_equals($stored,$capture))throw new \InvalidArgumentException('扣款凭证发生变化。');
            $duplicates=wc_get_orders(['transaction_id'=>$capture,'payment_method'=>'ozpb','exclude'=>[$id],'limit'=>1,'return'=>'ids']);
            if($duplicates)throw new \InvalidArgumentException('该扣款凭证已关联其他订单。');
            if(!$stored) {
                $order->update_meta_data('_ozpb_capture_id',$capture);$order->save();
            }
            if(!$order->get_meta('_ozpb_paid_applied')) {
                if($order->has_status(['cancelled','refunded']) || $order->get_meta('_ozpb_needs_review') || $event['status']==='reversed' || $event['refunded']===$event['total']) {
                    $order->set_transaction_id($capture);$order->update_meta_data('_ozpb_needs_review','yes');$order->save();
                    if(!$order->has_status('on-hold'))$order->update_status('on-hold','跨站付款已到账，但原订单已取消/退款。请人工核对库存和退款。');
                } elseif(!$order->is_paid()) {
                    if(!$order->payment_complete($capture))throw new \RuntimeException('WooCommerce 尚未完成支付更新，将自动重试。');
                    $order=wc_get_order($id);if(!$order->is_paid())throw new \RuntimeException('订单未进入已支付状态，需要重试或人工复核。');
                }
                $order->update_meta_data('_ozpb_paid_applied','yes');$order->save();
            }
            if($event['status']==='reversed') {
                $order->update_meta_data('_ozpb_needs_review','yes');$order->update_meta_data('_ozpb_reversed','yes');$order->save();
                if(!$order->has_status(['on-hold','refunded']))$order->update_status('on-hold','PayPal 扣款被撤销，请人工复核，暂停履约。');
            }
            $already=Protocol::minor(wc_format_decimal($order->get_total_refunded(),2));
            if($event['refunded']>$already) {
                $refund=wc_create_refund(['order_id'=>$id,'amount'=>Protocol::decimal($event['refunded']-$already),'reason'=>'B 站 PayPal 退款同步','refund_payment'=>false,'restock_items'=>false]);
                if(is_wp_error($refund))throw new \RuntimeException(__('Refund synchronisation failed: ', 'ozpb').$refund->get_error_message());
            }
            Sites::recordPayment($order);
            Sites::recordPayPalConfig($order, $event);
            return ['ok'=>true,'event_id'=>$event['event_id']??''];
        });
    }
    public static function poll(int $id): void {
        $order=wc_get_order($id);if(!$order||!$order->get_meta('_ozpb_bridge_id'))return;
        Transport::using(Sites::forOrder($order),static function()use($order){
            $result=Transport::request('GET','/payments/'.(int)$order->get_meta('_ozpb_bridge_id'));
            self::apply($result);
        });
    }
    public static function tick(): void {
        // Continue polling settled orders so refunds/reversals can recover when push delivery is unavailable.
        $statuses=array_values(array_unique(array_merge(['pending','failed','on-hold','cancelled','refunded'],wc_get_is_paid_statuses())));
        $orders=wc_get_orders(['payment_method'=>'ozpb','status'=>$statuses,'limit'=>20,'orderby'=>'modified','order'=>'ASC']);
        foreach($orders as $order) {
            $error='';try {self::poll($order->get_id());}catch(\Throwable $e){$error=$e->getMessage();}
            $order=wc_get_order($order->get_id());$order->update_meta_data('_ozpb_last_error',$error);$order->update_meta_data('_ozpb_last_poll',time());$order->set_date_modified(time());$order->save();
        }
    }
    public static function routes(): void {
        Transport::route('/catalog','POST',static fn($request)=>Catalog::listing((array)$request->get_json_params()));
        Transport::route('/catalog/resolve','POST',static fn($request)=>Catalog::resolve((array)($request->get_json_params()['ids']??[])));
        Transport::route('/events','POST',static function($request){return self::apply((array)$request->get_json_params());});
    }
    /** 待支付页的「返回订单」链接；配置密钥后附带 ozpb_sig。 */
    public static function retryUrl(int $id, string $state): string {
        return add_query_arg(PaymentSignature::returnArgs($id, $state), home_url('/'));
    }
    public static function resultPage(): void {
        $id=absint($_GET['ozpb_return']??0);if(!$id)return;
        $order=wc_get_order($id);$state=sanitize_text_field(wp_unslash($_GET['ozpb_state']??''));
        if(!$order || !$state || !hash_equals((string)$order->get_meta('_ozpb_return_state'),$state))wp_die(__('The order access link is invalid.', 'ozpb'),'', ['response'=>403]);
        try{self::poll($id);}catch(\Throwable $e){/* Durable retry continues independently of browser. */}
        $order=wc_get_order($id);
        if($order->is_paid() || $order->has_status('refunded')){wp_safe_redirect($order->get_checkout_order_received_url());exit;}
        nocache_headers();header('Referrer-Policy: no-referrer');header('X-Robots-Tag: noindex, nofollow');
        $retry=self::retryUrl((int)$id,$state);
        require __DIR__.'/../templates/payment-pending.php';exit;
    }
}
