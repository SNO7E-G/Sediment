<?php

/**
 * Runs the Sediment WordPress plugin inside a real WordPress: a lookup with
 * the network stubbed out, the Tools screen, the database check, and the
 * plugin's own uninstall.php. Emits one JSON line for the calling test.
 *
 * usage: php run-plugin-check.php <path-to-wordpress>
 */

declare(strict_types=1);

$wordpress = $argv[1] ?? '';
if (!is_file($wordpress . '/wp-load.php')) {
    fwrite(STDERR, "usage: run-plugin-check.php <path-to-wordpress>\n");
    exit(2);
}

define('WP_ADMIN', true);
require $wordpress . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';

$plugin = dirname(__DIR__, 2) . '/wordpress-plugin/sediment';
require $plugin . '/sediment.php';

wp_set_current_user(1);

// The network is stubbed: akismet is in the Index, the other plugin is not.
$requests = [];
add_filter('pre_http_request', static function ($pre, $args, $url) use (&$requests) {
    $requests[] = $url;
    if (str_ends_with($url, '/manifests/ak/akismet.json')) {
        return ['headers' => [], 'body' => (string) file_get_contents(dirname(__DIR__) . '/Golden/manifests/akismet.json'), 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null];
    }

    return ['headers' => [], 'body' => '404: Not Found', 'response' => ['code' => 404, 'message' => 'Not Found'], 'cookies' => [], 'filename' => null];
}, 10, 3);

// Nothing reaches the network until somebody asks.
ob_start();
Sediment_Admin::render();
ob_end_clean();
$requestsBeforeLookup = count($requests);

Sediment_Index::lookup(['akismet', 'sediment-not-a-plugin']);
$cache = Sediment_Index::cached();

// One of akismet's options is in this database; the rest are not.
update_option('akismet_available_servers', ['x'], false);
$presence = Sediment_Index::presence($cache['akismet']['items'] ?? []);

ob_start();
Sediment_Admin::render();
$screen = (string) ob_get_clean();

$autoload = $wpdb->get_var($wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Sediment_Index::OPTION));

define('WP_UNINSTALL_PLUGIN', 'sediment/sediment.php');
require $plugin . '/uninstall.php';
wp_cache_flush();

echo json_encode([
    'requests_before_lookup' => $requestsBeforeLookup,
    'requests' => $requests,
    'akismet_status' => $cache['akismet']['status'] ?? null,
    'akismet_grade' => $cache['akismet']['grade'] ?? null,
    'missing_status' => $cache['sediment-not-a-plugin']['status'] ?? null,
    'present' => $presence['options:akismet_available_servers'] ?? null,
    'absent' => $presence['options:akismet_connectivity_time'] ?? null,
    'screen_has_table' => str_contains($screen, 'akismet_available_servers'),
    'screen_has_disclosure' => str_contains($screen, 'raw.githubusercontent.com'),
    'autoload' => $autoload,
    'option_after_uninstall' => get_option(Sediment_Index::OPTION, 'gone'),
], JSON_UNESCAPED_SLASHES), "\n";
