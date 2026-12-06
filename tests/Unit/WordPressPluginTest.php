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
        require_once self::PLUGIN . '/includes/class-sediment-index.php';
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

    public function test_the_plugin_grades_a_and_removes_everything_it_writes(): void
    {
        $scan = (new Scanner())->scan(self::PLUGIN);
        $grade = (new Grader())->grade($scan['findings'], $scan['cleanup']);

        self::assertSame([], $scan['errors']);
        self::assertSame('A', $grade->letter);
        self::assertContains('sediment_index_cache', array_map(static fn ($f) => $f->key, $scan['findings']));
    }
}
