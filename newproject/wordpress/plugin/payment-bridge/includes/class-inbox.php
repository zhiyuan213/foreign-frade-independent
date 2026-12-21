<?php
namespace OZPB;
defined('ABSPATH') || exit;

/** A verified webhook is acknowledged only after durable, account-scoped storage. */
final class Inbox {
    public static function enqueue(array $event,AccountContext $account): void {
        global $wpdb;$id=$event['id']??'';
        if(!is_string($id)||!preg_match('/^[A-Za-z0-9_-]{1,100}$/D',$id))throw new \InvalidArgumentException('Webhook 无效。');
        $result=$wpdb->query($wpdb->prepare('INSERT IGNORE INTO '.Accounts::table('inbox')." (event_id,account_id,account_version,mode,payload,status,next_attempt,attempts,last_error,created) VALUES (%s,%s,%d,%s,%s,'pending',0,0,'',%d)",$id,$account->id,$account->version,$account->mode,wp_json_encode($event),time()));
        if($result===false)throw new \RuntimeException('Webhook 尚未持久保存，请重试。');
    }
    public static function tick(): void {
        if(!Accounts::ready())return;
        global $wpdb;$table=Accounts::table('inbox');
        $events=$wpdb->get_results($wpdb->prepare("SELECT * FROM $table WHERE status='pending' AND next_attempt<=%d ORDER BY next_attempt,created LIMIT 20",time()));
        foreach($events as $event){
            $where=['event_id'=>$event->event_id,'account_id'=>$event->account_id,'account_version'=>$event->account_version,'mode'=>$event->mode];
            try{Storage::locked('event-'.hash('sha256',wp_json_encode($where)),static function()use($event,$where,$table,$wpdb){
                $current=$wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE event_id=%s AND account_id=%s AND account_version=%d AND mode=%s",$event->event_id,$event->account_id,$event->account_version,$event->mode));
                if(!$current || $current->status!=='pending')return;
                $account=Accounts::context($event->account_id,(int)$event->account_version);
                if($account->mode!==$event->mode)throw new \RuntimeException('Webhook 环境不匹配。');
                $payload=json_decode($current->payload,true);
                if(($payload['event_type']??'')==='OZPB.EMAIL.IPN')EmailPayments::process($payload['resource'],$account);
                else Receiver::processWebhook($payload,$account);
                if($wpdb->update($table,['status'=>'done','last_error'=>''],$where)===false)throw new \RuntimeException('Webhook 处理结果保存失败。');
            });}catch(\Throwable $e){
                $attempts=(int)$event->attempts+1;$wpdb->update($table,['attempts'=>$attempts,'last_error'=>sanitize_text_field($e->getMessage()),'next_attempt'=>time()+min(21600,30*2**min($attempts,9))],$where);
                if($attempts===8)wc_get_logger()->warning('账户 '.$event->account_id.' 回调 '.$event->event_id.' 持续未处理，请核对。',['source'=>'ozpb']);
            }
        }
    }
}
