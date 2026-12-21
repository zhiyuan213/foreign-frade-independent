<?php
/** Plugin Name: Site B 订单邮件测试 */
namespace AlderHide\TestMail;

defined('ABSPATH') || exit;
if (!in_array(wp_get_environment_type(), ['local', 'production'], true)) {
    return;
}

const OPTION = 'ah_local_order_mail';
const PAGE = 'ah-order-mail';
const CAP = 'manage_options';

// Restrict mail transport only in local tests; production follows WP Mail SMTP settings.
add_filter('wp_mail_smtp_options_get', static function ($value, $group, $key) {
    if (wp_get_environment_type() !== 'local' || $group !== 'mail' || !in_array($key, ['mailer','from_email_force','from_name_force'], true)
        || !empty($GLOBALS['ah_test_mail_sending'])) {
        return $value;
    }
    foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
        if (($frame['function'] ?? '') === 'wp_mail' && empty($frame['class'])) {
            return $key === 'mailer' ? 'mail' : false;
        }
    }
    return $value;
}, 99, 3);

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
        'mailer' => 'gmail', 'from_email' => $sender, 'from_name' => get_bloginfo('name'),
        'from_email_force' => true, 'from_name_force' => true,
    ]], false, false);
    update_option(OPTION, compact('sender', 'recipient'), false);
    return true;
}

