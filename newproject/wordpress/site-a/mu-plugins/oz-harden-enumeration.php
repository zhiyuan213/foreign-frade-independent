<?php
/**
 * Plugin Name: OZ Harden Enumeration
 * Description: Block anonymous WordPress user enumeration via REST and ?author= redirects.
 * Author: RRS
 * Version: 1.0.0
 */

if (!defined('ABSPATH')) {
	exit;
}

add_filter('rest_endpoints', static function ($endpoints) {
	if (is_user_logged_in() && current_user_can('list_users')) {
		return $endpoints;
	}
	foreach (array_keys($endpoints) as $route) {
		if ($route === '/wp/v2/users' || str_starts_with($route, '/wp/v2/users/')) {
			unset($endpoints[$route]);
		}
	}
	return $endpoints;
});

add_action('init', static function () {
	if (is_admin() || is_user_logged_in()) {
		return;
	}
	if (!isset($_GET['author'])) {
		return;
	}
	wp_safe_redirect(home_url('/'), 301);
	exit;
}, 0);

add_action('template_redirect', static function () {
	if (is_author() && !is_user_logged_in()) {
		global $wp_query;
		$wp_query->set_404();
		status_header(404);
		nocache_headers();
	}
}, 0);
