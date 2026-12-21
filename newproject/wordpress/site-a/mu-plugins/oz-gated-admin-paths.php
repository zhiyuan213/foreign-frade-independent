<?php
/**
 * Plugin Name: OZ Gated Admin Paths
 * Description: 入口域冷门后台路径 /oz-login.php、/oz-admin/；登录页去掉 OZKAMA/ozkama 文案与站点图标。
 */

if (!defined('ABSPATH')) {
    exit;
}

add_filter('login_url', static function ($login_url, $redirect, $force_reauth) {
    $url = home_url('/oz-login.php');
    if (!empty($redirect)) {
        $url = add_query_arg('redirect_to', $redirect, $url);
    }
    if ($force_reauth) {
        $url = add_query_arg('reauth', '1', $url);
    }
    return $url;
}, 20, 3);

add_filter('site_url', static function ($url, $path, $scheme, $blog_id) {
    if ($scheme === 'login' || $scheme === 'login_post') {
        return home_url('/oz-login.php');
    }
    $path = (string) $path;
    if ($path === 'wp-login.php' || str_starts_with($path, 'wp-login.php?')) {
        $qs = '';
        if (str_contains($path, '?')) {
            $qs = substr($path, strpos($path, '?'));
        }
        return home_url('/oz-login.php' . $qs);
    }
    return $url;
}, 20, 4);

add_filter('admin_url', static function ($url, $path, $blog_id) {
    $base = home_url('/oz-admin/');
    $path = ltrim((string) $path, '/');
    return $path === '' ? $base : $base . $path;
}, 20, 3);

// Cookie Path 双保险在 wp-config.php（ADMIN_COOKIE_PATH=/oz-admin）；
// RRS 仍会改写 Set-Cookie Path=/wp-admin → /oz-admin。

add_action('login_init', static function () {
    add_filter('login_title', static function ($title) {
        return 'Log In';
    }, 99);
    add_filter('login_headertext', static function () {
        return 'Log In';
    }, 99);
    add_filter('login_headerurl', static function () {
        return home_url('/');
    }, 99);
    add_filter('get_site_icon_url', static function () {
        return '';
    }, 99);
    // 「← Go to {blogname}」：仅登录页临时中性化，不改 option blogname。
    add_filter('pre_option_blogname', static function () {
        return 'Site';
    }, 99);
});
