<?php
namespace OZPB;
defined('ABSPATH') || exit;

/** Receiver owns account state; source never persists returned credentials. */
final class AccountManagement {
    private static function receiver(): void {
        if(Settings::role()!=='receiver')throw new \RuntimeException('仅 B 站提供账户管理接口。');
    }
    public static function routes(): void {
        Transport::route('/accounts','GET',static function(){return self::snapshot();});
        Transport::route('/accounts','POST',static function($r){try{self::mutate($r->get_json_params()?:[]);}catch(\Throwable $e){throw new \RuntimeException('账户操作失败，请检查输入及 B 站配置。');}return ['ok'=>true];});
    }
    public static function snapshot(): array {
        self::receiver();
        $out=['ready'=>Accounts::ready(),'primary'=>get_option('ozpb_primary_account','legacy'),'failover'=>get_option('ozpb_failover_enabled','yes'),'ipn_url'=>rest_url('ozpb/v1/paypal/ipn'),'webhook_base'=>rest_url('ozpb/v1/paypal/webhook/'),'accounts'=>[]];
        if(!$out['ready'])return $out;
        foreach(Accounts::all() as $a){
            $c=Accounts::context($a->id,(int)$a->version);
            $row=[];
            foreach(['id','name','type','payment_verified','mode','merchant_id','version','priority','weight','enabled','verified','generation','cooldown_until'] as $field)$row[$field]=$a->$field??($field==='weight'?1:0);
            $row['email']=$c->email;$row['client_id']=$c->clientId;$row['webhook_id']=$c->webhookId;$row['pdt_configured']=$c->pdtToken!=='';
            // Provider diagnostics may include credential material: never serialize them.
            $row['last_error']=empty($a->last_error)?'':'连接异常，请检查账户配置。';
            $out['accounts'][]=$row;
        }
        return $out;
    }
    public static function mutate(array $input): void {
        self::receiver();
        $id=sanitize_key($input['id']??'');$operation=$input['operation']??'';
        if(!in_array($operation,['migrate','save','check','disable','enable','resume','delete','routing','retry_ipn'],true))throw new \InvalidArgumentException('操作无效。');
        if($operation==='migrate'){Accounts::migrateLegacy();return;}
        Accounts::requireReady();
        switch($operation){
            case 'save': Accounts::save(array_intersect_key($input,array_flip(['id','name','type','email','pdt_token','mode','merchant_id','client_id','client_secret','webhook_id','priority','weight'])));break;
            case 'check': $a=Accounts::row($id);if(!$a)throw new \InvalidArgumentException('账户不存在。');Accounts::check(Accounts::context($id,(int)$a->version));break;
            case 'retry_ipn':
                $a=Accounts::row($id);if(!$a || $a->type!=='email')throw new \InvalidArgumentException('请选择邮箱账号。');
                global $wpdb;if($wpdb->update(Accounts::table('inbox'),['next_attempt'=>0],['account_id'=>$id,'status'=>'pending'])===false)throw new \RuntimeException('IPN 重试保存失败。');Inbox::tick();break;
            case 'disable': Accounts::setEnabled($id,false);break;
            case 'enable':case 'resume': Accounts::resume($id,(int)($input['generation']??-1));break;
            case 'delete': Accounts::delete($id);break;
            case 'routing': if(!Accounts::row($id))throw new \InvalidArgumentException('请选择有效的默认账户。');update_option('ozpb_primary_account',$id,false);update_option('ozpb_failover_enabled',isset($input['failover'])?'yes':'no',false);break;
        }
    }
    public static function read(): array {
        if(Settings::role()!=='source')return self::snapshot();
        $connection=Sites::selected(sanitize_key($_GET['site_id']??''));
        return Transport::using($connection,static fn()=>Transport::request('GET','/accounts',null,'',90));
    }
    public static function write(array $input): void {
        if(Settings::role()==='source'){
            $connection=Sites::selected(sanitize_key($input['site_id']??''));
            unset($input['_wpnonce'],$input['action'],$input['site_id']);
            Transport::using($connection,static fn()=>Transport::request('POST','/accounts',$input,'',90));return;
        }
        self::mutate($input);
    }
}
