<?php

declare(strict_types=1);

/**
 * Re-pin the Index's plugin list to the versions wordpress.org serves today.
 *
 * The list pins exact versions so a run is reproducible. wordpress.org does
 * not keep every old archive, though, so after a few months a share of the
 * pinned versions can no longer be downloaded, and plugins get closed. The
 * run's coverage gate then refuses to publish, as it should. This script
 * refreshes the pins for the same set of plugins and drops the ones that are
 * gone, so the next run measures the same population at today's versions.
 *
 *     php scripts/index-repin.php            # rewrites scripts/index-plugins.json
 *     php scripts/index-repin.php --dry-run  # only reports what would change
 *
 * A plugin whose lookup fails for any reason other than "not found" keeps its
 * old pin, so a network hiccup never drops a plugin from the dataset.
 */

$listFile = __DIR__ . '/index-plugins.json';
$dryRun = in_array('--dry-run', $argv, true);
$concurrency = 16;

$list = json_decode((string) file_get_contents($listFile), true);
if (!is_array($list) || $list === []) {
    fwrite(STDERR, "Cannot read {$listFile}\n");
    exit(1);
}

$infoUrl = static fn (string $slug): string => 'https://api.wordpress.org/plugins/info/1.2/?action=plugin_information'
    . '&request[slug]=' . rawurlencode($slug)
    . '&request[fields][sections]=0&request[fields][description]=0&request[fields][reviews]=0'
    . '&request[fields][screenshots]=0&request[fields][versions]=0&request[fields][banners]=0';

$repinned = [];
$closed = [];
$unchanged = 0;
$kept = [];

$slugs = array_keys($list);
foreach (array_chunk($slugs, $concurrency) as $batch) {
    $multi = curl_multi_init();
    $handles = [];
    foreach ($batch as $slug) {
        $handle = curl_init($infoUrl((string) $slug));
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_USERAGENT => 'Sediment index re-pin',
        ]);
        curl_multi_add_handle($multi, $handle);
        $handles[$slug] = $handle;
    }

    do {
        $status = curl_multi_exec($multi, $running);
        if ($running > 0) {
            curl_multi_select($multi, 1.0);
        }
    } while ($running > 0 && $status === CURLM_OK);

    foreach ($handles as $slug => $handle) {
        $code = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $body = (string) curl_multi_getcontent($handle);
        curl_multi_remove_handle($multi, $handle);

        $info = json_decode($body, true);
        $version = is_array($info) && isset($info['version']) && is_string($info['version']) ? $info['version'] : null;

        if ($code === 404 || (is_array($info) && isset($info['error']) && $version === null)) {
            $closed[] = $slug;
        } elseif ($version === null || preg_match('/^[a-z0-9][a-z0-9.\-]*\z/i', $version) !== 1) {
            $kept[] = $slug; // unreachable or unreadable: keep the old pin
        } elseif ($version !== $list[$slug]) {
            $repinned[$slug] = [$list[$slug], $version];
        } else {
            $unchanged++;
        }
    }
    curl_multi_close($multi);
}

foreach ($closed as $slug) {
    unset($list[$slug]);
}
foreach ($repinned as $slug => [, $version]) {
    $list[$slug] = $version;
}
ksort($list);

printf(
    "%d plugins: %d re-pinned, %d unchanged, %d closed on wordpress.org and dropped, %d kept on the old pin after a failed lookup\n",
    count($slugs),
    count($repinned),
    $unchanged,
    count($closed),
    count($kept),
);
if ($closed !== []) {
    echo 'dropped: ' . implode(', ', $closed) . "\n";
}
if ($kept !== []) {
    echo 'kept on old pin: ' . implode(', ', $kept) . "\n";
}

if ($dryRun) {
    exit(0);
}

file_put_contents($listFile, json_encode($list, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
echo "Wrote {$listFile}\n";
