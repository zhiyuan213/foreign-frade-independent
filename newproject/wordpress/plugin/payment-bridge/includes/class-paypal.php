<?php
namespace OZPB;
defined('ABSPATH') || exit;

final class PayPal {
    public static function assertContext(object $row): void { if(Accounts::forPayment($row)->type!=='api')throw new \RuntimeException('邮箱收款请前往 PayPal 退款，系统通过 IPN 同步。'); }
    // Preserve the original namespace across domain migrations for evidence and idempotency.
    public static function reference(object $row): string { return 'ozpb-'.substr(hash('sha256',(string)get_option('ozpb_reference_origin',home_url())),0,12).'-'.$row->id; }
    private static function base(AccountContext $account): string {
        if($account->mode==='live' && !Settings::production())throw new \RuntimeException('测试环境禁止 PayPal Live。');
        return $account->mode==='live'?'https://api-m.paypal.com':'https://api-m.sandbox.paypal.com';
    }
    private static function token(AccountContext $account): string {
        $base=self::base($account);$key='ozpb_pp_'.substr(hash('sha256',$base.$account->clientId.$account->clientSecret),0,32);
        $token=get_transient($key);if($token)return $token;
        $response=wp_remote_post($base.'/v1/oauth2/token',['timeout'=>20,'redirection'=>0,'headers'=>['Authorization'=>'Basic '.base64_encode($account->clientId.':'.$account->clientSecret)],'body'=>['grant_type'=>'client_credentials']]);
        if(is_wp_error($response))throw new PayPalError('transient','auth');
        $body=json_decode(wp_remote_retrieve_body($response),true);$code=wp_remote_retrieve_response_code($response);
        if($code!==200 || empty($body['access_token']))throw PayPalError::response('auth',$code,is_array($body)?$body:[]);
        set_transient($key,$body['access_token'],max(1,min(3000,(int)($body['expires_in']??300)-60)));return $body['access_token'];
    }
    public static function authenticate(AccountContext $account): void {self::token($account);}
    public static function api(AccountContext $account,string $method,string $path,?array $body=null,string $key=''): array {
        if($account->type!=='api')throw new \RuntimeException('邮箱账户不支持 REST API。');
        $before=Accounts::row($account->id);
        try{return self::request($account,$method,$path,$body,$key);}
        catch(PayPalError $e){
            // Creation is counted by its durable attempt; old App failures cannot disable a replacement App.
            if($before && (int)$before->version===$account->version && str_starts_with($path,'/v2/') && $path!=='/v2/checkout/orders')Accounts::recordResult($account->id,$key?:bin2hex(random_bytes(16)),$e,time(),(int)$before->generation);
            throw $e;
        }
    }
    private static function request(AccountContext $account,string $method,string $path,?array $body,string $key): array {
        $headers=['Authorization'=>'Bearer '.self::token($account),'Content-Type'=>'application/json','Prefer'=>'return=representation'];
        if($key)$headers['PayPal-Request-Id']=substr(hash('sha256',$key),0,38);
        $response=wp_remote_request(self::base($account).$path,['method'=>$method,'timeout'=>25,'redirection'=>0,'headers'=>$headers,'body'=>$body===null?'':wp_json_encode($body===[]?(object)[]:$body,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
        if(is_wp_error($response))throw new PayPalError('transient','api');
        $result=json_decode(wp_remote_retrieve_body($response),true);$code=wp_remote_retrieve_response_code($response);
        if($code<200 || $code>=300 || !is_array($result)) {
            $retry=wp_remote_retrieve_header($response,'retry-after');$delay=is_numeric($retry)?(int)$retry:max(0,(int)strtotime((string)$retry)-time());
            throw PayPalError::response('api',$code,is_array($result)?$result:[],$delay);
        }
        return $result;
    }
    public static function buildCreate(object $row,AccountContext $account): array {
        $p=json_decode($row->payload,true);
        $unit=Protocol::purchaseUnit($p,self::reference($row),$account->merchantId);
        $address=$p['shipping_address'];
        if (!empty($address['address_1']) && !empty($address['country']) && !empty($address['city'])) {
            $unit['shipping']=['name'=>['full_name'=>trim(($address['first_name']??'').' '.($address['last_name']??''))],
                'address'=>array_filter(['address_line_1'=>$address['address_1'],'address_line_2'=>$address['address_2']??'',
                    'admin_area_2'=>$address['city'],'admin_area_1'=>$address['state']??'','postal_code'=>$address['postcode']??'','country_code'=>$address['country']])];
        }
        $base=add_query_arg(PaymentSignature::payArgs((string)$row->token),home_url('/'));
        return ['intent'=>'CAPTURE','purchase_units'=>[$unit],
            'payment_source'=>['paypal'=>['experience_context'=>['user_action'=>'PAY_NOW','shipping_preference'=>isset($unit['shipping'])?'SET_PROVIDED_ADDRESS':'NO_SHIPPING',
                'return_url'=>add_query_arg('ozpb_action','return',$base),'cancel_url'=>add_query_arg('ozpb_action','cancel',$base)]]]];
    }
    public static function create(object $row,AccountContext $account,array $body,string $key): array {
        return self::api($account,'POST','/v2/checkout/orders',$body,$key);
    }
    public static function get(object $row): array { self::assertContext($row);return self::api(Accounts::forPayment($row),'GET','/v2/checkout/orders/'.rawurlencode($row->paypal_id)); }
    public static function capture(object $row): array { self::assertContext($row);return self::api(Accounts::forPayment($row),'POST','/v2/checkout/orders/'.rawurlencode($row->paypal_id).'/capture',[],self::reference($row).'-capture'); }
    public static function evidence(object $row,array $data): array {
        self::assertContext($row);$p=json_decode($row->payload,true);$units=$data['purchase_units']??[];
        if (count($units)!==1 || ($row->paypal_id && ($data['id']??'')!==$row->paypal_id)) throw new \RuntimeException('PayPal 订单关联不一致。');
        $unit=$units[0];
        if (($unit['custom_id']??'')!==self::reference($row) || ($unit['payee']['merchant_id']??'')!==Accounts::forPayment($row)->merchantId) throw new \RuntimeException('PayPal 收款主体或交易关联不一致。');
        $captures=$unit['payments']['captures']??[];
        if(count($captures)!==1) throw new \RuntimeException('尚未取得唯一的完整扣款凭证。');
        $capture=$captures[0];
        // REFUNDED/PARTIALLY_REFUNDED still prove the original successful capture; refunds sync separately.
        if (!in_array($capture['status']??'',['COMPLETED','PARTIALLY_REFUNDED','REFUNDED'],true) || empty($capture['id']) ||
            ($capture['amount']['currency_code']??'')!==$p['currency'] || Protocol::minor($capture['amount']['value']??'')!==$p['total']) throw new \RuntimeException('PayPal 尚未确认足额收款。');
        return $capture;
    }
    public static function verifyWebhook(\WP_REST_Request $request,AccountContext $account): array {
        $event=$request->get_json_params();
        if (!is_array($event) || empty($event['id']) || strlen($request->get_body())>262144) throw new \InvalidArgumentException('Webhook 无效。');
        $data=['webhook_id'=>$account->webhookId,'webhook_event'=>$event];
        foreach(['auth_algo'=>'paypal-auth-algo','cert_url'=>'paypal-cert-url','transmission_id'=>'paypal-transmission-id','transmission_sig'=>'paypal-transmission-sig','transmission_time'=>'paypal-transmission-time'] as $key=>$header) {
            $data[$key]=$request->get_header($header);if(!$data[$key])throw new \InvalidArgumentException('Webhook 缺少签名。');
        }
        $cert=wp_parse_url($data['cert_url']);
        if (($cert['scheme']??'')!=='https' || !preg_match('/(^|\.)paypal\.com$/D',$cert['host']??'')) throw new \InvalidArgumentException('Webhook 证书地址无效。');
        $response=self::api($account,'POST','/v1/notifications/verify-webhook-signature',$data);
        if (($response['verification_status']??'')!=='SUCCESS') throw new \InvalidArgumentException('Webhook 验签失败。');
        return $event;
    }
}
