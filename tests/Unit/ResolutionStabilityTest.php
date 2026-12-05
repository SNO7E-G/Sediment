<?php

declare(strict_types=1);

namespace Sediment\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Sediment\Analyzer\Finding;
use Sediment\Analyzer\Scanner;

/**
 * Regressions from the 0.13 stabilization pass: keys real plugins build
 * with namespaces, enums, traits and inheritance, read correctly — and the
 * ones that cannot be read reported as such.
 */
final class ResolutionStabilityTest extends TestCase
{
    private ?string $dir = null;

    protected function tearDown(): void
    {
        if ($this->dir !== null) {
            foreach (glob($this->dir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->dir);
        }
    }

    /**
     * @param array<string, string> $files
     * @return array{findings: list<Finding>, cleanup: array<string, mixed>}
     */
    private function scan(array $files): array
    {
        $this->dir = sys_get_temp_dir() . '/sediment-resolution-' . getmypid() . '-' . bin2hex(random_bytes(3));
        mkdir($this->dir, 0777, true);
        foreach ($files as $name => $source) {
            file_put_contents($this->dir . '/' . $name, $source);
        }

        return (new Scanner())->scan($this->dir);
    }

    /**
     * @param list<Finding> $findings
     * @return array<string, Finding>
     */
    private static function byKey(array $findings): array
    {
        $byKey = [];
        foreach ($findings as $finding) {
            if ($finding->key !== null) {
                $byKey[$finding->type . ':' . $finding->key] = $finding;
            }
        }

        return $byKey;
    }

    /**
     * @param list<Finding> $findings
     * @return list<string>
     */
    private static function unresolved(array $findings): array
    {
        return array_values(array_map(
            static fn (Finding $f): string => (string) $f->expression,
            array_filter($findings, static fn (Finding $f): bool => $f->key === null),
        ));
    }

    public function test_namespaced_constants_resolve_and_do_not_collide(): void
    {
        $scan = $this->scan([
            'a.php' => "<?php\nnamespace A;\nconst K = 'a_key';\nadd_option(K, 1);\n",
            'b.php' => "<?php\nnamespace B;\nconst K = 'b_key';\nadd_option(K, 1);\nadd_option(\\A\\K, 2);\n",
        ]);

        $byKey = self::byKey($scan['findings']);
        self::assertArrayHasKey('option:a_key', $byKey);
        self::assertArrayHasKey('option:b_key', $byKey);
        self::assertSame([], self::unresolved($scan['findings']));
    }

    public function test_enum_values_interface_and_trait_constants_resolve(): void
    {
        $scan = $this->scan(['plugin.php' => <<<'PHP'
            <?php
            enum Key: string { case Settings = 'enum_opt'; const PREFIX = 'enumc_'; }
            interface Names { const LOG = 'iface_opt'; }
            trait HasKeys { const T = 'trait_opt'; public function save() { add_option(self::T, 1); } }
            add_option(Key::Settings->value, 1);
            add_option(Key::PREFIX . 'x', 1);
            add_option(Names::LOG, 1);
            PHP]);

        $byKey = self::byKey($scan['findings']);
        foreach (['option:enum_opt', 'option:enumc_x', 'option:iface_opt', 'option:trait_opt'] as $id) {
            self::assertArrayHasKey($id, $byKey);
        }
    }

    public function test_an_enum_case_without_value_is_not_its_backing_string(): void
    {
        // `Key::Settings` is an enum object; only `->value` is the string.
        $scan = $this->scan(['plugin.php' => "<?php\nenum Key: string { case Settings = 'enum_opt'; }\nadd_option(Key::Settings, 1);\n"]);

        self::assertArrayNotHasKey('option:enum_opt', self::byKey($scan['findings']));
    }

    public function test_a_static_property_written_from_outside_its_class_is_not_trusted(): void
    {
        $scan = $this->scan(['plugin.php' => <<<'PHP'
            <?php
            class Keys { public static $k = 'keys_a'; }
            class Other { function f() { Keys::$k = $_GET['x']; } }
            add_option(Keys::$k, 1);
            PHP]);

        self::assertArrayNotHasKey('option:keys_a', self::byKey($scan['findings']));
    }

    public function test_inherited_and_new_receiver_wrappers_expand(): void
    {
        $scan = $this->scan(['plugin.php' => <<<'PHP'
            <?php
            class Base { public function set($key, $v) { update_option($key, $v); } }
            class Child extends Base { public function go() { $this->set('inherited_opt', 1); } }
            class Store { public function put($key) { update_option($key, 1); } }
            (new Store())->put('store_opt');
            PHP]);

        $byKey = self::byKey($scan['findings']);
        self::assertArrayHasKey('option:inherited_opt', $byKey);
        self::assertArrayHasKey('option:store_opt', $byKey);
    }

    public function test_a_wrapper_also_reached_through_an_unknown_object_stays_partly_unresolved(): void
    {
        // $helper could be a Store; whatever it passes is not seen, so the
        // write is reported alongside the key that was found.
        $scan = $this->scan(['plugin.php' => <<<'PHP'
            <?php
            class Store { public function put($key) { update_option($key, 1); } }
            (new Store())->put('store_opt');
            function run($helper) { $helper->put('mystery'); }
            PHP]);

        self::assertArrayHasKey('option:store_opt', self::byKey($scan['findings']));
        self::assertContains('$key', self::unresolved($scan['findings']));
    }

    public function test_a_namespaced_uninstall_hook_is_recognised(): void
    {
        $scan = $this->scan(['plugin.php' => <<<'PHP'
            <?php
            namespace Acme;
            add_option('ns_opt', 1, '', 'no');
            register_uninstall_hook(__FILE__, __NAMESPACE__ . '\\uninstall_me');
            function uninstall_me() { delete_option('ns_opt'); }
            PHP]);

        self::assertTrue($scan['cleanup']['has_uninstall_hook']);
        self::assertTrue(self::byKey($scan['findings'])['option:ns_opt']->cleaned);
    }

    public function test_upload_directories_resolve_and_rmdir_credits_them(): void
    {
        $scan = $this->scan([
            'plugin.php' => <<<'PHP'
                <?php
                $up = wp_upload_dir();
                wp_mkdir_p($up['basedir'] . '/acme-logs');
                wp_mkdir_p(wp_upload_dir()['basedir'] . '/acme-cache');
                wp_mkdir_p(WP_CONTENT_DIR . '/acme-tmp');
                PHP,
            'uninstall.php' => <<<'PHP'
                <?php
                if (!defined('WP_UNINSTALL_PLUGIN')) { exit; }
                $u = wp_upload_dir();
                rmdir($u['basedir'] . '/acme-logs');
                global $wp_filesystem;
                $wp_filesystem->rmdir(WP_CONTENT_DIR . '/acme-tmp', true);
                PHP,
        ]);

        $byKey = self::byKey($scan['findings']);
        self::assertTrue($byKey['directory:{uploads}/acme-logs']->cleaned);
        self::assertFalse($byKey['directory:{uploads}/acme-cache']->cleaned);
        self::assertTrue($byKey['directory:{content_dir}/acme-tmp']->cleaned);
    }
}
