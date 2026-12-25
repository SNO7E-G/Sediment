<?php

/**
 * Runs the Sediment WordPress plugin, as packaged, inside a real WordPress: a
 * lookup with the network stubbed out, a scan paused, interrupted and finished, the Sediment screen and its Database view, the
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

$plugin = dirname(__DIR__, 2) . '/build/wordpress/sediment';
if (!is_file($plugin . '/vendor/sediment/Analyzer/Scanner.php')) {
    fwrite(STDERR, "build the plugin first: php bin/build-wordpress-plugin.php\n");
    exit(2);
}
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

// The full scan. A plugin that is in no Index, whose names a quick scan cannot
// follow: a constant, and a helper its callers pass the name to.
$fixture = WP_PLUGIN_DIR . '/sediment-fixture';
@mkdir($fixture);
$header = "<?php\n/*\nPlugin Name: Sediment Fixture\nVersion: %s\n*/\n";
file_put_contents($fixture . '/sediment-fixture.php', sprintf($header, '1.0') . "const SDMF_KEY = 'sdmf_settings';\nrequire __DIR__ . '/store.php';\nupdate_option( SDMF_KEY, 1 );\nsdmf_save( 'sdmf_helper' );\n");
file_put_contents($fixture . '/store.php', "<?php\nfunction sdmf_save( \$name ) {\n\tupdate_option( \$name, 1 );\n}\n");
file_put_contents($fixture . '/uninstall.php', "<?php\ndelete_option( 'sdmf_settings' );\n");
$fixtureId = 'plugin:sediment-fixture/sediment-fixture.php';
$requestsBeforeScan = count($requests);

/** Change the stored job, as a request that was cut off would have left it. */
$left = static function (array $change): void {
    update_option(Sediment_Engine::JOB, $change + (array) Sediment_Engine::job(), false);
};
$installed = static function (): array {
    wp_cache_delete('plugins', 'plugins');

    return Sediment_Scanner::targets();
};
$scanned = static fn (): array => Sediment_Scanner::cached()[$fixtureId] ?? [];
$finish = static function () use ($installed): int {
    for ($steps = 1; !Sediment_Engine::step($installed())['finished'] && $steps < 200; $steps++);

    return $steps;
};

// One file per step, each step picking up what the last one stored.
Sediment_Engine::start([$fixtureId]);
$paused = 0;
do {
    $left(['budget' => 0]);
    $progress = Sediment_Engine::step($installed());
    $paused++;
} while (!$progress['finished'] && $paused < 50);
$pausedScan = $scanned();

// A second tab while the first is at work.
Sediment_Engine::start([$fixtureId]);
WP_Upgrader::create_lock(Sediment_Engine::LOCK, 60);
$busy = Sediment_Engine::step($installed());
WP_Upgrader::release_lock(Sediment_Engine::LOCK);

// The host ended a one-file step: that file is left out, and the result says so.
$left(['budget' => 0]);
Sediment_Engine::step($installed());
$left(['budget' => 0, 'running' => true]);
$finish();
$interruptedScan = $scanned();

// The host has ended every step so far: the plugin is given up on, and the
// scan still comes to an end.
Sediment_Engine::start([$fixtureId]);
$left(['budget' => 0]);
Sediment_Engine::step($installed());
$left(['budget' => 0, 'running' => true, 'failed' => Sediment_Engine::ATTEMPTS - 1]);
Sediment_Engine::step($installed());
$gaveUp = [$scanned()['status'] ?? null, Sediment_Engine::job()];

// Asking for one more target joins the scan under way instead of replacing it.
Sediment_Engine::start([$themeId]);
$joined = [Sediment_Engine::request([$fixtureId]), Sediment_Engine::request([$fixtureId]), Sediment_Engine::job()['queue'] ?? null, Sediment_Engine::job()['total'] ?? null];
WP_Upgrader::create_lock(Sediment_Engine::LOCK, 60);
$joined[] = Sediment_Engine::request([$fixtureId]);
WP_Upgrader::release_lock(Sediment_Engine::LOCK);
$joinedExpected = [true, true, [$fixtureId, $themeId], 2, false];

// A stored state from another target is never finished under this one's name.
Sediment_Engine::start([$themeId]);
$left(['budget' => 0]);
Sediment_Engine::step($installed());
$left(['current' => $fixtureId, 'version' => '1.0']);
$finish();
$notMixed = array_column($scanned()['items'] ?? [], 'key');

