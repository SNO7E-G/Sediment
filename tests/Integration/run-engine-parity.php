<?php

/**
 * Runs the analyzer the way the WordPress plugin ships it, bundled and
 * renamespaced, pausing after a set number of milliseconds and carrying on
 * from the stored state each time, and compares the manifest with the one
 * recorded in tests/Golden. It needs nothing but PHP 8.1: not Composer, not
 * PHPUnit, not WordPress. Build the plugin first.
 *
 * usage: php run-engine-parity.php <built plugin> <plugin cache> <pause ms> [slug ...]
 */

declare(strict_types=1);

[, $built, $cache, $pause] = $argv + [1 => '', 2 => '', 3 => '0'];
$slugs = array_slice($argv, 4);

define('ABSPATH', sys_get_temp_dir() . '/');
require $built . '/includes/class-sediment-engine.php';
Sediment_Engine::boot($built . '/vendor');

$manifests = glob(dirname(__DIR__) . '/Golden/manifests/*.json') ?: [];
$unknown = array_diff($slugs, array_map(static fn (string $file): string => basename($file, '.json'), $manifests));
if ($manifests === [] || $unknown !== []) {
    fwrite(STDERR, 'no recorded manifest for: ' . (implode(', ', $unknown) ?: 'anything') . "\n");
    exit(1);
}

$failed = false;
foreach ($manifests as $file) {
    $slug = basename($file, '.json');
    if ($slugs !== [] && !in_array($slug, $slugs, true)) {
        continue;
    }
    $expected = json_decode((string) file_get_contents($file), true);
    $path = $cache . '/' . $slug . '-' . $expected['plugin']['version'];
    if (!is_dir($path)) {
        echo "{$slug}: not in the cache\n";
        $failed = true;
        continue;
    }

    $started = hrtime(true);
    $steps = 0;
    $largest = 0;
    $scanner = new Sediment\Analyzer\Scanner();
    $state = $scanner->start($path);
    do {
        $steps++;
        $done = $scanner->advance($state, microtime(true) + (int) $pause / 1000);
        $stored = serialize($state);
        $largest = max($largest, strlen(base64_encode((string) gzcompress($stored, 1))));
        $state = unserialize($stored);
        unset($stored);
        // A step is one request: it starts with a new scanner.
        $scanner = new Sediment\Analyzer\Scanner();
    } while (!$done);

    $scan = $scanner->finish($state);
    $manifest = Sediment\Manifest\Manifest::build($scan, (new Sediment\Manifest\Grader())->grade($scan['findings'], $scan['cleanup']), $path, '', $slug);
    unset($manifest['plugin']['scanned_at'], $manifest['plugin']['analyzer_version']);

    $same = $manifest === $expected;
    $failed = $failed || !$same;
    printf(
        "%-16s %s  %d steps, %.1fs, peak %d MB, stored state up to %.2f MB\n",
        $slug,
        $same ? 'identical' : 'DIFFERENT',
        $steps,
        (hrtime(true) - $started) / 1e9,
        memory_get_peak_usage(true) / 1048576,
        $largest / 1e6,
    );
}

exit($failed ? 1 : 0);
