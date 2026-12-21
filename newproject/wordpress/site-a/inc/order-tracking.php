<?php
namespace OzStore\Tracking;

defined('ABSPATH') || exit;

add_action('template_redirect', static function () {
    if (is_page('track-your-order')) {
        nocache_headers();
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Robots-Tag: noindex, noarchive');
    }
}, 0);

add_action('wp_enqueue_scripts', static function () {
    if (is_page('track-your-order')) {
        $file = '/assets/css/order-tracking.css';
        wp_enqueue_style('oz-order-tracking', get_template_directory_uri() . $file, ['oz-premium'], filemtime(get_template_directory() . $file));
    }
}, 125);

function field($name) {
    return isset($_POST[$name]) && is_string($_POST[$name]) ? trim(wp_unslash($_POST[$name])) : '';
}

function key_for($scope, $value) {
    return 'oz_track_' . $scope . '_' . hash_hmac('sha256', $value, wp_salt('auth'));
}

// Serialize issuance and consumption across PHP workers, including shared IP limits.
function process_code($email, $action, $code) {
    global $wpdb;
    $lock = 'oz_track_' . md5(DB_NAME . $wpdb->prefix);
    $busy = __('Please try again shortly.', 'ozkamagra');
    if ('1' !== (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 3)', $lock))) {
        return ['error' => $busy];
    }
    $key = key_for('code', $email);
    try {
        $state = get_transient($key);
        if ($action === 'verify') {
            $invalid = __('The code is incorrect or expired. Try again or request a new code.', 'ozkamagra');
            if (!$state || time() >= $state['expires']) {
                return ['error' => $invalid];
            }
            if (!hash_equals($state['hash'], wp_hash($email . '|' . $code)) || $state['attempts'] < 1) {
                --$state['attempts'];
                if ($state['attempts'] <= 0) {
                    delete_transient($key);
                } else {
                    set_transient($key, $state, max(1, $state['expires'] - time()));
                }
                return ['error' => $invalid];
            }
            return delete_transient($key) ? ['verified' => true] : ['error' => $busy];
        }

        $ip_key = key_for('ip', $_SERVER['REMOTE_ADDR'] ?? '');
        $ip_count = (int) get_transient($ip_key);
        $mail_limit = key_for('mail', $email);
        if ($ip_count >= 20 || get_transient($mail_limit)) {
            return ['error' => __('Please wait before requesting another code.', 'ozkamagra')];
        }
        $code = (string) random_int(100000, 999999);
        $ttl = 10 * MINUTE_IN_SECONDS;
        set_transient($ip_key, $ip_count + 1, HOUR_IN_SECONDS);
        set_transient($mail_limit, 1, MINUTE_IN_SECONDS);
        if (!set_transient($key, ['hash' => wp_hash($email . '|' . $code), 'attempts' => 5, 'expires' => time() + $ttl], $ttl)) {
            return ['error' => $busy];
        }
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }

    $sent = wp_mail($email, __('Your order tracking code', 'ozkamagra'), sprintf(
        __('Your verification code is %s. It expires in 10 minutes. If you did not request this code, you can ignore this email.', 'ozkamagra'), $code
    ));
    return $sent ? ['sent' => true] : ['error' => __('We could not send your code. Please try again in a minute.', 'ozkamagra')];
}

function recent_orders($email) {
    $now = time();
    $orders = wc_get_orders([
        'type' => 'shop_order', 'billing_email' => $email,
        'date_created' => ($now - 30 * DAY_IN_SECONDS) . '...' . $now,
        'orderby' => 'date', 'order' => 'DESC', 'limit' => -1,
    ]);
    return array_filter($orders, static function ($order) use ($email) {
        return strcasecmp($order->get_billing_email(), $email) === 0;
    });
}
