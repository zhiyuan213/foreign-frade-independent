<?php
/**
 * Plugin Name: Site B template configuration helpers
 * Description: Reads the generated Site B profile (000-site-profile.php) or AH_SITE_* environment values. No real site data is bundled.
 * Version: 1.0.0
 */
defined('ABSPATH') || exit;

if (!function_exists('ah_site_profile_values')) {
    function ah_site_profile_values(): array {
        if (function_exists('ah_template_site_profile')) {
            $profile = ah_template_site_profile();
            if (is_array($profile)) {
                return $profile;
            }
        }
        return array();
    }
}

if (!function_exists('ah_site_config')) {
    function ah_site_config(string $key, $default = '') {
        $profile = ah_site_profile_values();
        if (array_key_exists($key, $profile) && $profile[$key] !== '' && $profile[$key] !== array()) {
            return $profile[$key];
        }
        $env_key = 'AH_SITE_' . strtoupper((string) preg_replace('/[^a-z0-9]+/i', '_', $key));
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

if (!function_exists('ah_site_brand')) {
    function ah_site_brand(): string {
        $brand = trim((string) ah_site_config('brand_name', ''));
        if ($brand === '') {
            $brand = html_entity_decode((string) get_bloginfo('name'), ENT_QUOTES, 'UTF-8');
        }
        return $brand;
    }
}

if (!function_exists('ah_site_company')) {
    function ah_site_company(string $field): string {
        return trim((string) ah_site_config('company_' . $field, ''));
    }
}
