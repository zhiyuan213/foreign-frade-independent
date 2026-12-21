<?php
/**
 * Plugin Name: OZ TikTok Pixel
 * Description: TikTok browser events and confirmed payment Events API integration.
 */
if (!defined('ABSPATH') && !defined('OZ_TIKTOK_TEST')) { return; }
final class Oz_TikTok_Pixel {
    private static function config($key, $default = '') {
        $settings = get_option('oz_tiktok_settings', []);
        if (is_array($settings) && array_key_exists($key, $settings) && (in_array($key, ['enabled','test_event_code'], true) || $settings[$key] !== '')) return $settings[$key];
        $name = 'OZ_TIKTOK_'.strtoupper($key);
        return defined($name) ? constant($name) : $default;
    }
    private static function configured() { return (bool)self::config('enabled', false) && (bool)self::config('pixel_id'); }
    private static function enabled() {
        if (!self::configured()) return false;
        $hosts = array_filter(array_map('trim', explode(',', strtolower((string) self::config('allowed_hosts')))));
        $host = strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));
        $forwarded = trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_HOST'] ?? ''), 2)[0]);
        $raw = $forwarded ?: (string)($_SERVER['HTTP_HOST'] ?? '');
        if ($raw !== '') $host = strtolower((string)wp_parse_url('http://'.wp_unslash($raw), PHP_URL_HOST));
        return $hosts && in_array($host, $hosts, true);
    }
    private static function consent_key() {
        $token = $_COOKIE['oz_tiktok_consent_id'] ?? '';
        if (!is_string($token) || !preg_match('/^([a-f0-9]{64})\.([a-f0-9]{64})$/D', $token, $m) || !hash_equals(hash_hmac('sha256', $m[1], wp_salt('auth')), $m[2])) return '';
        return hash('sha256', $m[1]);
    }
    private static function consent_value($key) {
        if (!$key) return false;
        $record = get_option('oz_tt_consent_'.$key, false);
        if (!is_string($record) || !preg_match('/^(yes|no):([0-9]+)$/D', $record, $m) || (int)$m[2] <= time()) return false;
        return $m[1] === 'yes';
    }
    private static function consent() {
        if (self::config('consent_mode', 'denied') === 'grant') return true;
        return self::consent_value(self::consent_key());
    }
    public static function prepare_consent() {
        if (!self::enabled() || self::config('consent_mode', 'denied') === 'grant' || self::consent_key() || headers_sent()) return;
        try { $token = bin2hex(random_bytes(32)); } catch (Throwable $e) { return; }
        $signed = $token.'.'.hash_hmac('sha256', $token, wp_salt('auth'));
        setcookie('oz_tiktok_consent_id', $signed, ['expires'=>time()+31536000,'path'=>'/','secure'=>is_ssl(),'httponly'=>true,'samesite'=>'Lax']);
        $_COOKIE['oz_tiktok_consent_id'] = $signed;
        if (self::config('consent_mode', 'denied') === 'grant' && ($_COOKIE['oz_tiktok_consent'] ?? '') !== 'no') update_option('oz_tt_consent_'.hash('sha256', $token), 'yes:'.(time()+31536000), false);
    }
    public static function set_consent($request) {
        $key = self::consent_key();
        $value = sanitize_text_field((string)$request->get_param('consent'));
        if (!wp_verify_nonce((string)$request->get_param('nonce'), 'oz_tiktok_consent') || !self::enabled() || !$key || !in_array($value, ['yes','no'], true)) return new WP_Error('invalid_consent', 'Invalid consent request', ['status'=>403]);
        if ($value === 'yes' || get_option('oz_tt_consent_'.$key, false) !== false) update_option('oz_tt_consent_'.$key, $value.':'.(time()+31536000), false);
        setcookie('oz_tiktok_consent', $value, ['expires'=>time()+31536000,'path'=>'/','secure'=>is_ssl(),'httponly'=>true,'samesite'=>'Lax']);
        return rest_ensure_response(['success'=>true]);
    }
    public static function order_consent($order) {
        if (self::config('consent_mode', 'denied') === 'grant') return true;
        return $order->get_meta('_oz_tiktok_consent') === 'yes' && self::consent_value($order->get_meta('_oz_tiktok_consent_key'));
    }
    public static function cleanup_consent() {
        global $wpdb;
        $like = $wpdb->esc_like('oz_tt_consent_').'%';
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value REGEXP '^(yes|no):[0-9]+$' AND CAST(SUBSTRING_INDEX(option_value, ':', -1) AS UNSIGNED) < %d", $like, time()));
    }
    public static function schedule_cleanup() {
        if (self::configured() && !wp_next_scheduled('oz_tiktok_cleanup_consent')) wp_schedule_event(time()+3600, 'daily', 'oz_tiktok_cleanup_consent');
    }
    public static function event_id($event, $id) { return 'oz-'.$event.'-'.(int)$id; }
    public static function response_ok($status, $body) {
        $data = json_decode($body, true);
        return $status >= 200 && $status < 300 && is_array($data) && isset($data['code']) && (int)$data['code'] === 0;
    }
    public static function order_contents($items) {
        $out = [];
        foreach ($items as $item) {
            $qty = (int)$item->get_quantity();
            $id = (int)($item->get_variation_id() ?: $item->get_product_id());
            if ($id && $qty > 0) $out[] = ['content_id'=>(string)$id, 'quantity'=>$qty, 'price'=>round((float)$item->get_total()/$qty, 2)];
        }
        return $out;
    }
    public static function capture_click() {
        if (!self::enabled() || !self::consent() || empty($_GET['ttclid']) || headers_sent()) return;
        $v = sanitize_text_field(wp_unslash($_GET['ttclid']));
        setcookie('oz_tiktok_ttclid', $v, ['expires'=>time()+86400*30,'path'=>'/','secure'=>is_ssl(),'httponly'=>true,'samesite'=>'Lax']);
        $_COOKIE['oz_tiktok_ttclid']=$v;
    }
    public static function add_cart($key, $product_id, $quantity, $variation_id=0) {
        if (!self::enabled() || !self::consent() || headers_sent()) return;
        $id = (int)($variation_id ?: $product_id);
        $product = wc_get_product($id);
        if (!$product) return;
        $qty = max(1,(int)$quantity); $price=(float)wc_get_price_to_display($product);
        $event=['contents'=>[['content_id'=>(string)$id,'quantity'=>$qty,'price'=>$price]],'content_type'=>'product','value'=>round($price*$qty,2),'currency'=>get_woocommerce_currency()];
        $pending = json_decode(wp_unslash($_COOKIE['oz_tiktok_cart'] ?? ''), true);
        if (!is_array($pending) || !array_is_list($pending)) $pending = [];
        $pending[] = $event;
        $pending = array_slice($pending, -20);
        $encoded = wp_json_encode($pending);
        setcookie('oz_tiktok_cart', $encoded, ['expires'=>time()+300,'path'=>'/','secure'=>is_ssl(),'httponly'=>false,'samesite'=>'Lax']);
        $_COOKIE['oz_tiktok_cart']=$encoded;
    }
    public static function scripts() {
        if (!self::enabled() || is_admin()) return;
        wp_enqueue_script('oz-tiktok-cart', content_url('/mu-plugins/oz-tiktok-pixel/cart.js'), ['jquery'], '1.1.0', false);
        wp_localize_script('oz-tiktok-cart', 'ozTikTokConsent', ['url'=>rest_url('oz-tiktok/v1/consent'), 'nonce'=>wp_create_nonce('oz_tiktok_consent'), 'currency'=>function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : 'AUD', 'consentManaged'=>self::config('consent_mode', 'denied') !== 'grant']);
    }
    public static function consent_ui() {
        if (!self::enabled() || is_admin() || self::config('consent_mode', 'denied') === 'grant') return;
        $needs = empty($_COOKIE['oz_tiktok_consent']) && self::config('consent_mode', 'denied') !== 'grant';
        echo '<div id="oz-tiktok-consent" role="dialog" aria-label="Advertising cookies" style="'.($needs ? '' : 'display:none;').'position:fixed;z-index:99999;bottom:16px;left:16px;right:16px;max-width:480px;background:#fff;color:#111;padding:18px;border:1px solid #777;box-shadow:0 3px 18px #0003;font:14px/1.5 sans-serif"><p style="margin:0 0 12px">Allow TikTok advertising cookies to measure how our ads perform? You can change this choice later.</p><button type="button" data-tiktok-consent="yes">Allow</button> <button type="button" data-tiktok-consent="no">Decline</button><p id="oz-tiktok-consent-error" role="alert" style="display:none;margin:8px 0 0">Could not save your choice. Please try again.</p></div><button type="button" id="oz-tiktok-consent-settings" style="position:fixed;bottom:4px;right:4px;z-index:99998;font:11px sans-serif;padding:3px 6px;background:#fff;color:#333;border:1px solid #aaa">Advertising cookies</button>';
    }
    public static function base() {
        if (!self::enabled() || !self::consent() || is_admin()) return;
        $id = wp_json_encode((string)self::config('pixel_id'));
        echo '<script>!function(w,d,t){w.TiktokAnalyticsObject=t;var ttq=w[t]=w[t]||[];ttq.methods=["page","track","identify","instances","debug","on","off","once","ready","alias","group","enableCookie","disableCookie","holdConsent","revokeConsent","grantConsent"],ttq.setAndDefer=function(t,e){t[e]=function(){t.push([e].concat(Array.prototype.slice.call(arguments,0)))}};for(var i=0;i<ttq.methods.length;i++)ttq.setAndDefer(ttq,ttq.methods[i]);ttq.instance=function(t){for(var e=ttq._i[t]||[],n=0;n<ttq.methods.length;n++)ttq.setAndDefer(e,ttq.methods[n]);return e},ttq.load=function(e,n){var r="https://analytics.tiktok.com/i18n/pixel/events.js";ttq._i=ttq._i||{},ttq._i[e]=[],ttq._i[e]._u=r,ttq._t=ttq._t||{},ttq._t[e]=+new Date,ttq._o=ttq._o||{},ttq._o[e]=n||{};n=d.createElement("script");n.type="text/javascript",n.async=!0,n.src=r+"?sdkid="+e+"&lib="+t;e=d.getElementsByTagName("script")[0];e.parentNode.insertBefore(n,e)};ttq.load(' . $id . ');ttq.page()}(window,document,"ttq");</script>' . "\n";
    }
    public static function pages() {
        if (!self::enabled() || !self::consent() || is_admin()) return;
        $events = [];
        if (!empty($_COOKIE['oz_tiktok_cart'])) {
            $cart = json_decode(wp_unslash($_COOKIE['oz_tiktok_cart']),true);
            if (is_array($cart) && array_is_list($cart)) foreach ($cart as $item) {
                if (!is_array($item) || !is_array($item['contents'] ?? null) || !isset($item['value'], $item['currency'])) continue;
                $contents=[]; foreach ($item['contents'] as $part) {
                    if (!is_array($part) || empty($part['content_id']) || !ctype_digit((string)$part['content_id'])) continue;
                    $contents[]=['content_id'=>(string)$part['content_id'],'quantity'=>max(1,(int)($part['quantity'] ?? 1)),'price'=>(float)($part['price'] ?? 0)];
                }
                if ($contents) $events[]=['AddToCart',['contents'=>$contents,'content_type'=>'product','value'=>(float)$item['value'],'currency'=>substr(sanitize_text_field((string)$item['currency']),0,3)]];
            }
        }
        if (function_exists('is_product') && is_product() && ($p = wc_get_product(get_queried_object_id()))) {
            $price = (float)wc_get_price_to_display($p);
            $events[] = ['ViewContent', ['contents'=>[['content_id'=>(string)$p->get_id(), 'quantity'=>1, 'price'=>$price]], 'content_type'=>'product', 'value'=>$price, 'currency'=>get_woocommerce_currency()]];
        }
        if (function_exists('is_checkout') && is_checkout() && !is_wc_endpoint_url() && WC()->cart && !WC()->cart->is_empty()) {
            $contents=[];
            foreach (WC()->cart->get_cart() as $item) {
                $id = (int)($item['variation_id'] ?: $item['product_id']);
                $qty = (int)$item['quantity'];
                if ($id && $qty > 0) $contents[]=['content_id'=>(string)$id,'quantity'=>$qty,'price'=>round((float)$item['line_total']/$qty,2)];
            }
            $events[]=['InitiateCheckout',['contents'=>$contents,'content_type'=>'product','value'=>(float)WC()->cart->get_total('edit'),'currency'=>get_woocommerce_currency()]];
        }
        foreach ($events as $event) echo '<script>window.ttq&&ttq.track('.wp_json_encode($event[0]).','.wp_json_encode($event[1]).');</script>';
    }
    public static function clear_cart_cookie() {
        if (!empty($_COOKIE['oz_tiktok_cart']) && !headers_sent()) setcookie('oz_tiktok_cart','', ['expires'=>time()-3600,'path'=>'/','secure'=>is_ssl(),'httponly'=>true,'samesite'=>'Lax']);
    }
    public static function remember_order($order) {
        if (!self::enabled() || !self::consent() || !$order) return;
        $key = self::consent_key();
        if (self::config('consent_mode', 'denied') !== 'grant' && (!$key || !self::consent_value($key))) return;
        $order->update_meta_data('_oz_tiktok_consent', 'yes');
        $order->update_meta_data('_oz_tiktok_consent_key', $key);
        foreach (['_ttp', 'ttclid'] as $key) {
            $v = $_COOKIE[$key] ?? ($key === 'ttclid' ? ($_GET['ttclid'] ?? ($_COOKIE['oz_tiktok_ttclid'] ?? '')) : '');
            if (is_string($v) && $v !== '') $order->update_meta_data('_oz_tiktok_'.$key, sanitize_text_field(wp_unslash($v)));
        }
        $order->update_meta_data('_oz_tiktok_ua', substr(sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'] ?? '')),0,512));
    }
    public static function queue_order($id) {
        if (!self::configured() || !self::config('access_token') || !function_exists('as_enqueue_async_action')) return;
        $order=wc_get_order($id);
        if (!$order || !self::order_consent($order) || $order->get_meta('_oz_tiktok_order_sent')) return;
        as_enqueue_async_action('oz_tiktok_send_order',[(int)$id,0],'oz-tiktok',true);
    }
    public static function send_order($id, $attempt=0) { self::send_event($id,$attempt,'PlaceAnOrder'); }
    public static function queue_paid($id) {
        if (!self::configured() || !self::config('access_token') || !function_exists('as_enqueue_async_action')) return;
        $order = wc_get_order($id);
        if (!$order || !$order->is_paid() || !self::order_consent($order) || $order->get_meta('_oz_tiktok_paid_sent')) return;
        as_enqueue_async_action('oz_tiktok_send_payment', [(int)$id, 0], 'oz-tiktok', true);
    }
    public static function send_payment($id, $attempt = 0) { self::send_event($id,$attempt,'CompletePayment'); }
    private static function send_event($id, $attempt, $name) {
        if (!self::configured() || !self::config('access_token')) return;
        $order = wc_get_order($id);
        $meta = $name === 'CompletePayment' ? '_oz_tiktok_paid_sent' : '_oz_tiktok_order_sent';
        if (!$order || ($name === 'CompletePayment' && !$order->is_paid()) || !self::order_consent($order) || $order->get_meta($meta)) return;
        $user = array_filter(['ttp'=>$order->get_meta('_oz_tiktok__ttp'), 'ttclid'=>$order->get_meta('_oz_tiktok_ttclid'), 'user_agent'=>$order->get_meta('_oz_tiktok_ua')]);
        $email = strtolower(trim((string)$order->get_billing_email()));
        if ($email !== '' && is_email($email)) $user['email'] = hash('sha256', $email);
        $event = ['event'=>$name,'event_time'=>($name === 'CompletePayment' && $order->get_date_paid() ? $order->get_date_paid()->getTimestamp() : ($order->get_date_created() ? $order->get_date_created()->getTimestamp() : time())),'event_id'=>self::event_id($name,$id),'user'=>(object)$user,'properties'=>['contents'=>self::order_contents($order->get_items()),'content_type'=>'product','currency'=>$order->get_currency(),'value'=>(float)$order->get_total()]];
        $body=['event_source'=>'web','event_source_id'=>(string)self::config('pixel_id'),'data'=>[$event]];
        if (self::config('test_event_code')) $body['test_event_code']=(string)self::config('test_event_code');
        $res=wp_remote_post('https://business-api.tiktok.com/open_api/v1.3/event/track/', ['timeout'=>15,'headers'=>['Content-Type'=>'application/json','Access-Token'=>(string)self::config('access_token')],'body'=>wp_json_encode($body)]);
        if (!is_wp_error($res) && self::response_ok(wp_remote_retrieve_response_code($res),wp_remote_retrieve_body($res))) {
            $order->update_meta_data($meta,'yes'); $order->save(); return;
        }
        if ($attempt < 4 && function_exists('as_schedule_single_action')) as_schedule_single_action(time()+60*(2**$attempt),$name === 'CompletePayment' ? 'oz_tiktok_send_payment' : 'oz_tiktok_send_order',[(int)$id,$attempt+1],'oz-tiktok',true);
        elseif (function_exists('wc_get_logger')) wc_get_logger()->error('TikTok payment event failed for order '.(int)$id, ['source'=>'oz-tiktok']);
    }
}
add_action('wp_head',['Oz_TikTok_Pixel','base'], 1);
add_action('wp_footer',['Oz_TikTok_Pixel','pages'], 20);
add_action('woocommerce_checkout_create_order',['Oz_TikTok_Pixel','remember_order'],10,1);
add_action('woocommerce_store_api_checkout_update_order_from_request',['Oz_TikTok_Pixel','remember_order'],10,1);
add_action('woocommerce_payment_complete',['Oz_TikTok_Pixel','queue_paid']);
add_action('oz_tiktok_send_payment',['Oz_TikTok_Pixel','send_payment'],10,2);

add_action('init',['Oz_TikTok_Pixel','capture_click'], 1);
add_action('template_redirect',['Oz_TikTok_Pixel','clear_cart_cookie'], 1);
add_action('woocommerce_add_to_cart',['Oz_TikTok_Pixel','add_cart'],10,4);
add_action('woocommerce_checkout_order_processed',['Oz_TikTok_Pixel','queue_order'],10,1);
add_action('woocommerce_store_api_checkout_order_processed',static function($order) { Oz_TikTok_Pixel::queue_order($order->get_id()); });
add_action('oz_tiktok_send_order',['Oz_TikTok_Pixel','send_order'],10,2);

add_action('wp_enqueue_scripts',['Oz_TikTok_Pixel','scripts'], 5);

add_action('init',['Oz_TikTok_Pixel','prepare_consent'], 0);
add_action('rest_api_init',static function () { register_rest_route('oz-tiktok/v1','/consent',['methods'=>'POST','callback'=>['Oz_TikTok_Pixel','set_consent'],'permission_callback'=>'__return_true']); });

add_action('wp_footer',['Oz_TikTok_Pixel','consent_ui'], 99);

add_action('init',['Oz_TikTok_Pixel','schedule_cleanup']);
add_action('oz_tiktok_cleanup_consent',['Oz_TikTok_Pixel','cleanup_consent']);
