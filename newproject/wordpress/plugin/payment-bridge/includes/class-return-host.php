<?php
namespace OZPB;
defined('ABSPATH') || exit;

/**
 * 支付回跳域名：只允许公开入口 / 配置的 return host / home，
 * 拒绝任意 X-Forwarded-Host 或快照里的陌生 host。
 */
final class ReturnHost {
    public static function normalize(string $host): string {
        $host = strtolower(trim($host));
        if (str_contains($host, ',')) {
            $host = trim(explode(',', $host, 2)[0]);
        }
        if (str_contains($host, ':') && !str_starts_with($host, '[')) {
            $host = explode(':', $host, 2)[0];
        }
        return (string) preg_replace('/^www\./i', '', $host);
    }

    public static function isValid(string $host): bool {
        $host = self::normalize($host);
        return (bool) preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/i', $host);
    }

    /** @return list<string> */
    public static function allowed(): array {
        $hosts = [];
        $home = self::normalize((string) (wp_parse_url(home_url(), PHP_URL_HOST) ?? ''));
        if ($home !== '') {
            $hosts[] = $home;
        }
        $public = self::normalize((string) get_option('ozpb_return_host', ''));
        if ($public !== '') {
            $hosts[] = $public;
        }
        if (function_exists('oz_cloak_public_hosts')) {
            foreach (oz_cloak_public_hosts() as $h) {
                $n = self::normalize((string) $h);
                if ($n !== '') {
                    $hosts[] = $n;
                }
            }
        }
        $hosts = apply_filters('ozpb_allowed_return_hosts', $hosts);
        $out = [];
        foreach ((array) $hosts as $h) {
            $n = self::normalize((string) $h);
            if ($n !== '' && self::isValid($n)) {
                $out[$n] = true;
            }
        }
        return array_keys($out);
    }

    /** @return list<string> */
    public static function originHosts(): array {
        $hosts = [];
        if (function_exists('oz_cloak_origin_hosts')) {
            $hosts = array_map([self::class, 'normalize'], oz_cloak_origin_hosts());
        }
        $out = [];
        foreach ($hosts as $h) {
            $n = self::normalize((string) $h);
            if ($n !== '') {
                $out[$n] = true;
            }
        }
        return array_keys($out);
    }

    /**
     * A 站下单时写入 snapshot.return_domain。
     * 仅信任 allowlist 内的 XFH / Host；技术回源 Host 回落 home。
     */
    public static function fromRequest(): string {
        $allowed = self::allowed();
        $xff = self::normalize((string) ($_SERVER['HTTP_X_FORWARDED_HOST'] ?? ''));
        if ($xff !== '' && self::isValid($xff) && in_array($xff, $allowed, true)) {
            return $xff;
        }
        $rawHost = strtolower(trim((string) ($_SERVER['HTTP_HOST'] ?? '')));
        $host = self::normalize($rawHost);
        $home = self::normalize((string) (wp_parse_url(home_url(), PHP_URL_HOST) ?? ''));
        if ($rawHost !== '' && in_array($host, self::originHosts(), true) && $home !== '' && self::isValid($home)) {
            return $home;
        }
        if ($host !== '' && self::isValid($host) && in_array($host, $allowed, true)) {
            return $host;
        }
        return $home;
    }

    /**
     * B 站拼顾客回跳 URL 的 host：快照域必须在白名单，否则改写为 ozpb_return_host / peer。
     */
    public static function forCustomer(string $fromSnapshot): string {
        $host = self::normalize($fromSnapshot);
        $allowed = self::allowed();
        $public = self::normalize((string) get_option('ozpb_return_host', ''));
        $peer = self::normalize((string) (wp_parse_url(Settings::get('peer'), PHP_URL_HOST) ?? ''));
        $fallback = $public !== '' && self::isValid($public) ? $public : $peer;

        if ($host === '' || in_array($host, self::originHosts(), true)) {
            return $fallback;
        }
        if (in_array($host, $allowed, true)) {
            return $host;
        }
        return $fallback;
    }
}
