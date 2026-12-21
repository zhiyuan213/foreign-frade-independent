<?php
defined('ABSPATH') || exit;

add_action('admin_menu', function () {
    $screen = add_submenu_page('woocommerce', '叮单来啦', '叮单来啦', 'manage_woocommerce', 'ddll', 'ddll_admin_page');
    add_action("load-$screen", function () {
        wp_enqueue_style('ddll-settings', plugins_url('admin.css', __FILE__), [], '1.3.0');
    });
});

// Show the template on the shipping screens registered by the team's WooCommerce extensions.
add_action('admin_notices', function () {
    $screen = get_current_screen();
    if (!$screen || !in_array($screen->id, ['woocommerce_page_oz-a-shipment', 'woocommerce_page_ah-shipment'], true)
        || !current_user_can('edit_shop_orders')) {
        return;
    }
    echo '<p><a class="button" download="叮单来啦-批量发货模板.xlsx" href="'
        . esc_url(plugins_url('shipping-template.xlsx', __FILE__)) . '">下载发货模板（Excel）</a></p>';
});

function ddll_manage() {
    if (!current_user_can('manage_woocommerce')) {
        wp_send_json_error(['message' => '无权管理本站订阅。'], 403);
    }
    check_ajax_referer('ddll_manage', 'nonce');
    $operation = isset($_POST['operation']) && is_string($_POST['operation']) ? wp_unslash($_POST['operation']) : '';
    $allowed = ['pair/start', 'pair/status', 'pair/confirm', 'bindings/list', 'bindings/remove', 'deliveries/list'];
    if (!in_array($operation, $allowed, true)) {
        wp_send_json_error(['message' => '未知操作。'], 400);
    }
    $input = [];
    if (strpos($operation, 'pair/') === 0) {
        $session = wp_get_session_token();
        if (!$session) {
            wp_send_json_error(['message' => '请重新登录。'], 403);
        }
        $input = ['actor' => (string) get_current_user_id(), 'session' => hash('sha256', $session)];
    }
    $field = $operation === 'bindings/remove' ? 'id' : (in_array($operation, ['pair/status', 'pair/confirm'], true) ? 'token' : '');
    if ($field) {
        $value = isset($_POST[$field]) && is_string($_POST[$field]) ? wp_unslash($_POST[$field]) : '';
        if ($value === '' || strlen($value) > 256) {
            wp_send_json_error(['message' => '缺少有效参数。'], 400);
        }
        $input[$field] = $value;
    }
    $result = ddll_request('/v1/' . $operation, $input);
    if (is_wp_error($result)) {
        wp_send_json_error(['message' => $result->get_error_message()], 502);
    }
    wp_send_json_success($result);
}
add_action('wp_ajax_ddll_manage', 'ddll_manage');

add_action('admin_post_ddll_save_statuses', function () {
    if (!current_user_can('manage_woocommerce')) {
        wp_die('无权设置本站推送。', '', ['response' => 403]);
    }
    check_admin_referer('ddll_save_statuses');
    $input = $_POST['statuses'] ?? [];
    if (!is_array($input) || array_diff($input, array_keys(ddll_status_labels()))) {
        wp_die('无效的订单状态。', '', ['response' => 400]);
    }
    if (in_array('pending', $input, true) && !in_array('pending', get_option('ddll_statuses', []), true)) {
        update_option('ddll_pending_since', time(), false);
    }
    update_option('ddll_statuses', array_values(array_intersect(array_keys(ddll_status_labels()), $input)), false);
    wp_safe_redirect(admin_url('admin.php?page=ddll&statuses_saved=1'));
    exit;
});

