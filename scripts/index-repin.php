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
 *     php scripts/index-repin.php --grow-to=6000
 *
 * `--grow-to` then adds the most popular plugins not already on the list, in
 * wordpress.org's popularity order at their current versions, until the list
 * holds that many. Plugins already pinned stay, so the population only grows.
 *
 * A plugin whose lookup fails for any reason other than "not found" keeps its
 * old pin, so a network hiccup never drops a plugin from the dataset.
 */

$listFile = __DIR__ . '/index-plugins.json';
$dryRun = in_array('--dry-run', $argv, true);
$growTo = 0;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--grow-to=')) {
        $growTo = (int) substr($arg, strlen('--grow-to='));
    }
}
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
$added = [];
for ($page = 1; count($list) < $growTo && $page <= 200; $page++) {
    $url = 'https://api.wordpress.org/plugins/info/1.2/?action=query_plugins&request[browse]=popular'
        . '&request[per_page]=250&request[page]=' . $page
        . '&request[fields][description]=0&request[fields][sections]=0&request[fields][short_description]=0'
        . '&request[fields][tags]=0&request[fields][ratings]=0&request[fields][icons]=0&request[fields][banners]=0';
    $body = false;
    for ($try = 0; $try < 3 && $body === false; $try++) {
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_USERAGENT => 'Sediment index re-pin',
        ]);
        $body = curl_exec($handle);
    }
    $plugins = json_decode((string) $body, true)['plugins'] ?? null;
    if (!is_array($plugins) || $plugins === []) {
        fwrite(STDERR, "popular page {$page} could not be read; stopping the growth here\n");
        break;
    }

    foreach ($plugins as $plugin) {
        $slug = $plugin['slug'] ?? null;
        $version = $plugin['version'] ?? null;
        if (!is_string($slug) || !is_string($version) || isset($list[$slug])
            || preg_match('/^[a-z0-9][a-z0-9\-]*\z/i', $slug) !== 1
            || preg_match('/^[a-z0-9][a-z0-9.\-]*\z/i', $version) !== 1) {
            continue;
        }
        $list[$slug] = $version;
        $added[] = $slug;
        if (count($list) >= $growTo) {
            break;
        }
    }
}
if ($growTo > 0) {
    printf("added %d popular plugins not already on the list; it now holds %d\n", count($added), count($list));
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
