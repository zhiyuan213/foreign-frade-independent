<?php
namespace OZAB;

defined('ABSPATH') || exit;

final class Settings {
    public static function get(string $key, $default = ''): string {
        $v = get_option('ozab_settings', [])[$key] ?? $default;
        return is_string($v) ? $v : (string) $default;
    }

    public static function ready(): bool {
        if (self::get('enabled') !== 'yes') {
            return false;
        }
        $secret = self::get('secret');
        $site = self::get('site_id');
        $peer = self::get('peer');
        $parts = wp_parse_url($peer);
        if (strlen($secret) < 32 || !preg_match('/^[a-z0-9_-]{1,40}$/D', $site) || empty($parts['host'])) {
            return false;
        }
        $scheme = $parts['scheme'] ?? '';
        if (!in_array($scheme, wp_get_environment_type() === 'production' ? ['https'] : ['http', 'https'], true)) {
            return false;
        }
        return !isset($parts['user'], $parts['pass'], $parts['query'], $parts['fragment']);
    }

    public static function peer(string $path): string {
        return rtrim(self::get('peer'), '/') . '/wp-json/ozab/v1' . $path;
    }

    public static function boot(): void {
        add_action('admin_menu', [self::class, 'menu']);
        add_action('admin_post_ozab_save', [self::class, 'save']);
        add_action('admin_post_ozab_push_all', [self::class, 'pushAll']);
    }

    public static function menu(): void {
        add_options_page('跨站后台互通', '跨站后台互通', 'manage_options', 'ozab', [self::class, 'page']);
    }

    public static function save(): void {
        if (!current_user_can('manage_options')) {
            wp_die('无权限');
        }
        check_admin_referer('ozab_save');
        $old = get_option('ozab_settings', []);
        $v = [];
        $v['site_id'] = sanitize_key(wp_unslash($_POST['site_id'] ?? ''));
        $v['peer'] = untrailingslashit(esc_url_raw(wp_unslash($_POST['peer'] ?? '')));
        $secret = trim(wp_unslash($_POST['secret'] ?? ''));
        $v['secret'] = $secret !== '' ? $secret : ($old['secret'] ?? '');
        $v['enabled'] = isset($_POST['enabled']) ? 'yes' : 'no';
        if ($v['enabled'] === 'yes') {
            if (strlen($v['secret']) < 32 || !preg_match('/^[a-z0-9_-]{1,40}$/D', $v['site_id'])) {
                wp_die('本站标识须为 1–40 位字母数字；共享密钥至少 32 字节。');
            }
            $parts = wp_parse_url($v['peer']);
            $okScheme = in_array($parts['scheme'] ?? '', wp_get_environment_type() === 'production' ? ['https'] : ['http', 'https'], true);
            if (empty($parts['host']) || !$okScheme || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
                wp_die('对端必须是固定的站点地址；生产环境要求 HTTPS。');
            }
        }
        update_option('ozab_settings', $v, false);
        wp_safe_redirect(admin_url('options-general.php?page=ozab&saved=1'));
        exit;
    }

    public static function pushAll(): void {
        if (!current_user_can('manage_options')) {
            wp_die('无权限');
        }
        check_admin_referer('ozab_push_all');
        if (class_exists(Sync::class) && self::ready()) {
            Sync::pushAllStaff();
        }
        wp_safe_redirect(admin_url('options-general.php?page=ozab&pushed=1'));
        exit;
    }

    public static function page(): void {
        if (!current_user_can('manage_options')) {
            return;
        }
        echo '<div class="wrap"><h1>跨站后台互通</h1>';
        if (!empty($_GET['saved'])) {
            echo '<div class="updated"><p>已保存。</p></div>';
        }
        if (!empty($_GET['pushed'])) {
            echo '<div class="updated"><p>已排队推送本站后台用户。</p></div>';
        }
        echo '<p>两端安装同一插件，填写对端地址与相同共享密钥。仅同步能进 wp-admin 的账号；顾客不同步。</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="ozab_save">';
        wp_nonce_field('ozab_save');
        echo '<table class="form-table">';
        echo '<tr><th><label for="ozab-site_id">本站标识</label></th><td><input class="regular-text" id="ozab-site_id" name="site_id" value="' . esc_attr(self::get('site_id')) . '" pattern="[a-z0-9_-]{1,40}" required></td></tr>';
        echo '<tr><th><label for="ozab-peer">对端站点地址</label></th><td><input class="regular-text" id="ozab-peer" name="peer" type="url" value="' . esc_attr(self::get('peer')) . '" placeholder="https://site-b.example.com"></td></tr>';
        echo '<tr><th><label for="ozab-secret">共享密钥</label></th><td><input class="regular-text" id="ozab-secret" name="secret" type="password" autocomplete="off" value=""><p class="description">留空保留已有值。' . (self::get('secret') !== '' ? '已配置。' : '尚未配置。') . ' 可用 <code>openssl rand -hex 32</code> 生成。</p></td></tr>';
        echo '<tr><th>启用</th><td><label><input type="checkbox" name="enabled" ' . checked(self::get('enabled'), 'yes', false) . '>启用同步与 SSO</label></td></tr>';
        echo '</table>';
        submit_button('保存配置');
        echo '</form>';
        if (self::ready()) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin-top:1em"><input type="hidden" name="action" value="ozab_push_all">';
            wp_nonce_field('ozab_push_all');
            submit_button('推送本站后台用户到对端', 'secondary');
            echo '</form>';
        }
        if (class_exists(Alerts::class)) {
            $alerts = Alerts::recent();
            if ($alerts) {
                echo '<h2>最近告警</h2><ul>';
                foreach ($alerts as $row) {
                    echo '<li><code>' . esc_html((string) ($row['at'] ?? '')) . '</code> ' . esc_html((string) ($row['message'] ?? '')) . '</li>';
                }
                echo '</ul>';
            }
        }
        echo '<p>状态：' . (self::ready() ? '已就绪' : '未就绪') . '</p></div>';
    }
}
