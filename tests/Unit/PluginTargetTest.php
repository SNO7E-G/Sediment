<?php

declare(strict_types=1);

namespace Sediment\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Sediment\Command\CheckCommand;
use Sediment\Command\ScanCommand;
use Sediment\Command\UninstallCommand;
use Sediment\Source\PluginTarget;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use ZipArchive;

/**
 * Every command that takes a plugin also takes a .zip or a wordpress.org
 * `slug@version`, and names the plugin by its slug rather than by whatever
 * directory it happened to be unpacked into.
 */
final class PluginTargetTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        if (!class_exists(ZipArchive::class)) {
            self::markTestSkipped('needs ext-zip');
        }
        $this->dir = sys_get_temp_dir() . '/sediment-target-' . getmypid() . '-' . bin2hex(random_bytes(3));
        @mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        putenv('SEDIMENT_CACHE');
        if ($this->dir === '' || !is_dir($this->dir)) {
            return;
        }
        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            /** @var \SplFileInfo $entry */
            $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }
        @rmdir($this->dir);
    }

    /** @param array<string, string> $files entry name => contents */
    private function zip(string $name, array $files): string
    {
        $path = $this->dir . '/' . $name;
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);
        foreach ($files as $entry => $contents) {
            $zip->addFromString($entry, $contents);
        }
        $zip->close();

        return $path;
    }

    /** A value deep inside decoded JSON, or null when any step is missing. */
    private static function dig(mixed $data, string|int ...$path): mixed
    {
        foreach ($path as $step) {
            if (!is_array($data) || !array_key_exists($step, $data)) {
                return null;
            }
            $data = $data[$step];
        }

        return $data;
    }

    private function scanJson(string $argument): mixed
    {
        $tester = new CommandTester(new ScanCommand());
        $tester->execute(['path' => $argument, '--json' => true], ['capture_stderr_separately' => true]);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getErrorOutput());

        $manifest = json_decode($tester->getDisplay(), true);
        self::assertIsArray($manifest);

        return $manifest;
    }

    public function test_a_zip_is_scanned_under_its_wrapping_directory_name_and_cleaned_up(): void
    {
        $zip = $this->zip('upload-1.2.zip', [
            'my-plugin/my-plugin.php' => "<?php\n/*\nPlugin Name: Mine\nVersion: 1.2\n*/\nadd_option('mine_opt', 1);\n",
        ]);

        $before = glob(sys_get_temp_dir() . '/sediment-zip-*') ?: [];
        $manifest = $this->scanJson($zip);

        self::assertSame('my-plugin', self::dig($manifest, 'plugin', 'slug'));
        self::assertSame('1.2', self::dig($manifest, 'plugin', 'version'));
        self::assertSame('zip', self::dig($manifest, 'plugin', 'source'));
        self::assertSame('mine_opt', self::dig($manifest, 'creates', 'options', 0, 'key'));
        self::assertSame($before, glob(sys_get_temp_dir() . '/sediment-zip-*') ?: [], 'the unpacked zip must not outlive the command');
    }

    public function test_a_zip_without_a_wrapping_directory_is_named_after_the_zip(): void
    {
        $zip = $this->zip('flat-plugin.zip', ['main.php' => "<?php\nadd_option('flat_opt', 1);\n"]);

        $manifest = $this->scanJson($zip);

        self::assertSame('flat-plugin', self::dig($manifest, 'plugin', 'slug'));
        self::assertSame('flat_opt', self::dig($manifest, 'creates', 'options', 0, 'key'));
    }

    public function test_a_zip_that_escapes_its_directory_is_refused_not_unpacked(): void
    {
        $zip = $this->zip('evil.zip', ['../escape.php' => "<?php\n"]);

        $tester = new CommandTester(new CheckCommand());
        $tester->execute(['path' => $zip], ['capture_stderr_separately' => true]);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertStringContainsString('escapes its directory', $tester->getErrorOutput());
        self::assertFileDoesNotExist(sys_get_temp_dir() . '/escape.php');
    }

    public function test_slug_at_version_scans_the_wordpress_org_copy_and_names_it_by_slug(): void
    {
        // A cached copy, as `fetch` leaves it, so the test needs no network.
        putenv('SEDIMENT_CACHE=' . $this->dir . '/cache');
        @mkdir($this->dir . '/cache/demo-plugin-1.0.0', 0777, true);
        file_put_contents($this->dir . '/cache/demo-plugin-1.0.0/demo-plugin.php', "<?php\nadd_option('demo_opt', 1);\n");
        file_put_contents($this->dir . '/cache/demo-plugin-1.0.0.sha256', str_repeat('a', 64));

        $manifest = $this->scanJson('demo-plugin@1.0.0');
        self::assertSame('demo-plugin', self::dig($manifest, 'plugin', 'slug'));
        self::assertSame('wordpress.org', self::dig($manifest, 'plugin', 'source'));

        $tester = new CommandTester(new UninstallCommand());
        $tester->execute(['path' => 'demo-plugin@1.0.0']);
        self::assertStringContainsString('demo-plugin', $tester->getDisplay());
        self::assertStringNotContainsString('demo-plugin-1.0.0', $tester->getDisplay());
    }

    public function test_a_bare_word_that_is_not_on_disk_never_reaches_the_network(): void
    {
        try {
            PluginTarget::open('akismet-typo-' . getmypid());
            self::fail('a missing bare path must not be fetched');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Path not found', $e->getMessage());
            self::assertStringContainsString('@latest', $e->getMessage());
        }
    }
}
