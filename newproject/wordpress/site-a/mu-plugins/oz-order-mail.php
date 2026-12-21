<?php
/** Plugin Name: OZKAMAGRA 订单邮件 */
namespace OzStore\OrderMail;

defined('ABSPATH') || exit;
if (!function_exists('oz_site_is_production') || !oz_site_is_production()) {
    return;
}

const OPTION = 'oz_a_local_order_mail';
const PAGE = 'oz-a-order-mail';
const CAP = 'manage_options';

const COMPLETE_SHIPMENT = 'oz_a_complete_shipped_order';
const SHIPMENT_DUE = '_oz_a_shipment_complete_at';

// Check frequently even when stock is reserved for a full day.
add_filter('woocommerce_cancel_unpaid_orders_interval_minutes', static function ($minutes) {
    return min(5, $minutes);
});

function status_label($status) {
    $chinese = strpos(determine_locale(), 'zh') === 0;
    return $status === 'shipped' ? ($chinese ? '已发货' : 'Shipped') : ($chinese ? '已付款' : 'Paid');
}

add_filter('woocommerce_register_shop_order_post_statuses', static function ($statuses) {
    foreach (['processing', 'shipped'] as $status) {
        $key = 'wc-' . $status;
        $statuses[$key] = $statuses['wc-processing'];
        $statuses[$key]['label'] = status_label($status);
        $count = status_label($status) . ' <span class="count">(%s)</span>';
        $statuses[$key]['label_count'] = _n_noop($count, $count);
    }
    return $statuses;
});
add_filter('wc_order_statuses', static function ($statuses) {
    $result = [];
    foreach ($statuses as $key => $label) {
        $result[$key] = $label;
        if ($key === 'wc-processing') {
            $result[$key] = status_label('processing');
            $result['wc-shipped'] = status_label('shipped');
        }
    }
    return $result;
});
add_filter('woocommerce_order_is_paid_statuses', static function ($statuses) {
    $statuses[] = 'shipped';
    return $statuses;
});

// Store the deadline with the status so an old scheduled action cannot complete a later shipment.
add_action('woocommerce_before_order_object_save', static function ($order) {
    if (!array_key_exists('status', $order->get_changes())) { return; }
    if ($order->has_status('shipped')) {
        $order->update_meta_data(SHIPMENT_DUE, time() + 2 * DAY_IN_SECONDS);
    } elseif ($order->get_meta(SHIPMENT_DUE)) {
        $order->delete_meta_data(SHIPMENT_DUE);
    }
});
add_action('woocommerce_order_status_shipped', static function ($id, $order) {
    $due = (int)$order->get_meta(SHIPMENT_DUE);
    if (!$due) { return; }
    $args = [(int)$id, $due];
    if (!as_schedule_single_action($due, COMPLETE_SHIPMENT, $args, 'oz-a-shipping', true)
        && !as_has_scheduled_action(COMPLETE_SHIPMENT, $args, 'oz-a-shipping')) {
        wp_schedule_single_event($due, COMPLETE_SHIPMENT, $args);
    }
}, 10, 2);

function complete_due_shipment($order, $due) {
    if (!$order || !$order->has_status('shipped') || (int)$order->get_meta(SHIPMENT_DUE) !== (int)$due || time() < $due) {
        return;
    }
    if (!$order->update_status('completed', '发货满 48 小时，订单自动完成。')) {
        throw new \RuntimeException('无法更新已发货订单状态。');
    }
}
add_action(COMPLETE_SHIPMENT, static function ($id, $due) {
    complete_due_shipment(wc_get_order($id), $due);
}, 10, 2);

// Production mail uses the configured WP Mail SMTP transport for every message.
function settings() {
    $config = get_option(OPTION, ['sender' => '', 'recipient' => '']);
    if (function_exists('fluentMailDefaultConnection')) $config['sender'] = \OzStore\Senders\sender();
    return $config;
}

function connected($sender) {
    if (function_exists('fluentMailDefaultConnection')) {
        $config = fluentMailDefaultConnection();
        return $sender && $sender === ($config['sender_email'] ?? '') && in_array($config['provider'] ?? '', ['gmail','outlook'], true) && !empty($config['refresh_token']);
    }
    if (!$sender || !function_exists('wp_mail_smtp')) {
        return false;
    }
    $options = \WPMailSMTP\Options::init();
    return $options->get('mail', 'mailer') === 'gmail'
        && strcasecmp((string)$options->get('mail', 'from_email'), $sender) === 0
        && strcasecmp($options->get('gmail', 'user_details')['email'] ?? '', $sender) === 0
        && !empty($options->get('gmail', 'access_token'));
}

