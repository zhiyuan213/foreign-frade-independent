<?php
/**
 * CLI asserts for recent-purchase helpers (no WordPress bootstrap).
 * Run: php tests/recent-purchases-test.php
 */
$lib = dirname(__DIR__) . '/inc/recent-purchases-lib.php';
$fails = 0;
function check($cond, $msg) {
    global $fails;
    if ($cond) {
        echo "OK  $msg\n";
        return;
    }
    echo "FAIL $msg\n";
    $fails++;
}

if (!is_file($lib)) {
    check(false, 'missing inc/recent-purchases-lib.php');
    exit(1);
}
require_once $lib;

use function OzStore\RecentPurchases\mask_name;
use function OzStore\RecentPurchases\resolve_date;
use function OzStore\RecentPurchases\load_mock_rows_from_string;
use function OzStore\RecentPurchases\records_from_rows;
use function OzStore\RecentPurchases\distribute_mock_dates;
use function OzStore\RecentPurchases\roll_stale_mock_dates;
use function OzStore\RecentPurchases\merge_display_records;
use function OzStore\RecentPurchases\to_display_record;
use function OzStore\RecentPurchases\mock_boxes_plan;
use function OzStore\RecentPurchases\boxes_label;
use function OzStore\RecentPurchases\order_for_display;

check(mask_name('Jackson') === 'J********n', 'Jackson mask');
check(mask_name('Jo') === 'J********o', 'two-char mask');
check(mask_name('J') === 'J', 'single-char mask');
check(mask_name('') === '', 'empty mask');
check(mask_name('Zoë') === 'Z********ë', 'Zoë multibyte mask');
check(mask_name('李') === '李', 'CJK single-char mask');
check(mask_name('李明') === '李********明', 'CJK two-char mask');
check(mask_name('Émile') === 'É********e', 'Émile multibyte mask');
check(resolve_date(0, strtotime('2026-11-21 12:00:00 UTC')) === '2026/11/21', 'daysAgo 0');
check(resolve_date(4, strtotime('2026-11-21 12:00:00 UTC')) === '2026/11/17', 'daysAgo 4');
check(load_mock_rows_from_string('{') === [], 'bad json empty');
check(records_from_rows([['region' => 'AUS']], strtotime('2026-11-21 12:00:00 UTC')) === [], 'incomplete skipped');
check(
    records_from_rows(
        [['region' => 'AUS', 'flag' => '🇦🇺', 'name' => 'Jackson', 'daysAgo' => 4]],
        strtotime('2026-11-21 12:00:00 UTC')
    ) === [['region' => 'AUS', 'flag' => '🇦🇺', 'maskedName' => 'J********n', 'date' => '2026/11/17', 'boxes' => 2]],
    'full row resolves'
);
check(boxes_label(1) === '1 box', '1 box label');
check(boxes_label(2) === '2 boxes', '2 boxes label');
$plan30 = mock_boxes_plan(30);
$byBoxes = array_count_values($plan30);
check(($byBoxes[2] ?? 0) === 18, '60% are 2 boxes');
check(($byBoxes[1] ?? 0) === 4 && ($byBoxes[3] ?? 0) === 4 && ($byBoxes[4] ?? 0) === 4, 'rest split 1/3/4');

$templates = [];
for ($i = 0; $i < 30; $i++) {
    $templates[] = ['region' => 'AUS', 'flag' => '🇦🇺', 'name' => 'Name' . $i];
}
$seeded = distribute_mock_dates($templates, '2026/11/21');
check(count($seeded) === 30, 'seed count 30');
$byDay = [];
foreach ($seeded as $row) {
    check(isset($row['date']) && preg_match('#^\d{4}/\d{2}/\d{2}$#', $row['date']), 'seed date format');
    $byDay[$row['date']] = ($byDay[$row['date']] ?? 0) + 1;
}
check(count($byDay) === 7, 'seed spans 7 days');
$counts = array_values($byDay);
sort($counts);
check($counts === [4, 4, 4, 4, 4, 5, 5] || min($counts) >= 4 && max($counts) <= 5, 'seed roughly even 4–5/day');
check(isset($byDay['2026/11/21']) && isset($byDay['2026/11/15']), 'seed includes today and today-6');
$seedBoxes = array_count_values(array_map(static fn($r) => (int) $r['boxes'], $seeded));
check(($seedBoxes[2] ?? 0) === 18, 'seeded 60% two boxes');

