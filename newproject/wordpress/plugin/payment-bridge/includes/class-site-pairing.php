<?php
namespace OZPB;
defined('ABSPATH') || exit;

/** Pairing is explicitly opened on B for one configured A, expires after ten minutes. */
final class SitePairing {
    public static function generate(string $peer,string $source,string $mode): string {
        if (!in_array(Settings::role(),['receiver','disabled'],true)) throw new \RuntimeException('仅 B 收款站可生成配对码。');
        $peer=Sites::url($peer);
        if (!preg_match('/^[a-z0-9_-]{1,40}$/D',$source) || !in_array($mode,['sandbox','live'],true) || ($mode==='live' && !Settings::production())) throw new \InvalidArgumentException('来源标识或环境无效。');
        return Storage::locked('site-pairing',static function()use($peer,$source,$mode){
            if(get_option('ozpb_paired_source'))throw new \RuntimeException('本站已配对，不可覆盖连接；历史交易必须继续使用原连接。');
            global $wpdb;
            if((int)$wpdb->get_var('SELECT COUNT(*) FROM '.Storage::table())>0)throw new \RuntimeException('已有收款订单，请在 A 迁移原连接，不要重新配对。');
            if(class_exists('\\OzFly\\Storage') && (int)$wpdb->get_var('SELECT COUNT(*) FROM '.\OzFly\Storage::table())>0)throw new \RuntimeException('已有 FlyPay 订单，不可重新配对。');
            $code=bin2hex(random_bytes(32));$id=bin2hex(random_bytes(12));$secret=bin2hex(random_bytes(32));
            // Encrypt first: a missing encryption runtime must not mutate the connection.
            $sealed=Sites::seal(['secret'=>$secret]);
            $s=get_option('ozpb_settings',[]);$s['role']='receiver';$s['peer']=$peer;$s['source']=$source;$s['mode']=$mode;$s['secret']=$secret;
            update_option('ozpb_settings',$s,false);
            update_option('ozpb_site_pairing',['hash'=>hash('sha256',$code),'expires'=>time()+600,'id'=>$id,'peer'=>$peer,'source'=>$source,'mode'=>$mode,'credentials'=>$sealed],false);
            return $code;
        });
    }
    public static function accept(string $code,array $p): array {
        if(Settings::role()!=='receiver' || !preg_match('/^[a-f0-9]{64}$/D',$code))throw new \InvalidArgumentException('配对码无效或已过期。');
        return Storage::locked('site-pairing',static function()use($code,$p){
            $v=get_option('ozpb_site_pairing',[]);
            if(!$v || $v['expires']<time() || !hash_equals($v['hash'],hash('sha256',$code))
                || ($p['source']??'')!==$v['source'] || ($p['mode']??'')!==$v['mode'] || Sites::url((string)($p['peer']??''))!==$v['peer'])throw new \InvalidArgumentException('配对码无效、已过期或 A 站身份不匹配。');
            $claimed=get_option('ozpb_paired_source');
            if($claimed && $claimed!==$v['id'])throw new \InvalidArgumentException('配对码已使用。');
            // The same A/code can retry a lost response during the original expiry only.
            update_option('ozpb_paired_source',$v['id'],false);
            return ['id'=>$v['id'],'source'=>$v['source'],'mode'=>$v['mode'],'secret'=>Sites::open($v['credentials'])['secret']];
        });
    }
    public static function exchange(string $url,string $code,array $data): array {
        $response=wp_remote_post(Sites::url($url).'/wp-json/ozpb/v1/node/pair',[
            'timeout'=>15,'redirection'=>0,'sslverify'=>true,'reject_unsafe_urls'=>Settings::production(),
            'headers'=>['Content-Type'=>'application/json','X-OZPB-Pairing'=>$code],'body'=>wp_json_encode($data)]);
        if(is_wp_error($response))throw new \RuntimeException('配对响应未收到，可在配对码有效期内用相同信息重试。');
        $data=json_decode(wp_remote_retrieve_body($response),true);
        if(wp_remote_retrieve_response_code($response)!==200 || !is_array($data))throw new \RuntimeException('配对失败，请检查 B 站配对码、A 站地址和来源标识。');
        return $data;
    }
    public static function capabilities(): array {
        if(Settings::role()!=='receiver')throw new \RuntimeException('仅 B 站提供收款能力。');
        $methods=[];$mode=Settings::get('mode','sandbox');
        if(Accounts::ready()) {
            foreach(Accounts::all() as $a){
                if(!$a->enabled || !$a->verified || $a->mode!==$mode || (int)$a->cooldown_until>time() || (int)$a->probe_until>time())continue;
                if(get_option('ozpb_failover_enabled','yes')!=='yes' && $a->id!==get_option('ozpb_primary_account','legacy'))continue;
                Accounts::context($a->id,(int)$a->version); // Also ensure stored credentials can be decrypted.
                $methods[]='ozpb';break;
            }
        } elseif(Settings::get('client_id') && Settings::get('client_secret') && Settings::get('merchant_id')) $methods[]='ozpb';
        if(class_exists('\\OzFly\\Receiver') && function_exists('WC')) {
            $gateways=WC()->payment_gateways()->payment_gateways();
            if(isset($gateways['camelpay_mastercard']) && $gateways['camelpay_mastercard']->enabled==='yes')$methods[]='oz_flypay';
        }
        $products=[];
        foreach(Settings::get('mappings',[]) as $key=>$id){
            $p=wc_get_product($id);
            if(!$p || !$p->is_type(['simple','variation']) || $p->get_status()!=='publish')continue;
            if($p->is_type('variation')){$parent=wc_get_product($p->get_parent_id());if(!$parent || $parent->get_status()!=='publish')continue;}
            $products[]=(string)$key;
        }
        return ['protocol'=>1,'source'=>Settings::get('source'),'mode'=>$mode,'methods'=>$methods,'currencies'=>Protocol::CURRENCIES,'products'=>$products];
    }
    public static function routes(): void {
        if(Settings::role()!=='receiver')return;
        Transport::route('/node/pair','POST',static function($r){
            if(strlen($r->get_body())>4096)throw new \InvalidArgumentException('配对请求过大。');
            return self::accept((string)$r->get_header('x-ozpb-pairing'),(array)$r->get_json_params());
        },false);
        Transport::route('/node/capabilities','GET',static fn()=>self::capabilities());
    }
}