function save_addresses($sender, $recipient) {
    if (function_exists('fluentMailDefaultConnection')) {
        if (!is_email($recipient)) return false;
        $config = settings();
        $config['recipient'] = $recipient;
        update_option(OPTION, $config, false);
        return true;
    }
    if (!is_email($sender) || !preg_match('/@gmail\.com$/i', $sender) || !is_email($recipient)) {
        return false;
    }
    if (!function_exists('wp_mail_smtp')) {
        return false;
    }
    \WPMailSMTP\Options::init()->set(['mail' => [
        'mailer' => 'gmail', 'from_email' => $sender, 'from_name' => 'OZKAMAGRA',
        'from_email_force' => true, 'from_name_force' => true,
    ]], false, false);
    update_option(OPTION, compact('sender', 'recipient'), false);
    return true;
}

function send($subject, $message, $shipment_recipient = null, $type = null, $payment_url = '') {
    $config = settings();
    if ($shipment_recipient !== null) {
        $config['recipient'] = $shipment_recipient;
    }
    if (!is_email($config['recipient']) || !connected($config['sender'])) {
        return false;
    }
    $mime = 'text/plain';
    if ($type !== null) {
        $mime = 'text/html';
        $message = order_mail_card($type, $message, payment_link($payment_url));
    }
    $headers = ['Reply-To: ' . $config['sender'], 'Content-Type: ' . $mime . '; charset=UTF-8'];
    // Only this exact message can pass the local mail guard.
    $allow = static function ($result, $args) use ($config, $subject, $message, $headers) {
        if ($args['to'] === $config['recipient'] && $args['subject'] === $subject
            && $args['message'] === $message && $args['headers'] === $headers && empty($args['attachments'])) {
            return null;
        }
        return $result;
    };
    add_filter('pre_wp_mail', $allow, PHP_INT_MAX, 2);
    $GLOBALS['oz_a_test_mail_sending'] = true;
    try {
        return wp_mail($config['recipient'], $subject, $message, $headers);
    } finally {
        unset($GLOBALS['oz_a_test_mail_sending']);
        remove_filter('pre_wp_mail', $allow, PHP_INT_MAX);
    }
}

function order_values($order) {
    $items = [];
    foreach ($order->get_items() as $item) {
        $items[] = $item->get_name() . ' × ' . $item->get_quantity();
    }
    return [
        '{order_number}' => $order->get_order_number(), '{first_name}' => $order->get_billing_first_name(),
        '{items}' => implode("\n", $items), '{total}' => $order->get_currency() . ' ' . $order->get_total(),
        '{status}' => ucfirst(str_replace('-', ' ', $order->get_status())),
    ];
}

function queue_pending($order) {
    if ($order instanceof \WC_Order && $order->has_status('pending') && connected(settings()['sender'])) {
        as_enqueue_async_action('oz_a_pending_mail', [$order->get_id(), 0], 'oz-store-mail', true);
    }
}
add_action('woocommerce_checkout_order_processed', static function ($id, $data, $order) { queue_pending($order); }, 10, 3);
add_action('woocommerce_store_api_checkout_order_processed', __NAMESPACE__.'\\queue_pending');

add_action('oz_a_pending_mail', static function ($id, $attempt) {
    $order = wc_get_order($id);
    if (!$order || !$order->has_status('pending') || !is_email($order->get_billing_email())) { return; }
    $flag = 'oz_a_pending_sent_'.$id;
    if (!add_option($flag, 'sending', '', false)) { return; }
    $mail = render_template(order_template('pending'), order_values($order));
    if (send($mail['subject'], $mail['body'], $order->get_billing_email(), 'pending', $order->needs_payment() ? $order->get_checkout_payment_url() : '')) {
        update_option($flag, 'sent', false);
    } else {
        delete_option($flag);
        if ($attempt < 5) {
            as_schedule_single_action(time()+60*(2**$attempt), 'oz_a_pending_mail', [$id,$attempt+1], 'oz-store-mail', true);
        } else {
            $order->add_order_note('待付款通知发送失败，请检查 A 站发件邮箱授权。');
        }
    }
}, 10, 2);

// Reuse WooCommerce's actual status transitions, recipient selection and enable switches.
add_filter('woocommerce_mail_callback_params', static function ($args, $email) {
    if (!$email->object instanceof \WC_Order || !connected(settings()['sender'])) { return $args; }
    $types = ['customer_processing_order'=>'paid','customer_on_hold_order'=>'status','customer_completed_order'=>'status',
        'customer_failed_order'=>'status','customer_cancelled_order'=>'status'];
    $type = $types[$email->id] ?? null;
    if ($email->id === 'customer_invoice') return invoice_card($args, $email->object, $email->get_email_type() === 'plain');
    if (!$type) { return $args; }
    $mail = render_template(order_template($type), order_values($email->object));
    $args[1] = $mail['subject'];
    $args[2] = order_mail_card($type, $mail['body']);
    $args[3] = preg_replace('/Content-Type:[^\r\n]*/i', 'Content-Type: text/html; charset=UTF-8', $args[3]);
    return $args;
}, 20, 2);