// Sediment itself updated halfway through: what the old analyzer read is dropped.
$dropsOldState = [];
foreach ([SEDIMENT_PLUGIN_VERSION, '0.1.0'] as $engine) {
    Sediment_Engine::start([$fixtureId]);
    $left(['budget' => 0]);
    Sediment_Engine::step($installed());
    [$format, $body] = explode(':', (string) get_option(Sediment_Engine::STATE), 2);
    $body = (string) base64_decode($body, true);
    $half = unserialize($format === 'gz' ? (string) gzuncompress($body) : $body);
    $half->settings[] = ['key' => 'read_before', 'file' => 'x.php', 'line' => 1];
    $body = serialize($half);
    update_option(Sediment_Engine::STATE, $format . ':' . base64_encode($format === 'gz' ? (string) gzcompress($body) : $body), false);
    $left(['engine' => $engine]);
    $finish();
    $dropsOldState[] = in_array('read_before', $scanned()['settings'] ?? [], true);
}

// The same after the host had ended the old version's last step: started over,
// not given up on. And if the host ends the first new step too, as soon as the
// job is saved, nothing the old version read is left to go on from.
Sediment_Engine::start([$fixtureId]);
$left(['budget' => 0]);
Sediment_Engine::step($installed());
$left(['engine' => '0.1.0', 'budget' => 0, 'running' => true]);
$endStep = static function (): void {
    throw new RuntimeException('The host ended the step.');
};
add_action('update_option_' . Sediment_Engine::JOB, $endStep);
try {
    Sediment_Engine::step($installed());
} catch (RuntimeException) {
    Sediment_Engine::unlock();
}
remove_action('update_option_' . Sediment_Engine::JOB, $endStep);
$afterUpdate = [Sediment_Engine::job()['engine'] ?? null, get_option(Sediment_Engine::STATE)];
$finish();
$afterUpdate[] = $scanned()['status'] ?? null;

// Updated halfway through: the result is for the version now installed.
Sediment_Engine::start([$fixtureId]);
$left(['budget' => 0]);
Sediment_Engine::step($installed());
file_put_contents($fixture . '/sediment-fixture.php', sprintf($header, '2.0') . "update_option( 'sdmf_two', 1 );\n");
$finish();
$updatedScan = $scanned();

// Names no line of code proves: one in the plugin's family of names, and one it
// registers as a setting. Shown as likely, kept out of what is counted.
file_put_contents($fixture . '/sediment-fixture.php', sprintf($header, '3.0') . "update_option( 'sdmf_a', 1 );\nupdate_option( 'sdmf_b', 1 );\nupdate_option( 'sdmf_c', 1 );\nregister_setting( 'fixture', 'fixture_colour' );\n");
update_option('sdmf_built_at_runtime', 1, false);
update_option('fixture_colour', 'red', false);
$wpdb->query("CREATE TABLE {$wpdb->prefix}sdmf_log (id INT)");
wp_schedule_single_event(time() + 600, 'sdmf_later');
Sediment_Engine::start([$fixtureId]);
$installed();
$finish();
$likelyItems = array_column($scanned()['items'] ?? [], 'key');
$likelyGrade = $scanned()['grade'] ?? null;
$likely = array_column(Sediment_Site::likely(Sediment_Site::owners(['sediment-fixture' => $scanned()]))['sediment-fixture'] ?? [], 'claim', 'key');
ob_start();
Sediment_Admin::render();
$likelyScreen = (string) ob_get_clean();
preg_match_all('/data-sdm-show="(\w*)".*?__n">(\d+)</s', explode('</details>', explode('id="sdm-sediment-fixture"', $likelyScreen, 2)[1] ?? '', 2)[0], $picks);
$picks = array_map(static fn (string $name, string $count): string => $name . ':' . $count, $picks[1], $picks[2]);
$_GET['view'] = 'database';
ob_start();
Sediment_Admin::render();
$likelyDatabase = (string) ob_get_clean();

// Nothing but a theme scanned: what it stores is still credited to it.
$allScans = Sediment_Scanner::cached();
$allLookups = get_option(Sediment_Index::OPTION);
delete_option(Sediment_Index::OPTION);
update_option(Sediment_Scanner::OPTION, [$themeId => ['items' => [['type' => 'option', 'group' => 'options', 'key' => 'sdmf_later', 'cleaned' => false], ['type' => 'cron', 'group' => 'cron', 'key' => 'sdmf_later', 'cleaned' => false]]] + $scanned()], false);
ob_start();
Sediment_Admin::render();
$themeOnly = preg_match('/<code>sdmf_later<\/code>\s*<\/td>\s*<td[^>]*>\s*' . preg_quote(esc_html(wp_get_theme()->get('Name')), '/') . '/', (string) ob_get_clean()) === 1;
unset($_GET['view']);
update_option(Sediment_Scanner::OPTION, $allScans, false);
update_option(Sediment_Index::OPTION, $allLookups, false);

