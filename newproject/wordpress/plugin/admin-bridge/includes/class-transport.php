<?php
namespace OZAB;

defined('ABSPATH') || exit;

final class Transport {
    /**
     * @return array{ok:bool,code:int,body:string,error?:string}
     */
    public static function post(string $path, array $payload, int $timeout = 8): array {
        if (!Settings::ready()) {
            return ['ok' => false, 'code' => 0, 'body' => '', 'error' => 'not_ready'];
        }
        $body = wp_json_encode($payload);
        if (!is_string($body)) {
            return ['ok' => false, 'code' => 0, 'body' => '', 'error' => 'json'];
        }
        $time = time();
        $nonce = bin2hex(random_bytes(16));
        $sig = Protocol::sign('POST', $path, $body, $time, $nonce, Settings::get('secret'));
        $url = Settings::peer($path);
        $res = wp_remote_post($url, [
            'timeout' => $timeout,
            'headers' => [
                'Content-Type' => 'application/json',
                'X-OZAB-Time' => (string) $time,
                'X-OZAB-Nonce' => $nonce,
                'X-OZAB-Signature' => $sig,
            ],
            'body' => $body,
        ]);
        if (is_wp_error($res)) {
            return ['ok' => false, 'code' => 0, 'body' => '', 'error' => $res->get_error_message()];
        }
        $code = (int) wp_remote_retrieve_response_code($res);
        $respBody = (string) wp_remote_retrieve_body($res);
        return ['ok' => $code >= 200 && $code < 300, 'code' => $code, 'body' => $respBody];
    }

    public static function verifyRequest(\WP_REST_Request $request, string $path): bool {
        if (!Settings::ready()) {
            return false;
        }
        $time = (int) $request->get_header('x-ozab-time');
        $nonce = (string) $request->get_header('x-ozab-nonce');
        $sig = (string) $request->get_header('x-ozab-signature');
        $body = $request->get_body();
        if (!Protocol::verify('POST', $path, $body, $time, $nonce, $sig, Settings::get('secret'), time())) {
            return false;
        }
        return self::consumeNonce($nonce);
    }

    private static function consumeNonce(string $nonce): bool {
        if (!preg_match('/^[a-f0-9]{32,64}$/D', $nonce)) {
            return false;
        }
        $key = 'ozab_n_' . $nonce;
        if (get_transient($key)) {
            return false;
        }
        set_transient($key, 1, 600);
        return true;
    }
}
