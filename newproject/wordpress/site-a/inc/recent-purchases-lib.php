<?php
/**
 * Pure helpers for KA recent-purchase tip (no WordPress required).
 */
namespace OzStore\RecentPurchases;

function mock_roll_today(\DateTimeImmutable $now): \DateTimeImmutable {
    return $now->setTime(8, 30);
}

function next_mock_roll(\DateTimeImmutable $now): \DateTimeImmutable {
    $today = mock_roll_today($now);
    return $now < $today ? $today : $today->modify('+1 day');
}

function mask_name(string $name): string {
    $name = trim($name);
    if ($name === '') {
        return '';
    }
    $len = function_exists('mb_strlen') ? mb_strlen($name, 'UTF-8') : strlen($name);
    if ($len === 1) {
        return $name;
    }
    if (function_exists('mb_substr')) {
        $first = mb_substr($name, 0, 1, 'UTF-8');
        $last = mb_substr($name, -1, 1, 'UTF-8');
    } else {
        $first = $name[0];
        $last = $name[strlen($name) - 1];
    }
    return $first . str_repeat('*', 8) . $last;
}

function resolve_date(int $days_ago, ?int $now = null): string {
    $now = $now ?? time();
    $days_ago = max(0, $days_ago);
    if (function_exists('wp_timezone')) {
        $tz = wp_timezone();
        $dt = (new \DateTimeImmutable('@' . $now))->setTimezone($tz);
        return $dt->modify('-' . $days_ago . ' days')->format('Y/m/d');
    }
    return gmdate('Y/m/d', $now - ($days_ago * DAY_IN_SECONDS_FALLBACK()));
}

function DAY_IN_SECONDS_FALLBACK(): int {
    return 86400;
}

/** @return list<array<string,mixed>> */
function load_mock_rows_from_string(string $json): array {
    $decoded = json_decode($json, true);
    return is_array($decoded) ? array_values($decoded) : [];
}

/** @return list<array<string,mixed>> */
function load_mock_rows_from_file(string $path): array {
    if (!is_readable($path)) {
        return [];
    }
    $raw = file_get_contents($path);
    if ($raw === false) {
        return [];
    }
    return load_mock_rows_from_string($raw);
}

/**
 * @param list<array<string,mixed>> $rows
 * @return list<array{region:string,flag:string,maskedName:string,date:string,boxes:int}>
 */
function records_from_rows(array $rows, ?int $now = null): array {
    $out = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $region = isset($row['region']) ? trim((string) $row['region']) : '';
        $flag = isset($row['flag']) ? (string) $row['flag'] : '';
        $name = isset($row['name']) ? (string) $row['name'] : '';
        if ($region === '' || $flag === '' || trim($name) === '' || !isset($row['daysAgo'])) {
            continue;
        }
        if (!is_numeric($row['daysAgo'])) {
            continue;
        }
        $boxes = isset($row['boxes']) && is_numeric($row['boxes']) ? (int) $row['boxes'] : 2;
        $out[] = to_display_record($region, $flag, $name, resolve_date((int) $row['daysAgo'], $now), $boxes);
    }
    return $out;
}

/**
 * @return array{region:string,flag:string,maskedName:string,date:string,boxes:int}
 */
function to_display_record(string $region, string $flag, string $name, string $date, int $boxes = 2): array {
    return [
        'region' => $region,
        'flag' => $flag,
        'maskedName' => mask_name($name),
        'date' => $date,
        'boxes' => max(1, $boxes),
    ];
}

/** "1 box" / "2 boxes" */
function boxes_label(int $boxes): string {
    $n = max(1, $boxes);
    return $n === 1 ? '1 box' : $n . ' boxes';
}

/**
 * 60% → 2 boxes; remaining split evenly across 1, 3, 4.
 *
 * @return list<int>
 */
