<?php
/**
 * Plugin Name: 跨站后台互通
 * Description: A/B 站后台管理员账号同步与单点登录。
 * Version: 1.0.1
 * Requires at least: 6.5
 * Requires PHP: 8.1
 * Author: Store Engineering
 * Text Domain: ozab
 */
namespace OZAB;

defined('ABSPATH') || exit;

foreach (['protocol', 'sso-gate', 'settings', 'eligibility', 'alerts', 'users', 'transport', 'sync', 'sso'] as $file) {
    $path = __DIR__ . '/includes/class-' . $file . '.php';
    if (is_readable($path)) {
        require_once $path;
    }
}

add_action('plugins_loaded', static function () {
    if (!class_exists(Settings::class)) {
        return;
    }
    Settings::boot();
    if (class_exists(Sync::class)) {
        Sync::boot();
    }
    if (class_exists(Sso::class)) {
        Sso::boot();
    }
    if (class_exists(Users::class)) {
        Users::boot();
    }
});
