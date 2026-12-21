<?php
namespace OZAB;

/** Pure gate for whether lazy SSO redirect may run. */
final class SsoGate {
    public static function shouldLazyRedirect(string $method, array $get, bool $loggedIn): bool {
        if ($loggedIn) {
            return false;
        }
        if (strtoupper($method) !== 'GET') {
            return false;
        }
        if (isset($get['ozab_sso']) && (string) $get['ozab_sso'] === '0') {
            return false;
        }
        if (!empty($get['ozab_ticket']) || !empty($get['action'])) {
            return false;
        }
        return true;
    }
}
