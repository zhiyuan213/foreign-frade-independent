<?php
/**
 * Plugin Name: OZ Failed Mail Admin
 * Description: Review and retry failed Fluent SMTP messages from WooCommerce.
 */
defined('ABSPATH') || exit;

add_action('admin_menu', static function () {
    add_menu_page('失败邮件补发', '失败邮件补发', 'manage_options', 'oz-failed-mail', 'oz_failed_mail_page', 'dashicons-email-alt', 58);
});

function oz_failed_mail_page() {
    if (!current_user_can('manage_options')) { wp_die(esc_html__('Permission denied.')); }
    global $wpdb;
    $table = $wpdb->prefix . 'fsmpt_email_logs';
    echo '<div class="wrap"><h1>失败邮件补发</h1>';
    if (!class_exists('\\FluentMail\\App\\Models\\Logger') || $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
        echo '<div class="notice notice-error"><p>邮件日志不可用，请检查 Fluent SMTP 是否启用。</p></div></div>'; return;
    }
    $notice = sanitize_key(wp_unslash($_GET['mail_result'] ?? ''));
    $messages = [
        'sent' => ['success', '邮件已提交给发信服务，请注意这不代表已送达收件箱。'],
        'failed' => ['error', '重发失败，记录仍保留在列表中。请检查发件账号授权和 Fluent SMTP 日志。'],
        'busy' => ['warning', '该邮件正在重发，请稍后刷新。'],
        'changed' => ['warning', '记录不存在或状态已改变，请刷新列表。'],
        'attachments' => ['error', '原邮件的附件不可用，未发送。请在 Fluent SMTP 日志中检查附件。'],
        'config' => ['error', '当前默认发件账号不可用，请先检查 Fluent SMTP 设置。'],
    ];
    if (isset($messages[$notice])) {
        echo '<div class="notice notice-' . esc_attr($messages[$notice][0]) . '"><p>' . esc_html($messages[$notice][1]) . '</p></div>';
    }
    $per_page = 25;
    $page = max(1, (int)($_GET['paged'] ?? 1));
    $count = (int)$wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE status = 'failed' OR (status = 'sent' AND retries > 0)");
    $pages = max(1, (int)ceil($count / $per_page));
    $page = min($page, $pages);
    $rows = $wpdb->get_results($wpdb->prepare("SELECT id, `to`, subject, response, created_at, retries, status, updated_at FROM {$table} WHERE status = %s OR (status = %s AND retries > 0) ORDER BY id DESC LIMIT %d OFFSET %d", 'failed', 'sent', $per_page, ($page - 1) * $per_page));
    $settings = get_option('fluentmail-settings', []);
    $days = absint($settings['misc']['log_saved_interval_days'] ?? 0);
    echo '<p>共 ' . esc_html((string)$count) . ' 条失败或已补发记录。重发前请核对订单状态和收件人；旧待付款邮件可能已过时。</p>';
    if ($days) echo '<p>日志保留期限：' . esc_html((string)$days) . ' 天（由 Fluent SMTP 设置）。</p>';
    echo '<table class="widefat striped"><thead><tr><th>时间（站点时区）</th><th>收件人</th><th>主题</th><th>状态 / 失败原因</th><th>重试</th><th>操作</th></tr></thead><tbody>';
    if (!$rows) echo '<tr><td colspan="6">目前没有失败或已补发邮件。</td></tr>';
    foreach ($rows as $row) {
        $recipients = maybe_unserialize($row->to);
        $names = [];
        foreach ((array)$recipients as $recipient) {
            if (is_array($recipient)) $names[] = (string)($recipient['email'] ?? '');
            elseif (is_string($recipient)) $names[] = $recipient;
        }
        $response = maybe_unserialize($row->response);
        $error = is_array($response) ? (string)($response['message'] ?? '') : '';
        if (stripos($error, 'Token has been expired or revoked') !== false || stripos($error, 'invalid_grant') !== false) $error = '邮箱授权已失效，请重新连接发件账号。';
        elseif ($error !== '') $error = '发送服务报告错误；详情请查看 Fluent SMTP 日志。';
        else $error = '请查看 Fluent SMTP 日志。';
        echo '<tr><td>' . esc_html($row->created_at) . '</td><td>' . esc_html(implode(', ', array_filter($names))) . '</td><td>' . esc_html($row->subject) . '</td>';
        if ($row->status === 'sent') {
            echo '<td><strong style="color:#087443">已补发</strong>' . ($row->updated_at ? '<br><small>' . esc_html($row->updated_at) . '</small>' : '') . '</td><td>' . esc_html((string)$row->retries) . '</td><td>已提交给发信服务</td></tr>';
            continue;
        }
        echo '<td><strong style="color:#b32d2e">发送失败</strong><br>' . esc_html($error) . '</td><td>' . esc_html((string)$row->retries) . '</td><td><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="oz_retry_failed_mail"><input type="hidden" name="mail_id" value="' . esc_attr((string)$row->id) . '">';
        wp_nonce_field('oz_retry_failed_mail_' . $row->id);
        echo '<button class="button button-primary" type="submit">重新发送</button></form></td></tr>';
    }
    echo '</tbody></table>';
    if ($pages > 1) echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post(paginate_links(['base' => add_query_arg('paged', '%#%', admin_url('admin.php?page=oz-failed-mail')), 'format' => '', 'current' => $page, 'total' => $pages])) . '</div></div>';
    echo '</div>';
}

add_action('admin_post_oz_retry_failed_mail', 'oz_retry_failed_mail');
function oz_retry_failed_mail() {
    if (!current_user_can('manage_options')) wp_die(esc_html__('Permission denied.'));
    $id = absint($_POST['mail_id'] ?? 0);
    check_admin_referer('oz_retry_failed_mail_' . $id);
    $result = 'changed';
    global $wpdb;
    $lock = 'oz_mail_retry_' . $id;
    if ($id && class_exists('\\FluentMail\\App\\Models\\Logger')) {
        if ((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock)) !== 1) {
            $result = 'busy';
        } else {
            try {
                $logger = new \FluentMail\App\Models\Logger();
                $row = $logger->find($id);
                if (is_array($row) && ($row['status'] ?? '') === 'failed') {
                    $attachments = $logger::describeAttachments(maybe_unserialize($row['attachments'] ?? []));
                    $missing = false;
                    foreach ((array)$attachments as $attachment) if (($attachment['status'] ?? '') !== 'ok') $missing = true;
                    $connection = function_exists('fluentMailDefaultConnection') ? fluentMailDefaultConnection() : [];
                    $sender = sanitize_email($connection['sender_email'] ?? '');
                    if ($missing) $result = 'attachments';
                    elseif (!$sender || !is_email($sender)) $result = 'config';
                    else {
                        $force_sender = static function () use ($sender) { return $sender; };
                        add_filter('wp_mail_from', $force_sender, PHP_INT_MAX);
                        try {
                            // check_realtime preserves failed status if the transport rejects the message.
                            $outcome = $logger->resendEmailFromLog($id, 'check_realtime');
                            $result = !empty($outcome['resend_succeeded']) ? 'sent' : 'failed';
                        } finally { remove_filter('wp_mail_from', $force_sender, PHP_INT_MAX); }
                    }
                }
            } catch (Throwable $e) { $result = 'failed'; }
            finally { $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock)); }
        }
    }
    wp_safe_redirect(add_query_arg('mail_result', $result, admin_url('admin.php?page=oz-failed-mail')));
    exit;
}
