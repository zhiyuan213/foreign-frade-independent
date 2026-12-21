<?php
/** Plugin Name: 订单发件邮箱管理 */
namespace OzStore\Senders;
defined('ABSPATH') || exit;

function connections() {
    $list = [];
    foreach (fluentMailGetSettings()['connections'] ?? [] as $key => $entry) {
        $config = $entry['provider_settings'];
        if (in_array($config['provider'], ['gmail', 'outlook'], true) && is_email($config['sender_email']) && !empty($config['refresh_token'])) {
            $list[$key] = $config;
        }
    }
    return $list;
}

function sender() {
    return fluentMailDefaultConnection()['sender_email'] ?? '';
}

add_action('admin_menu', static function () {
    if (function_exists('fluentMailGetSettings')) {
        add_submenu_page('woocommerce', '发件邮箱管理', '发件邮箱管理', 'manage_options', 'oz-mail-senders', __NAMESPACE__ . '\\page');
    }
});

function page() {
    if (!current_user_can('manage_options')) return;
    $current = sender();
    echo '<div class="wrap"><h1>发件邮箱管理</h1><p>当前默认发件邮箱：<strong>'.esc_html($current).'</strong></p>';
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="oz_select_sender">';
    wp_nonce_field('oz_select_sender');
    echo '<label for="oz-sender">切换发件邮箱</label> <select id="oz-sender" name="connection" required>';
    foreach (connections() as $key => $config) {
        $provider = $config['provider'] === 'gmail' ? 'Gmail' : 'Outlook';
        printf('<option value="%s" %s>%s</option>', esc_attr($key), selected($current, $config['sender_email'], false), esc_html($provider.' · '.$config['sender_email']));
    }
    echo '</select> ';
    submit_button('使用此邮箱', 'primary', 'submit', false);
    echo '</form><p><a href="'.esc_url(admin_url('options-general.php?page=fluent-mail#/connections')).'">添加或授权 Gmail / Outlook 邮箱</a></p></div>';
}

add_action('admin_post_oz_select_sender', static function () {
    if (!current_user_can('manage_options')) wp_die('无权限');
    check_admin_referer('oz_select_sender');
    $key = sanitize_key(wp_unslash($_POST['connection'] ?? ''));
    $config = connections()[$key] ?? null;
    if (!$config) wp_die('请先在 FluentSMTP 添加并授权该邮箱。');
    $health = (new \FluentMail\App\Services\ConnectionHealth())->checkConnection($config);
    if ($health['status'] !== 'healthy') wp_die('邮箱授权验证失败，请在 FluentSMTP 重新授权后再试。');
    // Read after the OAuth probe, which may have renewed encrypted tokens.
    $settings = get_option('fluentmail-settings');
    if (empty($settings['connections'][$key])) wp_die('邮箱配置已更新，请刷新后重试。');
    $settings['misc']['default_connection'] = $key;
    update_option('fluentmail-settings', $settings);
    wp_safe_redirect(admin_url('admin.php?page=oz-mail-senders'));
    exit;
});

add_filter('woocommerce_email_from_address', static function ($address) {
    if (function_exists('fluentMailDefaultConnection') && sender()) return sender();
    return $address;
}, 99);
