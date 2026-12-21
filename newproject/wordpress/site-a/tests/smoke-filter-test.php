<?php
/**
 * CLI asserts for smoke catalog filter helpers (no WordPress bootstrap).
 * Run: php tests/smoke-filter-test.php
 */
define('ABSPATH', __DIR__ . '/../');

$smoke = dirname(__DIR__) . '/inc/smoke.php';
if (!is_file($smoke)) {
    fwrite(STDERR, "FAIL: missing inc/smoke.php\n");
    exit(1);
}
require_once $smoke;

$products = array(
    array('name' => 'A', 'bestSeller' => true, 'categories' => array('Cigarette', 'Marlboro')),
    array('name' => 'B', 'bestSeller' => false, 'categories' => array('Tobacco', 'Drum')),
    array('name' => 'C', 'bestSeller' => false, 'categories' => array('Cigarette', 'JPS')),
);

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

check(function_exists('oz_smoke_filter_catalog_products'), 'oz_smoke_filter_catalog_products exists');
check(function_exists('oz_smoke_display_brand'), 'oz_smoke_display_brand exists');

if (function_exists('oz_smoke_filter_catalog_products')) {
    check(count(oz_smoke_filter_catalog_products($products, 'bestsellers')) === 1, 'bestsellers count === 1');
    check(count(oz_smoke_filter_catalog_products($products, 'cigarettes')) === 2, 'cigarettes count === 2');
    check(count(oz_smoke_filter_catalog_products($products, 'tobacco')) === 1, 'tobacco count === 1');
}

if (function_exists('oz_smoke_display_brand')) {
    check(oz_smoke_display_brand() === 'OZKAMA', 'display brand OZKAMA');
}

check(function_exists('oz_home_path_should_redirect_to_ka'), 'oz_home_path_should_redirect_to_ka exists');
if (function_exists('oz_home_path_should_redirect_to_ka')) {
    check(oz_home_path_should_redirect_to_ka('/') === true, 'path / redirects');
    check(oz_home_path_should_redirect_to_ka('') === true, 'empty path redirects');
    check(oz_home_path_should_redirect_to_ka('/ka') === false, 'path /ka does not redirect');
    check(oz_home_path_should_redirect_to_ka('/ka/') === false, 'path /ka/ does not redirect');
    check(oz_home_path_should_redirect_to_ka('/sk/') === false, 'path /sk/ does not redirect');
}

exit($fails === 0 ? 0 : 1);
