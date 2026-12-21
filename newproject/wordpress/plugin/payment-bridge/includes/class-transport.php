<?php
namespace OZPB;
defined('ABSPATH') || exit;

final class Transport {
    private static ?array $connection = null;
    private static ?\WeakMap $authenticated = null;
    public static function connection(): ?array { return self::$connection; }
    public static function using(?array $connection, callable $fn) {
        $previous=self::$connection; self::$connection=$connection;
        try { return $fn(); } finally { self::$connection=$previous; }
    }
    public static function auth(\WP_REST_Request $request) {
        if (!Settings::ready()) return new \WP_Error('ozpb_disabled','跨站支付未配置。',['status'=>503]);
        $path=substr($request->get_route(),strlen('/ozpb/v1'));
        $time=(int)$request->get_header('x-ozpb-time');$nonce=(string)$request->get_header('x-ozpb-nonce');
        if (strlen($request->get_body())>131072) return new \WP_Error('ozpb_auth','请求过大。',['status'=>401]);
        $matched=null;$valid=false;
        try { $candidates=Sites::active()?array_map(static fn($id)=>Sites::connection((string)$id),array_keys(Sites::all())):[null]; }
        catch(\Throwable $e){return new \WP_Error('ozpb_configuration','收款站凭证不可用，请恢复配置。',['status'=>503]);}
        foreach($candidates as $candidate) {
            $secret=$candidate['secret']??Settings::get('secret');
            if(Protocol::verify($request->get_method(),$path,$request->get_body(),$time,$nonce,(string)$request->get_header('x-ozpb-signature'),$secret,time())){$matched=$candidate;$valid=true;break;}
        }
        if(!$valid)return new \WP_Error('ozpb_auth','签名无效或已过期。',['status'=>401]);
        if (!Storage::claimNonce($nonce)) return new \WP_Error('ozpb_replay','重复请求。',['status'=>409]);
        self::$authenticated ??= new \WeakMap(); self::$authenticated[$request]=$matched;
        return true;
    }
    public static function request(string $method,string $path,?array $data=null,string $originIp='',int $timeout=20): array {
        if (!Settings::ready()) throw new \RuntimeException('跨站支付未配置。');
        $body=$data===null?'':wp_json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        $time=time();$nonce=bin2hex(random_bytes(16));
        $url=Settings::peer($path);
        if (Settings::production() && wp_parse_url($url,PHP_URL_SCHEME)!=='https') throw new \RuntimeException('生产接口必须使用 HTTPS。');
        $resolved=false;$resolve=null;
        if($originIp!=='') {
            if(!in_array($path,['/catalog','/catalog/resolve'],true) || !filter_var($originIp,FILTER_VALIDATE_IP))throw new \InvalidArgumentException('商品接口源站 IP 无效。');
            if(!function_exists('curl_init'))throw new \RuntimeException('后台直连商品接口需要 PHP cURL 扩展。');
            $resolve=static function($handle,$args,$requestUrl)use($url,$originIp,&$resolved){
                if($requestUrl!==$url)return;
                $host=wp_parse_url($url,PHP_URL_HOST);$port=wp_parse_url($url,PHP_URL_PORT)?:((wp_parse_url($url,PHP_URL_SCHEME)==='https')?443:80);
                $ip=str_contains($originIp,':')?'['.$originIp.']':$originIp;
                if(!curl_setopt($handle,CURLOPT_RESOLVE,[$host.':'.$port.':'.$ip]))throw new \RuntimeException('无法设置商品接口源站连接。');
                $resolved=true;
            };
            add_action('http_api_curl',$resolve,10,3);
        }
        try {$response=wp_remote_request($url,['method'=>$method,'timeout'=>$timeout,'redirection'=>0,'sslverify'=>true,
            'reject_unsafe_urls'=>Settings::production(),'headers'=>['Content-Type'=>'application/json','X-OZPB-Time'=>(string)$time,'X-OZPB-Nonce'=>$nonce,
                'X-OZPB-Signature'=>Protocol::sign($method,$path,$body,$time,$nonce,Settings::get('secret'))],'body'=>$body]);}finally{if($resolve)remove_action('http_api_curl',$resolve,10);}
        if($originIp!=='' && !$resolved)throw new \RuntimeException('商品接口未使用支持源站连接的 cURL 传输，请检查服务器配置。');
        if (is_wp_error($response)) throw new \RuntimeException('对端暂时不可达，请稍后重试。');
        $result=json_decode(wp_remote_retrieve_body($response),true);
        if (wp_remote_retrieve_response_code($response)<200 || wp_remote_retrieve_response_code($response)>=300 || !is_array($result)) throw new \RuntimeException('对端请求失败：'.sanitize_text_field($result['message']??'响应异常'));
        return $result;
    }
    public static function route(string $path,string $method,callable $fn,bool $signed=true): void {
        register_rest_route('ozpb/v1',$path,['methods'=>$method,'permission_callback'=>$signed?[self::class,'auth']:'__return_true',
            'callback'=>static function($request) use($fn,$signed) {
                try { $context=$signed && self::$authenticated ? (self::$authenticated[$request] ?? null) : null; $response=rest_ensure_response(self::using($context,static fn()=>$fn($request)));$response->header('Cache-Control','no-store, private');return $response; }
                catch(\Throwable $e) { return new \WP_Error('ozpb_error',$e->getMessage(),['status'=>$e instanceof \InvalidArgumentException?400:503]); }
            }]);
    }
}
