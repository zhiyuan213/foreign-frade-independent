<?php
namespace OZAB;

defined('ABSPATH') || exit;

final class Sso {
    private static bool $establishing = false;

    public static function boot(): void {
        add_action('rest_api_init', [self::class, 'routes']);
        add_action('wp_login', [self::class, 'onLogin'], 20, 2);
        add_action('wp_logout', [self::class, 'onLogout'], 10, 1);
        add_action('clear_auth_cookie', [self::class, 'captureLogoutLogin'], 1);
        add_action('ozab_sso_destroy_retry', [self::class, 'retryDestroy'], 10, 2);
        add_action('login_init', [self::class, 'lazyLocal'], 1);
        add_action('admin_init', [self::class, 'lazyAdmin'], 1);
        add_filter('allowed_redirect_hosts', [self::class, 'allowPeerHost']);
    }

    /** @param list<string> $hosts */
    public static function allowPeerHost(array $hosts): array {
        $peer = wp_parse_url(Settings::get('peer'));
        if (!empty($peer['host'])) {
            $hosts[] = $peer['host'];
        }
        return $hosts;
    }

    public static function captureLogoutLogin(): void {
        $user = wp_get_current_user();
        if ($user && $user->ID) {
            $GLOBALS['ozab_logout_login'] = $user->user_login;
        }
    }

    public static function routes(): void {
        register_rest_route('ozab/v1', '/sso/establish', [
            'methods' => 'GET',
            'permission_callback' => '__return_true',
            'callback' => [self::class, 'establish'],
        ]);
        register_rest_route('ozab/v1', '/sso/check', [
            'methods' => 'GET',
            'permission_callback' => '__return_true',
            'callback' => [self::class, 'check'],
        ]);
        register_rest_route('ozab/v1', '/sso/destroy', [
            'methods' => 'POST',
            'permission_callback' => '__return_true',
            'callback' => [self::class, 'destroy'],
        ]);
    }

