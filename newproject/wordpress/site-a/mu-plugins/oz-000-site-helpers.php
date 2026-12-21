<?php
/**
 * Plugin Name: Site A template configuration helpers
 * Description: Reads the generated Site A profile (000-site-profile.php) or OZ_SITE_* environment values. No real site data is bundled.
 * Version: 1.0.0
 */
defined('ABSPATH') || exit;

if (!function_exists('oz_site_profile_values')) {
    function oz_site_profile_values(): array {
        if (function_exists('oz_template_site_profile')) {
            $profile = oz_template_site_profile();
            if (is_array($profile)) {
                return $profile;
            }
        }
        return array();
    }
}

if (!function_exists('oz_site_config')) {
    function oz_site_config(string $key, $default = '') {
        $profile = oz_site_profile_values();
        if (array_key_exists($key, $profile) && $profile[$key] !== '' && $profile[$key] !== array()) {
            return $profile[$key];
        }
        $env_key = 'OZ_SITE_' . strtoupper((string) preg_replace('/[^a-z0-9]+/i', '_', $key));
        $env = getenv($env_key);
        if ($env !== false && $env !== '') {
            if (in_array($key, array('public_hosts', 'origin_hosts'), true)) {
                return array_values(array_filter(array_map('trim', explode(',', $env))));
            }
            return $env;
        }
        if (defined($env_key)) {
            return constant($env_key);
        }
        return $default;
    }
}

if (!function_exists('oz_site_normalize_hosts')) {
    function oz_site_normalize_hosts($hosts): array {
        $out = array();
        foreach ((array) $hosts as $host) {
            $host = strtolower(trim((string) $host));
            if ($host === '') {
                continue;
            }
            $parsed = wp_parse_url(str_contains($host, '://') ? $host : 'https://' . $host, PHP_URL_HOST);
            if (!$parsed) {
                continue;
            }
            $parsed = rtrim(strtolower((string) $parsed), '.');
            if (preg_match('/^[a-z0-9.-]+$/', $parsed) && str_contains($parsed, '.')) {
                $out[$parsed] = true;
            }
        }
        return array_keys($out);
    }
}

if (!function_exists('oz_site_public_hosts')) {
    function oz_site_public_hosts(): array {
        $hosts = oz_site_normalize_hosts(oz_site_config('public_hosts', array()));
        if (!$hosts) {
            $home = oz_site_normalize_hosts(array((string) wp_parse_url(home_url('/'), PHP_URL_HOST)));
            $hosts = $home;
            foreach ($home as $host) {
                $hosts[] = str_starts_with($host, 'www.') ? substr($host, 4) : 'www.' . $host;
            }
            $hosts = array_values(array_unique(oz_site_normalize_hosts($hosts)));
        }
        return apply_filters('oz_site_public_hosts', $hosts);
    }
}

if (!function_exists('oz_site_origin_hosts')) {
    function oz_site_origin_hosts(): array {
        $hosts = oz_site_normalize_hosts(oz_site_config('origin_hosts', array()));
        if (!$hosts) {
            $hosts = oz_site_public_hosts();
        }
        return apply_filters('oz_site_origin_hosts', $hosts);
    }
}

if (!function_exists('oz_site_brand')) {
    function oz_site_brand(): string {
        $brand = trim((string) oz_site_config('brand_name', ''));
        if ($brand === '') {
            $brand = html_entity_decode((string) get_bloginfo('name'), ENT_QUOTES, 'UTF-8');
        }
        return $brand;
    }
}

if (!function_exists('oz_site_company')) {
    function oz_site_company(string $field): string {
        return trim((string) oz_site_config('company_' . $field, ''));
    }
}

if (!function_exists('oz_site_is_production')) {
    function oz_site_is_production(): bool {
        if (function_exists('wp_get_environment_type') && wp_get_environment_type() === 'production') {
            return true;
        }
        return (bool) apply_filters('oz_site_enable_production_tools', false);
    }
}
