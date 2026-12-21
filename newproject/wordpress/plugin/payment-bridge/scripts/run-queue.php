<?php
/** Server cron entry point; keep outside the public WordPress directory. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = $argv[1] ?? '';
if (!$root || !is_file(rtrim($root, '/') . '/wp-load.php')) {
    fwrite(STDERR, "Usage: php run-queue.php /absolute/wordpress/root\n");
    exit(1);
}
require rtrim($root, '/') . '/wp-load.php';
if (!class_exists('OZPB\\Settings') || !OZPB\Settings::ready()) exit(0);
try {
    OZPB\Storage::locked('maintenance', static function () { do_action('ozpb_tick'); });
} catch (Throwable $error) {
    fwrite(STDERR, 'Payment bridge maintenance: ' . $error->getMessage() . "\n");
    exit(1);
}
