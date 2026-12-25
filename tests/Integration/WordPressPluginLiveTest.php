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

        // The full analyzer, inside WordPress.
        self::assertTrue($result['engine_available']);
        self::assertSame(0, $result['requests_during_scan'], 'a scan sends nothing anywhere');
        self::assertGreaterThan(5, $result['paused_steps'], 'three files, read twice, one per step');
        self::assertEquals(['sdmf_helper' => false, 'sdmf_settings' => true], $result['paused_items'], 'a constant and a helper are followed across the pauses');
        self::assertSame('sediment-fixture.php:8', ((array) $result['paused_proof'])['sdmf_settings'] ?? null);
        self::assertSame(0, $result['paused_skipped']);
        self::assertTrue($result['busy'], 'two tabs never work on one scan at once');
        self::assertSame('scanned', $result['interrupted_status'], 'a step the host ended does not end the scan');
        self::assertSame(1, $result['interrupted_skipped'], 'and the file that ended it is reported');
        self::assertSame(['error', null], $result['gave_up'], 'a plugin no step can get through is reported, not retried for ever');
        self::assertTrue($result['joined'], 'a second request joins the scan, and waits its turn while one is at work');
        self::assertEqualsCanonicalizing(['sdmf_helper', 'sdmf_settings'], $result['not_mixed'], 'one target never gets another one\'s findings');
        self::assertSame('2.0', $result['updated_version']);
        self::assertSame(['sdmf_two'], $result['updated_items'], 'nothing read from the old version is kept');
        self::assertEquals(['fixture_colour' => 'setting', 'sdmf_built_at_runtime' => 'family', 'sdmf_later' => 'family', '{prefix}sdmf_log' => 'family'], $result['likely'], 'names no code proves are matched to their likely owner');
        self::assertSame(['sdmf_a', 'sdmf_b', 'sdmf_c'], $result['likely_items'], 'and never join what is proven');
        self::assertSame('D', $result['likely_grade'], 'so the grade rests on proof alone');
        self::assertTrue($result['likely_screen']);
        self::assertSame([true, false], $result['drops_old_state'], 'a scan resumes only under the analyzer version that began it');
        self::assertTrue($result['after_update'], 'an update during a scan starts the plugin over, even if a step is cut short');
        self::assertSame([':7', 'stays:3', 'here:4', 'likely:4'], $result['picks'], 'the filters count proven and likely items');
        self::assertTrue($result['only_likely'], 'a plugin with nothing proven still shows what is likely its');
        self::assertTrue($result['theme_only_owner'], 'a scanned theme is an owner without any plugin scanned');
        self::assertTrue($result['core_owner'], 'what WordPress stores is called its own');
        self::assertTrue($result['likely_database'], 'the Database view says which owners are only likely');
        self::assertTrue($result['deleted_finished'], 'a plugin deleted while queued does not hold the scan up');
        self::assertSame('scanned', $result['theme_full_status']);
        self::assertSame('', $result['theme_full_grade'], 'a theme has no uninstall routine to grade');
        self::assertTrue($result['scanned_screen_offers_scan']);
        self::assertContains($result['job_autoload'], ['no', 'off'], 'a scan under way must not autoload either');
        self::assertSame(['gone', 'gone', 'gone'], $result['job_after_uninstall']);
        self::assertSame('gone', $result['scan_option_after_uninstall']);
        self::assertSame('gone', $result['option_after_uninstall']);
    }
}
