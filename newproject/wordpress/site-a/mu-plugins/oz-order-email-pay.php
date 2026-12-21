<?php
/** Plugin Name: OZKAMAGRA 单笔订单邮箱验证付款 */
namespace OzStore\EmailPay;

defined('ABSPATH') || exit;
if (!function_exists('oz_site_is_production') || !oz_site_is_production()) {
    return;
}

function input($source, $key) {
    return isset($source[$key]) && is_string($source[$key]) ? wp_unslash($source[$key]) : '';
}

function browser_token($order, $create = false) {
    $name = '__Host-oz_pay_' . $order->get_id();
    $token = input($_COOKIE, $name);
    if (preg_match('/^[a-f0-9]{64}$/D', $token)) {
        return $token;
    }
    if (!$create) return '';
    $token = bin2hex(random_bytes(32));
    setcookie($name, $token, ['expires'=>0, 'path'=>'/', 'secure'=>true, 'httponly'=>true, 'samesite'=>'Lax']);
    return $token;
}

function signature($order, $token, $purpose) {
    $scope = [$purpose, $order->get_id(), $order->get_order_key(), strtolower(trim($order->get_billing_email())),
        $order->get_currency(), $order->get_total(), $token];
    return hash_hmac('sha256', wp_json_encode($scope), wp_salt('auth'));
}

function grant_key($order, $token) {
    return 'oz_pay_grant_' . signature($order, $token, 'pay');
}

function has_grant($order) {
    $token = browser_token($order);
    if (is_user_logged_in() && (int)$order->get_customer_id() !== get_current_user_id()) return false;
    return $token && $order->needs_payment() && get_transient(grant_key($order, $token)) === 'yes';
}

function matches_request($order) {
    global $wp;
    return $order && $order->get_id() === absint($wp->query_vars['order-pay'] ?? 0)
        && $order->get_order_key() !== '' && hash_equals($order->get_order_key(), input($_GET, 'key'));
}

function confirm_email($order, $token, $entered) {
    global $wpdb;
    $key = 'oz_pay_email_errors_' . $order->get_id();
    $lock = 'ozpay_' . substr(hash('sha256', $wpdb->prefix . $key), 0, 40);
    if ('1' !== (string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 3)', $lock))) {
        return 'Please try again in a moment.';
    }
    try {
        $errors = (int)get_transient($key);
        if ($errors >= 5) return 'Too many attempts. Please try again in 10 minutes.';
        $email = trim($entered);
        if (!is_email($email) || strcasecmp(trim($order->get_billing_email()), $email) !== 0) {
            set_transient($key, $errors + 1, 10 * MINUTE_IN_SECONDS);
            return 'The email does not match this order. Check the address you used at checkout.';
        }
        if (!set_transient(grant_key($order, $token), 'yes', 15 * MINUTE_IN_SECONDS) && !has_grant($order)) {
            return 'Please try again in a moment.';
        }
        delete_transient($key);
        return true;
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
}

function show_email_form($order, $token, $message) {
    ?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Pay for your order | OZKAMAGRA</title><style>
    *{box-sizing:border-box}body{margin:0;padding:clamp(24px,9vh,88px) 16px;background:#f7f5f0;color:#192e26;font:16px/1.5 Arial,sans-serif}main{max-width:440px;margin:auto;padding:clamp(22px,5vw,36px);background:white;border:1px solid #dcded8;border-radius:14px}header{font-weight:800;letter-spacing:.08em}h1{font-size:26px;line-height:1.2}input,button{width:100%;padding:12px;font:inherit;border:1px solid #89958d;border-radius:7px}input{margin:4px 0 12px}button{background:#102a22;color:white;font-weight:700;cursor:pointer}[role=status]{font-weight:600}
    </style></head><body><main><header>OZKAMAGRA</header><h1>Pay for your order</h1>
    <p>Enter the billing email you used for order #<?php echo esc_html($order->get_order_number()); ?>.</p>
    <?php if ($message) { ?><p role="status"><?php echo esc_html($message); ?></p><?php } ?>
    <form method="post"><input type="hidden" name="oz_pay_csrf" value="<?php echo esc_attr(signature($order, $token, 'form')); ?>">
    <label for="billing-email">Billing email</label>
    <input type="email" id="billing-email" name="oz_pay_email" autocomplete="email" autocapitalize="none" spellcheck="false" required>
    <button type="submit">Continue to payment</button>
    </form></main></body></html><?php
    exit;
}

add_action('template_redirect', static function () {
    if (!function_exists('is_wc_endpoint_url') || !is_wc_endpoint_url('order-pay') || !isset($_GET['pay_for_order'])) return;
    $order = wc_get_order(absint(get_query_var('order-pay')));
    if (!matches_request($order)) return;
    wc_nocache_headers();
    header('Referrer-Policy: no-referrer');
    if (!$order->needs_payment()) wp_die('This order is no longer awaiting payment.', 'Order payment', ['response'=>409]);
    if (is_user_logged_in() && (int)$order->get_customer_id() !== get_current_user_id()) {
        wp_die('Open the payment link in a private browsing window to verify the billing email for this order.', 'Order payment', ['response'=>403]);
    }
    if (has_grant($order)) return;
    if (!is_email($order->get_billing_email())) wp_die('Please contact the store to verify your billing email.', 'Order payment', ['response'=>403]);
    $token = browser_token($order, true);
    $message = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (hash_equals(signature($order, $token, 'form'), input($_POST, 'oz_pay_csrf')) && isset($_POST['oz_pay_email'])) {
            $message = confirm_email($order, $token, input($_POST, 'oz_pay_email'));
            if ($message === true) {
                wp_safe_redirect($order->get_checkout_payment_url(), 303);
                exit;
            }
        } else {
            $message = 'Please enter your billing email again with cookies enabled.';
        }
    }
    show_email_form($order, $token, $message);
}, -100);

add_filter('user_has_cap', static function ($all, $caps, $args) {
    if (($args[0] ?? '') !== 'pay_for_order' || empty($args[2]) || !isset($_GET['pay_for_order'])) return $all;
    $order = wc_get_order($args[2]);
    if ((int)$args[1] === get_current_user_id() && matches_request($order) && has_grant($order)) $all['pay_for_order'] = true;
    return $all;
}, 30, 3);

add_filter('woocommerce_order_email_verification_required', static function ($required, $order, $context) {
    return $context === 'order-pay' && matches_request($order) && has_grant($order) ? false : $required;
}, 30, 3);

add_action('woocommerce_before_pay_action', static function ($order) {
    if (!matches_request($order) || !has_grant($order)) {
        wp_safe_redirect($order->get_checkout_payment_url(), 303);
        exit;
    }
}, -100);
