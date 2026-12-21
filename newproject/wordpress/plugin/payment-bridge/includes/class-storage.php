<?php
namespace OZPB;
defined('ABSPATH') || exit;

final class Storage {
    private static array $held = [];
    public static function table(): string { global $wpdb; return $wpdb->prefix . 'ozpb_payments'; }
    public static function install(): void {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table(); $collate = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE $table (
 id bigint unsigned NOT NULL AUTO_INCREMENT,
 origin varchar(40) NOT NULL,
 source_order bigint unsigned NOT NULL,
 wc_order bigint unsigned NOT NULL DEFAULT 0,
 payload longtext NOT NULL,
 fingerprint varchar(64) NOT NULL,
 token varchar(64) NOT NULL,
 pp_started bigint unsigned NOT NULL DEFAULT 0,
 token_expires bigint unsigned NOT NULL DEFAULT 0,
 account_id varchar(40) NOT NULL DEFAULT '',
 account_version int unsigned NOT NULL DEFAULT 0,
 active_attempt_id bigint unsigned NOT NULL DEFAULT 0,
 email_invoice varchar(100) DEFAULT NULL,
 email_custom varchar(64) DEFAULT NULL,
 paypal_id varchar(64) NOT NULL DEFAULT '',
 capture_state varchar(24) NOT NULL DEFAULT '',
 wc_state varchar(20) NOT NULL DEFAULT 'none',
 capture_id varchar(64) NOT NULL DEFAULT '',
 status varchar(20) NOT NULL DEFAULT 'pending',
 refunded bigint unsigned NOT NULL DEFAULT 0,
 sync_state varchar(20) NOT NULL DEFAULT 'none',
 attempts int unsigned NOT NULL DEFAULT 0,
 next_attempt bigint unsigned NOT NULL DEFAULT 0,
 last_error text NOT NULL,
 created bigint unsigned NOT NULL,
 PRIMARY KEY  (id),
 UNIQUE KEY source_order (origin,source_order),
 UNIQUE KEY token (token),
 UNIQUE KEY email_invoice (email_invoice),
 UNIQUE KEY email_custom (email_custom),
 KEY paypal_id (paypal_id),
 KEY sync_due (sync_state,next_attempt)
) $collate;");
        $nonces = $wpdb->prefix . 'ozpb_nonces';
        dbDelta("CREATE TABLE $nonces (
 nonce varchar(64) NOT NULL,
 expires bigint unsigned NOT NULL,
 PRIMARY KEY  (nonce),
 KEY expires (expires)
) $collate;");
        $refunds = $wpdb->prefix . 'ozpb_refunds';
        dbDelta("CREATE TABLE $refunds (
 request_id varchar(64) NOT NULL,
 bridge_id bigint unsigned NOT NULL,
 paypal_id varchar(64) DEFAULT NULL,
 amount bigint unsigned NOT NULL,
 status varchar(20) NOT NULL DEFAULT 'requested',
 next_attempt bigint unsigned NOT NULL DEFAULT 0,
 created bigint unsigned NOT NULL,
 PRIMARY KEY  (request_id),
 UNIQUE KEY paypal_id (paypal_id),
 KEY bridge_id (bridge_id)
) $collate;");
        $inbox=$wpdb->prefix.'ozpb_inbox';
        $exists=$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($inbox)));
        $primary=$exists?$wpdb->get_results("SHOW INDEX FROM $inbox WHERE Key_name='PRIMARY'"):[];
        $inboxPrimary=count($primary)===1?'event_id':'account_id,account_version,mode,event_id';
        dbDelta("CREATE TABLE $inbox (
 event_id varchar(100) NOT NULL,
 account_id varchar(40) NOT NULL DEFAULT '',
 account_version int unsigned NOT NULL DEFAULT 0,
 mode varchar(12) NOT NULL DEFAULT '',
 payload longtext NOT NULL,
 status varchar(20) NOT NULL DEFAULT 'pending',
 next_attempt bigint unsigned NOT NULL DEFAULT 0,
 attempts int unsigned NOT NULL DEFAULT 0,
 last_error text NOT NULL,
 created bigint unsigned NOT NULL,
 PRIMARY KEY  ($inboxPrimary),
 KEY due (status,next_attempt)
) $collate;");
        $primary=$wpdb->get_results("SHOW INDEX FROM $inbox WHERE Key_name='PRIMARY'");
        if(count($primary)!==4 && $wpdb->query("ALTER TABLE $inbox DROP PRIMARY KEY, ADD PRIMARY KEY (account_id,account_version,mode,event_id)")===false)throw new \RuntimeException('Webhook 索引迁移失败。');
        $accounts=$wpdb->prefix.'ozpb_accounts';
        dbDelta("CREATE TABLE $accounts (
 id varchar(40) NOT NULL,
 name varchar(120) NOT NULL,
 mode varchar(12) NOT NULL,
 merchant_id varchar(80) NOT NULL,
 type varchar(12) NOT NULL DEFAULT 'api',
 payment_verified bigint unsigned NOT NULL DEFAULT 0,
 version int unsigned NOT NULL,
 priority int unsigned NOT NULL DEFAULT 10,
 weight int unsigned NOT NULL DEFAULT 1,
 enabled tinyint NOT NULL DEFAULT 0,
 verified tinyint NOT NULL DEFAULT 0,
 generation int unsigned NOT NULL DEFAULT 0,
 failures int unsigned NOT NULL DEFAULT 0,
 failure_start bigint unsigned NOT NULL DEFAULT 0,
 cooldown_until bigint unsigned NOT NULL DEFAULT 0,
 probe_until bigint unsigned NOT NULL DEFAULT 0,
 last_error text NOT NULL,
 PRIMARY KEY  (id)
) $collate;");
        $versions=$wpdb->prefix.'ozpb_account_versions';
        dbDelta("CREATE TABLE $versions (
 account_id varchar(40) NOT NULL,
 version int unsigned NOT NULL,
 credentials longtext NOT NULL,
 check_key varchar(64) NOT NULL DEFAULT '',
 check_started bigint unsigned NOT NULL DEFAULT 0,
 check_body longtext NOT NULL,
 check_order varchar(64) NOT NULL DEFAULT '',
 verified tinyint NOT NULL DEFAULT 0,
 created bigint unsigned NOT NULL,
 PRIMARY KEY  (account_id,version)
) $collate;");
        $attempts=$wpdb->prefix.'ozpb_attempts';
        dbDelta("CREATE TABLE $attempts (
 id bigint unsigned NOT NULL AUTO_INCREMENT,
 bridge_id bigint unsigned NOT NULL,
 account_id varchar(40) NOT NULL,
 account_version int unsigned NOT NULL,
 generation int unsigned NOT NULL DEFAULT 0,
 request_key varchar(120) NOT NULL,
 request_body longtext NOT NULL,
 state varchar(24) NOT NULL DEFAULT 'prepared',
 started bigint unsigned NOT NULL DEFAULT 0,
 next_attempt bigint unsigned NOT NULL DEFAULT 0,
 paypal_id varchar(64) NOT NULL DEFAULT '',
 response longtext NOT NULL,
 last_error text NOT NULL,
 PRIMARY KEY  (id),
 KEY bridge_id (bridge_id),
 KEY due (state,next_attempt)
) $collate;");
        $events=$wpdb->prefix.'ozpb_account_events';
        dbDelta("CREATE TABLE $events (
 id varchar(64) NOT NULL,
 created bigint unsigned NOT NULL,
 PRIMARY KEY  (id),
 KEY created (created)
) $collate;");
        $emailTxns=$wpdb->prefix.'ozpb_email_txns';
        dbDelta("CREATE TABLE $emailTxns (
 mode varchar(12) NOT NULL,
 txn_id varchar(64) NOT NULL,
 bridge_id bigint unsigned NOT NULL,
 kind varchar(12) NOT NULL,
 amount bigint unsigned NOT NULL,
 PRIMARY KEY  (mode,txn_id),
 KEY bridge_id (bridge_id)
) $collate;");
        update_option('ozpb_db_version', '9', false);
    }
    public static function get(int $id): ?object { global $wpdb; return $wpdb->get_row($wpdb->prepare('SELECT * FROM '.self::table().' WHERE id=%d', $id)); }
    public static function find(string $origin, int $id): ?object { global $wpdb; return $wpdb->get_row($wpdb->prepare('SELECT * FROM '.self::table().' WHERE origin=%s AND source_order=%d', $origin, $id)); }
    public static function byPayPal(string $id,AccountContext $account): ?object { global $wpdb; return $wpdb->get_row($wpdb->prepare('SELECT * FROM '.self::table().' WHERE paypal_id=%s AND account_id=%s', $id,$account->id)); }
    public static function byToken(string $token): ?object { global $wpdb; return $wpdb->get_row($wpdb->prepare('SELECT * FROM '.self::table().' WHERE token=%s', $token)); }
    public static function insert(array $data): object {
        global $wpdb;
        if (!$wpdb->insert(self::table(), $data)) throw new \RuntimeException('支付记录保存失败。');
        return self::get((int) $wpdb->insert_id);
    }
    public static function update(int $id, array $data): void {
        global $wpdb;
        if ($wpdb->update(self::table(), $data, ['id'=>$id]) === false) throw new \RuntimeException('支付记录更新失败。');
    }
    public static function locked(string $resource, callable $fn) {
        global $wpdb;
        $name = 'ozpb_' . hash('sha224', $wpdb->prefix . $resource);
        if (isset(self::$held[$name]) || (int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $name)) !== 1) throw new \RuntimeException('该支付正在处理，请稍后重试。');
        self::$held[$name] = true;
        try { return $fn(); } finally { unset(self::$held[$name]); $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name)); }
    }
    public static function claimNonce(string $nonce): bool {
        global $wpdb;
        return $wpdb->query($wpdb->prepare('INSERT IGNORE INTO '.$wpdb->prefix.'ozpb_nonces (nonce,expires) VALUES (%s,%d)', hash('sha256', $nonce), time()+600)) === 1;
    }
    public static function maintain(): void {
        global $wpdb;
        $wpdb->query($wpdb->prepare('DELETE FROM '.$wpdb->prefix.'ozpb_nonces WHERE expires < %d', time()));
    }
}