function send($subject, $message, $shipment_recipient = null, $type = null) {
    $config = settings();
    if ($shipment_recipient !== null && wp_get_environment_type() === 'production') {
        $config['recipient'] = $shipment_recipient;
    }
    if (!is_email($config['recipient']) || !connected($config['sender'])) {
        return false;
    }
    $mime = 'text/plain';
    if ($type !== null) {
        $mime = 'text/html';
        $message = order_mail_card($type, $message);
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
    $GLOBALS['ah_test_mail_sending'] = true;
    try {
        return wp_mail($config['recipient'], $subject, $message, $headers);
    } finally {
        unset($GLOBALS['ah_test_mail_sending']);
        remove_filter('pre_wp_mail', $allow, PHP_INT_MAX);
    }
}

function notify_order($order, $paid) {
    if (!$order || $order->get_payment_method() !== 'camelpay_mastercard'
        || (wp_get_environment_type() !== 'local' && strcasecmp($order->get_billing_email(), settings()['recipient']) !== 0)
        || $order->get_meta('_ozpb_receiver') === 'yes'
        || ($paid ? !$order->is_paid() : !$order->has_status('pending'))
        || !connected(settings()['sender'])) {
        return;
    }
    $flag = 'ah_test_mail_' . $order->get_id() . ($paid ? '_paid' : '_pending');
    if (!add_option($flag, 'sending', '', false)) {
        return;
    }
    $items = [];
    foreach ($order->get_items() as $item) {
        $items[] = $item->get_name() . ' × ' . $item->get_quantity();
    }
    $values = [
        '{order_number}' => $order->get_order_number(),
        '{first_name}' => $order->get_billing_first_name(),
        '{items}' => implode("\n", $items),
        '{total}' => $order->get_currency() . ' ' . $order->get_total(),
    ];
    $mail = render_template(order_template($paid ? 'paid' : 'pending'), $values);
    if (send($mail['subject'], $mail['body'], null, $paid ? 'paid' : 'pending')) {
        update_option($flag, 'sent', false);
    } else {
        delete_option($flag);
    }
}

add_action('ah_flypay_checkout_pending', static function ($order) { notify_order($order, false); });
add_action('woocommerce_checkout_order_processed', static function ($id, $data, $order) { notify_order($order, false); }, 10, 3);
add_action('woocommerce_store_api_checkout_order_processed', static function ($order) { notify_order($order, false); });
add_action('woocommerce_payment_complete', static function ($id) { notify_order(wc_get_order($id), true); });

add_action('admin_menu', static function () {
    add_submenu_page('woocommerce', '订单邮件测试', '订单邮件测试', CAP, PAGE, __NAMESPACE__ . '\\page');
});

add_action('admin_post_ah_test_mail', static function () {
    if (!current_user_can(CAP)) { wp_die('无权限', '', ['response' => 403]); }
    check_admin_referer('ah_test_mail');
    if (($_POST['operation'] ?? '') === 'save') {
        $ok = save_addresses(trim(wp_unslash($_POST['sender'] ?? '')), trim(wp_unslash($_POST['recipient'] ?? '')));
        $result = $ok ? 'saved' : 'invalid';
    } else {
        $brand = function_exists('ah_site_brand') ? ah_site_brand() : get_bloginfo('name');
        $result = send($brand . ' — Order email test', 'This is a test from ' . $brand . '. Reply to verify the return address.') ? 'sent' : 'failed';
    }
    wp_safe_redirect(add_query_arg(['page'=>PAGE, 'result'=>$result], admin_url('admin.php')));
    exit;
});

function page() {
    if (!current_user_can(CAP)) { return; }
    $config = settings();
    $ready = connected($config['sender']);
    $messages = ['saved'=>'已保存邮箱设置。','invalid'=>'保存失败，请检查邮箱格式与发件配置。','sent'=>'测试邮件已提交，请检查测试收件箱。','failed'=>'发送失败，请检查发件邮箱授权及邮件日志。'];
    echo '<div class="wrap"><h1>订单邮件测试</h1>';
    $result = sanitize_key($_GET['result'] ?? '');
    if (isset($messages[$result])) {
        echo '<div class="notice notice-'.(in_array($result,['saved','sent'],true)?'success':'error').'"><p>'.esc_html($messages[$result]).'</p></div>';
    }
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="ah_test_mail"><input type="hidden" name="operation" value="save">';
    wp_nonce_field('ah_test_mail');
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
    echo '<h2>验证收件</h2><p>线上测试下单时请填写上方保存的测试收件邮箱。待付款和付款确认通知仅用于该测试订单。</p><form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="ah_test_mail"><input type="hidden" name="operation" value="test">';
    wp_nonce_field('ah_test_mail');
    echo '<button class="button button-primary" '.disabled(!$ready,true,false).'>发送测试邮件</button></form>';
    template_editor();
    echo '</div>';
}

function template_types() {
    return ['pending' => '待付款通知', 'paid' => '付款确认通知', 'shipped' => '发货通知'];
}

function order_template($type) {
    $brand = function_exists('ah_site_brand') ? ah_site_brand() : get_bloginfo('name');
    $templates = [
        'pending' => [
            'subject' => 'Awaiting payment for order #{order_number} | ' . $brand,
            'body' => "Hi {first_name},\n\nWe’ve received order #{order_number}. Your payment is still pending. If you still have the FlyPay checkout open, you can finish your payment there.\n\nYour order\n{items}\nAmount due: {total}\n\nIf you’ve already approved the payment, please wait for your confirmation email before trying again. If you closed checkout and need help, reply to this email with your order number.",
        ],
        'paid' => [
            'subject' => 'Payment received for order #{order_number} | ' . $brand,
            'body' => "Hi {first_name},\n\nThank you for shopping with us. We’ve received your payment for order #{order_number}.\n\nYour order\n{items}\nAmount paid: {total}\n\nWhen your order ships, we’ll email you the carrier and tracking number. If you have a question about your order, just reply to this email.",
        ],
        'shipped' => [
            'subject' => 'Your order #{order_number} has shipped | ' . $brand,
            'body' => "Hi {first_name},\n\nYour order #{order_number} is on its way. You can follow its progress using the tracking details below.\n\nTracking details\nCarrier: {carrier}\nTracking number: {tracking_number}\n{tracking_url}\n\nIn your shipment\n{items}\n\nTracking updates appear after the carrier scans your parcel. If you need a hand finding it, reply to this email and we’ll help.",
        ],
    ];
    return get_option('ah_mail_template_' . $type, $templates[$type]);
}

function order_mail_card($type, $body) {
    $titles = ['pending'=>'Awaiting payment', 'paid'=>'Payment received', 'shipped'=>'Your order has shipped'];
    $brand = function_exists('ah_site_brand') ? ah_site_brand() : get_bloginfo('name');
    $html = '<div lang="en" style="padding:18px 8px;background:#F5F8FF;color:#4A4B7A"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" align="center" style="max-width:560px;margin:auto;background:#FFFFFF;border:1px solid #D8DCF0;border-collapse:collapse"><tr><td style="padding:18px 24px;background:#5B5CA8;color:#F5F8FF;font:18px Arial,sans-serif;letter-spacing:2px">'.esc_html(strtoupper($brand)).'</td></tr><tr><td style="padding:24px;font:16px/1.55 Arial,sans-serif;overflow-wrap:anywhere">';
    $html .= '<h2 style="margin:0 0 20px;color:#5B5CA8;font:normal 28px/1.2 Arial,sans-serif">'.esc_html($titles[$type]).'</h2>';
    foreach (preg_split('/\R\s*\R/u', trim($body)) as $paragraph) {
        $lines = preg_split('/\R/u', trim($paragraph));
        $section = count($lines) > 1 && in_array($lines[0], ['Your order','Tracking details','In your shipment'], true);
        $html .= $section ? '<div style="margin:16px 0;padding:14px 18px;background:#EEF1FB;border-left:3px solid #A78BDB">' : '<div style="margin:0 0 14px">';
        $rendered = [];
        foreach ($lines as $index => $line) {
            if (preg_match('~^https://[^\s]+$~i', $line) && esc_url($line)) {
                $rendered[] = '<a style="color:#7B7CC4" href="'.esc_url($line).'">'.esc_html($line).'</a>';
            } else {
                $text = esc_html($line);
                $rendered[] = $section && $index === 0 ? '<strong>'.$text.'</strong>' : $text;
            }
        }
        $html .= implode('<br>', $rendered).'</div>';
    }
    return $html.'</td></tr></table></div>';
}

function render_template($template, $values) {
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
    if ($type === 'shipped') { $allowed = array_merge($allowed, ['{carrier}', '{tracking_number}', '{tracking_url}']); }
    $notice = '';
    $error = false;
    if (isset($_POST['ah_template_operation'])) {
        check_admin_referer('ah_template_' . $type);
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
        } elseif ($_POST['ah_template_operation'] === 'save') {
            update_option('ah_mail_template_' . $type, $template, false);
            $notice = '模板已保存，将用于后续符合测试条件的订单。';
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
    wp_nonce_field('ah_template_' . $type);
    echo '<p><label>邮件主题<br><input required class="large-text" name="subject" value="'.esc_attr($template['subject']).'"></label></p>';
    echo '<p><label>正文（纯文本）<br><textarea required class="large-text" rows="7" name="body">'.esc_textarea($template['body']).'</textarea></label></p>';
    echo '<p>可用变量：<code>{order_number}</code> 订单号，<code>{first_name}</code> 客户名字，<code>{items}</code> 商品和数量，<code>{total}</code> 币种和总额。</p>';
    if ($type === 'shipped') { echo '<p><code>{carrier}</code> 承运商，<code>{tracking_number}</code> 快递单号，<code>{tracking_url}</code> 查询链接。</p>'; }
    echo '<button class="button" name="ah_template_operation" value="preview">预览草稿</button> <button class="button button-primary" name="ah_template_operation" value="save">保存模板</button></form>';
    $preview = render_template($template, ['{order_number}'=>'1024','{first_name}'=>'Alex','{items}'=>'The Heritage Briefcase × 1','{total}'=>'AUD 259.00','{carrier}'=>'Australia Post','{tracking_number}'=>'EXAMPLE1024','{tracking_url}'=>'https://auspost.com.au/mypost/track/']);
    echo '<h3>示例订单预览</h3><p><strong>'.esc_html($preview['subject']).'</strong></p>'.order_mail_card($type, $preview['body']).'</section>';
}

add_action('woocommerce_admin_order_data_after_shipping_address', static function ($order) {
    if (!$order->is_paid() || $order->get_meta('_ozpb_receiver') === 'yes') { return; }
    $url = add_query_arg(['page'=>'ah-shipment', 'order_id'=>$order->get_id()], admin_url('admin.php'));
    echo '<p><a class="button" href="'.esc_url($url).'">发货与物流通知</a></p>';
});

add_action('admin_menu', static function () {
    add_submenu_page('woocommerce', '发货与物流通知', '发货与物流通知', 'edit_shop_orders', 'ah-shipment', __NAMESPACE__.'\\shipment_page');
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
    $shipment = (array)$order->get_meta('_ah_shipment');
    $recipient = wp_get_environment_type() === 'production' ? $order->get_billing_email() : settings()['recipient'];
    echo '<div class="wrap"><h1>发货与物流通知 · #'.esc_html($order->get_order_number()).'</h1><p><a href="'.esc_url($order->get_edit_order_url()).'">返回订单</a></p>';
    $states = ['saved'=>'物流信息已保存。','sending'=>'发送结果待核对。请先检查 Gmail 已发送邮件。','failed'=>'物流信息已保存，邮件发送失败。请检查 Gmail 连接后重试。','sent'=>'Gmail 已接受此发货通知。'];
    if (isset($states[$shipment['state'] ?? ''])) { echo '<p>'.esc_html($states[$shipment['state']]).'</p>'; }
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
    wp_nonce_field('ah_ship_'.$order->get_id());
    echo '<input type="hidden" name="action" value="ah_ship"><input type="hidden" name="order_id" value="'.esc_attr($order->get_id()).'">';
    foreach (['carrier'=>'承运商','number'=>'快递单号','url'=>'物流查询链接（选填，https）'] as $key=>$label) {
        printf('<p><label>%s<br><input class="regular-text" type="%s" name="%s" %s value="%s"></label></p>',esc_html($label),$key==='url'?'url':'text',esc_attr($key),$key==='url'?'':'required',esc_attr($shipment[$key] ?? ''));
    }
    echo '<p>通知收件人：<strong>'.esc_html($recipient).'</strong></p><button class="button" name="op" value="save">仅保存物流</button> <button class="button button-primary" name="op" value="notify">通知买家并完成订单</button></form></div>';
}

// The shipment message already confirms fulfillment, including for queued Woo emails.
add_filter('woocommerce_email_enabled_customer_completed_order', static function ($enabled, $order) {
    return $order instanceof \WC_Order && $order->get_meta('_ah_completed_by_shipment') === 'yes' ? false : $enabled;
}, 10, 2);

add_action('woocommerce_order_status_changed', static function ($id, $from, $to, $order) {
    if ($from === 'completed' && $to !== 'completed' && $order->get_meta('_ah_completed_by_shipment')) {
        $order->delete_meta_data('_ah_completed_by_shipment');
        $order->save_meta_data();
    }
}, 10, 4);

add_action('admin_post_ah_ship', static function () {
    global $wpdb;
    $id = absint($_POST['order_id'] ?? 0);
    check_admin_referer('ah_ship_'.$id);
    $carrier = sanitize_text_field(wp_unslash($_POST['carrier'] ?? ''));
    $number = sanitize_text_field(wp_unslash($_POST['number'] ?? ''));
    $url = trim(wp_unslash($_POST['url'] ?? ''));
    $notify = ($_POST['op'] ?? '') === 'notify';
    if (!$carrier || !$number || ($url && (wp_parse_url($url, PHP_URL_SCHEME) !== 'https' || !wp_http_validate_url($url)))) {
        wp_die('请填写承运商、单号和有效的 HTTPS 查询链接。');
    }
    $lock = 'ah_shipment_'.$wpdb->prefix.$id;
    if ((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock)) !== 1) { wp_die('此订单正在处理，请稍后刷新。'); }
    $redirect = add_query_arg(['page'=>'ah-shipment','order_id'=>$id],admin_url('admin.php'));
    try {
        $order = shipment_order($id);
        $recipient = $order->get_billing_email();
        $fingerprint = hash('sha256', wp_json_encode([$carrier,$number,$url,$recipient]));
        $history = (array)($order->get_meta('_ah_shipment_notices') ?: []);
        $shipment = compact('carrier','number','url') + ['state'=>$history[$fingerprint] ?? 'saved'];
        $order->update_meta_data('_ah_shipment',$shipment);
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
                $order->update_meta_data('_ah_shipment',$shipment);
                $order->update_meta_data('_ah_shipment_notices',$history);
                $order->save_meta_data();
            };
            $record('sending');
            $record(send($mail['subject'],$mail['body'],$recipient,'shipped') ? 'sent' : 'failed');
            if ($shipment['state'] === 'sent') { $order->add_order_note('发货通知已提交：'.$carrier.' '.$number); }
        }
        if ($notify && $shipment['state'] === 'sent') {
            if (!$order->has_status('completed')) {
                $order->update_meta_data('_ah_completed_by_shipment', 'yes');
                if (!$order->update_status('completed', '发货通知已提交。')) {
                    wp_die('发货邮件已提交，但订单状态更新失败。请返回后用相同物流信息重试。');
                }
            }
            $redirect = $order->get_edit_order_url();
        }
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
    wp_safe_redirect($redirect);
    exit;
});
