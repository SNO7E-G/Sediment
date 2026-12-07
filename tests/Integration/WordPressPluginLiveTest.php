<?php

declare(strict_types=1);

namespace Sediment\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The WordPress plugin, run inside a real WordPress: it asks the network
 * nothing until an administrator clicks, shows what the Index says, checks the
 * database honestly, and removes its own option on uninstall.
 */
#[Group('integration')]
final class WordPressPluginLiveTest extends TestCase
{
    public function test_the_plugin_looks_up_shows_and_cleans_up_after_itself(): void
    {
        $wordpress = getenv('SEDIMENT_WP_PATH');
        if ($wordpress === false || !is_file($wordpress . '/wp-load.php')) {
            self::markTestSkipped('Set SEDIMENT_WP_PATH to a configured WordPress install to run the live check.');
        }

        $output = (string) shell_exec(sprintf(
            '%s %s %s 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg(__DIR__ . '/run-plugin-check.php'),
            escapeshellarg($wordpress),
        ));
        $result = json_decode(trim((string) strrchr("\n" . trim($output), "\n")), true);
        self::assertIsArray($result, "the plugin check did not return a result:\n" . $output);

        self::assertSame(0, $result['requests_before_lookup'], 'nothing may be sent before the administrator asks');
        self::assertSame([
            'https://raw.githubusercontent.com/SNO7E-G/Sediment/index-data/manifests/ak/akismet.json',
            'https://raw.githubusercontent.com/SNO7E-G/Sediment/index-data/manifests/se/sediment-not-a-plugin.json',
        ], $result['requests']);
        self::assertSame('found', $result['akismet_status']);
        self::assertSame('missing', $result['missing_status']);
        self::assertIsString($result['akismet_grade']);
        self::assertTrue($result['present']);
        self::assertFalse($result['absent']);
        self::assertTrue($result['screen_has_table']);
        self::assertTrue($result['screen_has_disclosure']);
        self::assertTrue($result['transient_present']);
        self::assertTrue($result['cron_present']);
        self::assertGreaterThanOrEqual(2048, $result['autoload_bytes'], 'the autoloaded akismet_strictness counts toward akismet');
        self::assertGreaterThan(0, $result['site_autoload_bytes']);
        self::assertContains($result['health_status'], ['good', 'recommended'], 'the Site Health check is registered once a lookup exists');
        self::assertTrue($result['database_screen_has_event'], 'the Database view lists scheduled events');
        self::assertContains($result['autoload'], ['no', 'off'], 'the cache must not autoload on every request');
        self::assertTrue($result['targets_have_theme'], 'themes are listed for the quick scan');
        self::assertSame('scanned', $result['theme_scan_status'], 'the active theme is read on the server');
        self::assertSame('scanned', $result['registered_theme_status'], 'a theme in a registered theme directory is read too');
        self::assertTrue($result['registered_theme_has_item'], 'and what it stores is named');
        self::assertSame(['theme_mods_sediment-collection/sediment-nested'], $result['nested_theme_mods'], 'a theme in a subfolder keeps its settings under its full name');
        self::assertTrue($result['outside_refused'], 'a path outside the plugin and theme folders is never read');
        self::assertTrue($result['coverage_has_index'], 'the Coverage view says what came from the Index');
        self::assertTrue($result['coverage_has_quick'], 'and what came from a quick scan');
        self::assertContains($result['scan_autoload'], ['no', 'off'], 'the scan results must not autoload either');
        self::assertSame('gone', $result['scan_option_after_uninstall']);
        self::assertSame('gone', $result['option_after_uninstall']);
    }
}