add_filter('woocommerce_mail_callback', static function ($callback, $email) {
    if (!$email->is_customer_email() || !$email->object instanceof \WC_Order || !connected(settings()['sender'])) { return $callback; }
    return static function (...$args) use ($callback) {
        $GLOBALS['oz_a_test_mail_sending'] = true;
        try { return $callback(...$args); } finally { unset($GLOBALS['oz_a_test_mail_sending']); }
    };
}, 20, 2);

add_action('admin_menu', static function () {
    add_submenu_page('woocommerce', '订单邮件', '订单邮件', CAP, PAGE, __NAMESPACE__ . '\\page');
});

add_action('admin_post_oz_a_test_mail', static function () {
    if (!current_user_can(CAP)) { wp_die('无权限', '', ['response' => 403]); }
    check_admin_referer('oz_a_test_mail');
    if (($_POST['operation'] ?? '') === 'save') {
        $ok = save_addresses(trim(wp_unslash($_POST['sender'] ?? '')), trim(wp_unslash($_POST['recipient'] ?? '')));
        $result = $ok ? 'saved' : 'invalid';
    } else {
        $result = send('OZKAMAGRA — Order email test', 'This is a test from the OZKAMAGRA store. Reply to verify the return address.', null, 'test') ? 'sent' : 'failed';
    }
    wp_safe_redirect(add_query_arg(['page'=>PAGE, 'result'=>$result], admin_url('admin.php')));
    exit;
});

function page() {
    if (!current_user_can(CAP)) { return; }
    $config = settings();
    $ready = connected($config['sender']);
    $messages = ['saved'=>'已保存邮箱设置。','invalid'=>'保存失败，请检查邮箱格式与发件配置。','sent'=>'测试邮件已提交，请检查测试收件箱。','failed'=>'发送失败，请检查发件邮箱授权及邮件日志。'];
    echo '<div class="wrap"><h1>订单邮件</h1>';
    $result = sanitize_key($_GET['result'] ?? '');
    if (isset($messages[$result])) {
        echo '<div class="notice notice-'.(in_array($result,['saved','sent'],true)?'success':'error').'"><p>'.esc_html($messages[$result]).'</p></div>';
    }
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="oz_a_test_mail"><input type="hidden" name="operation" value="save">';
    wp_nonce_field('oz_a_test_mail');
    if (function_exists('fluentMailDefaultConnection')) {
        echo '<p>当前发件邮箱：<strong>'.esc_html($config['sender']).'</strong> · <a href="'.esc_url(admin_url('admin.php?page=oz-mail-senders')).'">管理与切换发件邮箱</a></p>';
        echo '<input type="hidden" name="sender" value="'.esc_attr($config['sender']).'"><label>测试收件邮箱 <input type="email" name="recipient" required value="'.esc_attr($config['recipient']).'"></label>';
        submit_button('保存测试收件邮箱');
        echo '</form>';
    } else {
    foreach (['sender'=>'发件 Gmail','recipient'=>'测试收件邮箱'] as $key=>$label) {
        echo '<p><label>'.esc_html($label).'<br><input class="regular-text" type="email" required name="'.esc_attr($key).'" value="'.esc_attr($config[$key]).'"></label></p>';
    }
    submit_button('保存邮箱');
    echo '</form><h2>Google 授权</h2><p>'.($ready?'已连接发件 Gmail。':'等待连接发件 Gmail。').'</p><p><a class="button" href="'.esc_url(admin_url('admin.php?page=wp-mail-smtp')).'">配置 Gmail OAuth 并授权</a></p>';
    }
    echo '<h2>验证收件</h2><p>测试按钮投递至测试邮箱。授权后，订单通知发至各订单的买家账单邮箱。</p><form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="oz_a_test_mail"><input type="hidden" name="operation" value="test">';
    wp_nonce_field('oz_a_test_mail');
    echo '<button class="button button-primary" '.disabled(!$ready,true,false).'>发送测试邮件</button></form>';
    template_editor();
    echo '</div>';
}

function template_types() {
    return ['pending' => '待付款通知', 'paid' => '付款确认通知', 'status'=>'订单状态更新', 'shipped' => '发货通知'];
}

