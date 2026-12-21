<?php
/** Plugin Name: OZ 像素设置 */
if (!defined('ABSPATH') && !defined('OZ_TIKTOK_TEST')) { return; }

function oz_pixel_tiktok_value($key, $default = '') {
    $settings = get_option('oz_tiktok_settings', []);
    if (is_array($settings) && array_key_exists($key, $settings) && (in_array($key, ['enabled','test_event_code'], true) || $settings[$key] !== '')) return $settings[$key];
    $constant = 'OZ_TIKTOK_'.strtoupper($key);
    return defined($constant) ? constant($constant) : $default;
}
function oz_pixel_sanitize_tiktok($input) {
    $old = get_option('oz_tiktok_settings', []);
    $old = is_array($old) ? $old : [];
    $input = is_array($input) ? $input : [];
    $enabled = !empty($input['enabled']);
    $pixel = sanitize_text_field($input['pixel_id'] ?? '');
    $hosts = strtolower(sanitize_text_field($input['allowed_hosts'] ?? ''));
    $consent = sanitize_text_field($input['consent_mode'] ?? 'denied');
    $token = sanitize_text_field($input['access_token'] ?? '');
    $test = sanitize_text_field($input['test_event_code'] ?? '');
    $host_list = array_filter(array_map('trim', explode(',', $hosts)), 'strlen');
    $valid_hosts = true;
    foreach ($host_list as $host) {
        if (strlen($host) > 253 || !preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $host)) $valid_hosts = false;
    }
    if (($enabled && ($pixel === '' || !$host_list)) || ($pixel !== '' && !preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $pixel)) || !$valid_hosts || !in_array($consent, ['grant','denied'], true)) {
        add_settings_error('oz_tiktok_settings', 'invalid', '配置无效：启用时需填写像素 ID 和允许域名；域名不含协议、端口或路径。原设置已保留。');
        return $old;
    }
    return ['enabled'=>$enabled, 'pixel_id'=>$pixel, 'allowed_hosts'=>implode(',',array_unique($host_list)), 'consent_mode'=>$consent, 'access_token'=>$token !== '' ? $token : ($old['access_token'] ?? ''), 'test_event_code'=>$test];
}
add_action('admin_menu', static function () {
    add_menu_page('像素设置','像素设置','manage_options','oz-pixel-settings','oz_pixel_settings_page','dashicons-chart-line',4.1);
});
add_action('admin_init', static function () {
    register_setting('oz_tiktok_settings_group','oz_tiktok_settings',['type'=>'array','sanitize_callback'=>'oz_pixel_sanitize_tiktok','default'=>[]]);
});
function oz_pixel_settings_page() {
    if (!current_user_can('manage_options')) return;
    $tab = isset($_GET['tab']) && $_GET['tab'] === 'meta' ? 'meta' : 'tiktok';
    $url = admin_url('admin.php?page=oz-pixel-settings');
    echo '<div class="wrap oz-pixel-admin"><style>
    .oz-pixel-admin{max-width:1120px;margin:24px 24px 40px 4px;color:#15262e;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif}.oz-pixel-admin *{box-sizing:border-box}
    .oz-pixel-admin .oz-pixel-header{background:#192e37;border-radius:10px;padding:24px 28px;color:#fff}.oz-pixel-admin .oz-pixel-header h1{color:#fff;font-size:24px;font-weight:600;line-height:1.3;margin:0;padding:0}.oz-pixel-admin .oz-pixel-header p{color:#cad8d9;margin:8px 0 0;font-size:13px}
    .oz-pixel-admin .oz-pixel-content{margin-top:20px;background:#fff;border:1px solid #e1e7ea;border-radius:9px;padding:24px}.oz-pixel-admin .nav-tab-wrapper{display:flex;gap:4px;padding:4px;margin:0 0 24px;border:0;background:#edf1f2;border-radius:8px;width:max-content;max-width:100%}.oz-pixel-admin .nav-tab{float:none;margin:0;border:0;border-radius:5px;background:transparent;color:#40565d;font-size:13px;padding:8px 20px}.oz-pixel-admin .nav-tab-active{background:#fff;color:#176d5b;box-shadow:0 1px 4px #102b3614}
    .oz-pixel-admin .wrap{margin:0}.oz-pixel-admin h2,.oz-pixel-admin .wrap h1{font-size:18px;font-weight:600;color:#15262e;margin:0 0 8px;padding:0}.oz-pixel-admin p{color:#60737b;line-height:1.6}.oz-pixel-admin .form-table{margin-top:16px;border-top:1px solid #edf1f2}.oz-pixel-admin .form-table th,.oz-pixel-admin .form-table td{padding:18px 16px 18px 0;border-bottom:1px solid #edf1f2;vertical-align:top}.oz-pixel-admin .form-table th{color:#243a42;font-weight:600}.oz-pixel-admin .form-table input[type=text],.oz-pixel-admin .form-table input[type=password],.oz-pixel-admin .form-table select{max-width:100%;min-height:38px;border:1px solid #cbd7d7;border-radius:5px}.oz-pixel-admin .description{font-size:12px;color:#63777d}.oz-pixel-admin .button-primary{background:#176d5b;border-color:#176d5b;min-height:38px;padding:0 16px}.oz-pixel-admin .button-primary:hover{background:#115847;border-color:#115847}.oz-pixel-admin a:focus-visible,.oz-pixel-admin input:focus-visible,.oz-pixel-admin select:focus-visible{outline:2px solid #176d5b;outline-offset:2px}
    @media(max-width:782px){.oz-pixel-admin{margin:16px 12px 32px 0}.oz-pixel-admin .oz-pixel-header,.oz-pixel-admin .oz-pixel-content{padding:20px}.oz-pixel-admin .form-table th{padding:16px 0 4px;border:0}.oz-pixel-admin .form-table td{padding:4px 0 16px}.oz-pixel-admin .form-table input.regular-text{width:100%}}
    </style><header class="oz-pixel-header"><h1>像素设置</h1><p>管理 TikTok 和 Meta 像素及事件上报</p></header><div class="oz-pixel-content"><nav class="nav-tab-wrapper" aria-label="像素平台">';
    foreach (['tiktok'=>'TikTok','meta'=>'Meta'] as $key=>$label) {
        echo '<a class="nav-tab'.($tab === $key ? ' nav-tab-active' : '').'" href="'.esc_url(add_query_arg('tab',$key,$url)).'">'.esc_html($label).'</a>';
    }
    echo '</nav>';
    if ($tab === 'meta') {
        if (class_exists('Meta_Pixel_Privacy')) Meta_Pixel_Privacy::instance()->render_settings_page();
        else echo '<p>Meta 像素插件未加载。</p>';
        echo '</div></div>'; return;
    }
    if (!class_exists('Oz_TikTok_Pixel')) { echo '<p>TikTok 像素插件未加载。</p></div></div>'; return; }
    settings_errors('oz_tiktok_settings');
    echo '<h2>TikTok Pixel 与 Events API</h2><p>保存后生效。未在后台设置的值继续使用服务器配置；访问令牌留空则保留已有令牌。</p><form method="post" action="options.php">';
    settings_fields('oz_tiktok_settings_group');
    $id = (string)oz_pixel_tiktok_value('pixel_id');
    $hosts = (string)oz_pixel_tiktok_value('allowed_hosts');
    $consent = (string)oz_pixel_tiktok_value('consent_mode','denied');
    $test = (string)oz_pixel_tiktok_value('test_event_code');
    echo '<table class="form-table" role="presentation"><tr><th scope="row">启用 TikTok</th><td><label><input type="checkbox" name="oz_tiktok_settings[enabled]" value="1" '.checked((bool)oz_pixel_tiktok_value('enabled',false),true,false).'> 启用像素和事件上报</label></td></tr>';
    echo '<tr><th scope="row"><label for="oz-tt-id">像素 ID</label></th><td><input class="regular-text" id="oz-tt-id" name="oz_tiktok_settings[pixel_id]" value="'.esc_attr($id).'"></td></tr>';
    echo '<tr><th scope="row"><label for="oz-tt-token">Events API 访问令牌</label></th><td><input class="regular-text" id="oz-tt-token" type="password" name="oz_tiktok_settings[access_token]" value="" autocomplete="new-password"><p class="description">'.(oz_pixel_tiktok_value('access_token') ? '已配置；留空保留现有令牌。' : '未配置；仅浏览器像素可运行。').'</p></td></tr>';
    echo '<tr><th scope="row"><label for="oz-tt-hosts">允许入口域名</label></th><td><input class="regular-text" id="oz-tt-hosts" name="oz_tiktok_settings[allowed_hosts]" value="'.esc_attr($hosts).'"><p class="description">多个域名用英文逗号分隔，不含协议、端口或路径。</p></td></tr>';
    echo '<tr><th scope="row"><label for="oz-tt-consent">默认同意状态</label></th><td><select id="oz-tt-consent" name="oz_tiktok_settings[consent_mode]"><option value="grant" '.selected($consent,'grant',false).'>默认发送事件</option><option value="denied" '.selected($consent,'denied',false).'>访客同意后发送</option></select></td></tr>';
    echo '<tr><th scope="row"><label for="oz-tt-test">Test Events 代码</label></th><td><input class="regular-text" id="oz-tt-test" name="oz_tiktok_settings[test_event_code]" value="'.esc_attr($test).'"><p class="description">仅在测试时填写；留空可关闭测试代码。</p></td></tr></table>';
    submit_button('保存 TikTok 设置');
    echo '</form></div></div>'; 
}
