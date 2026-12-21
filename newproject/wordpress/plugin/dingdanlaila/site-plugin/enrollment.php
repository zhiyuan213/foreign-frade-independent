<?php
defined('ABSPATH') || exit;

function ddll_https_address($url) {
    if (!is_string($url) || !$url || strlen($url) > 2048 || preg_match('~[\x00-\x20\x7f\\\\?#]~', $url)) {
        return false;
    }
    $parts = parse_url($url);
    return $parts && ($parts['scheme'] ?? '') === 'https' && !empty($parts['host'])
        && !isset($parts['user']) && !isset($parts['pass']);
}

function ddll_site_credentials() {
    if (defined('DDLL_HUB_URL') && defined('DDLL_SITE_ID') && defined('DDLL_SITE_SECRET')
            && ddll_https_address(DDLL_HUB_URL) && DDLL_SITE_ID !== '' && DDLL_SITE_SECRET !== '') {
        return ['site' => DDLL_SITE_ID, 'secret' => DDLL_SITE_SECRET, 'hub' => rtrim(DDLL_HUB_URL, '/')];
    }
    $saved = get_option('ddll_site_credentials');
    if (is_array($saved) && ($saved['address_hash'] ?? '') === ddll_admin_address_hash()
            && is_string($saved['site'] ?? null) && $saved['site'] !== ''
            && is_string($saved['secret'] ?? null) && $saved['secret'] !== '' && ddll_https_address($saved['hub'] ?? null)) {
        return ['site' => $saved['site'], 'secret' => $saved['secret'], 'hub' => $saved['hub']];
    }
    return [];
}

// A hash survives URL search-and-replace operations during a WordPress database clone.
function ddll_admin_address_hash() {
    return hash('sha256', admin_url('', 'https'));
}

function ddll_copied_connection() {
    $saved = get_option('ddll_site_credentials');
    return is_array($saved) && ($saved['address_hash'] ?? '') !== ddll_admin_address_hash();
}

// A lost HTTPS reply can be retried using the same site-specific key.
function ddll_enrollment_secret($token_hash) {
    return hash_hmac('sha256', "ddll-enroll-v1\n" . admin_url('', 'https') . "\n" . $token_hash, wp_salt('auth'));
}

function ddll_enroll_proof() {
    $id = $_POST['id'] ?? null;
    $nonce = $_POST['nonce'] ?? null;
    $auth = $_POST['auth'] ?? null;
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !is_string($id) || !preg_match('/^[a-f0-9]{64}$/D', $id)
            || !is_string($nonce) || !preg_match('/^[a-f0-9]{48}$/D', $nonce) || !is_string($auth)) {
        wp_send_json(['error' => '接入验证失败'], 403);
    }
    $secret = ddll_enrollment_secret($id);
    if (!hash_equals(hash_hmac('sha256', "request\n$id\n$nonce", $secret), $auth)) {
        wp_send_json(['error' => '接入验证失败'], 403);
    }
    wp_send_json(['proof' => hash_hmac('sha256', "response\n$id\n$nonce", $secret)]);
}
add_action('admin_post_ddll_enroll_proof', 'ddll_enroll_proof');
add_action('admin_post_nopriv_ddll_enroll_proof', 'ddll_enroll_proof');

function ddll_enroll_code($code) {
    global $wpdb;
    // Share the outbox worker's lock when replacing a cloned installation.
    $lock = 'ddll_' . md5(DB_NAME . ':' . $wpdb->prefix);
    if ('1' !== (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $lock))) {
        return new WP_Error('ddll_busy', '另一个接入请求正在处理，请稍后再试。');
    }
    try {
        return ddll_redeem_code($code);
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
}

function ddll_redeem_code($code) {
    if (ddll_site_credentials()) {
        return new WP_Error('ddll_connected', '本站已接入通知中心。');
    }
    if (!is_string($code) || !preg_match('/^DDLL1\.([A-Za-z0-9_-]{1,2731})\.([A-Za-z0-9_-]{43})$/D', trim($code), $parts)) {
        return new WP_Error('ddll_code', '接入码格式有误，请完整复制接入码。');
    }
    $hub = base64_decode(strtr($parts[1], '-_', '+/'), true);
    if (!ddll_https_address($hub)) {
        return new WP_Error('ddll_hub', '接入码中的通知中心 HTTPS 地址无效。');
    }
    $hub = rtrim($hub, '/');
    $secret = ddll_enrollment_secret(hash('sha256', $parts[2]));
    $response = wp_safe_remote_post($hub . '/v1/enroll', [
        'headers' => ['Content-Type' => 'application/json'],
        'body' => wp_json_encode(['admin_url' => admin_url('', 'https'), 'token' => $parts[2], 'secret' => $secret, 'callback_version' => 2]),
        'timeout' => 16, 'redirection' => 0, 'sslverify' => true,
    ]);
    if (is_wp_error($response)) {
        return new WP_Error('ddll_connect', '连接通知中心失败，请检查网络并使用同一接入码重试。');
    }
    $data = json_decode(wp_remote_retrieve_body($response), true);
    if (wp_remote_retrieve_response_code($response) !== 200 || ($data['status'] ?? null) !== 'connected'
            || !is_string($data['site'] ?? null) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $data['site'])) {
        return new WP_Error('ddll_rejected', '中心未确认接入。请核对接入码有效期、授权后台地址及中心到本站的 HTTPS 连通性。');
    }
    $credentials = ['site' => $data['site'], 'secret' => $secret, 'hub' => $hub];
    $previous = get_option('ddll_site_credentials');
    $stored = $credentials + ['address_hash' => ddll_admin_address_hash()];
    // A pre-release credential without an address can be recovered on its original
    // installation by retrying the original token (same hub, site and derived secret).
    $original = is_array($previous) && !isset($previous['address_hash'])
        && $previous === $credentials;
    if (is_array($previous) && !$original) {
        global $wpdb;
        $baseline = time() + 1;
        $cursor = ['start' => $baseline, 'end' => 0, 'page' => 1];
        if (false === $wpdb->query("DELETE FROM " . ddll_table())) {
            return new WP_Error('ddll_cleanup', '清理复制的待发送记录失败，请使用同一接入码重试。');
        }
        update_option('ddll_enabled_at', $baseline, false);
        update_option('ddll_scan_cursor', $cursor, false);
        if ((int) get_option('ddll_enabled_at') !== $baseline || get_option('ddll_scan_cursor') !== $cursor) {
            return new WP_Error('ddll_cleanup', '重置本站订单扫描起点失败，请重试。');
        }
        $stored['created_after'] = $baseline;
    }
    $saved = is_array($previous) ? update_option('ddll_site_credentials', $stored, false)
        : add_option('ddll_site_credentials', $stored, '', false);
    if (!$saved && get_option('ddll_site_credentials') !== $stored) {
        return new WP_Error('ddll_save', '本站未能保存连接，请检查已有配置并重试。');
    }
    return true;
}

function ddll_enroll_admin() {
    if (!current_user_can('manage_options')) {
        wp_die('仅站点管理员可以配置接入。', '', ['response' => 403]);
    }
    check_admin_referer('ddll_enroll');
    $code = isset($_POST['code']) && is_string($_POST['code']) ? wp_unslash($_POST['code']) : '';
    $result = ddll_enroll_code($code);
    if (is_wp_error($result)) {
        wp_die(esc_html($result->get_error_message()), '', ['back_link' => true]);
    }
    wp_safe_redirect(admin_url('admin.php?page=ddll'));
    exit;
}
add_action('admin_post_ddll_enroll', 'ddll_enroll_admin');
