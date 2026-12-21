<?php
// Test-only settings: HTTP calls are intercepted by tiktok-woocommerce-test.php.
define('OZ_TIKTOK_ENABLED', true);
define('OZ_TIKTOK_PIXEL_ID', 'TESTPIXEL');
define('OZ_TIKTOK_ACCESS_TOKEN', 'TESTTOKEN');
define('OZ_TIKTOK_ALLOWED_HOSTS', 'localhost');
define('OZ_TIKTOK_CONSENT_MODE', 'grant');
$_SERVER['HTTP_HOST'] = 'localhost:8092';
