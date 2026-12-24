<?php

declare(strict_types=1);

namespace Sediment\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sediment\Analyzer\Scanner;
use Sediment\Analyzer\ScanState;

/**
 * The WordPress plugin scans a few seconds per request and stores the scan in
 * between. Where it was cut must never show in the result.
 */
final class ResumedScanTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function fixtures(): iterable
    {
        foreach ((array) glob(dirname(__DIR__) . '/fixtures/*', GLOB_ONLYDIR) as $fixture) {
            yield basename((string) $fixture) => [(string) $fixture];
        }
    }

    #[DataProvider('fixtures')]
    public function test_a_scan_stored_after_every_file_finds_what_an_uninterrupted_one_does(string $fixture): void
    {
        $state = (new Scanner())->start($fixture);
        $steps = 0;
        do {
            // A deadline already past still reads one file.
            $done = (new Scanner())->advance($state, 0.0);
            $state = self::stored($state);
            $steps++;
        } while (!$done);

        self::assertGreaterThanOrEqual(count($state->files), $steps);
        self::assertEquals((new Scanner())->scan($fixture), (new Scanner())->finish($state));
    }

    public function test_progress_only_moves_forward_and_ends_complete(): void
    {
        $state = (new Scanner())->start(dirname(__DIR__) . '/fixtures/dirty-plugin');
        $seen = [];
        do {
            $seen[] = $state->progress();
            $done = (new Scanner())->advance($state, 0.0);
        } while (!$done);

        $sorted = $seen;
        sort($sorted);
        self::assertSame($sorted, $seen);
        self::assertSame($state->total(), $state->progress());
    }

    public function test_a_file_that_ends_the_process_can_be_passed_over_and_is_reported(): void
    {
        $scanner = new Scanner();
        $state = $scanner->start(dirname(__DIR__) . '/fixtures/dirty-plugin');
        $count = count($state->files);

        $scanner->skip($state);
        $scanner->advance($state);
        $result = $scanner->finish($state);

        self::assertCount($count, $result['files']);
        self::assertCount(1, $result['errors']);
        self::assertSame('E_SIZE', $result['errors'][0]['code']);
    }

    public function test_an_unfinished_scan_has_no_result(): void
    {
        $scanner = new Scanner();
        $this->expectException(\LogicException::class);
        $scanner->finish($scanner->start(dirname(__DIR__) . '/fixtures/dirty-plugin'));
    }

    private static function stored(ScanState $state): ScanState
    {
        $restored = unserialize(serialize($state));
        self::assertInstanceOf(ScanState::class, $restored);

        return $restored;
    }
}
