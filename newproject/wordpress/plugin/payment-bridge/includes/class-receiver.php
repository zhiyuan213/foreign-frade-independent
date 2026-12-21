<?php
namespace OZPB;
defined('ABSPATH') || exit;

final class Receiver {
    public static function create(array $p): object {
        Protocol::validate($p);
        if($p['source']!==Settings::get('source') || !preg_match('/^[a-f0-9]{64}$/D',$p['return_state']??''))throw new \InvalidArgumentException(__('The payment source or return link is invalid.', 'ozpb'));
        return Storage::locked('create-'.$p['source'].'-'.$p['order_id'],static function()use($p){
            $fingerprint=hash('sha256',wp_json_encode($p));$row=Storage::find($p['source'],$p['order_id']);
            if($row) {
                if(!hash_equals($row->fingerprint,$fingerprint))throw new \InvalidArgumentException(__('The payment order has changed. Please contact the store before paying again.', 'ozpb'));
                if(!$row->wc_order || !wc_get_order($row->wc_order))throw new \RuntimeException(__('The payment order no longer exists. Please contact the store.', 'ozpb'));
                if((int)$row->token_expires<time()) { Storage::update($row->id,['token_expires'=>time()+86400]);$row=Storage::get($row->id); }
                return $row;
            }
            $mapped=[];
            foreach($p['items'] as $line) {
                $id=Settings::get('mappings',[])[$line['product_id'].':'.$line['variation_id']]??0;$product=wc_get_product($id);
                if(!$product || !$product->is_type(['simple','variation']) || $product->get_status()!=='publish')throw new \InvalidArgumentException('A 商品 '.$line['product_id'].' / '.$line['variation_id'].' 未绑定有效的 B 商品。');
                $mapped[]=$product;
            }
            global $wpdb;$wpdb->query('START TRANSACTION');$order=null;
            try {
                $payload=$p;
                $row=Storage::insert(['origin'=>$p['source'],'source_order'=>$p['order_id'],'payload'=>wp_json_encode($payload),'fingerprint'=>$fingerprint,
                    'token'=>bin2hex(random_bytes(32)),'created'=>time(),'token_expires'=>time()+86400,'last_error'=>'']);
                $order=wc_create_order(['status'=>'pending','created_via'=>'ozpb']);
                if(is_wp_error($order))throw new \RuntimeException($order->get_error_message());
                $order->update_meta_data('_ozpb_receiver','yes');$order->update_meta_data('_ozpb_bridge_id',(int)$row->id);
                $order->update_meta_data('_ozpb_source_order',$p['order_id']);$order->set_currency($p['currency']);$order->set_payment_method('ozpb_receiver');$order->set_payment_method_title('PayPal — '.$p['source']);
                $order->set_prices_include_tax(false);$order->set_address($p['billing'],'billing');$order->set_address($p['shipping_address'],'shipping');$order->save();
                $productTax=0;$shippingTax=0;
                foreach($p['items'] as $i=>$line) {
                    $item=new \WC_Order_Item_Product();$item->set_product($mapped[$i]);$item->set_quantity($line['quantity']);
                    $item->set_subtotal(Protocol::decimal($line['subtotal']));$item->set_total(Protocol::decimal($line['total']));
                    $item->set_taxes(['total'=>[0=>Protocol::decimal($line['tax'])],'subtotal'=>[0=>Protocol::decimal($line['subtotal_tax']??$line['tax'])]]);
                    $item->add_meta_data('_ozpb_actual_name',$line['name']);$item->add_meta_data('_ozpb_source_product',$line['product_id']);$item->add_meta_data('_ozpb_source_variation',$line['variation_id']);
                    $order->add_item($item);$productTax+=$line['tax'];
                }
                $shippingTotal=0;
                foreach($p['shipping'] as $line){$item=new \WC_Order_Item_Shipping();$item->set_method_title($line['name']);$item->set_method_id('ozpb_source');$item->set_total(Protocol::decimal($line['total']));$item->set_taxes(['total'=>[0=>Protocol::decimal($line['tax'])]]);$order->add_item($item);$shippingTotal+=$line['total'];$shippingTax+=$line['tax'];}
                foreach($p['fees'] as $line){$item=new \WC_Order_Item_Fee();$item->set_name($line['name']);$item->set_total(Protocol::decimal($line['total']));$item->set_taxes(['total'=>[0=>Protocol::decimal($line['tax'])]]);$order->add_item($item);$productTax+=$line['tax'];}
                if($productTax+$shippingTax){$tax=new \WC_Order_Item_Tax();$tax->set_rate_id(0);$tax->set_label('Tax from source order');$tax->set_tax_total(Protocol::decimal($productTax));$tax->set_shipping_tax_total(Protocol::decimal($shippingTax));$order->add_item($tax);}
                $order->set_shipping_total(Protocol::decimal($shippingTotal));$order->set_cart_tax(Protocol::decimal($productTax));$order->set_shipping_tax(Protocol::decimal($shippingTax));
                $discount=array_sum(array_column($p['items'],'subtotal'))-array_sum(array_column($p['items'],'total'));$order->set_discount_total(Protocol::decimal($discount));$discountTax=0;foreach($p['items'] as $l)$discountTax+=($l['subtotal_tax']??$l['tax'])-$l['tax'];$order->set_discount_tax(Protocol::decimal($discountTax));
                $order->set_total(Protocol::decimal($p['total']));$order->save();
                if(Protocol::minor($order->get_total())!==$p['total'])throw new \RuntimeException(__('The payment order total does not match.', 'ozpb'));
                Storage::update($row->id,['wc_order'=>$order->get_id()]);$wpdb->query('COMMIT');return Storage::get($row->id);
            }catch(\Throwable $e){$wpdb->query('ROLLBACK');if($order instanceof \WC_Order)clean_post_cache($order->get_id());throw $e;}
        });
    }
    public static function event(object $row): array {
        $p=json_decode($row->payload,true);
        $event=['bridge_id'=>(int)$row->id,'source'=>$row->origin,'order_id'=>(int)$row->source_order,'currency'=>$p['currency'],'total'=>$p['total'],
            'status'=>$row->status,'capture_id'=>$row->capture_id,'refunded'=>(int)$row->refunded];
        // Report the account actually attached to this payment, never the current default.
        $config=$p['_payment_config']??null;
        if(is_array($config) && ($config['id']??'')===($row->account_id??'') && (int)($config['version']??0)===(int)($row->account_version??0)) {
            $event['payment_config']=array_intersect_key($config,array_flip(['id','version','name','type','mode']));
        } elseif(!empty($row->account_id) && (int)$row->account_version>0) {
            $event['payment_config']=['id'=>(string)$row->account_id,'version'=>(int)$row->account_version,'name'=>(string)$row->account_id,'type'=>!empty($row->email_invoice)?'email':'api','mode'=>$p['_receiver_mode']??''];
        }
        $event['event_id']=hash('sha256',wp_json_encode($event));return $event;
    }
    public static function recordEvidence(object $row,array $data): void {
        $capture=PayPal::evidence($row,$data);
        if($row->capture_id && !hash_equals($row->capture_id,$capture['id']))throw new \RuntimeException('扣款 ID 变化，已暂停自动处理。');
        $p=json_decode($row->payload,true);
        $settled=$capture['status']==='COMPLETED' || ($capture['status']==='PARTIALLY_REFUNDED' && (int)$row->refunded>0) || ($capture['status']==='REFUNDED' && (int)$row->refunded===$p['total']);
        $status=$row->status==='reversed'?'reversed':($settled?'paid':'pending');
        if(!$row->capture_id || $row->capture_state!==$capture['status'] || $row->status!==$status)Storage::update($row->id,['capture_id'=>$capture['id'],'capture_state'=>$capture['status'],'status'=>$status,'sync_state'=>'pending','wc_state'=>'pending','next_attempt'=>0,'attempts'=>0,'last_error'=>'']);
        self::repairOrder(Storage::get($row->id));
    }
    public static function repairOrder(object $row): void {
        if(!$row->capture_id || $row->status==='pending')return;
        $order=wc_get_order($row->wc_order);
        if(!$order)throw new \RuntimeException('B 订单不存在，请人工复核已收款记录。');
        if(!$order->get_date_paid()){$order->set_transaction_id($row->capture_id);$order->set_date_paid(time());$order->save();}
        if($row->status==='reversed') {if(!$order->has_status(['on-hold','refunded']))$order->update_status('on-hold','PayPal 撤销扣款，请人工核对。');}
        elseif($order->has_status('pending'))$order->update_status('completed','跨站支付已收款；订单由来源站履约。');
        Refunds::mirror($row);
        Storage::update($row->id,['wc_state'=>'synced']);
    }
    public static function reconcile(int $id): void {
        $candidate=Storage::get($id);
        if($candidate && $candidate->email_invoice && $candidate->status==='pending' && !empty(json_decode($candidate->payload,true)['_pdt_tx'])){
            Storage::locked('pdt-'.$id,static function()use($id){
                $current=Storage::get($id);if(!$current || $current->status!=='pending')return;
                $p=json_decode($current->payload,true);$last=null;$verified=false;
                foreach(array_values(array_unique(array_merge(!empty($p['_pdt_verified'])?[$p['_pdt_verified']]:[],$p['_pdt_candidates']??[$p['_pdt_tx']]))) as $tx){
                    try{EmailPayments::pdt(Accounts::forPayment($current),$tx,$current);Inbox::tick();$verified=true;if(Storage::get($id)->status!=='pending')break;}
                    catch(\Throwable $e){$last=$e;}
                }
                if(!$verified && $last)throw $last;
            });
        }
        Storage::locked('payment-'.$id,static function()use($id){
            $row=Storage::get($id);if(!$row)return;
            if($row->email_invoice){self::repairOrder($row);return;}
            if(!$row->paypal_id)return;
            $data=PayPal::get($row);
            if(($data['status']??'')==='APPROVED' && !$row->capture_id) $data=PayPal::capture($row);
            $captures=$data['purchase_units'][0]['payments']['captures']??[];
            if($captures && in_array($captures[0]['status']??'',['COMPLETED','PARTIALLY_REFUNDED','REFUNDED'],true)) self::recordEvidence($row,$data);
            elseif(($data['status']??'')==='COMPLETED' && !$row->capture_id)throw new \RuntimeException('PayPal 订单完成但缺少可验证扣款，请人工核对。');
        });
    }
    public static function notify(int $id): void {
        $row=Storage::get($id);if(!$row || !$row->capture_id || !in_array($row->status,['paid','reversed'],true) || $row->sync_state!=='pending')return;
        $event=self::event($row);
        try {
            $result=Transport::request('POST','/events',$event);
            if(empty($result['ok']) || !hash_equals($event['event_id'],(string)($result['event_id']??'')))throw new \RuntimeException('来源站未确认当前事件。');
            Storage::locked('payment-'.$id,static function()use($id,$event){$current=Storage::get($id);if(hash_equals(self::event($current)['event_id'],$event['event_id']))Storage::update($id,['sync_state'=>'synced','last_error'=>'','attempts'=>0]);});
        }catch(\Throwable $e){
            $attempts=(int)$row->attempts+1;Storage::update($id,['attempts'=>$attempts,'next_attempt'=>time()+min(21600,60*(2**min($attempts,8))),'last_error'=>sanitize_text_field($e->getMessage())]);
            if($attempts===8)wc_get_logger()->error('支付 '.$id.' 通知 A 持续失败，请检查 WooCommerce → 跨站支付。',['source'=>'ozpb']);
        }
    }
    public static function routes(): void {
        Transport::route('/payments','POST',static function($request){$row=self::create((array)$request->get_json_params());return ['bridge_id'=>(int)$row->id,'payment_url'=>self::paymentUrl((string)$row->token,true)];});
        Transport::route('/payments/(?P<id>\d+)','GET',static function($request){$row=Storage::get((int)$request->get_url_params()['id']);if(!$row || $row->origin!==Settings::get('source'))throw new \InvalidArgumentException(__('The payment order does not exist.', 'ozpb'));return self::event($row);});
        Transport::route('/paypal/ipn/(?P<account>[a-z0-9_-]{1,40})/(?P<version>\\d+)','POST',[EmailPayments::class,'receive'],false);
        Transport::route('/paypal/webhook','POST',[self::class,'webhook'],false);
        Transport::route('/paypal/webhook/(?P<account>[a-z0-9_-]{1,40})/(?P<version>\\d+)','POST',[self::class,'webhook'],false);
    }
    public static function webhook(\WP_REST_Request $request): array {
        $params=$request->get_url_params();$id=$params['account']??'legacy';$version=(int)($params['version']??1);
        if($id==='legacy' && !Accounts::row('legacy')) {
            // During initial migration the original app must still be able to enqueue verified events.
            $account=new AccountContext('legacy',1,Settings::get('mode','sandbox'),Settings::get('merchant_id'),Settings::get('client_id'),Settings::get('client_secret'),Settings::get('webhook_id'));
            if(!$account->clientSecret || !$account->webhookId)throw new \RuntimeException(__('The payment account is currently unavailable.', 'ozpb'));
        }else $account=Accounts::context($id,$version);
        Inbox::enqueue(PayPal::verifyWebhook($request,$account),$account);return ['ok'=>true];
    }
    public static function processWebhook(array $event,AccountContext $account): array {
        $resource=$event['resource']??[];$type=$event['event_type']??'';
        if($type==='PAYMENT.CAPTURE.REFUNDED') {Refunds::webhook($resource,$account);return ['ok'=>true];}
        $pp=$type==='CHECKOUT.ORDER.APPROVED'?($resource['id']??''):($resource['supplementary_data']['related_ids']['order_id']??'');
        if(!$pp)return ['ok'=>true];$row=Storage::byPayPal($pp,$account);if(!$row)throw new \RuntimeException('Webhook 暂无匹配订单，等待补查。');
        PayPal::assertContext($row);
        if($type==='PAYMENT.CAPTURE.REVERSED') {
            Storage::locked('payment-'.$row->id,static function()use($row,$resource){$current=Storage::get($row->id);if(!$current->capture_id || ($resource['id']??'')!==$current->capture_id)throw new \RuntimeException('撤销事件的交易关联不一致。');Storage::update($row->id,['status'=>'reversed','sync_state'=>'pending','wc_state'=>'pending','next_attempt'=>0]);$order=wc_get_order($row->wc_order);if($order)$order->update_status('on-hold','PayPal 撤销扣款，请人工核对。');});
        }elseif(in_array($type,['CHECKOUT.ORDER.APPROVED','PAYMENT.CAPTURE.COMPLETED','PAYMENT.CAPTURE.PENDING','PAYMENT.CAPTURE.DENIED'],true)) self::reconcile((int)$row->id);
        self::scheduleNotify((int)$row->id);return ['ok'=>true];
    }
    public static function scheduleNotify(int $id): void {
        if(function_exists('as_enqueue_async_action'))as_enqueue_async_action('ozpb_notify',[$id],'ozpb',true);
    }
    public static function tick(): void {
        if(!Accounts::ready())return;
        Attempts::tick();Inbox::tick();
        global $wpdb;
        $rows=$wpdb->get_results($wpdb->prepare('SELECT * FROM '.Storage::table()." WHERE (paypal_id<>'' OR email_invoice IS NOT NULL) AND (status='pending' OR sync_state='pending' OR wc_state='pending') AND next_attempt<=%d ORDER BY next_attempt,id LIMIT 20",time()));
        foreach($rows as $row) {
            try {
                if($row->status==='pending')self::reconcile((int)$row->id);
                elseif($row->wc_state==='pending')Storage::locked('payment-'.$row->id,static function()use($row){self::repairOrder(Storage::get($row->id));});
                self::notify((int)$row->id);
                $current=Storage::get($row->id);if($current->status==='pending')Storage::update($row->id,['next_attempt'=>time()+300]);
            }catch(\Throwable $e){Storage::update($row->id,['last_error'=>sanitize_text_field($e->getMessage()),'next_attempt'=>time()+300]);}
        }
        Refunds::tick();
    }
    /** B 站收银台地址；配置回跳签名密钥后自动附带 ozpb_sig。 */
    public static function paymentUrl(string $token, bool $auto = false): string {
        $args = PaymentSignature::payArgs($token);
        if ($auto) $args['ozpb_auto'] = '1';
        return add_query_arg($args, home_url('/'));
    }
    public static function returnUrl(object $row): string {
        $p=json_decode($row->payload,true);
        $host=ReturnHost::forCustomer((string)($p['return_domain']??''));
        if($host==='' || !ReturnHost::isValid($host)) {
            $host=ReturnHost::normalize((string)(wp_parse_url(Settings::get('peer'),PHP_URL_HOST)??''));
        }
        return add_query_arg(PaymentSignature::returnArgs((int)$row->source_order,(string)$p['return_state']),'https://'.$host);
    }
    public static function page(): void {
        $token=sanitize_text_field(wp_unslash($_GET['ozpb_pay']??''));if(!$token)return;
        if(!preg_match('/^[a-f0-9]{64}$/D',$token) || !($row=Storage::byToken($token)))wp_die(__('The payment link is invalid.', 'ozpb'),'',['response'=>404]);
        nocache_headers();header('Referrer-Policy: no-referrer');header('X-Robots-Tag: noindex, nofollow');header('X-Frame-Options: DENY');
        $action=sanitize_key($_GET['ozpb_action']??'');$error='';
        try {
            if($action==='cancel'){wp_redirect(self::returnUrl($row),303);exit;}
            if($action==='return') {
                if(!$row->email_invoice && (!$row->paypal_id || !hash_equals($row->paypal_id,sanitize_text_field(wp_unslash($_GET['token']??'')))))throw new \RuntimeException(__('The returned PayPal order does not match.', 'ozpb'));
                if($row->email_invoice && !empty($_GET['tx'])){
                    EmailPayments::rememberPdt($row,sanitize_text_field(wp_unslash($_GET['tx'])));
                    try{self::reconcile((int)$row->id);}catch(\Throwable $e){Storage::update($row->id,['last_error'=>sanitize_text_field($e->getMessage()),'next_attempt'=>time()+30]);}
                    self::scheduleNotify((int)$row->id);wp_redirect(self::returnUrl($row),303);exit;
                }
                self::reconcile((int)$row->id);self::scheduleNotify((int)$row->id);$row=Storage::get($row->id);
                wp_redirect(self::returnUrl($row),303);exit;
            }
            if($_SERVER['REQUEST_METHOD']==='POST') {
                if(!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce']??'')),'ozpb_pay_'.$token))throw new \RuntimeException(__('This payment page has expired. Please refresh it.', 'ozpb'));
                if((int)$row->token_expires<time())throw new \RuntimeException(__('This payment link has expired. Please return to your order.', 'ozpb'));
                $current=Storage::get($row->id);if($current->capture_id){wp_redirect(self::returnUrl($current),303);exit;}
                $data=Attempts::checkout((int)$row->id);
                if(($data['type']??'')==='email'){EmailPayments::render($data);exit;}
                $approval='';
                if(!in_array($data['status']??'',['APPROVED','COMPLETED'],true)){
                    foreach($data['links']??[] as $link)if(in_array($link['rel']??'',['approve','payer-action'],true)){
                        $parts=wp_parse_url($link['href']);if(($parts['scheme']??'')==='https' && in_array($parts['host']??'',['www.paypal.com','www.sandbox.paypal.com'],true)){$approval=$link['href'];break;}
                    }
                    if(!$approval)throw new \RuntimeException(__('The PayPal payment link is temporarily unavailable. Please check your order shortly.', 'ozpb'));
                }
                if($approval){wp_redirect($approval,303);exit;}
                self::reconcile((int)$row->id);self::scheduleNotify((int)$row->id);wp_redirect(self::returnUrl($row),303);exit;
            }
        }catch(\Throwable $e){$error=$e->getMessage();Storage::update($row->id,['last_error'=>sanitize_text_field($error)]);}
        $p=json_decode($row->payload,true);$paid=$row->capture_id!=='';
        $automatic=CheckoutPage::shouldForward($row,$error,$_SERVER['REQUEST_METHOD'],sanitize_text_field(wp_unslash($_GET['ozpb_auto']??'')));
        CheckoutPage::start(__('Pay with PayPal', 'ozpb'));
        echo '<p class="meta">'.esc_html__('Order #', 'ozpb').''.esc_html($row->source_order).' · '.esc_html(wp_parse_url(Settings::get('peer'),PHP_URL_HOST)).'</p>';
        if(Settings::get('mode','sandbox')!=='live')echo '<p class="badge">'.esc_html__('Sandbox · Test payment only', 'ozpb').'</p>';
        if($error)echo '<p class="error" role="alert">'.esc_html__('We could not confirm this payment. Please check your order or contact the store before paying again.', 'ozpb').'</p>';
        echo '<ul>';foreach($p['items'] as $line)echo '<li>'.esc_html($line['name'].' × '.$line['quantity'].' — '.Protocol::decimal($line['total']).' '.$p['currency']).'</li>';echo '</ul>';
        foreach(['shipping'=>__('Shipping', 'ozpb'),'fees'=>__('Fees', 'ozpb')] as $group=>$label)foreach($p[$group] as $line)echo '<p class="meta">'.esc_html($label.': '.$line['name'].' — '.Protocol::decimal($line['total']).' '.$p['currency']).'</p>';
        $tax=array_sum(array_column($p['items'],'tax'))+array_sum(array_column($p['shipping'],'tax'))+array_sum(array_column($p['fees'],'tax'));
        echo '<p class="meta">'.esc_html__('Tax: ', 'ozpb').''.esc_html(Protocol::decimal($tax).' '.$p['currency']).'</p><p class="total"><span>'.esc_html__('Total', 'ozpb').'</span><strong>'.esc_html(Protocol::decimal($p['total']).' '.$p['currency']).'</strong></p>';
        if(!$paid && !empty($p['_pdt_verified']))echo '<p class="status">'.esc_html__('Your payment is being verified. Return to your order for the latest status. Please do not pay again.', 'ozpb').'</p>';
        if(!$paid && empty($p['_pdt_verified']) && $row->status==='pending' && (int)$row->token_expires>=time()){
            echo '<p id="ozpb-status" class="status" role="status">'.($automatic?esc_html__('Connecting to PayPal. Please wait…', 'ozpb'):esc_html__('Review your total, then continue to PayPal.', 'ozpb')).'</p><form id="ozpb-forward" method="post" action="'.esc_url(self::paymentUrl($token)).'">';
            wp_nonce_field('ozpb_pay_'.$token);echo '<button type="submit">'.esc_html__('Continue to PayPal', 'ozpb').'</button></form><noscript><p>'.esc_html__('Select Continue to PayPal to complete payment.', 'ozpb').'</p></noscript>';
            CheckoutPage::forward($token,$automatic);
        }
        if(!$paid && (int)$row->token_expires<time())echo '<p class="error">'.esc_html__('This payment link has expired. Return to your order to continue.', 'ozpb').'</p>';
        echo '<p class="support">'.esc_html__('Collected by ', 'ozpb').''.esc_html(get_bloginfo('name')).esc_html__(' via PayPal. Fulfilment and order support: ', 'ozpb').esc_html(wp_parse_url(Settings::get('peer'),PHP_URL_HOST)).''.esc_html__('. You approve payment on PayPal.', 'ozpb').'</p><p class="back"><a href="'.esc_url(self::returnUrl($row)).'">'.esc_html__('Return to your order', 'ozpb').'</a></p>';
        CheckoutPage::end();exit;
    }
}
