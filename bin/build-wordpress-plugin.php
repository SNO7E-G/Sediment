#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Builds the WordPress plugin as it ships: wordpress-plugin/sediment plus the
 * analyzer itself, in build/wordpress/sediment.
 *
 * The analyzer is copied from src/ as it stands. PHP-Parser, the one library it
 * needs, is copied from vendor/ with its namespace moved under
 * Sediment\Vendor, because WordPress loads every plugin into one process: if
 * another plugin had loaded a different PhpParser first, the two would collide.
 * Nothing is minified or renamed otherwise, so the shipped code reads like the
 * code here.
 *
 * Run with:  php bin/build-wordpress-plugin.php
 */

$root = str_replace('\\', '/', (string) realpath(__DIR__ . '/..'));
$output = $root . '/build/wordpress/sediment';
$parser = $root . '/vendor/nikic/php-parser';

if (!is_dir($parser . '/lib/PhpParser')) {
    fwrite(STDERR, "Dependencies are missing. Run: composer install\n");
    exit(1);
}

/** Copy a tree, passing PHP source through $rewrite. */
$copy = static function (string $from, string $to, ?callable $rewrite = null) use (&$copy): int {
    if (is_file($from)) {
        $source = file_get_contents($from);
        if ($source === false) {
            fwrite(STDERR, "Could not read {$from}\n");
            exit(1);
        }
        if ($rewrite !== null && str_ends_with($from, '.php')) {
            $source = $rewrite($source);
        }
        @mkdir(dirname($to), 0777, true);
        if (file_put_contents($to, $source) !== strlen($source)) {
            fwrite(STDERR, "Could not write {$to}\n");
            exit(1);
        }

        return 1;
    }

    $names = scandir($from);
    if ($names === false) {
        fwrite(STDERR, "Could not list {$from}\n");
        exit(1);
    }
    $count = 0;
    foreach (array_diff($names, ['.', '..']) as $name) {
        $count += $copy($from . '/' . $name, $to . '/' . $name, $rewrite);
    }

    return $count;
};

$remove = static function (string $path) use (&$remove): void {
    if (is_dir($path) && !is_link($path)) {
        foreach (array_diff((array) scandir($path), ['.', '..']) as $name) {
            $remove($path . '/' . $name);
        }
        rmdir($path);
    } elseif (file_exists($path)) {
        unlink($path);
    }
};

// PhpParser at the root of a name: in a namespace or use statement, a
// qualified name, a doc comment, or a string holding a class name.
$prefix = static fn (string $source): string => (string) preg_replace(
    '/(?<![\w\\\\])(\\\\{0,2})PhpParser(?=\\\\|;)/',
    '$1Sediment\\Vendor\\PhpParser',
    $source,
);

$remove($output);
$files = $copy($root . '/wordpress-plugin/sediment', $output);

// Under vendor/: it is built from elsewhere, and a scan of this plugin should
// read the plugin, not the scanner it carries.
$files += $copy($root . '/src/Version.php', $output . '/vendor/sediment/Version.php');
foreach (['Analyzer', 'Cleanup', 'Manifest'] as $part) {
    $files += $copy($root . '/src/' . $part, $output . '/vendor/sediment/' . $part, $prefix);
}
$files += $copy($parser . '/lib/PhpParser', $output . '/vendor/php-parser', $prefix);
$files += $copy($parser . '/LICENSE', $output . '/vendor/php-parser/LICENSE');
$files += $copy($root . '/wordpress-plugin/engine-readme.md', $output . '/vendor/README.md');

printf("Built %s from %d files.\n", $output, $files);