$stale = [
    ['region' => 'AUS', 'flag' => '🇦🇺', 'name' => 'Old', 'date' => '2026/11/10'],
    ['region' => 'AUS', 'flag' => '🇦🇺', 'name' => 'Ok', 'date' => '2026/11/16'],
    ['region' => 'NZ', 'flag' => '🇳🇿', 'name' => 'Edge', 'date' => '2026/11/14'],
];
$rolled = roll_stale_mock_dates($stale, '2026/11/21', 7);
check($rolled[0]['date'] === '2026/11/21', 'stale (>7d) → today');
check($rolled[1]['date'] === '2026/11/16', 'fresh kept');
check($rolled[2]['date'] === '2026/11/14', 'exactly 7d kept');

$real = [
    to_display_record('AUS', '🇦🇺', 'Alice', '2026/11/20', 2),
    to_display_record('NZ', '🇳🇿', 'Bob', '2026/11/19', 1),
];
$mocks = [];
for ($i = 0; $i < 8; $i++) {
    $mocks[] = to_display_record('AUS', '🇦🇺', 'Mock' . $i, '2026/11/1' . ($i % 10), 2);
}
$merged = merge_display_records($real, $mocks, 10);
check(count($merged) === 10, 'merge fills to 10');
check($merged[0]['maskedName'] === 'A********e', 'real first');
check($merged[1]['maskedName'] === 'B********b', 'real second');
check($merged[2]['maskedName'] === 'M********0', 'mock fills after real');

$manyReal = [];
for ($i = 0; $i < 12; $i++) {
    $manyReal[] = to_display_record('AUS', '🇦🇺', 'Real' . $i, '2026/11/20', 2);
}
$capped = merge_display_records($manyReal, $mocks, 10);
check(count($capped) === 10, 'real≥10 caps at 10');
check($capped[0]['maskedName'] === mask_name('Real0'), 'keeps real order head');

$ordered_in = [
    to_display_record('AUS', '🇦🇺', 'Old', '2026/11/18', 1),
    to_display_record('AUS', '🇦🇺', 'Mid', '2026/11/19', 2),
    to_display_record('NZ', '🇳🇿', 'New', '2026/11/21', 2),
    to_display_record('AUS', '🇦🇺', 'Also', '2026/11/17', 3),
];
$ordered = order_for_display($ordered_in, static function (&$items) {
    $items = array_reverse($items);
});
check($ordered[0]['maskedName'] === 'N********w' && $ordered[0]['date'] === '2026/11/21', 'newest first');
check(count($ordered) === 4, 'order keeps count');
check($ordered[1]['maskedName'] === 'A********o', 'rest shuffled by callback');

$sydney = new DateTimeZone('Australia/Sydney');
foreach ([
    ['2026-11-23 08:29:59', '2026-11-23 08:30 +11:00'],
    ['2026-11-23 08:30:00', '2026-11-24 08:30 +11:00'],
    ['2026-10-03 09:00:00', '2026-10-04 08:30 +11:00'],
    ['2027-04-03 09:00:00', '2027-04-04 08:30 +10:00'],
] as [$input, $expected]) {
    $now = new DateTimeImmutable($input, $sydney);
    $next = OzStore\RecentPurchases\next_mock_roll($now);
    check($next->format('Y-m-d H:i P') === $expected, "next Sydney roll after $input");
}

exit($fails === 0 ? 0 : 1);
