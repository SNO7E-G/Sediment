<?php

declare(strict_types=1);

namespace Sediment\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Sediment\Analyzer\WordPressCore;

/**
 * The WordPress plugin's quick scan: what it reads from source on a site, how
 * it credits cleanup, and how closely it agrees with the full analyzer. Any
 * figure the plugin or its readme quotes about the quick scan comes from
 * {@see test_the_quick_scan_agrees_with_the_analyzer_on_the_reference_plugins()}.
 */
final class QuickScanTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../wordpress-plugin/sediment';

    private string $dir = '';

    public static function setUpBeforeClass(): void
    {
        if (!defined('ABSPATH')) {
            define('ABSPATH', sys_get_temp_dir() . '/');
        }
        require_once self::PLUGIN . '/includes/class-sediment-core.php';
        require_once self::PLUGIN . '/includes/class-sediment-scanner.php';
    }

    protected function tearDown(): void
    {
        if ($this->dir !== '' && is_dir($this->dir)) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
                /** @var \SplFileInfo $entry */
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($this->dir);
        }
    }

    /** @param array<string, string> $files */
    private function plugin(array $files): string
    {
        $this->dir = sys_get_temp_dir() . '/sediment-quick-' . bin2hex(random_bytes(4));
        foreach ($files as $name => $source) {
            $path = $this->dir . '/' . $name;
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0777, true);
            }
            file_put_contents($path, $source);
        }

        return $this->dir;
    }

    /**
     * @param array<string, mixed> $result
     * @return array<string, bool> "group:key" => cleaned
     */
    private static function items(array $result): array
    {
        $items = [];
        self::assertIsArray($result['items']);
        foreach ($result['items'] as $item) {
            self::assertIsArray($item);
            self::assertSame('quick', $item['confidence']);
            self::assertIsString($item['group']);
            self::assertIsString($item['key']);
            $items[$item['group'] . ':' . $item['key']] = (bool) $item['cleaned'];
        }

        return $items;
    }

    public function test_the_core_names_the_plugin_ships_match_the_analyzer(): void
    {
        $core = new \ReflectionClass(WordPressCore::class);
        $expected = [
            'options' => 'OPTIONS',
            'tables' => 'TABLES',
            'cron' => 'CRON_HOOKS',
            'post_types' => 'POST_TYPES',
            'taxonomies' => 'TAXONOMIES',
            'roles' => 'ROLES',
        ];
        /** @var array<string, array<string, true>> $meta */
        $meta = (array) $core->getConstant('META');

        $shipped = \Sediment_Core::NAMES;
        foreach ($expected as $group => $constant) {
            $names = array_keys((array) $core->getConstant($constant));
            sort($names);
            $have = array_keys($shipped[$group]);
            sort($have);
            self::assertSame($names, $have, "$group drifted: run php scripts/plugin-core-names.php");
        }
        foreach ($meta as $group => $keys) {
            $names = array_keys($keys);
            sort($names);
            $have = array_keys($shipped[$group]);
            sort($have);
            self::assertSame($names, $have, "$group drifted: run php scripts/plugin-core-names.php");
        }
    }

    public function test_a_plugin_is_read_for_what_it_stores_and_what_its_uninstall_removes(): void
    {
        $dir = $this->plugin([
            'acme.php' => <<<'PHP'
                <?php
                add_option( 'acme_settings', array() );
                update_option( "acme_cache_{$id}", 1 );
                update_option( 'acme_' . $suffix, 1 );
                update_option( $dynamic, 1 );
                update_option( 'blogname', 'core owns this' );
                $store->update_option( 'acme_method', 1 );
                Acme::update_option( 'acme_static', 1 );
                function update_option_later() {}
                set_transient( 'acme_rates', 1, 60 );
                \wp_schedule_event( time(), 'daily', 'acme_daily' );
                wp_schedule_single_event( time(), 'acme_once', array( 42 ) );
                add_post_meta( $id, '_wp_page_template', 'core owns this too' );
                update_user_meta( $id, 'acme_seen', 1 );
                register_post_type( 'acme_book' );
                $wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}acme_log (id int)" );
                // We CREATE TABLE for later, maybe.
                register_uninstall_hook( __FILE__, 'acme_uninstall' );
                PHP,
            'uninstall.php' => <<<'PHP'
                <?php
                delete_option( 'acme_settings' );
                wp_clear_scheduled_hook( 'acme_daily' );
                wp_clear_scheduled_hook( 'acme_once' );
                $wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}acme_log" );
                $wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_acme_%'" );
                PHP,
            'vendor/lib/store.php' => "<?php update_option( 'library_option', 1 );",
        ]);

        $result = \Sediment_Scanner::scan_path($dir);

        self::assertSame([
            'cron:acme_daily' => true,
            'cron:acme_once' => false, // scheduled with arguments, cleared without them
            'options:acme_*' => false,
            'options:acme_cache_*' => false,
            'options:acme_settings' => true,
            'post_types:acme_book' => false,
            'tables:{prefix}acme_log' => true,
            'transients:acme_rates' => true, // the LIKE covers _transient_acme_rates
            'user_meta:acme_seen' => false,
        ], self::items($result));
        self::assertSame(1, $result['unnamed']);
        self::assertTrue($result['has_uninstall']);
        self::assertTrue($result['uninstall_hook']);
        self::assertFalse($result['truncated']);
        self::assertSame(2, $result['files'], 'vendor/ is skipped, as the analyzer skips it');
    }

    public function test_a_theme_owns_its_theme_mods_and_a_single_file_plugin_is_read_alone(): void
    {
        $dir = $this->plugin([
            'functions.php' => "<?php set_theme_mod( 'accent', '#123' ); update_option( 'acme_theme_flag', 1 );",
        ]);

        self::assertSame(
            ['options:acme_theme_flag' => false, 'options:theme_mods_acme-theme' => false],
            self::items(\Sediment_Scanner::scan_path($dir, 'acme-theme'))
        );

        $single = \Sediment_Scanner::scan_path($dir . '/functions.php');
        self::assertSame(['options:acme_theme_flag' => false], self::items($single));
        self::assertFalse($single['has_uninstall']);
    }

    public function test_the_quick_scan_agrees_with_the_analyzer_on_the_reference_plugins(): void
    {
        $cache = getenv('SEDIMENT_PLUGIN_CACHE') ?: dirname(__DIR__, 2) . '/build/plugins';
        $groups = ['options', 'transients', 'cron', 'actions', 'post_meta', 'user_meta', 'term_meta', 'comment_meta', 'post_types', 'taxonomies', 'roles', 'tables'];

        $truth = $found = $agreed = $overclaimed = 0;
        foreach (glob(dirname(__DIR__) . '/Golden/manifests/*.json') ?: [] as $manifestFile) {
            $slug = basename($manifestFile, '.json');
            $source = (glob($cache . '/' . $slug . '-*', GLOB_ONLYDIR) ?: [])[0] ?? null;
            if ($source === null) {
                continue;
            }

            /** @var array{creates: array<string, list<array{key: string, cleaned: bool}>>} $manifest */
            $manifest = json_decode((string) file_get_contents($manifestFile), true);
            $analyzer = [];
            foreach ($groups as $group) {
                foreach ($manifest['creates'][$group] ?? [] as $item) {
                    $analyzer[$group . ':' . $item['key']] = $item['cleaned'];
                }
            }

            $quick = self::items(\Sediment_Scanner::scan_path($source));
            $truth += count($analyzer);
            $found += count($quick);
            foreach (array_intersect_key($quick, $analyzer) as $id => $cleaned) {
                ++$agreed;
                if ($cleaned && !$analyzer[$id]) {
                    ++$overclaimed;
                }
            }
        }

        if ($truth === 0) {
            self::markTestSkipped('The reference plugin sources are not cached; set SEDIMENT_PLUGIN_CACHE.');
        }

        // Measured on the ten reference plugins: 60% recall, 98% agreement.
        self::assertGreaterThanOrEqual(0.55, $agreed / $truth, 'the quick scan names at least half of what the analyzer names');
        self::assertGreaterThanOrEqual(0.95, $agreed / $found, 'and almost nothing the analyzer does not');
        self::assertSame(0, $overclaimed, 'the quick scan never credits a cleanup the analyzer does not');
    }
}
