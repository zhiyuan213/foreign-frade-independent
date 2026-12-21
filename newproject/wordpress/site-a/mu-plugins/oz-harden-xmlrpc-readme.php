<?php
/**
 * Plugin Name: OZ Harden XML-RPC & Readme
 * Description: Disable XML-RPC and block public readme/license disclosure files.
 * Author: RRS
 * Version: 1.0.0
 */

if (!defined('ABSPATH')) {
	exit;
}

add_filter('xmlrpc_enabled', '__return_false');

add_filter('xmlrpc_methods', static function () {
	return array();
});

add_action('init', static function () {
	if (is_admin()) {
		return;
	}
	$uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
	$path = strtolower((string) (wp_parse_url($uri, PHP_URL_PATH) ?? ''));
	if ($path === '/xmlrpc.php' || str_ends_with($path, '/xmlrpc.php')) {
		status_header(403);
		nocache_headers();
		exit;
	}
	foreach (array('/readme.html', '/license.txt', '/wp-config-sample.php') as $deny) {
		if ($path === $deny) {
			status_header(404);
			nocache_headers();
			exit;
		}
	}
}, 0);
