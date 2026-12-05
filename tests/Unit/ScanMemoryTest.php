<?php

declare(strict_types=1);

namespace Sediment\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Sediment\Analyzer\Scanner;

/**
 * A scan's memory use must stay bounded, not grow with the whole tree. Holding
 * every syntax tree between the two passes cost hundreds of megabytes on a
 * large plugin — enough to exceed PHP's default limit and end a batch run on the
 * first big plugin it met. Trees are now kept only up to a budget sized to
 * memory_limit; with the budget at zero, memory follows the largest file alone.
 */
final class ScanMemoryTest extends TestCase
{
    private string $dir = '';

    protected function tearDown(): void
    {
        if ($this->dir !== '' && is_dir($this->dir)) {
            foreach ((array) glob($this->dir . '/*.php') as $file) {
                @unlink((string) $file);
            }
            @rmdir($this->dir);
        }
    }

    public function test_memory_does_not_grow_with_the_number_of_files(): void
    {
        $this->dir = sys_get_temp_dir() . '/sediment-mem-' . getmypid();
        @mkdir($this->dir, 0777, true);

        // Each file is substantial enough that holding all of their syntax trees
        // would be obvious in the measurement.
        $body = str_repeat("    add_option('mem_key_N_' . __LINE__, array(1, 2, 3));\n", 40);
        for ($i = 0; $i < 120; $i++) {
            file_put_contents(
                $this->dir . "/file{$i}.php",
                "<?php\nfunction mem_fn{$i}() {\n" . str_replace('_N_', "_{$i}_", $body) . "}\n",
            );
        }

        $before = memory_get_usage(true);
        $result = (new Scanner(astCacheBytes: 0))->scan($this->dir);
        $used = memory_get_usage(true) - $before;

        self::assertCount(120, $result['files']);
        self::assertNotEmpty($result['findings']);

        // Measured on this corpus: re-reading retains about 6 MB (nearly all of it
        // the findings themselves), while holding every tree costs about 36 MB.
        // The ceiling sits between the two with room on both sides, so it fails
        // if trees are retained again without being flaky in normal operation.
        self::assertLessThan(
            16 * 1024 * 1024,
            $used,
            sprintf('a scan retained %.1f MB, which suggests syntax trees are being held', $used / 1048576),
        );
    }

    public function test_a_cached_scan_finds_exactly_what_a_rereading_scan_does(): void
    {
        $this->dir = sys_get_temp_dir() . '/sediment-mem-cache-' . getmypid();
        @mkdir($this->dir, 0777, true);

        $body = str_repeat("    add_option('mem_key_N_' . __LINE__, array(1, 2, 3));\n", 40);
        for ($i = 0; $i < 40; $i++) {
            file_put_contents(
                $this->dir . "/file{$i}.php",
                "<?php\nfunction mem_fn{$i}() {\n" . str_replace('_N_', "_{$i}_", $body) . "}\n",
            );
        }

        // A small budget holds some of the trees and re-reads the rest: the
        // cache may only change how fast a scan is, never what it reports.
        $partlyCached = (new Scanner(astCacheBytes: 20_000))->scan($this->dir);
        $fullyCached = (new Scanner(astCacheBytes: 10_000_000))->scan($this->dir);
        $reread = (new Scanner(astCacheBytes: 0))->scan($this->dir);

        self::assertNotEmpty($reread['findings']);
        self::assertEquals($reread['findings'], $partlyCached['findings']);
        self::assertEquals($reread['findings'], $fullyCached['findings']);
    }

    public function test_a_file_too_big_to_parse_in_the_memory_left_is_skipped_not_fatal(): void
    {
        // TCPDF's font tables are 1.5 MB array literals that need ~400 MB to
        // tokenise; four Index plugins died on them at a 512 MB limit. The file
        // must be skipped with a recorded reason and the rest still scanned.
        $this->dir = sys_get_temp_dir() . '/sediment-mem-huge-' . getmypid();
        @mkdir($this->dir, 0777, true);
        file_put_contents($this->dir . '/plugin.php', "<?php\nadd_option('huge_ok', 1);\n");
        file_put_contents($this->dir . '/table.php', "<?php\n\$t = array(" . str_repeat("1=>2,", 60_000) . ");\n");

        $limit = (string) ini_get('memory_limit');
        ini_set('memory_limit', (string) (memory_get_usage(true) + 48 * 1024 * 1024));

        try {
            $result = (new Scanner(astCacheBytes: 0))->scan($this->dir);
        } finally {
            ini_set('memory_limit', $limit);
        }

        self::assertSame(['table.php'], array_column($result['errors'], 'file'));
        self::assertSame('E_SIZE', $result['errors'][0]['code']);
        self::assertSame('huge_ok', $result['findings'][0]->key ?? null);
    }
}
