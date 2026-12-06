<?php

declare(strict_types=1);

/**
 * Copy a batch's flat manifest directory into the published dataset layout,
 * `manifests/<first two characters>/<slug>.json`, so no directory on the data
 * branch holds more than the 1,000 entries GitHub will list.
 *
 *     php scripts/index-layout.php build/index/manifests /tmp/index-data
 */

use Sediment\Command\IndexCommand;

require __DIR__ . '/../vendor/autoload.php';

[, $from, $to] = $argv + [null, null, null];
if (!is_string($from) || !is_string($to) || !is_dir($from)) {
    fwrite(STDERR, "usage: php scripts/index-layout.php <manifests-dir> <dataset-root>\n");
    exit(2);
}

$copied = 0;
foreach (new FilesystemIterator($from, FilesystemIterator::SKIP_DOTS) as $entry) {
    /** @var SplFileInfo $entry */
    $name = $entry->getFilename();
    if (!$entry->isFile() || !str_ends_with($name, '.json') || str_starts_with($name, '.')) {
        continue;
    }

    $target = $to . '/' . IndexCommand::publishedPath(basename($name, '.json'));
    if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0777, true) && !is_dir(dirname($target))) {
        fwrite(STDERR, "cannot create " . dirname($target) . "\n");
        exit(1);
    }
    if (!copy($entry->getPathname(), $target)) {
        fwrite(STDERR, "cannot copy {$name}\n");
        exit(1);
    }
    $copied++;
}

echo "layout: {$copied} manifests filed under {$to}/manifests\n";