function mock_boxes_plan(int $n): array {
    $n = max(0, $n);
    if ($n === 0) {
        return [];
    }
    $two = (int) round($n * 0.6);
    if ($two > $n) {
        $two = $n;
    }
    $rest = $n - $two;
    $each = intdiv($rest, 3);
    $rem = $rest % 3;
    $plan = array_fill(0, $two, 2);
    foreach ([1, 3, 4] as $i => $boxes) {
        $count = $each + ($i < $rem ? 1 : 0);
        for ($j = 0; $j < $count; $j++) {
            $plan[] = $boxes;
        }
    }
    return $plan;
}

/**
 * Attach boxes to mock rows (deterministic shuffle from names).
 *
 * @param list<array<string,mixed>> $mocks
 * @return list<array<string,mixed>>
 */
function assign_mock_boxes(array $mocks): array {
    $n = count($mocks);
    $plan = mock_boxes_plan($n);
    $seed = 0;
    foreach ($mocks as $row) {
        $seed = crc32(($row['name'] ?? '') . '|' . $seed);
    }
    mt_srand((int) sprintf('%u', $seed));
    for ($i = $n - 1; $i > 0; $i--) {
        $j = mt_rand(0, $i);
        $tmp = $plan[$i];
        $plan[$i] = $plan[$j];
        $plan[$j] = $tmp;
    }
    mt_srand();
    $out = [];
    foreach ($mocks as $i => $row) {
        if (!is_array($row)) {
            continue;
        }
        $copy = $row;
        $copy['boxes'] = $plan[$i] ?? 2;
        $out[] = $copy;
    }
    return $out;
}

/**
 * Assign absolute Y/m/d dates evenly across today … today-6 (7 days).
 *
 * @param list<array{region?:string,flag?:string,name?:string}> $templates
 * @return list<array{region:string,flag:string,name:string,date:string,boxes:int}>
 */
function distribute_mock_dates(array $templates, string $today_ymd): array {
    $today = parse_ymd($today_ymd);
    if ($today === null) {
        return [];
    }
    $n = count($templates);
    if ($n === 0) {
        return [];
    }
    $out = [];
    foreach ($templates as $i => $row) {
        if (!is_array($row)) {
            continue;
        }
        $region = isset($row['region']) ? trim((string) $row['region']) : '';
        $flag = isset($row['flag']) ? (string) $row['flag'] : '';
        $name = isset($row['name']) ? trim((string) $row['name']) : '';
        if ($region === '' || $flag === '' || $name === '') {
            continue;
        }
        $days_ago = (int) ($i % 7);
        $date = $today->modify('-' . $days_ago . ' days')->format('Y/m/d');
        $out[] = [
            'region' => $region,
            'flag' => $flag,
            'name' => $name,
            'date' => $date,
        ];
    }
    return assign_mock_boxes($out);
}

/**
 * Dates older than $keep_days (exclusive of the boundary day) become $today_ymd.
 *
 * @param list<array{region:string,flag:string,name:string,date:string}> $mocks
 * @return list<array{region:string,flag:string,name:string,date:string}>
 */
function roll_stale_mock_dates(array $mocks, string $today_ymd, int $keep_days = 7): array {
    $today = parse_ymd($today_ymd);
    if ($today === null) {
        return $mocks;
    }
    $cutoff = $today->modify('-' . max(0, $keep_days) . ' days');
    $out = [];
    foreach ($mocks as $row) {
        if (!is_array($row)) {
            continue;
        }
        $copy = $row;
        $date = isset($copy['date']) ? parse_ymd((string) $copy['date']) : null;
        if ($date !== null && $date < $cutoff) {
            $copy['date'] = $today_ymd;
        }
        $out[] = $copy;
    }
    return $out;
}

/**
 * Real first, then mocks, capped at $limit.
 *
 * @param list<array{region:string,flag:string,maskedName:string,date:string,boxes:int}> $real
 * @param list<array{region:string,flag:string,maskedName:string,date:string,boxes:int}> $mocks
 * @return list<array{region:string,flag:string,maskedName:string,date:string,boxes:int}>
 */
