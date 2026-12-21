<?php
namespace OZAB;

/** HMAC signing and short-lived SSO tickets. */
final class Protocol {
    public static function sign(string $method, string $path, string $body, int $time, string $nonce, string $secret): string {
        return hash_hmac('sha256', strtoupper($method) . "\n" . $path . "\n" . $time . "\n" . $nonce . "\n" . hash('sha256', $body), $secret);
    }

    public static function verify(string $method, string $path, string $body, int $time, string $nonce, string $signature, string $secret, int $now): bool {
        return strlen($secret) >= 32 && abs($now - $time) <= 300 &&
            preg_match('/^[a-f0-9]{32,64}$/D', $nonce) && preg_match('/^[a-f0-9]{64}$/D', $signature) &&
            hash_equals(self::sign($method, $path, $body, $time, $nonce, $secret), $signature);
    }

    /** @param array{user_login:string,aud:string,iat:int,exp:int,nonce:string} $claims */
    public static function ticket(array $claims, string $secret): string {
        $payload = self::b64(json_encode($claims, JSON_UNESCAPED_SLASHES));
        $sig = hash_hmac('sha256', $payload, $secret);
        return $payload . '.' . $sig;
    }

    public static function parseTicket(string $ticket, string $secret, int $now, string $expectedAud = ''): ?array {
        if (strlen($secret) < 32 || !preg_match('/^([A-Za-z0-9_-]+)\.([a-f0-9]{64})$/D', $ticket, $m)) {
            return null;
        }
        if (!hash_equals(hash_hmac('sha256', $m[1], $secret), $m[2])) {
            return null;
        }
        $raw = self::unb64($m[1]);
        if ($raw === null) {
            return null;
        }
        $claims = json_decode($raw, true);
        if (!is_array($claims) || empty($claims['user_login']) || !is_string($claims['user_login']) ||
            empty($claims['aud']) || !is_string($claims['aud']) ||
            !isset($claims['iat'], $claims['exp'], $claims['nonce']) ||
            !is_int($claims['iat']) || !is_int($claims['exp']) || !is_string($claims['nonce'])) {
            return null;
        }
        if ($expectedAud !== '' && !hash_equals(strtolower($claims['aud']), strtolower($expectedAud))) {
            return null;
        }
        if ($claims['exp'] - $claims['iat'] > 60 || $now > $claims['exp'] || $now < $claims['iat'] - 5) {
            return null;
        }
        if (!preg_match('/^[a-f0-9]{16,64}$/D', $claims['nonce'])) {
            return null;
        }
        return $claims;
    }

    private static function b64(string $bin): string {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    private static function unb64(string $b64): ?string {
        $pad = 4 - (strlen($b64) % 4);
        if ($pad < 4) {
            $b64 .= str_repeat('=', $pad);
        }
        $raw = base64_decode(strtr($b64, '-_', '+/'), true);
        return $raw === false ? null : $raw;
    }
}
