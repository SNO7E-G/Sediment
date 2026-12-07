<?php

/**
 * Runs the Sediment WordPress plugin inside a real WordPress: a lookup with
 * the network stubbed out, the Sediment screen and its Database view, the
 * database checks, Site Health, and the plugin's own uninstall.php. Emits one JSON line for the calling test.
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

// One of akismet's options is in this database, one autoloaded option, one
// transient and one scheduled event; the rest are not.
update_option('akismet_available_servers', ['x'], false);
update_option('akismet_strictness', str_repeat('x', 2048), true);
set_transient('akismet_connector_key_status', 'x', 3600);
wp_schedule_single_event(time() + 3600, 'akismet_email_fallback');
$autoload = 0;
$presence = Sediment_Index::presence($cache['akismet']['items'] ?? [], $autoload);
$health = apply_filters('site_status_tests', ['direct' => [], 'async' => []]);
$healthResult = isset($health['direct']['sediment_scheduled_events']) ? Sediment_Admin::health_test() : null;

ob_start();
Sediment_Admin::render();
$screen = (string) ob_get_clean();

$_GET['view'] = 'database';
ob_start();
Sediment_Admin::render();
$databaseScreen = (string) ob_get_clean();
unset($_GET['view']);


// A theme in a directory another plugin registered is still a theme.
$extraRoot = sys_get_temp_dir() . '/sediment-extra-themes';
@mkdir($extraRoot . '/sediment-extra', 0777, true);
file_put_contents($extraRoot . '/sediment-extra/style.css', "/*\nTheme Name: Sediment Extra\n*/\n");
file_put_contents($extraRoot . '/sediment-extra/index.php', "<?php\n"); // WordPress lists no theme without one.
file_put_contents($extraRoot . '/sediment-extra/functions.php', "<?php\nadd_option( 'sediment_extra_setting', 1 );\n");
// One folder down, WordPress names it "collection/theme", and so its theme_mods_ option.
@mkdir($extraRoot . '/sediment-collection/sediment-nested', 0777, true);
file_put_contents($extraRoot . '/sediment-collection/sediment-nested/style.css', "/*\nTheme Name: Sediment Nested\n*/\n");
file_put_contents($extraRoot . '/sediment-collection/sediment-nested/index.php', "<?php\n");
file_put_contents($extraRoot . '/sediment-collection/sediment-nested/functions.php', "<?php\nset_theme_mod( 'accent', 'red' );\n");
register_theme_directory($extraRoot);
search_theme_directories(true);

// The quick scan reads what the Index does not cover, here on the server.
$targets = Sediment_Scanner::targets();
Sediment_Scanner::scan($targets);
$scans = Sediment_Scanner::cached();
$themeId = 'theme:' . get_stylesheet();
$_GET['view'] = 'coverage';
ob_start();
Sediment_Admin::render();
$coverageScreen = (string) ob_get_clean();
unset($_GET['view']);
$scanAutoload = $wpdb->get_var($wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Sediment_Scanner::OPTION));
$cacheAutoload = $wpdb->get_var($wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Sediment_Index::OPTION));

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
    'autoload' => $cacheAutoload,
    'transient_present' => $presence['transients:akismet_connector_key_status'] ?? null,
    'cron_present' => $presence['cron:akismet_email_fallback'] ?? null,
    'autoload_bytes' => $autoload,
    'site_autoload_bytes' => Sediment_Site::autoload_total()['bytes'],
    'health_status' => $healthResult['status'] ?? null,
    'database_screen_has_event' => str_contains($databaseScreen, 'akismet_email_fallback'),
    'theme_scan_status' => $scans[$themeId]['status'] ?? null,
    'targets_have_theme' => isset($targets[$themeId]),
    'registered_theme_status' => $scans['theme:sediment-extra']['status'] ?? null,
    'registered_theme_has_item' => in_array('sediment_extra_setting', array_column($scans['theme:sediment-extra']['items'] ?? [], 'key'), true),
    'nested_theme_mods' => array_column($scans['theme:sediment-collection/sediment-nested']['items'] ?? [], 'key'),
    'outside_refused' => Sediment_Scanner::inside_roots(ABSPATH . 'wp-config-sample.php') === null,
    'coverage_has_index' => str_contains($coverageScreen, 'Index, grade'),
    'coverage_has_quick' => str_contains($coverageScreen, 'Quick scan'),
    'scan_autoload' => $scanAutoload,
    'scan_option_after_uninstall' => get_option(Sediment_Scanner::OPTION, 'gone'),
    'option_after_uninstall' => get_option(Sediment_Index::OPTION, 'gone'),
], JSON_UNESCAPED_SLASHES), "\n";