function merge_display_records(array $real, array $mocks, int $limit = 10): array {
    $limit = max(0, $limit);
    if ($limit === 0) {
        return [];
    }
    $out = [];
    foreach ($real as $row) {
        if (count($out) >= $limit) {
            break;
        }
        if (is_display_record($row)) {
            $out[] = $row;
        }
    }
    foreach ($mocks as $row) {
        if (count($out) >= $limit) {
            break;
        }
        if (is_display_record($row)) {
            $out[] = $row;
        }
    }
    return $out;
}

/**
 * Newest date first; remaining records shuffled (not time-sorted).
 *
 * @param list<array{region:string,flag:string,maskedName:string,date:string,boxes:int}> $records
 * @param callable|null $shuffler function(array &$items): void — defaults to shuffle()
 * @return list<array{region:string,flag:string,maskedName:string,date:string,boxes:int}>
 */
function order_for_display(array $records, ?callable $shuffler = null): array {
    $valid = [];
    foreach ($records as $row) {
        if (is_display_record($row)) {
            $valid[] = $row;
        }
    }
    if (count($valid) <= 1) {
        return $valid;
    }
    $newest_i = 0;
    $newest_date = (string) $valid[0]['date'];
    foreach ($valid as $i => $row) {
        $d = (string) $row['date'];
        if (strcmp($d, $newest_date) > 0) {
            $newest_date = $d;
            $newest_i = $i;
        }
    }
    $newest = $valid[$newest_i];
    $rest = [];
    foreach ($valid as $i => $row) {
        if ($i === $newest_i) {
            continue;
        }
        $rest[] = $row;
    }
    if ($rest) {
        if ($shuffler) {
            $shuffler($rest);
        } else {
            shuffle($rest);
        }
    }
    return array_merge([$newest], $rest);
}

/**
 * @param mixed $row
 */
function is_display_record($row): bool {
    return is_array($row)
        && isset($row['region'], $row['flag'], $row['maskedName'], $row['date'], $row['boxes'])
        && $row['region'] !== ''
        && $row['flag'] !== ''
        && $row['maskedName'] !== ''
        && $row['date'] !== ''
        && (int) $row['boxes'] >= 1;
}

function parse_ymd(string $ymd): ?\DateTimeImmutable {
    $ymd = str_replace('-', '/', $ymd);
    $dt = \DateTimeImmutable::createFromFormat('!Y/m/d', $ymd);
    if (!$dt instanceof \DateTimeImmutable) {
        return null;
    }
    $errors = \DateTimeImmutable::getLastErrors();
    if (is_array($errors) && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0)) {
        return null;
    }
    return $dt;
}

/**
 * Map ISO country to tip region + flag (AU/NZ preferred; default AUS).
 *
 * @return array{region:string,flag:string}
 */
function region_from_country(string $country): array {
    $c = strtoupper(trim($country));
    if ($c === 'NZ') {
        return ['region' => 'NZ', 'flag' => '🇳🇿'];
    }
    return ['region' => 'AUS', 'flag' => '🇦🇺'];
}

/**
 * @param list<array{region:string,flag:string,name:string,date:string,boxes?:int}> $mocks
 * @return list<array{region:string,flag:string,maskedName:string,date:string,boxes:int}>
 */
function mocks_to_display(array $mocks): array {
    $out = [];
    foreach ($mocks as $row) {
        if (!is_array($row)) {
            continue;
        }
        $region = isset($row['region']) ? trim((string) $row['region']) : '';
        $flag = isset($row['flag']) ? (string) $row['flag'] : '';
        $name = isset($row['name']) ? (string) $row['name'] : '';
        $date = isset($row['date']) ? (string) $row['date'] : '';
        if ($region === '' || $flag === '' || trim($name) === '' || $date === '') {
            continue;
        }
        $boxes = isset($row['boxes']) && is_numeric($row['boxes']) ? (int) $row['boxes'] : 2;
        $out[] = to_display_record($region, $flag, $name, $date, $boxes);
    }
    return $out;
}
