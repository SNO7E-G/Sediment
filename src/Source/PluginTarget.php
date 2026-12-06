<?php

declare(strict_types=1);

namespace Sediment\Source;

use RuntimeException;

/**
 * What a command's `<path>` argument names, made into a directory to scan.
 *
 *  - a directory or PHP file on disk is scanned where it is;
 *  - a `.zip` is unpacked into a temporary directory, removed again when the
 *    target is released;
 *  - `slug@version` or `slug@latest` is fetched from wordpress.org into the
 *    download cache (`$SEDIMENT_CACHE`, or `sediment-plugins` in the system
 *    temp directory).
 *
 * A bare word never reaches the network: a mistyped local path must fail as
 * "not found", not quietly scan somebody else's plugin of the same name.
 */
final class PluginTarget
{
    private function __construct(
        public readonly string $path,
        /** The plugin's slug when the path alone does not say it, else null. */
        public readonly ?string $slug,
        /** `local`, `zip` or `wordpress.org` — recorded in the manifest. */
        public readonly string $source,
        private readonly ?string $temporary = null,
    ) {
    }

    public static function open(string $argument, ?WordPressOrgClient $client = null): self
    {
        if (file_exists($argument)) {
            if (is_file($argument) && strtolower(pathinfo($argument, PATHINFO_EXTENSION)) === 'zip') {
                $directory = sys_get_temp_dir() . '/sediment-zip-' . bin2hex(random_bytes(6));
                $unpacked = (new WordPressOrgClient(sys_get_temp_dir()))->unpackLocal($argument, $directory);

                return new self($unpacked['path'], $unpacked['slug'], 'zip', $directory);
            }

            return new self($argument, null, 'local');
        }

        if (preg_match('/^([a-z0-9][a-z0-9\-]*)@([a-z0-9][a-z0-9.\-]*)\z/i', $argument, $m) === 1) {
            $client ??= new WordPressOrgClient(self::cacheDirectory());
            $fetched = $client->fetch($m[1], strtolower($m[2]) === 'latest' ? null : $m[2]);

            return new self($fetched['path'], $m[1], 'wordpress.org');
        }

        $hint = preg_match('/^[a-z0-9][a-z0-9\-]*\z/i', $argument) === 1
            ? " To scan the wordpress.org plugin, use {$argument}@latest."
            : '';

        throw new RuntimeException("Path not found: {$argument}.{$hint}");
    }

    public static function cacheDirectory(): string
    {
        $configured = getenv('SEDIMENT_CACHE');

        return is_string($configured) && $configured !== '' ? $configured : sys_get_temp_dir() . '/sediment-plugins';
    }

    /** The name a person would call this plugin by. */
    public function name(): string
    {
        return $this->slug ?? (basename(rtrim($this->path, '/\\')) ?: 'this plugin');
    }

    /** An unpacked zip lives only as long as the command that asked for it. */
    public function __destruct()
    {
        if ($this->temporary === null || !is_dir($this->temporary)) {
            return;
        }

        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->temporary, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            /** @var \SplFileInfo $entry */
            $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }
        @rmdir($this->temporary);
    }
}
