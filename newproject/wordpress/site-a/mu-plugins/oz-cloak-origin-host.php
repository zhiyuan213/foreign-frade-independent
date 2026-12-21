<?php
/**
 * Plugin Name: OZ Cloak Origin Host
 * Description: When RRS pulls Site A through its origin host (or X-Forwarded-Host is the public entry), skip WordPress canonical host redirects so the reverse proxy does not loop. Hosts come from the generated site profile or the oz_site_public_hosts / oz_site_origin_hosts filters.
 * Author: RRS
 * Version: 1.0.0
 */

if (!defined('ABSPATH')) {
	exit;
}

/** Public entry hosts for Site A. Generated profile > OZ_SITE_PUBLIC_HOSTS > home_url. */
function oz_cloak_public_hosts(): array {
	return function_exists('oz_site_public_hosts') ? oz_site_public_hosts() : array();
}

/** Origin hosts RRS uses for user.target. Generated profile > home_url. */
function oz_cloak_origin_hosts(): array {
	return function_exists('oz_site_origin_hosts') ? oz_site_origin_hosts() : array();
}

add_filter('redirect_canonical', static function ($redirect_url, $requested_url) {
	$host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
	$xff_host = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_HOST'] ?? ''));
	if (str_contains($xff_host, ',')) {
		$xff_host = trim(explode(',', $xff_host, 2)[0]);
	}

	$public = oz_cloak_public_hosts();
	$origin = oz_cloak_origin_hosts();

	// RRS sets X-Forwarded-Host to the entry hostname.
	if ($xff_host !== '' && in_array($xff_host, $public, true)) {
		return false;
	}

	// Direct pulls with the origin Host while WordPress siteurl is the public entry.
	if ($host !== '' && in_array($host, $origin, true)) {
		return false;
	}

	return $redirect_url;
}, 10, 2);

/**
 * 仅当顾客「公网直打技术域」时，把支付回跳 303 到公开入口。
 * RRS 回源时 Host 也是技术域，但 X-Forwarded-Host 已是公开入口——此时禁止再跳，
 * 否则浏览器在 ozkamagra ↔ 回源之间死循环，最终触发「访问过于频繁」。
 */
add_action('template_redirect', static function () {
	$xff = strtolower(trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_HOST'] ?? ''), 2)[0]));
	if ($xff !== '' && in_array($xff, oz_cloak_public_hosts(), true)) {
		return;
	}
	$host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
	if ($host === '' || !in_array($host, oz_cloak_origin_hosts(), true)) {
		return;
	}
	if (empty($_GET['ozpb_return']) && empty($_GET['ozpb_pay']) && empty($_GET['ozpb_fly'])) {
		return;
	}
	$public = oz_cloak_public_hosts()[0] ?? '';
	if ($public === '') {
		return;
	}
	$uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
	wp_redirect('https://' . $public . $uri, 303);
	exit;
}, 0);