// Nothing proven, one name likely: the list is still there to open.
file_put_contents($fixture . '/sediment-fixture.php', sprintf($header, '4.0') . "register_setting( 'fixture', 'fixture_colour' );\n");
Sediment_Engine::start([$fixtureId]);
$installed();
$finish();
ob_start();
Sediment_Admin::render();
$onlyLikely = str_contains((string) ob_get_clean(), 'Show 1 likely');
delete_option('sdmf_built_at_runtime');
delete_option('fixture_colour');
$wpdb->query("DROP TABLE {$wpdb->prefix}sdmf_log");
wp_clear_scheduled_hook('sdmf_later');

// Deleted while queued: passed over.
Sediment_Engine::start([$fixtureId, $themeId]);
array_map('unlink', (array) glob($fixture . '/*.php'));
rmdir($fixture);
$deletedSteps = $finish();
$themeScan = Sediment_Scanner::cached()[$themeId] ?? [];

ob_start();
Sediment_Admin::render();
$scannedScreen = (string) ob_get_clean();

// Left unfinished, so uninstall has a job to clear.
Sediment_Engine::start([$themeId]);
$jobAutoload = $wpdb->get_var($wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Sediment_Engine::JOB));
update_option(Sediment_Engine::STATE, 'x', false);
update_option(Sediment_Engine::LOCK . '.lock', 1, false);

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
    'engine_available' => Sediment_Engine::available(),
    'requests_during_scan' => count($requests) - $requestsBeforeScan,
    'paused_steps' => $paused,
    'paused_items' => array_column($pausedScan['items'] ?? [], 'cleaned', 'key'),
    'paused_proof' => array_column($pausedScan['items'] ?? [], 'at', 'key'),
    'paused_skipped' => $pausedScan['skipped'] ?? null,
    'busy' => $busy['busy'] ?? false,
    'interrupted_status' => $interruptedScan['status'] ?? null,
    'interrupted_skipped' => $interruptedScan['skipped'] ?? null,
    'gave_up' => $gaveUp,
    'joined' => $joined === $joinedExpected,
    'not_mixed' => $notMixed,
    'updated_version' => $updatedScan['version'] ?? null,
    'likely' => array_map(static fn (array $claim): string => $claim['likely'], $likely),
    'likely_items' => $likelyItems,
    'likely_grade' => $likelyGrade,
    'likely_screen' => str_contains($likelyScreen, 'Likely stored by it too') && str_contains($likelyScreen, 'sdmf_built_at_runtime') && str_contains($likelyScreen, 'and 4 likely'),
    'drops_old_state' => $dropsOldState,
    'after_update' => $afterUpdate === [SEDIMENT_PLUGIN_VERSION, false, 'scanned'],
    'theme_only_owner' => $themeOnly,
    'only_likely' => $onlyLikely,
    'picks' => $picks,
    'core_owner' => preg_match('/<code>wp_version_check<\/code>\s*<\/td>\s*<td[^>]*>\s*<span[^>]*>WordPress</', $likelyDatabase) === 1,
    'likely_database' => preg_match('/<code>sdmf_later<\/code>.{0,400}Sediment Fixture.{0,200}Likely/s', $likelyDatabase) === 1,
    'updated_items' => array_column($updatedScan['items'] ?? [], 'key'),
    'deleted_finished' => $deletedSteps < 200,
    'theme_full_status' => $themeScan['status'] ?? null,
    'theme_full_grade' => $themeScan['grade'] ?? null,
    'scanned_screen_offers_scan' => str_contains($scannedScreen, 'data-sdm-scan'),
    'job_autoload' => $jobAutoload,
    'job_after_uninstall' => [get_option(Sediment_Engine::JOB, 'gone'), get_option(Sediment_Engine::STATE, 'gone'), get_option(Sediment_Engine::LOCK . '.lock', 'gone')],
    'scan_autoload' => $scanAutoload,
    'scan_option_after_uninstall' => get_option(Sediment_Scanner::OPTION, 'gone'),
    'option_after_uninstall' => get_option(Sediment_Index::OPTION, 'gone'),
], JSON_UNESCAPED_SLASHES), "\n";
