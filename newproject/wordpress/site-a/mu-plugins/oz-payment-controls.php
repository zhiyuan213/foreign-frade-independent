<?php
/** Plugin Name: OZ Payment Visibility Controls */
namespace OzPaymentControls;
defined('ABSPATH') || exit;

const OPTION = 'oz_payment_visibility';
const LINK = 'oz_paypal_whatsapp';
const LINK_SETTINGS = 'woocommerce_' . LINK . '_settings';
const METHODS = ['oz_flypay' => '飞来汇 FlyPay', 'ozpb' => 'PayPal', LINK => 'PayPal by Link（WhatsApp）'];

// Keep WooCommerce's enabled flag as the only source for classic and block checkout.
add_filter('woocommerce_settings_api_form_fields_' . LINK, static function (array $fields): array {
    unset($fields['enabled']);
    return ['visibility_help' => [
        'type' => 'title',
        'title' => 'PayPal by Link',
        'description' => '<a href="' . esc_url(admin_url('admin.php?page=oz-payment-controls')) . '">前往支付方式开关管理启用状态</a>',
    ]] + $fields;
});

function settings(): array {
    $saved = get_option(OPTION, []);
    $saved = is_array($saved) ? $saved : [];
    $saved[LINK] = get_option(LINK_SETTINGS, [])['enabled'] ?? 'no';
    return array_merge(array_fill_keys(array_keys(METHODS), 'yes'), array_intersect_key($saved, METHODS));
}

function visible_gateways(array $gateways): array {
    foreach (settings() as $id => $enabled) {
        if ($enabled !== 'yes') unset($gateways[$id]);
    }
    // WooCommerce selects the first available gateway for a new checkout session.
    // Preserve a customer's explicit selection on subsequent checkout updates.
    if (isset($gateways['oz_flypay'])) {
        $gateways = ['oz_flypay' => $gateways['oz_flypay']] + $gateways;
    }
    return $gateways;
}
add_filter('woocommerce_available_payment_gateways', __NAMESPACE__ . '\\visible_gateways', 100);

add_action('admin_menu', static function () {
    add_submenu_page('woocommerce', '支付方式开关', '支付方式开关', 'manage_woocommerce', 'oz-payment-controls', __NAMESPACE__ . '\\page');
});

function save(): void {
    if (!current_user_can('manage_woocommerce')) wp_die('无权限');
    check_admin_referer('oz_payment_visibility_save');
    $value = [];
    foreach (METHODS as $id => $label) {
        $value[$id] = (isset($_POST[$id]) && $_POST[$id] === 'yes') ? 'yes' : 'no';
    }
    // Older open forms do not include the link gateway.
    if (isset($_POST['has_link_control'])) {
        $link = get_option(LINK_SETTINGS, []);
        if (!is_array($link)) wp_die('PayPal by Link 配置异常，未保存。');
        $link['enabled'] = $value[LINK];
        update_option(LINK_SETTINGS, $link);
    }
    unset($value[LINK]);
    update_option(OPTION, $value, false);
    wp_safe_redirect(admin_url('admin.php?page=oz-payment-controls&saved=1'));
    exit;
}
add_action('admin_post_oz_payment_visibility_save', __NAMESPACE__ . '\\save');

function page(): void {
    if (!current_user_can('manage_woocommerce')) wp_die('无权限');
    $value = settings();
    $gateways = function_exists('WC') ? WC()->payment_gateways()->payment_gateways() : [];
    $ready = class_exists('OZPB\\Settings') && \OZPB\Settings::role() === 'source' && \OZPB\Settings::ready() && \OZPB\Settings::get('enabled') === 'yes';
    ?>
    <div class="wrap">
        <h1>支付方式开关</h1>
        <p>管理新结账页的付款入口。PayPal by Link 通过 WhatsApp 获取付款链接，可独立于普通 PayPal 开关使用。</p>
        <?php if (isset($_GET['saved'])) : ?><div class="notice notice-success is-dismissible"><p>支付方式显示设置已保存。</p></div><?php endif; ?>
        <?php if (!$ready) : ?><div class="notice notice-warning"><p>跨站支付总开关未开启或连接配置不完整；这会影响普通 PayPal 和飞来汇，不影响 PayPal by Link。请先检查 <a href="<?php echo esc_url(admin_url('admin.php?page=ozpb')); ?>">跨站支付配置</a>。</p></div><?php endif; ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="max-width:900px">
            <input type="hidden" name="action" value="oz_payment_visibility_save">
            <input type="hidden" name="has_link_control" value="1">
            <?php wp_nonce_field('oz_payment_visibility_save'); ?>
            <table class="widefat striped" style="margin-top:20px">
                <thead><tr><th scope="col">支付方式</th><th scope="col">是否显示</th><th scope="col">当前状态</th></tr></thead>
                <tbody>
                <?php foreach (METHODS as $id => $label) :
                    $gateway = $gateways[$id] ?? null;
                    $status = $value[$id] !== 'yes' ? '已隐藏' : (!$gateway ? '插件未加载' : ($gateway->is_available() ? '已开启，可供结账选择' : '已开启，但基础配置或当前币种不可用'));
                    ?>
                    <tr>
                        <th scope="row" style="padding:20px 12px"><?php echo esc_html($label); ?></th>
                        <td style="padding:20px 12px"><label><input type="checkbox" name="<?php echo esc_attr($id); ?>" value="yes" <?php checked($value[$id], 'yes'); ?>> 显示此支付方式</label></td>
                        <td style="padding:20px 12px"><?php echo esc_html($status); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php submit_button('保存支付方式设置'); ?>
        </form>
        <p>关闭全部开关后，结账页将不再提供以上三种支付方式。</p>
        <p>这里管理付款入口的显示，不取消已有订单，也不会关闭已打开的外部收银台或停用到账通知。</p>
        <p>生产环境、收款账号及连接信息仍在 <a href="<?php echo esc_url(admin_url('admin.php?page=ozpb')); ?>">WooCommerce → 跨站支付</a> 和收款站后台配置，无需在日常切换时修改。</p>
    </div>
    <?php
}