function order_template($type) {
    $templates = [
        'pending' => [
            'subject' => 'Awaiting payment for order #{order_number} | OZKAMAGRA',
            'body' => "Hi {first_name},\n\nWe’ve received order #{order_number}. Your payment is still pending. If you still have the checkout open, follow the payment instructions shown there.\n\nYour order\n{items}\nAmount due: {total}\n\nIf you’ve already approved the payment, please wait for your confirmation email before trying again. If you closed checkout and need help, reply to this email with your order number.",
        ],
        'paid' => [
            'subject' => 'Payment received for order #{order_number} | OZKAMAGRA',
            'body' => "Hi {first_name},\n\nThank you for shopping with us. We’ve received your payment for order #{order_number}.\n\nYour order\n{items}\nAmount paid: {total}\n\nWhen your order ships, we’ll email you the carrier and tracking number. If you have a question about your order, just reply to this email.",
        ],
        'status' => ['subject'=>'Order #{order_number} update: {status} | OZKAMAGRA', 'body'=>"Hi {first_name},\n\nThe status of order #{order_number} is now: {status}.\n\nYour order\n{items}\nTotal: {total}\n\nIf you have any questions, reply to this email with your order number."],
        'shipped' => [
            'subject' => 'Your order #{order_number} has shipped | OZKAMAGRA',
            'body' => "Hi {first_name},\n\nYour order #{order_number} is on its way. You can follow its progress using the tracking details below.\n\nTracking details\nCarrier: {carrier}\nTracking number: {tracking_number}\n{tracking_url}\n\nIn your shipment\n{items}\n\nTracking updates appear after the carrier scans your parcel. If you need a hand finding it, reply to this email and we’ll help.",
        ],
    ];
    return get_option('oz_a_mail_template_' . $type, $templates[$type]);
}

