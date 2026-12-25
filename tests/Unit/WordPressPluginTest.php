<?php

declare(strict_types=1);

namespace Sediment\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Sediment\Analyzer\Scanner;
use Sediment\Command\IndexCommand;
use Sediment\Manifest\Grader;

/**
 * The WordPress plugin reads manifests from the published dataset, so it must
 * build exactly the paths the Index publishes, and it must practise what the
 * project preaches: grade A, removing everything it writes.
 */
final class WordPressPluginTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../wordpress-plugin/sediment';

    public static function setUpBeforeClass(): void
    {
        if (!defined('ABSPATH')) {
            define('ABSPATH', sys_get_temp_dir() . '/');
        }
        $GLOBALS['wpdb'] ??= (object) ['prefix' => 'wp_'];
        require_once self::PLUGIN . '/includes/class-sediment-core.php';
        require_once self::PLUGIN . '/includes/class-sediment-index.php';
        require_once self::PLUGIN . '/includes/class-sediment-site.php';
        require_once self::PLUGIN . '/includes/class-sediment-admin.php';
    }

    public function test_the_plugin_and_the_index_agree_on_where_a_manifest_lives(): void
    {
        foreach (['akismet', 'a', 'wp-mail-smtp', '0-delay-late-caching', 'woocommerce'] as $slug) {
            self::assertSame(IndexCommand::publishedPath($slug), \Sediment_Index::manifest_path($slug), $slug);
        }
    }

    public function test_only_a_plugin_directory_is_matched_to_a_slug(): void
    {
        self::assertSame('akismet', \Sediment_Index::slug_of('akismet/akismet.php'));
        self::assertNull(\Sediment_Index::slug_of('hello.php'));
        self::assertNull(\Sediment_Index::slug_of('../escape/x.php'));
    }

    public function test_a_published_manifest_summarizes_to_what_the_screen_needs(): void
    {
        /** @var array{grade: string, creates: array<string, list<mixed>>} $manifest */
        $manifest = json_decode((string) file_get_contents(__DIR__ . '/../Golden/manifests/woocommerce.json'), true);

        $summary = \Sediment_Index::summarize($manifest);
        self::assertIsArray($summary);
        self::assertSame($manifest['grade'], $summary['grade']);
        self::assertSame('WC_REMOVE_ALL_DATA', $summary['condition_option']);
        self::assertTrue($summary['has_uninstall']);

        $total = 0;
        foreach ($manifest['creates'] as $items) {
            $total += count($items);
        }
        self::assertIsArray($summary['items']);
        self::assertCount($total, $summary['items']);
        self::assertNull(\Sediment_Index::summarize(['grade' => 'A']), 'not a manifest');
    }

    public function test_the_menu_icon_ships_as_its_source_svg(): void
    {
        self::assertSame(
            'data:image/svg+xml;base64,' . base64_encode((string) file_get_contents(self::PLUGIN . '/assets/menu-icon.svg')),
            \Sediment_Admin::MENU_ICON
        );
    }

    /**
     * @param list<string> $keys "group:key"
     * @param list<string> $settings
     * @return array<string, mixed>
     */
    private static function entry(array $keys, array $settings = []): array
    {
        return ['items' => array_map(static function (string $id): array {
            [$group, $key] = explode(':', $id, 2);

            return ['group' => $group, 'key' => $key, 'cleaned' => false, 'confidence' => ''];
        }, $keys), 'settings' => $settings];
    }

    /**
     * @param array<string, array<string, mixed>> $owners
     * @return string|null "id", or "id" and what makes it likely
     */
    private static function owner(array $owners, string $group, string $name): ?string
    {
        $claim = \Sediment_Site::owner($owners, $group, $name);

        return $claim === null ? null : trim($claim['id'] . ' ' . $claim['likely']);
    }

    public function test_options_and_cron_hooks_are_traced_to_the_plugin_that_stores_them(): void
    {
        $owners = \Sediment_Site::owners([
            'shop' => self::entry(['options:shop_settings', 'options:shop_cache_*', 'options:wp_*', 'transients:shop_rates', 'cron:shop_daily']),
            'gone' => ['status' => 'missing'],
        ]);

        self::assertSame('shop', self::owner($owners, 'options', 'shop_settings'));
        self::assertSame('shop prefix', self::owner($owners, 'options', 'shop_cache_42'), 'a wildcard names only the start, so it is never certain');
        self::assertSame('shop', self::owner($owners, 'options', '_transient_shop_rates'));
        self::assertSame('shop', self::owner($owners, 'options', '_transient_timeout_shop_rates'));
        self::assertSame('shop', self::owner($owners, 'cron', 'shop_daily'));
        self::assertNull(self::owner($owners, 'options', 'wp_user_roles'), 'a short prefix claims nothing');
    }

    public function test_a_name_no_code_spells_out_gets_a_likely_owner_or_none(): void
    {
        $shop = self::entry(['options:shop_a', 'options:shop_b', 'cron:shop_c', 'tables:{prefix}shop_d', 'options:wp_shop', 'options:wp_shop_x', 'options:wp_shop_y'], ['checkout_colour']);
        $rates = self::entry(['options:shop_rates_a', 'options:shop_rates_b', 'options:shop_rates_c', 'options:shop_rates_*', 'options:solo_a', 'options:solo_b']);

        $owners = \Sediment_Site::owners(['shop' => $shop]);
        self::assertSame('shop family', self::owner($owners, 'options', 'shop_new'));
        self::assertSame('shop family', self::owner($owners, 'tables', '{prefix}shop_orders'), 'families cross from one kind of data to another');
        self::assertSame('shop family', self::owner($owners, 'options', 'widget_shop_cart'));
        self::assertSame('shop setting', self::owner($owners, 'options', 'checkout_colour'));
        self::assertSame('shop', self::owner($owners, 'options', 'shop_a'), 'proof comes before inference');
        self::assertNull(self::owner($owners, 'options', 'shopping_list'), 'families are whole words');
        $addon = \Sediment_Site::owners(['shop-addon' => self::entry(['options:shop_*', 'options:widget_*', 'options:addon_a'])]);
        self::assertNull(self::owner($addon, 'options', 'shop_orders'), 'one line building shop_* does not make an add-on the owner of shop_');
        self::assertNull(self::owner($addon, 'options', 'widget_calendar_x'));
        self::assertNull(self::owner($owners, 'options', 'wp_shop_z'), 'a name that starts like WordPress\'s own is nobody\'s');
        self::assertNull(self::owner($owners, 'options', 'widget_text'), 'nor is what WordPress stores');
        self::assertNull(self::owner($owners, 'options', 'other_thing'));
        $GLOBALS['wpdb'] = (object) ['prefix' => 'shop_'];
        self::assertNull(self::owner($owners, 'options', 'shop_user_roles'), 'WordPress names its roles after the table prefix');
        $GLOBALS['wpdb'] = (object) ['prefix' => 'wp_'];

        $owners = \Sediment_Site::owners(['shop' => $shop, 'shop-rates' => $rates]);
        self::assertNull(self::owner($owners, 'options', 'shop_new'), 'a family two plugins use says nothing');
        self::assertSame('shop-rates prefix', self::owner($owners, 'options', 'shop_rates_9'));
        self::assertSame('shop-rates family', self::owner($owners, 'cron', 'shop_rates_sync'), 'the longer family decides');
        self::assertNull(self::owner($owners, 'options', 'solo_c'), 'two names are not a family');

        $owners = \Sediment_Site::owners(['shop' => $shop, 'copy' => $shop]);
        self::assertNull(self::owner($owners, 'options', 'shop_a'), 'what two plugins store is not one\'s alone');
        self::assertNull(self::owner($owners, 'options', 'checkout_colour'));
    }

    public function test_the_plugin_grades_a_and_removes_everything_it_writes(): void
    {
        $scan = (new Scanner())->scan(self::PLUGIN);
        $grade = (new Grader())->grade($scan['findings'], $scan['cleanup']);

        self::assertSame([], $scan['errors']);
        self::assertSame('A', $grade->letter);
        $keys = array_map(static fn ($f) => $f->key, $scan['findings']);
        self::assertContains('sediment_index_cache', $keys);
        self::assertContains('sediment_scan_cache', $keys);
    }
}