function ddll_admin_page() {
    if (!current_user_can('manage_woocommerce')) {
        wp_die('无权管理本站订阅。', '', ['response' => 403]);
    }
    ?>
    <div class="wrap ddll-console">
        <header class="ddll-mast">
            <img src="<?php echo esc_url(plugins_url('brand.jpg', __FILE__)); ?>" alt="" width="52" height="52">
            <div><h1>叮单来啦</h1><p><?php echo esc_html(get_bloginfo('name')); ?></p></div>
            <span class="ddll-connection"><?php echo ddll_configured() ? '店铺已接入' : '待接入'; ?></span>
        </header>
        <?php if (!ddll_configured()) : ?>
            <?php if (current_user_can('manage_options')) : ?>
                <form class="ddll-card ddll-enroll" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="ddll_enroll">
                    <?php wp_nonce_field('ddll_enroll'); ?>
                    <p><label for="ddll-code">一次性站点接入码</label></p>
                    <input id="ddll-code" class="regular-text" type="password" name="code" required autocomplete="off" spellcheck="false">
                    <p>请粘贴通知中心管理员为本站签发的接入码。</p>
                    <?php submit_button('接入通知中心'); ?>
                </form>
            <?php else : ?>
                <p>请联系本站管理员输入接入码。</p>
            <?php endif; ?>
        <?php else : ?>
            <div class="ddll-grid"><section class="ddll-card">
            <h2>推送状态</h2><p class="ddll-help">选择需要提醒的订单状态，每笔订单在每个状态只提醒一次。</p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="ddll_save_statuses">
                <?php wp_nonce_field('ddll_save_statuses'); ?>
                <div class="ddll-options"><?php foreach (ddll_status_labels() as $value => $label) : ?>
                    <label class="ddll-option"><span><?php echo esc_html($label); ?></span><input type="checkbox" name="statuses[]" value="<?php echo esc_attr($value); ?>" <?php checked(in_array($value, get_option('ddll_statuses', []), true)); ?>></label>
                <?php endforeach; ?></div>
                <p class="ddll-hint">正式启用后生效，全部取消可暂停本站提醒。</p>
                <?php submit_button('保存设置', 'primary', 'submit', false); ?>
                <?php if (isset($_GET['statuses_saved'])) : ?><p role="status">推送状态已保存。</p><?php endif; ?>
            </form>
            </section><section class="ddll-card ddll-pair-card"><h2>微信绑定</h2>
            <p>用接收提醒的微信扫码关注「叮单来啦」，然后回到这里确认绑定。</p>
            <button type="button" id="ddll-start" class="button button-primary">生成绑定二维码</button>
            <div id="ddll-pair">
                <p><img hidden id="ddll-qr" width="180" height="180" alt="微信绑定二维码" referrerpolicy="no-referrer"></p>
                <p id="ddll-state" role="status"></p>
                <button type="button" hidden id="ddll-status" class="button">查询扫码状态</button>
                <button type="button" hidden id="ddll-confirm" class="button button-primary">确认绑定这个微信</button>
            </div>
            </section></div>
            <section class="ddll-card ddll-records"><div class="ddll-section-head"><h2>本站订阅</h2>
            <button type="button" id="ddll-refresh" class="button">刷新列表</button></div>
            <p id="ddll-feedback" role="status"></p><div class="ddll-scroll">
            <table class="ddll-table"><thead><tr><th>后台用户 ID</th><th>绑定时间</th><th>操作</th></tr></thead><tbody id="ddll-bindings"></tbody></table>
            </div></section><section class="ddll-card ddll-records"><h2>最近投递</h2><div class="ddll-scroll">
            <table class="ddll-table"><thead><tr><th>订单号</th><th>订单状态</th><th>接收人后台 ID</th><th>投递结果</th><th>原因或微信消息 ID</th><th>更新时间</th></tr></thead><tbody id="ddll-deliveries"></tbody></table>
            </div></section>
            <?php
            wp_enqueue_script('ddll-admin', plugins_url('admin.js', __FILE__), [], '1.3.9', true);
            wp_localize_script('ddll-admin', 'ddllAdmin', [
                'url' => admin_url('admin-ajax.php'), 'nonce' => wp_create_nonce('ddll_manage'),
            ]);
        endif; ?>
    </div>
    <?php
}