// Manual order emails use the saved notification template for the current order state.
function invoice_card($args, $order, $plain) {
    $type = ['pending'=>'pending', 'processing'=>'paid'][$order->get_status()] ?? 'status';
    $values = order_values($order);
    if ($order->has_status('shipped')) {
        $shipment = $order->get_meta('_oz_a_shipment');
        if (is_array($shipment) && !empty($shipment['number'])) {
            $type = 'shipped';
            $values += ['{carrier}'=>$shipment['carrier'] ?? '', '{tracking_number}'=>$shipment['number'], '{tracking_url}'=>$shipment['url'] ?? ''];
        }
    }
    $mail = render_template(order_template($type), $values);
    $args[1] = $mail['subject'];
    $pay = $order->needs_payment() ? $order->get_checkout_payment_url() : '';
    if ($plain) {
        $args[2] = $mail['body'] . ($pay ? "\n\nPay for this order: ".$pay : '');
        return $args;
    }

    $extra = payment_link($pay);
    $doc = new \DOMDocument();
    $doc->loadHTML('<?xml encoding="UTF-8">' . $args[2], LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $content = $doc->getElementById('body_content_inner');
    $args[2] = order_mail_card($type, $mail['body'], $extra);
    if (!$content) return $args;
    $uploads = wp_get_upload_dir();
    $base = realpath($uploads['basedir']);
    $prefix = trailingslashit($uploads['baseurl']);
    foreach ($content->getElementsByTagName('img') as $image) {
        $url = $image->getAttribute('src');
        if (!$base || !str_starts_with($url, $prefix)) continue;
        $relative = substr($url, strlen($prefix));
        if (!preg_match('~^\d{4}/\d{2}/[^/?#]+-\d+x\d+\.(?:webp|png|jpe?g)$~iD', $relative)) continue;
        $path = $base . '/' . $relative;
        if (str_ends_with($path, '.webp')) {
            foreach (['.jpg', '.png', '.jpeg'] as $ext) {
                $alternate = substr($path, 0, -5) . $ext;
                if (is_file($alternate)) { $path = $alternate; break; }
            }
        }
        $path = realpath($path);
        if (!$path || !str_starts_with($path, $base.'/') || !is_readable($path) || filesize($path) > 512000) continue;
        $oz_mail_domain = trim((string) (function_exists('oz_site_config') ? oz_site_config('email_domain', '') : ''));
        if ($oz_mail_domain === '') {
            $oz_mail_domain = (string) (wp_parse_url(home_url('/'), PHP_URL_HOST) ?: 'localhost');
        }
        $cid = 'product-' . substr(hash('sha256', $path), 0, 20) . '@' . $oz_mail_domain;
        if (isset($args[5][$cid])) continue;
        $args[5][$cid] = $path;
        $extra .= '<img alt="'.esc_attr($image->getAttribute('alt')).'" src="cid:'.esc_attr($cid).'" width="48" height="48" style="vertical-align:middle;margin:4px">';
    }
    $args[2] = order_mail_card($type, $mail['body'], $extra);
    return $args;
}

function payment_link($url) {
    return $url ? '<p><a href="'.esc_url($url).'">Pay for this order</a></p>' : '';
}

function order_mail_card($type, $body, $invoice_html = '') {
    $titles = ['invoice'=>'Order details', 'pending'=>'Awaiting payment', 'paid'=>'Payment received', 'status'=>'Order update',
        'shipped'=>'Your order has shipped', 'test'=>'Email delivery test'];
    $display = "'Barlow Condensed','Arial Narrow','Helvetica Neue',Arial,sans-serif";
    $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        .'<meta name="color-scheme" content="light"><meta name="supported-color-schemes" content="light">'
        .'<style>:root{color-scheme:only light;supported-color-schemes:light} body{margin:0;-webkit-text-size-adjust:100%}</style>'
        .'</head><body bgcolor="#f7f5f0" style="margin:0"><div style="margin:0;padding:20px 8px;background-color:#f7f5f0;background-image:linear-gradient(#f7f5f0,#f7f5f0);color:#102a22;-webkit-text-fill-color:#102a22;font-family:Arial,sans-serif">'
        .'<table role="presentation" width="100%" cellpadding="0" cellspacing="0" align="center" bgcolor="#fffefa" style="width:100%;max-width:580px;margin:0 auto;border:1px solid #dedfd6;border-collapse:collapse;table-layout:fixed">'
        .'<tr><td bgcolor="#102a22" style="padding:24px;background-color:#102a22;background-image:linear-gradient(#102a22,#102a22);color:#fffefa;-webkit-text-fill-color:#fffefa;border-bottom:3px solid #c5b58b">'
        .'<a href="'.esc_url(home_url('/')).'" style="display:inline-block;color:#fffefa;-webkit-text-fill-color:#fffefa;text-decoration:none;font-family:'.$display.';font-size:28px;font-weight:700;line-height:1.1;letter-spacing:1.3px">'.esc_html(function_exists('oz_site_brand') ? oz_site_brand() : get_bloginfo('name')).'</a>'
        .((function_exists('oz_site_config') && trim((string) oz_site_config('tagline', '')) !== '') ? '<div style="margin-top:4px;color:#c5b58b;-webkit-text-fill-color:#c5b58b;font-size:13px;line-height:20px;letter-spacing:1px;white-space:nowrap">'.esc_html((string) oz_site_config('tagline', '')).'</div>' : '')
        .'</td></tr>'
        .'<tr><td bgcolor="#fffefa" style="padding:28px 24px;background-color:#fffefa;background-image:linear-gradient(#fffefa,#fffefa);color:#23382f;-webkit-text-fill-color:#23382f;font-size:16px;line-height:1.55;overflow-wrap:anywhere">'
        .'<h2 style="margin:0 0 18px;color:#102a22;-webkit-text-fill-color:#102a22;font-family:'.$display.';font-size:30px;font-weight:800;line-height:1.12">'.esc_html($titles[$type]).'</h2>';
    foreach (preg_split('/\R\s*\R/u', trim($body)) as $paragraph) {
        $lines = preg_split('/\R/u', trim($paragraph));
        $section = count($lines) > 1 && in_array($lines[0], ['Your order','Tracking details','In your shipment'], true);
        $html .= $section ? '<div style="margin:16px 0;padding:14px 16px;background-color:#f7f5f0;background-image:linear-gradient(#f7f5f0,#f7f5f0);border:1px solid #dedfd6;border-radius:10px">' : '<div style="margin:0 0 14px">';
        $rendered = [];
        foreach ($lines as $index => $line) {
            if (preg_match('~^https://[^\s]+$~i', $line) && esc_url($line)) {
                $tracking = $type === 'shipped' && $section && $lines[0] === 'Tracking details';
                $style = $tracking
                    ? 'display:inline-block;margin-top:8px;padding:8px 16px;background-color:#e3d8bd;background-image:linear-gradient(#e3d8bd,#e3d8bd);color:#102a22;-webkit-text-fill-color:#102a22;border:1px solid #c5b58b;border-radius:6px;font-weight:700;text-decoration:none'
                    : 'color:#102a22;-webkit-text-fill-color:#102a22;text-decoration:underline;word-break:break-all';
                $rendered[] = '<a style="'.$style.'" href="'.esc_url($line).'">'.($tracking ? 'Track shipment' : esc_html($line)).'</a>';
            } else {
                $text = esc_html($line);
                $rendered[] = $section && $index === 0 ? '<strong>'.$text.'</strong>' : $text;
            }
        }
        $html .= implode('<br>', $rendered).'</div>';
    }
    $html .= $invoice_html;
    $brand_host = (string) (wp_parse_url(home_url('/'), PHP_URL_HOST) ?: 'localhost');
    $brand_name = function_exists('oz_site_brand') ? oz_site_brand() : get_bloginfo('name');
    $company_location = function_exists('oz_site_company') ? oz_site_company('location') : '';
    return $html.'</td></tr><tr><td bgcolor="#f7f5f0" style="padding:20px 24px;border-top:1px solid #dedfd6;color:#606c65;-webkit-text-fill-color:#606c65;font-family:Arial,sans-serif;font-size:12px;line-height:1.7">'
        .'<strong style="color:#102a22;-webkit-text-fill-color:#102a22;letter-spacing:1px">'.esc_html($brand_name).'</strong>'
        .($company_location !== '' ? '<br>'.esc_html($company_location) : '')
        .'<br>'
        .'<a href="'.esc_url(home_url('/')).'" style="color:#102a22;-webkit-text-fill-color:#102a22;text-decoration:underline">'.esc_html($brand_host).'</a></td></tr></table></div></body></html>';
}

function render_template($template, $values) {
    $tracking_number = trim((string) ($values['{tracking_number}'] ?? ''));
    if (empty($values['{tracking_url}']) && $tracking_number !== '' && !in_array($tracking_number, ['.', '..'], true)) {
        $values['{tracking_url}'] = 'https://auspost.com.au/mypost/track/details/' . rawurlencode($tracking_number);
    }
    if (isset($values['{first_name}']) && trim($values['{first_name}']) === '') {
        $values['{first_name}'] = 'there';
    }
    return [
        'subject' => sanitize_text_field(strtr($template['subject'], $values)),
        'body' => strtr($template['body'], $values),
    ];
}

function template_editor() {
    $types = template_types();
    $type = sanitize_key($_GET['template'] ?? 'pending');
    if (!isset($types[$type])) { $type = 'pending'; }
    $template = order_template($type);
    $allowed = ['{order_number}', '{first_name}', '{items}', '{total}'];
    if ($type === 'status') { $allowed[] = '{status}'; }
    if ($type === 'shipped') { $allowed = array_merge($allowed, ['{carrier}', '{tracking_number}', '{tracking_url}']); }
    $notice = '';
    $error = false;
    if (isset($_POST['oz_a_template_operation'])) {
        check_admin_referer('oz_a_template_' . $type);
        $template = [
            'subject' => sanitize_text_field(wp_unslash($_POST['subject'] ?? '')),
            'body' => sanitize_textarea_field(wp_unslash($_POST['body'] ?? '')),
        ];
        $tokens = [];
        preg_match_all('/\{[^{}\r\n]*\}/u', implode("\n", $template), $tokens);
        if ($template['subject'] === '' || $template['body'] === '') {
            $notice = '请填写主题和正文。';
            $error = true;
        } elseif (array_diff($tokens[0], $allowed)) {
            $notice = '模板包含无法识别的变量，请使用下方列出的变量。';
            $error = true;
        } elseif ($_POST['oz_a_template_operation'] === 'save') {
            update_option('oz_a_mail_template_' . $type, $template, false);
            $notice = '模板已保存，将用于后续订单。';
        } else {
            $notice = '下方为当前草稿的预览。';
        }
    }
    $base = add_query_arg('page', PAGE, admin_url('admin.php'));
    echo '<section id="templates"><h2>订单邮件模板</h2><nav class="nav-tab-wrapper">';
    foreach ($types as $key => $label) {
        printf('<a class="nav-tab%s" href="%s">%s</a>', $key === $type ? ' nav-tab-active' : '',
            esc_url(add_query_arg('template', $key, $base) . '#templates'), esc_html($label));
    }
    echo '</nav>';
    if ($notice) {
        printf('<div class="notice %s inline"><p>%s</p></div>', $error ? 'notice-error' : 'notice-success', esc_html($notice));
    }
    echo '<form method="post" action="'.esc_url(add_query_arg('template', $type, $base).'#templates').'">';
    wp_nonce_field('oz_a_template_' . $type);
    echo '<p><label>邮件主题<br><input required class="large-text" name="subject" value="'.esc_attr($template['subject']).'"></label></p>';
    echo '<p><label>正文（纯文本）<br><textarea required class="large-text" rows="7" name="body">'.esc_textarea($template['body']).'</textarea></label></p>';
    echo '<p>可用变量：<code>{order_number}</code> 订单号，<code>{first_name}</code> 客户名字，<code>{items}</code> 商品和数量，<code>{total}</code> 币种和总额。</p>';
    if ($type === 'status') { echo '<p><code>{status}</code> 当前订单状态。</p>'; }
    if ($type === 'shipped') { echo '<p><code>{carrier}</code> 承运商，<code>{tracking_number}</code> 快递单号，<code>{tracking_url}</code> 查询链接。</p>'; }
    echo '<button class="button" name="oz_a_template_operation" value="preview">预览草稿</button> <button class="button button-primary" name="oz_a_template_operation" value="save">保存模板</button></form>';
    $preview = render_template($template, ['{status}'=>'Completed','{order_number}'=>'1024','{first_name}'=>'Alex','{items}'=>'Kamagra Oral Jelly — 4 Boxes × 1','{total}'=>'AUD 136.00','{carrier}'=>'Australia Post','{tracking_number}'=>'EXAMPLE1024','{tracking_url}'=>'https://auspost.com.au/mypost/track/']);
    echo '<h3>示例订单预览</h3><p><strong>'.esc_html($preview['subject']).'</strong></p><iframe title="订单邮件预览" sandbox style="display:block;width:100%;max-width:740px;height:700px;border:0" srcdoc="'.esc_attr(order_mail_card($type, $preview['body'])).'"></iframe></section>';
}

add_action('woocommerce_admin_order_data_after_shipping_address', static function ($order) {
    if (!$order->is_paid() || $order->get_meta('_ozpb_receiver') === 'yes') { return; }
    $url = add_query_arg(['page'=>'oz-a-shipment', 'order_id'=>$order->get_id()], admin_url('admin.php'));
    echo '<p><a class="button" href="'.esc_url($url).'">发货与物流通知</a></p>';
});

add_action('admin_menu', static function () {
    add_submenu_page('woocommerce', '发货与物流通知', '发货与物流通知', 'edit_shop_orders', 'oz-a-shipment', __NAMESPACE__.'\\shipment_page');
}, 99);

function shipment_order($id) {
    $order = wc_get_order($id);
    if (!$order instanceof \WC_Order || !current_user_can('edit_shop_order', $id)
        || !$order->is_paid() || $order->get_meta('_ozpb_receiver') === 'yes') {
        wp_die('仅支持有权限管理的本站已付款订单。', '', ['response'=>403]);
    }
    return $order;
}

function shipment_page() {
    if (empty($_GET['order_id'])) {
        $url = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()
            ? admin_url('admin.php?page=wc-orders') : admin_url('edit.php?post_type=shop_order');
        echo '<div class="wrap"><h1>发货与物流通知</h1><p>请打开一笔已付款订单，在收货地址下方点击「发货与物流通知」。</p><a class="button button-primary" href="'.esc_url($url).'">查看订单</a></div>';
        return;
    }
    $order = shipment_order(absint($_GET['order_id'] ?? 0));
    $shipment = (array)$order->get_meta('_oz_a_shipment');
    $recipient = $order->get_billing_email();
    echo '<div class="wrap"><h1>发货与物流通知 · #'.esc_html($order->get_order_number()).'</h1><p><a href="'.esc_url($order->get_edit_order_url()).'">返回订单</a></p>';
    $states = ['saved'=>'物流信息已保存。','sending'=>'发送结果待核对。请先检查 Gmail 已发送邮件。','failed'=>'物流信息已保存，邮件发送失败。请检查 Gmail 连接后重试。','sent'=>'Gmail 已接受此发货通知。'];
    if (isset($states[$shipment['state'] ?? ''])) { echo '<p>'.esc_html($states[$shipment['state']]).'</p>'; }
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
    wp_nonce_field('oz_a_ship_'.$order->get_id());
    echo '<input type="hidden" name="action" value="oz_a_ship"><input type="hidden" name="order_id" value="'.esc_attr($order->get_id()).'">';
    foreach (['carrier'=>'承运商','number'=>'快递单号','url'=>'物流查询链接（选填，https）'] as $key=>$label) {
        printf('<p><label>%s<br><input class="regular-text" type="%s" name="%s" %s value="%s"></label></p>',esc_html($label),$key==='url'?'url':'text',esc_attr($key),$key==='url'?'':'required',esc_attr($shipment[$key] ?? ''));
    }
    echo '<p>通知收件人：<strong>'.esc_html($recipient).'</strong></p><button class="button" name="op" value="save">仅保存物流</button> <button class="button button-primary" name="op" value="notify">通知买家并标记已发货</button></form></div>';
}

// The shipment message already confirms fulfillment, including for queued Woo emails.
add_filter('woocommerce_email_enabled_customer_completed_order', static function ($enabled, $order) {
    return $order instanceof \WC_Order && $order->get_meta('_oz_a_completed_by_shipment') === 'yes' ? false : $enabled;
}, 10, 2);

add_action('woocommerce_order_status_changed', static function ($id, $from, $to, $order) {
    if ($from === 'completed' && $to !== 'completed' && $order->get_meta('_oz_a_completed_by_shipment')) {
        $order->delete_meta_data('_oz_a_completed_by_shipment');
        $order->save_meta_data();
    }
}, 10, 4);

add_action('admin_post_oz_a_ship', static function () {
    global $wpdb;
    $id = absint($_POST['order_id'] ?? 0);
    check_admin_referer('oz_a_ship_'.$id);
    $carrier = sanitize_text_field(wp_unslash($_POST['carrier'] ?? ''));
    $number = sanitize_text_field(wp_unslash($_POST['number'] ?? ''));
    $url = trim(wp_unslash($_POST['url'] ?? ''));
    $notify = ($_POST['op'] ?? '') === 'notify';
    if (!$carrier || !$number || ($url && (wp_parse_url($url, PHP_URL_SCHEME) !== 'https' || !wp_http_validate_url($url)))) {
        wp_die('请填写承运商、单号和有效的 HTTPS 查询链接。');
    }
    $result = process_shipment($id, $carrier, $number, $url, $notify);
    if ($result === 'busy') { wp_die('此订单正在处理，请稍后刷新。'); }
    if ($result === 'unavailable') { wp_die('无权操作或订单状态已变化。', '', ['response'=>403]); }
    if ($result === 'check') { wp_die('发货邮件已提交，请核对订单状态并使用相同物流信息重试。'); }
    $redirect = $notify && $result === 'sent' ? wc_get_order($id)->get_edit_order_url()
        : add_query_arg(['page'=>'oz-a-shipment','order_id'=>$id],admin_url('admin.php'));
    wp_safe_redirect($redirect);
    exit;
});

function process_shipment($id, $carrier, $number, $url, $notify, $pending_only = false) {
    global $wpdb;
    $lock = 'oz_a_shipment_'.$wpdb->prefix.$id;
    if ((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock)) !== 1) { return 'busy'; }

    try {
        $order = wc_get_order($id);
        if (!$order instanceof \WC_Order || !current_user_can('edit_shop_order', $id)
            || !$order->is_paid() || $order->get_meta('_ozpb_receiver') === 'yes'
            || ($pending_only && !$order->has_status('processing'))) {
            return 'unavailable';
        }
        $recipient = $order->get_billing_email();
        $fingerprint = hash('sha256', wp_json_encode([$carrier,$number,$url,$recipient]));
        $history = (array)($order->get_meta('_oz_a_shipment_notices') ?: []);
        if ($pending_only && in_array('sending', $history, true)) { return 'sending'; }
        if ($pending_only && in_array('sent', $history, true) && ($history[$fingerprint] ?? '') !== 'sent') { return 'check'; }
        $shipment = compact('carrier','number','url') + ['state'=>$history[$fingerprint] ?? 'saved'];
        $order->update_meta_data('_oz_a_shipment',$shipment);
        $order->save_meta_data();
        if ($notify && !in_array($shipment['state'], ['sent','sending'], true)) {
            $items = [];
            foreach ($order->get_items() as $item) { $items[] = $item->get_name().' × '.$item->get_quantity(); }
            $mail = render_template(order_template('shipped'), [
                '{order_number}'=>$order->get_order_number(),'{first_name}'=>$order->get_billing_first_name(),
                '{items}'=>implode("\n",$items),'{total}'=>$order->get_currency().' '.$order->get_total(),
                '{carrier}'=>$carrier,'{tracking_number}'=>$number,'{tracking_url}'=>$url,
            ]);
            $record = static function ($state) use ($order, &$history, &$shipment, $fingerprint) {
                $history[$fingerprint] = $shipment['state'] = $state;
                $order->update_meta_data('_oz_a_shipment',$shipment);
                $order->update_meta_data('_oz_a_shipment_notices',$history);
                $order->save_meta_data();
            };
            $record('sending');
            $record(send($mail['subject'],$mail['body'],$recipient,'shipped') ? 'sent' : 'failed');
            if ($shipment['state'] === 'sent') { $order->add_order_note('发货通知已提交：'.$carrier.' '.$number); }
        }
        if ($notify && $shipment['state'] === 'sent') {
            $order = wc_get_order($id);
            if ($order && $order->has_status('processing')) {
                if (!$order->update_status('shipped', '发货通知已提交。')) {
                    return 'check';
                }
            }
            if ($pending_only && (!$order || !$order->has_status('shipped'))) { return 'check'; }
            return 'sent';
        }
        return $shipment['state'];
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
}
