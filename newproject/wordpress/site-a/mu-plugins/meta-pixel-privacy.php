<?php
/**
 * Plugin Name: Meta Pixel — Privacy First
 * Description: Meta Pixel + Conversions API（CAPI），隐私优先。关闭自动高级匹配(autoConfig)、Limited Data Use(LDU)、Consent Mode v2、SHA-256 哈希 PII、事件字段最小化、event_id 去重。代码内不含任何密钥。
 * Version:     1.1.0
 * Requires PHP: 7.4
 *
 * ---------------------------------------------------------------------
 * 密钥不写入本文件。请通过常量配置（建议放在各站点 wp-config.php）：
 *
 *   define('META_PIXEL_ID', 'YOUR_PIXEL_ID');              // 像素 ID（必填）
 *   define('META_CAPI_ACCESS_TOKEN', 'EAAB...');              // CAPI access token（启用 CAPI 时必填）
 *   define('META_PIXEL_GRAPH_VERSION', 'v21.0');              // Graph API 版本，默认 v21.0
 *   define('META_PIXEL_DEFAULT_CONSENT', 'grant');            // grant|denied，默认 grant
 *   define('META_PIXEL_ENABLE_CAPI', true);                   // true|false，默认 true
 *   define('META_PIXEL_ENABLE_LDU', true);                    // true|false，默认 true
 *   define('META_PIXEL_DEBUG', false);                        // true 时 error_log 记录 CAPI 响应
 *
 * 允许入口域名只读后台设置，没有默认值。留空 = 不限制，所有入口都上报。
 * 填写后：读 X-Forwarded-Host（RRS 入口）优先于 HTTP_HOST。
 * 浏览器事件仅按当前入口域名判断，不因历史 mpp_entry cookie 放行。
 * mpp_entry cookie 与订单 meta _mpp_entry 保留用于现有 CAPI 入口识别。
 *
 * 本地开发也可在同目录放 meta-pixel-local.php（已 gitignore，勿提交）：
 *   <?php
 *   if (!defined('META_PIXEL_ID')) define('META_PIXEL_ID', '...');
 *   if (!defined('META_CAPI_ACCESS_TOKEN')) define('META_CAPI_ACCESS_TOKEN', '...');
 *
 * 浏览器侧暴露的接口：
 *   window.ozFbq('track', 'EventName', data, options)  // 业务代码埋点
 *   window.ozSetConsent(true|false)                    // 同意横幅调用
 * ---------------------------------------------------------------------
 */

if (!defined('ABSPATH')) { exit; }

// 本地密钥文件（不纳入 git）。
$meta_pixel_local = __DIR__ . '/meta-pixel-local.php';
if (is_readable($meta_pixel_local)) {
    include $meta_pixel_local;
}

final class Meta_Pixel_Privacy {

    private static $instance = null;

    /** 待补发的 AddToCart 事件（读自 cookie，或在本次请求内累积）。 */
    private $pending_atc = array();

    public static function instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action('wp_head', array( $this, 'output_base_pixel' ), 1);
        add_action('wp_footer', array( $this, 'output_page_events' ), 20);

        // AddToCart（服务端钩子，覆盖经典表单 + Store API/React，无需动前端源码）。
        add_action('init', array( $this, 'maybe_mark_entry' ), 4);
        add_action('init', array( $this, 'capture_pending_atc' ), 5);
        add_action('woocommerce_add_to_cart', array( $this, 'on_add_to_cart' ), 10, 6);

        // 结账在 A 站：下单时把入口标记写入订单，供后续 CAPI webhook 识别。
        add_action('woocommerce_checkout_order_processed', array( $this, 'stamp_order_entry' ), 10, 1);
        add_action('woocommerce_store_api_checkout_order_processed', array( $this, 'stamp_order_entry_from_order' ), 10, 1);

        add_action('woocommerce_payment_complete', [$this, 'maybe_send_purchase']);
        add_action('woocommerce_order_status_processing', [$this, 'maybe_send_purchase']);
        add_action('woocommerce_order_status_completed', [$this, 'maybe_send_purchase']);
        add_action('mpp_deliver_purchase', [$this, 'deliver_purchase'], 10, 2);
        add_filter('woocommerce_order_actions', function ($actions) {
            if (current_user_can('manage_woocommerce')) {
                $actions['mpp_resend'] = 'Meta 像素 1：补发未确认的购买事件';
            }
            return $actions;
        });
        add_action('woocommerce_order_action_mpp_resend', function ($order) {
            if (current_user_can('manage_woocommerce')) {
                $this->deliver_purchase($order->get_id(), 0);
            }
        });

