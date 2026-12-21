<?php
namespace OZAB;

defined('ABSPATH') || exit;

final class Alerts {
    private const OPTION = 'ozab_alerts';
    private const MAX = 40;

    public static function add(string $message): void {
        $rows = get_option(self::OPTION, []);
        if (!is_array($rows)) {
            $rows = [];
        }
        array_unshift($rows, ['at' => gmdate('c'), 'message' => $message]);
        update_option(self::OPTION, array_slice($rows, 0, self::MAX), false);
        if (function_exists('error_log')) {
            error_log('[ozab] ' . $message);
        }
    }

    /** @return list<array{at?:string,message?:string}> */
    public static function recent(): array {
        $rows = get_option(self::OPTION, []);
        return is_array($rows) ? $rows : [];
    }
}