    public static function onLogin(string $login, \WP_User $user): void {
        if (self::$establishing || !Settings::ready() || !Eligibility::isStaff($user) || Users::isDisabled((int) $user->ID)) {
            return;
        }
        if (!empty($_GET['ozab_sso']) || !empty($_REQUEST['ozab_ticket'])) {
            return;
        }
        $return = self::localAdminUrl();
        $ticket = self::issueTicket($user->user_login);
        if ($ticket === null) {
            return;
        }
        $url = Settings::peer('/sso/establish') . '?' . http_build_query([
            'ticket' => $ticket,
            'return' => $return,
        ]);
        // Avoid breaking wp-cli / non-browser logins.
        if (defined('WP_CLI') && WP_CLI) {
            return;
        }
        if (wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST)) {
            return;
        }
        // Peer is a different host; wp_safe_redirect would block it.
        wp_redirect($url);
        exit;
    }

    public static function onLogout($userId = 0): void {
        if (!Settings::ready()) {
            return;
        }
        $login = '';
        $userId = (int) $userId;
        if ($userId > 0) {
            $u = get_userdata($userId);
            if ($u) {
                $login = $u->user_login;
            }
        }
        if ($login === '' && isset($GLOBALS['ozab_logout_login'])) {
            $login = (string) $GLOBALS['ozab_logout_login'];
        }
        // Never trust request input for which account to destroy remotely.
        if ($login === '') {
            return;
        }
        $user = get_user_by('login', $login);
        if (!$user || (!Eligibility::isStaff($user) && !Users::isDisabled((int) $user->ID))) {
            return;
        }
        self::postDestroy($login, 1);
    }

    public static function retryDestroy(string $login, int $attempt = 1): void {
        self::postDestroy($login, $attempt);
    }

    private static function postDestroy(string $login, int $attempt): void {
        $payload = [
            'user_login' => $login,
            'origin_site_id' => Settings::get('site_id'),
            'event_id' => bin2hex(random_bytes(8)),
        ];
        $res = Transport::post('/sso/destroy', $payload, 3);
        if ($res['ok']) {
            return;
        }
        Alerts::add('登出同步失败：' . $login . ' ' . ($res['error'] ?? $res['code']));
        if ($attempt >= 8) {
            return;
        }
        $delay = min(3600, 60 * (2 ** max(0, $attempt - 1)));
        if (function_exists('as_schedule_single_action')) {
            as_schedule_single_action(time() + $delay, 'ozab_sso_destroy_retry', [$login, $attempt + 1], 'ozab');
        } else {
            wp_schedule_single_event(time() + $delay, 'ozab_sso_destroy_retry', [$login, $attempt + 1]);
        }
    }

    public static function lazyLocal(): void {
        self::maybeLazyRedirect('login');
    }

    public static function lazyAdmin(): void {
        if (is_user_logged_in()) {
            return;
        }
        self::maybeLazyRedirect('admin');
    }

    private static function maybeLazyRedirect(string $ctx): void {
        if (!Settings::ready()) {
            return;
        }
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if (!SsoGate::shouldLazyRedirect((string) $method, $_GET, is_user_logged_in())) {
            return;
        }
        if (defined('WP_CLI') && WP_CLI) {
            return;
        }
        // Fail-open: if peer is unreachable, show local login instead of hanging.
        $probe = wp_remote_get(Settings::peer('/sso/check') . '?' . http_build_query(['return' => home_url('/'), 'ozab_probe' => '1']), [
            'timeout' => 3,
            'redirection' => 0,
        ]);
        if (is_wp_error($probe)) {
            return;
        }
        $return = $ctx === 'admin' ? self::localAdminUrl() : wp_login_url();
        $url = Settings::peer('/sso/check') . '?' . http_build_query(['return' => $return]);
        wp_redirect($url);
        exit;
    }

    public static function establish(\WP_REST_Request $request) {
        $ticket = (string) $request->get_param('ticket');
        $return = (string) $request->get_param('return');
        $safeReturn = self::sanitizeReturn($return);
        if (!Settings::ready()) {
            return self::redirectOrJson($safeReturn ?: home_url('/'), false);
        }
        $aud = self::localHost();
        $claims = Protocol::parseTicket($ticket, Settings::get('secret'), time(), $aud);
        if (!$claims || !self::consumeTicketNonce($claims['nonce'])) {
            return self::redirectOrJson(self::withSsoSkip($safeReturn), false);
        }
        $user = get_user_by('login', $claims['user_login']);
        if (!$user || !Eligibility::isStaff($user) || Users::isDisabled((int) $user->ID)) {
            return self::redirectOrJson(self::withSsoSkip($safeReturn), false);
        }
        self::$establishing = true;
        wp_set_auth_cookie((int) $user->ID, false);
        self::$establishing = false;
        return self::redirectOrJson($safeReturn ?: admin_url(), true);
    }

    public static function check(\WP_REST_Request $request) {
        if ($request->get_param('ozab_probe')) {
            return new \WP_REST_Response(['ok' => true], 204);
        }
        $return = self::sanitizeReturn((string) $request->get_param('return'));
        if (!Settings::ready()) {
            return self::redirectOrJson(self::withSsoSkip($return), false);
        }
        // Cross-site browser navigation has no wp_rest nonce, so REST core clears
        // the current user. Validate the signed, unexpired session cookie only for
        // this SSO endpoint; do not bypass nonce checks or change REST identity.
        $userId = wp_validate_auth_cookie('', 'logged_in');
        $user = $userId ? get_userdata((int) $userId) : false;
        if (!$user || !Eligibility::isStaff($user) || Users::isDisabled((int) $user->ID)) {
            return self::redirectOrJson(self::withSsoSkip($return), false);
        }
        $ticket = self::issueTicket($user->user_login);
        if ($ticket === null || $return === '') {
            return self::redirectOrJson(self::withSsoSkip($return), false);
        }
        // Peer asked us; send browser to peer's establish with ticket.
        // $return is the caller's URL — establish must run on the caller.
        $parts = wp_parse_url($return);
        if (empty($parts['scheme']) || empty($parts['host'])) {
            return self::redirectOrJson(self::withSsoSkip($return), false);
        }
        $establish = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . '/wp-json/ozab/v1/sso/establish';
        $url = $establish . '?' . http_build_query(['ticket' => $ticket, 'return' => $return]);
        wp_redirect($url);
        exit;
    }

    public static function destroy(\WP_REST_Request $request) {
        if (!Transport::verifyRequest($request, '/sso/destroy')) {
            return new \WP_REST_Response(['error' => 'unauthorized'], 401);
        }
        $payload = json_decode($request->get_body(), true);
        $login = sanitize_user((string) ($payload['user_login'] ?? ''), true);
        if ($login === '') {
            return new \WP_REST_Response(['error' => 'bad_login'], 400);
        }
        $user = get_user_by('login', $login);
        if ($user) {
            $sessions = \WP_Session_Tokens::get_instance((int) $user->ID);
            $sessions->destroy_all();
        }
        return new \WP_REST_Response(['ok' => true], 200);
    }

    private static function issueTicket(string $login): ?string {
        if (!Settings::ready()) {
            return null;
        }
        $peer = wp_parse_url(Settings::get('peer'));
        if (empty($peer['host'])) {
            return null;
        }
        $now = time();
        return Protocol::ticket([
            'user_login' => $login,
            'aud' => strtolower((string) $peer['host']),
            'iat' => $now,
            'exp' => $now + 60,
            'nonce' => bin2hex(random_bytes(16)),
        ], Settings::get('secret'));
    }

    private static function localHost(): string {
        $home = wp_parse_url(home_url('/'));
        return strtolower((string) ($home['host'] ?? ''));
    }

    private static function consumeTicketNonce(string $nonce): bool {
        $key = 'ozab_t_' . $nonce;
        // add_option is atomic for first writer; prevents dual redeem races on one site.
        if (!add_option($key, '1', '', 'no')) {
            return false;
        }
        // Bound lifetime via transient twin (option cleaned on cron-ish via transient expiry companion).
        set_transient($key, 1, 120);
        return true;
    }

    private static function localAdminUrl(): string {
        // A 站由 oz-gated-admin-paths 把 admin_url 滤成 /oz-admin/；B 仍为 /wp-admin/。
        return admin_url();
    }

    private static function sanitizeReturn(string $return): string {
        if ($return === '') {
            return '';
        }
        $parts = wp_parse_url($return);
        $peer = wp_parse_url(Settings::get('peer'));
        $home = wp_parse_url(home_url('/'));
        if (empty($parts['host']) || empty($parts['scheme'])) {
            return '';
        }
        $host = strtolower($parts['host']);
        $allowed = [];
        if (!empty($peer['host'])) {
            $allowed[] = strtolower($peer['host']);
        }
        if (!empty($home['host'])) {
            $allowed[] = strtolower($home['host']);
        }
        if (!in_array($host, $allowed, true)) {
            return '';
        }
        if (wp_get_environment_type() === 'production' && ($parts['scheme'] ?? '') !== 'https') {
            return '';
        }
        return esc_url_raw($return);
    }

    private static function withSsoSkip(string $url): string {
        if ($url === '') {
            return wp_login_url() . (str_contains(wp_login_url(), '?') ? '&' : '?') . 'ozab_sso=0';
        }
        $sep = str_contains($url, '?') ? '&' : '?';
        return $url . $sep . 'ozab_sso=0';
    }

    private static function redirectOrJson(string $url, bool $ok) {
        if ($url !== '') {
            wp_safe_redirect($url);
            exit;
        }
        return new \WP_REST_Response(['ok' => $ok], $ok ? 200 : 400);
    }
}