        // 后台设置页（设置 → Meta Pixel），可随时切换像素 ID / token。
        add_action('admin_menu', array( $this, 'admin_menu' ));
        add_action('admin_init', array( $this, 'admin_init' ));
    }

    /* -----------------------------------------------------------------
     * 后台设置：wp_options 优先，未填写项回退常量/过滤器
     * ----------------------------------------------------------------- */

    private static function settings() {
        $d = get_option('meta_pixel_settings', array());
        return is_array($d) ? $d : array();
    }

    private static function setting($key, $default = '') {
        $s = self::settings();
        return isset($s[$key]) && '' !== $s[$key] ? $s[$key] : $default;
    }

    public function admin_menu() {
        add_options_page(
            'Meta Pixel · Privacy First',
            'Meta Pixel',
            'manage_options',
            'meta-pixel-privacy',
            array( $this, 'render_settings_page' )
        );
    }

    public function admin_init() {
        register_setting('meta_pixel_settings_group', 'meta_pixel_settings', array(
            'type'              => 'array',
            'sanitize_callback' => array( $this, 'sanitize_settings' ),
            'default'           => array(),
        ));
    }

    public function sanitize_settings($in) {
        $in = is_array($in) ? $in : array();
        $out = array();
        $out['pixel_id'] = isset($in['pixel_id']) ? sanitize_text_field($in['pixel_id']) : '';
        $second = sanitize_text_field($in['second_pixel_id'] ?? '');
        if ($second !== '' && !ctype_digit($second)) {
            add_settings_error('meta_pixel_settings', 'invalid_second_pixel', '第二个像素 ID 只能包含数字，已保留原值。');
            $second = self::setting('second_pixel_id');
        }
        $out['second_pixel_id'] = $second;
        $out['capi_token'] = isset($in['capi_token']) ? sanitize_text_field($in['capi_token']) : '';
        $out['allowed_hosts'] = isset($in['allowed_hosts'])
            ? implode(',', self::parse_host_list($in['allowed_hosts']))
            : '';
        $consent = isset($in['default_consent']) ? $in['default_consent'] : '';
        $out['default_consent'] = in_array($consent, array( 'grant', 'denied' ), true) ? $consent : '';
        foreach (array( 'enable_capi', 'enable_ldu', 'debug' ) as $k) {
            $out[$k] = !empty($in[$k]) ? 'yes' : 'no';
        }
        return $out;
    }

    public function render_settings_page() {
        if (!current_user_can('manage_options')) {
            return;
        }
        $s = self::settings();
        $token_len = strlen((string) self::capi_token());
        ?>
        <div class="wrap">
            <h1>Meta Pixel · Privacy First</h1>
            <p>在此配置像素。保存后<b>本页设置优先</b>于代码常量/文件；未填写的字段回退到常量或默认值。改完保存即可，无需改代码。</p>
            <form method="post" action="options.php">
                <?php settings_fields('meta_pixel_settings_group'); ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="mpp_pixel_id">像素 ID</label></th>
                        <td><input id="mpp_pixel_id" class="regular-text" name="meta_pixel_settings[pixel_id]"
                            value="<?php echo esc_attr($s['pixel_id'] ?? ''); ?>" placeholder="15 位数字" />
                            <p class="description">随时改成新的像素 ID，保存后立即生效（用于 AB 站切换账号/像素）。</p></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="mpp_second_pixel">第二个像素 ID（可选）</label></th>
                        <td><input id="mpp_second_pixel" class="regular-text" inputmode="numeric" pattern="[0-9]+" name="meta_pixel_settings[second_pixel_id]"
                            value="<?php echo esc_attr($s['second_pixel_id'] ?? ''); ?>" />
                            <p class="description">与主像素一起接收页面事件。第二个像素的购买事件通过浏览器发送，无需 Token。</p></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="mpp_token">CAPI Access Token</label></th>
                        <td><input id="mpp_token" class="regular-text" type="password" name="meta_pixel_settings[capi_token]"
                            value="<?php echo esc_attr($s['capi_token'] ?? ''); ?>" autocomplete="off" />
                            <p class="description">服务端 Purchase 上报用。若留空则 CAPI 不发送（仅浏览器像素）。</p></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="mpp_hosts">允许入口域名</label></th>
                        <td><input id="mpp_hosts" class="regular-text" name="meta_pixel_settings[allowed_hosts]"
                            value="<?php echo esc_attr($s['allowed_hosts'] ?? ''); ?>" />
                            <p class="description">无默认值。留空不限制，所有入口都上报。填写后仅这些入口发浏览器像素，结账 CAPI 仍可用 mpp_entry 延续。优先读 X-Forwarded-Host。</p></td>
                    </tr>
                    <tr>
                        <th scope="row">默认同意状态</th>
                        <td><select name="meta_pixel_settings[default_consent]">
                            <option value="grant" <?php selected($s['default_consent'] ?? '', 'grant'); ?>>grant（默认发送事件）</option>
                            <option value="denied" <?php selected($s['default_consent'] ?? '', 'denied'); ?>>denied（需横幅调用 ozSetConsent(true) 才发）</option>
                        </select></td>
                    </tr>
                    <tr>
                        <th scope="row">启用 CAPI</th>
                        <td><label><input type="checkbox" name="meta_pixel_settings[enable_capi]" value="1" <?php checked($s['enable_capi'] ?? 'yes', 'yes'); ?> /> 服务端上报 Purchase（需填 token）</label></td>
                    </tr>
                    <tr>
                        <th scope="row">启用 LDU</th>
                        <td><label><input type="checkbox" name="meta_pixel_settings[enable_ldu]" value="1" <?php checked($s['enable_ldu'] ?? 'yes', 'yes'); ?> /> Limited Data Use（隐私法地区）</label></td>
                    </tr>
                    <tr>
                        <th scope="row">Debug 日志</th>
                        <td><label><input type="checkbox" name="meta_pixel_settings[debug]" value="1" <?php checked($s['debug'] ?? 'no', 'yes'); ?> /> 将 CAPI 响应写入 PHP error_log（不含 token）</label></td>
                    </tr>
                </table>
                <?php submit_button('保存设置'); ?>
            </form>
            <h2>当前生效值</h2>
            <ul>
                <li>第二个页面像素：<code><?php echo esc_html(self::second_browser_pixel() ?: '（未单独启用）'); ?></code></li>
                <li>主像素 ID：<code><?php echo esc_html(self::pixel_id() ?: '（未配置）'); ?></code></li>
                <li>CAPI Token：<code><?php echo $token_len ? '已配置（长度 ' . $token_len . '）' : '（未配置）'; ?></code></li>
                <li>允许入口：<code><?php echo esc_html(self::allowed_hosts() ? implode(', ', self::allowed_hosts()) : '（不限制）'); ?></code></li>
                <li>默认同意 <code><?php echo esc_html(self::default_consent()); ?></code> · CAPI <code><?php echo self::capi_enabled() ? '开' : '关'; ?></code> · LDU <code><?php echo self::ldu_enabled() ? '开' : '关'; ?></code> · Debug <code><?php echo self::debug() ? '开' : '关'; ?></code></li>
            </ul>
            <p class="description">说明：后台已填写的字段优先于 wp-config 常量 / B 站常量文件；留空字段回退常量。像素 ID 切换后，<code>fbevents.js</code> 与 <code>tr?id=</code> 会随下一次页面加载用新 ID。</p>
        </div>
        <?php
    }

    /* -----------------------------------------------------------------
     * 配置
     * ----------------------------------------------------------------- */

    public static function pixel_id() {
        $o = trim((string) self::setting('pixel_id'));
        if ('' !== $o) {
            return $o;
        }
        if (defined('META_PIXEL_ID')) {
            return trim((string) META_PIXEL_ID);
        }
        return trim((string) apply_filters('meta_pixel_id', ''));
    }

    private static function second_browser_pixel() {
        $second = self::setting('second_pixel_id');
        return ctype_digit($second) && $second !== self::pixel_id() ? $second : '';
    }

    public static function capi_token() {
        $o = trim((string) self::setting('capi_token'));
        if ('' !== $o) {
            return $o;
        }
        if (defined('META_CAPI_ACCESS_TOKEN')) {
            return trim((string) META_CAPI_ACCESS_TOKEN);
        }
        return trim((string) apply_filters('meta_pixel_capi_token', ''));
    }

    public static function graph_version() {
        $v = defined('META_PIXEL_GRAPH_VERSION') ? (string) META_PIXEL_GRAPH_VERSION : 'v21.0';
        return $v;
    }

    public static function default_consent() {
        $o = self::setting('default_consent');
        if (in_array($o, array( 'grant', 'denied' ), true)) {
            return $o;
        }
        $v = defined('META_PIXEL_DEFAULT_CONSENT') ? (string) META_PIXEL_DEFAULT_CONSENT : 'grant';
        return in_array($v, array( 'grant', 'denied' ), true) ? $v : 'grant';
    }

    public static function capi_enabled() {
        $o = self::setting('enable_capi');
        if (in_array($o, array( 'yes', 'no' ), true)) {
            return 'yes' === $o;
        }
        return (bool) apply_filters('meta_pixel_enable_capi', !defined('META_PIXEL_ENABLE_CAPI') || META_PIXEL_ENABLE_CAPI);
    }

    public static function ldu_enabled() {
        $o = self::setting('enable_ldu');
        if (in_array($o, array( 'yes', 'no' ), true)) {
            return 'yes' === $o;
        }
        return (bool) apply_filters('meta_pixel_enable_ldu', !defined('META_PIXEL_ENABLE_LDU') || META_PIXEL_ENABLE_LDU);
    }

    public static function debug() {
        $o = self::setting('debug');
        if (in_array($o, array( 'yes', 'no' ), true)) {
            return 'yes' === $o;
        }
        return (bool) apply_filters('meta_pixel_debug', defined('META_PIXEL_DEBUG') && META_PIXEL_DEBUG);
    }

    /**
     * 允许发像素的入口域名。只读后台设置，没有默认值。
     * 空数组 = 不限制，所有入口都上报。
     *
     * @return string[]
     */
    public static function allowed_hosts() {
        return self::parse_host_list((string) self::setting('allowed_hosts'));
    }

    /**
     * @param string $raw
     * @return string[]
     */
    public static function parse_host_list($raw) {
        $parts = preg_split('/[\s,;]+/', strtolower(trim((string) $raw)));
        $out = array();
        foreach ((array) $parts as $p) {
            $p = preg_replace('/:\d+$/', '', (string) $p);
            $p = preg_replace('#^https?://#', '', $p);
            $p = rtrim($p, '/');
            if ('' !== $p && false === strpos($p, '/')) {
                $out[] = $p;
            }
        }
        return array_values(array_unique($out));
    }

    /** 访客侧入口 Host：X-Forwarded-Host 优先（RRS），否则 HTTP_HOST。 */
    public static function request_public_host() {
        $xfh = '';
        if (!empty($_SERVER['HTTP_X_FORWARDED_HOST'])) {
            $xfh = (string) $_SERVER['HTTP_X_FORWARDED_HOST'];
        }
        $raw = $xfh !== '' ? $xfh : (string) ($_SERVER['HTTP_HOST'] ?? '');
        // 多级代理时取第一个。
        if (false !== strpos($raw, ',')) {
            $raw = trim(explode(',', $raw, 2)[0]);
        }
        $raw = strtolower(preg_replace('/:\d+$/', '', $raw));
        return $raw;
    }

    public static function host_allowed() {
        $allowed = self::allowed_hosts();
        if (!$allowed) {
            return true;
        }
        $host = self::request_public_host();
        return '' !== $host && in_array($host, $allowed, true);
    }

    public static function has_entry_cookie() {
        return !empty($_COOKIE['mpp_entry']) && '1' === (string) $_COOKIE['mpp_entry'];
    }

    /**
     * 是否应发浏览器/服务端像素事件。
     * allowlist 非空时：入口命中，或带 mpp_entry cookie（A 站结账延续）。
     */
    public static function should_track() {
        if ('' === self::pixel_id()) {
            return false;
        }
        if (!self::allowed_hosts()) {
            return true;
        }
        return self::host_allowed() || self::has_entry_cookie();
    }

    /** 浏览器像素仅允许当前入口域名，不使用历史入口 cookie。 */
    public static function should_track_browser() {
        return '' !== self::pixel_id() && self::host_allowed();
    }

    /** cookie Domain=.父域，使 shop.example.com → example.com 结账可读。 */
    public static function cookie_domain() {
        $hosts = self::allowed_hosts();
        if (!$hosts) {
            return '';
        }
        $h = $hosts[0];
        $parts = explode('.', $h);
        if (count($parts) < 2) {
            return '';
        }
        return '.' . $parts[count($parts) - 2] . '.' . $parts[count($parts) - 1];
    }

    /** 命中 allowlist 入口时刷新 mpp_entry cookie。 */
    public function maybe_mark_entry() {
        if (is_admin() || !self::allowed_hosts() || !self::host_allowed() || '' === self::pixel_id()) {
            return;
        }
        $this->write_entry_cookie();
    }

    private function write_entry_cookie() {
        if (headers_sent()) {
            return;
        }
        $opts = array(
            'expires'  => time() + 7 * (defined('DAY_IN_SECONDS') ? DAY_IN_SECONDS : 86400),
            'path'     => '/',
            'secure'   => is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
        );
        $domain = self::cookie_domain();
        if ('' !== $domain) {
            $opts['domain'] = $domain;
        }
        setcookie('mpp_entry', '1', $opts);
        $_COOKIE['mpp_entry'] = '1';
    }

    public function stamp_order_entry($order_id) {
        $order = function_exists('wc_get_order') ? wc_get_order($order_id) : null;
        if ($order) {
            $this->stamp_order_entry_from_order($order);
        }
    }

    /** @param \WC_Order|int $order */
    public function stamp_order_entry_from_order($order) {
        if (is_numeric($order) && function_exists('wc_get_order')) {
            $order = wc_get_order($order);
        }
        if (!$order || !is_object($order) || !method_exists($order, 'update_meta_data')) {
            return;
        }
        if (!self::should_track()) {
            return;
        }
        if ('grant' === self::default_consent() && '0' !== ($_COOKIE['mpp_consent'] ?? '')) {
            foreach (['fbp', 'fbc'] as $name) {
                $value = (string) ($_COOKIE['_' . $name] ?? '');
                if (preg_match('/^fb\.[0-9]+\.[0-9]{13}\.[A-Za-z0-9_-]{1,400}$/D', $value)) {
                    $order->update_meta_data('_mpp_' . $name, $value);
                }
            }
        } else {
            $order->update_meta_data('_mpp_optout', '1');
        }
        $order->update_meta_data('_mpp_entry', '1');
        $order->save();
    }

    public static function order_has_entry($order) {
        if (!$order || !is_object($order) || !method_exists($order, 'get_meta')) {
            return false;
        }
        return in_array((string) $order->get_meta('_mpp_entry'), array( '1', 'yes' ), true);
    }

    /* -----------------------------------------------------------------
     * 基础像素（wp_head）
     * ----------------------------------------------------------------- */

    public function output_base_pixel() {
        if (is_admin()) {
            return;
        }
        if (!self::should_track_browser()) {
            return;
        }
        $id = self::pixel_id();
        if ('' === $id) {
            return;
        }
        $consent = '0' === ($_COOKIE['mpp_consent'] ?? '') ? 'denied' : self::default_consent();
        $consent_js = 'grant' === $consent ? "'grant'" : "'revoke'";
        $ldu_js = self::ldu_enabled() ? "fbq('dataProcessingOptions', ['LDU'], 0, 0);" : '';
        $ids = array($id);
        $second = self::second_browser_pixel();
        if ('' !== $second) {
            $ids[] = $second;
        }
        $id_json = wp_json_encode($id);
        ?>
<script>
window.ozMetaPixel={id:<?php echo $id_json; /* phpcs:ignore */ ?>,consent:<?php echo wp_json_encode($consent); ?>};
!function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];t=b.createElement(e);t.async=!0;t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}(window,document,'script','https://connect.facebook.net/en_US/fbevents.js');
<?php echo $ldu_js; /* phpcs:ignore */ ?>
fbq('consent', <?php echo $consent_js; /* phpcs:ignore */ ?>);
<?php foreach ($ids as $browser_id) : ?>
fbq('set', 'autoConfig', false, <?php echo wp_json_encode($browser_id); ?>);
fbq('init', <?php echo wp_json_encode($browser_id); ?>);
<?php endforeach; ?>
fbq('track', 'PageView');
window.ozFbq=function(){return fbq.apply(null,arguments)};
window.ozSetConsent=function(g){g=!!g;document.cookie='mpp_consent='+(g?'1':'0')+'; Path=/; Secure; SameSite=Lax; Max-Age=31536000';fbq('consent', g?'grant':'revoke');window.ozMetaPixel.consent=g?'grant':'denied'};
</script>
<noscript><?php foreach ($ids as $browser_id) : ?><img height="1" width="1" style="display:none" src="https://www.facebook.com/tr?id=<?php echo esc_attr($browser_id); ?>&ev=PageView&noscript=1"/><?php endforeach; ?></noscript>
		<?php
    }

    /* -----------------------------------------------------------------
     * 页面级浏览器事件（wp_footer）：ViewContent / InitiateCheckout / Purchase 兜底
     * ----------------------------------------------------------------- */

    public function output_page_events() {
        if (is_admin()) {
            return;
        }
        if (!self::should_track_browser()) {
            return;
        }
        $id = self::pixel_id();
        if ('' === $id) {
            return;
        }
        $snippets = array();

        // AddToCart（服务端钩子累积，页面渲染时补发；无 PII）。
        foreach ($this->pending_atc as $ev) {
            if (empty($ev['content_ids']) || !isset($ev['value']) || !isset($ev['currency'])) {
                continue;
            }
            $snippets[] = "window.ozFbq&&window.ozFbq('track','AddToCart'," . wp_json_encode($ev) . ");";
        }

        // ViewContent：单品页（仅商品 ID + 价格，无 PII）。
        if (function_exists('is_product') && is_product()) {
            $p = wc_get_product(get_queried_object_id());
            if ($p) {
                $snippets[] = sprintf(
                    "window.ozFbq&&window.ozFbq('track','ViewContent',{content_ids:[%d],content_type:'product',value:%F,currency:%s});",
                    (int) $p->get_id(),
                    (float) wc_get_price_to_display($p),
                    wp_json_encode(function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : 'AUD')
                );
            }
        }

        // InitiateCheckout：结算页（仅金额 + 币种，无 PII）。
        if (function_exists('is_checkout') && is_checkout() && !is_order_received_page()) {
            $total = 0.0;
            $cur = 'AUD';
            if (function_exists('WC') && WC()->cart) {
                $total = (float) WC()->cart->get_total('edit');
                if (function_exists('get_woocommerce_currency')) {
                    $cur = (string) get_woocommerce_currency();
                }
            }
            $snippets[] = "window.ozFbq&&window.ozFbq('track','InitiateCheckout',{value:" . $total . ",currency:" . wp_json_encode($cur) . "});";
        }

        // 两个浏览器像素共用订单事件 ID，主像素与 CAPI 去重。
        if (function_exists('is_order_received_page') && is_order_received_page()) {
            $oid = absint(get_query_var('order-received', 0));
            $order = $oid ? wc_get_order($oid) : null;
            $key = (string) ($_GET['key'] ?? '');
            if ($order && $key !== '' && hash_equals($order->get_order_key(), $key)
                && $this->eligible_purchase($order) && time() - $order->get_date_paid()->getTimestamp() < DAY_IN_SECONDS) {
                $snippets[] = "window.ozFbq&&window.ozFbq('track','Purchase',"
                    . wp_json_encode($this->build_custom_data($order))
                    . ",{eventID:" . wp_json_encode('purchase_' . $oid) . "});";
            }
        }

        foreach ($snippets as $s) {
            echo '<script>' . $s . '</script>' . "\n";
        }
    }

    /* -----------------------------------------------------------------
     * AddToCart（服务端钩子 → 短时 cookie → 页面渲染时补发）
     * ----------------------------------------------------------------- */

    /**
     * 请求开始时读取上次残留的待补发事件并作废 cookie（避免重复触发）。
     * 之后由 on_add_to_cart 在本请求内继续累积。
     */
    public function capture_pending_atc() {
        if (empty($_COOKIE['mpp_atc'])) {
            return;
        }
        $raw = wp_unslash($_COOKIE['mpp_atc']);
        $data = json_decode($raw, true);
        if (is_array($data)) {
            $this->pending_atc = array_values(array_filter($data, 'is_array'));
        }
        $this->clear_atc_cookie();
    }

    /**
     * 加购成功（经典表单与 Store API/React 均触发此钩子）。只记商品 ID/数量/金额，无 PII。
     *
     * @param string $cart_item_key
     * @param int    $product_id
     * @param int    $quantity
     */
    public function on_add_to_cart($cart_item_key, $product_id, $quantity, $variation_id = 0, $variation = array(), $cart_item_data = array()) {
        if (!self::should_track_browser()) {
            return;
        }
        if (!function_exists('wc_get_product') || !function_exists('wc_get_price_to_display')) {
            return;
        }
        $product = wc_get_product($product_id);
        if (!$product) {
            return;
        }
        $qty = max(1, (int) $quantity);
        $unit = (float) wc_get_price_to_display($product);
        $this->pending_atc[] = array(
            'content_ids'  => array( (string) $product_id ),
            'content_type' => 'product',
            'value'        => round($unit * $qty, 2),
            'currency'     => function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : 'AUD',
            'num_items'    => $qty,
        );
        $this->write_atc_cookie($this->pending_atc);
    }

    private function cookie_opts($expires) {
        $opts = array(
            'expires'  => $expires,
            'path'     => '/',
            'secure'   => is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
        );
        $domain = self::cookie_domain();
        if ('' !== $domain) {
            $opts['domain'] = $domain;
        }
        return $opts;
    }

    private function write_atc_cookie(array $events) {
        if (headers_sent()) {
            return;
        }
        setcookie('mpp_atc', wp_json_encode($events), $this->cookie_opts(time() + 300));
    }

    private function clear_atc_cookie() {
        if (headers_sent()) {
            return;
        }
        setcookie('mpp_atc', '', $this->cookie_opts(time() - 3600));
    }

    /* -----------------------------------------------------------------
     * CAPI Purchase（服务端，PII 一律 SHA-256 哈希）
     * ----------------------------------------------------------------- */

    private function eligible_purchase($order) {
        return $order && $order->is_paid() && $order->get_date_paid()
            && time() - $order->get_date_paid()->getTimestamp() < 7 * DAY_IN_SECONDS
            && !in_array($order->get_meta('_ozpb_receiver'), ['yes', '1'], true)
            && !$order->get_meta('_mpp_optout')
            && (!self::allowed_hosts() || self::order_has_entry($order));
    }

    public function maybe_send_purchase($order_id) {
        $order = wc_get_order($order_id);
        if (!self::capi_enabled() || !$this->eligible_purchase($order)
            || get_post_meta($order_id, '_meta_pixel_purchase_sent', true)
            || get_post_meta($order_id, '_mpp_attempted', true)) {
            return;
        }
        if (!function_exists('as_enqueue_async_action')) {
            $this->deliver_purchase($order_id, 0);
            return;
        }
        if (!as_enqueue_async_action('mpp_deliver_purchase', [(int) $order_id, 0], 'meta-pixel', true)
            && !as_has_scheduled_action('mpp_deliver_purchase', [(int) $order_id, 0], 'meta-pixel')) {
            $this->deliver_purchase($order_id, 0);
        }
    }

    public function deliver_purchase($order_id, $attempt = 0) {
        global $wpdb;
        $order_id = absint($order_id);
        $lock = 'mpp_' . get_current_blog_id() . '_' . $order_id;
        if (!self::capi_enabled() || 'grant' !== self::default_consent()
            || !$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 2)', $lock))) {
            return;
        }
        try {
            $order = wc_get_order($order_id);
            if (!$this->eligible_purchase($order) || get_post_meta($order_id, '_meta_pixel_purchase_sent', true)) {
                return;
            }
            update_post_meta($order_id, '_mpp_attempted', current_time('mysql'));
            $this->submit_purchase($order, $attempt);
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    private function submit_purchase($order, $attempt) {
        $order_id = $order->get_id();
        $event_id = 'purchase_' . $order_id;
        $event = array(
            'event_name'       => 'Purchase',
            'event_time'       => $order->get_date_paid()->getTimestamp(),
            'event_id'         => $event_id,
            'action_source'    => 'website',
            'event_source_url' => preg_replace('/[?#].*$/', '', wc_get_checkout_url()),
            'user_data'        => $this->build_user_data($order),
            'custom_data'      => $this->build_custom_data($order),
        );

        $result = $this->send_capi([$event]);
        if (self::debug()) {
            error_log('[MetaPixel] ' . $event_id . ' ' . $result);
        }
        if ($result === 'accepted') {
            update_post_meta($order_id, '_meta_pixel_purchase_sent', current_time('mysql'));
            $order->add_order_note('Meta CAPI 像素 1 已接收 Purchase，events_received=1，' . $event_id);
            return;
        }
        $delays = [300, 1800, 7200];
        $queued = isset($delays[$attempt]) && function_exists('as_schedule_single_action') && as_schedule_single_action(time() + $delays[$attempt],
            'mpp_deliver_purchase', [$order_id, $attempt + 1], 'meta-pixel', true);
        $order->add_order_note('Meta CAPI 未确认接收 ' . $event_id . '，' . $result
            . ($queued ? '，已安排重试' : '，请检查配置后手动补发'));
    }

    private function hash_field($v) {
        $v = trim((string) $v);
        return '' === $v ? '' : hash('sha256', $v);
    }

    private function build_user_data($order) {
        $u = array();

        $email = trim((string) $order->get_billing_email());
        if (is_email($email)) {
            $u['em'] = $this->hash_field(strtolower($email));
        }

        $phone = preg_replace('/[^0-9]/', '', (string) $order->get_billing_phone());
        if ('' !== $phone) {
            $u['ph'] = $this->hash_field($phone);
        }

        $fn = preg_replace('/\s+/', ' ', trim((string) $order->get_billing_first_name()));
        if ('' !== $fn) {
            $u['fn'] = $this->hash_field(strtolower($fn));
        }

        $ln = preg_replace('/\s+/', ' ', trim((string) $order->get_billing_last_name()));
        if ('' !== $ln) {
            $u['ln'] = $this->hash_field(strtolower($ln));
        }

        $ct = trim((string) $order->get_billing_city());
        if ('' !== $ct) {
            $u['ct'] = $this->hash_field(strtolower($ct));
        }

        $st = trim((string) $order->get_billing_state());
        if ('' !== $st) {
            $u['st'] = $this->hash_field(strtolower($st));
        }

        $zp = preg_replace('/\s+/', '', trim((string) $order->get_billing_postcode()));
        if ('' !== $zp) {
            $u['zp'] = $this->hash_field($zp);
        }

        $country = strtolower(trim((string) $order->get_billing_country()));
        if ('' !== $country) {
            $u['country'] = $this->hash_field($country);
        }

        $ip = $order->get_customer_ip_address();
        if ($ip) {
            $u['client_ip_address'] = $ip;
        }
        $ua = $order->get_customer_user_agent();
        if ($ua) {
            $u['client_user_agent'] = $ua;
        }

        foreach (['fbp', 'fbc'] as $name) {
            $value = $order->get_meta('_mpp_' . $name);
            if ($value) {
                $u[$name] = $value;
            }
        }
        return $u;
    }

    private function build_custom_data($order) {
        $cur = $order->get_currency();
        if (!$cur && function_exists('get_woocommerce_currency')) {
            $cur = get_woocommerce_currency();
        }
        $c = array(
            'currency'     => $cur,
            'value'        => (float) $order->get_total(),
            'content_type' => 'product',
        );
        $ids = array();
        foreach ($order->get_items() as $item) {
            $pid = $item->get_product_id();
            if ($pid) {
                $ids[] = (string) $pid;
            }
        }
        if ($ids) {
            $c['content_ids'] = $ids;
        }
        $c['num_items'] = (int) $order->get_item_count();
        return $c;
    }

    private function send_capi(array $events) {
        $pixel = self::pixel_id();
        $token = self::capi_token();
        if ('' === $pixel || '' === $token) {
            return '缺少像素 ID 或 Token';
        }
        $url = 'https://graph.facebook.com/' . self::graph_version() . '/' . rawurlencode($pixel) . '/events';
        $resp = wp_remote_post($url, [
            'timeout' => 12,
            'redirection' => 0,
            'headers' => ['Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $token],
            'body' => wp_json_encode(['data' => $events]),
        ]);
        if (is_wp_error($resp)) {
            return '网络错误';
        }
        $code = (int) wp_remote_retrieve_response_code($resp);
        $json = json_decode(wp_remote_retrieve_body($resp), true);
        if ($code >= 200 && $code < 300 && !isset($json['error']) && ($json['events_received'] ?? null) === 1) {
            return 'accepted';
        }
        return sprintf('HTTP %d / Meta %d / %d', $code, $json['error']['code'] ?? 0, $json['error']['error_subcode'] ?? 0);
    }
}

Meta_Pixel_Privacy::instance();
