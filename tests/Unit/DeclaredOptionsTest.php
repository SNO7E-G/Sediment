<?php

declare(strict_types=1);

namespace Sediment\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sediment\Analyzer\Finding;
use Sediment\Analyzer\Scanner;

/**
 * Options no `update_option()` call names: a widget's row, a row inserted with
 * raw SQL, and the names a plugin only registers as settings.
 */
final class DeclaredOptionsTest extends TestCase
{
    /** @return array{findings: list<Finding>, settings: list<array{key: string, file: string, line: int}>, errors: list<mixed>} */
    private function scan(string $body): array
    {
        $dir = sys_get_temp_dir() . '/sediment-declared-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir . '/plugin.php', "<?php\n" . $body);
        try {
            return (new Scanner())->scan($dir);
        } finally {
            unlink($dir . '/plugin.php');
            rmdir($dir);
        }
    }

    /** @return list<string> "key confidence autoload" */
    private function options(string $body): array
    {
        $scan = $this->scan($body);
        self::assertSame([], $scan['errors']);

        return array_map(static fn (Finding $f): string => implode(' ', [$f->key ?? '-', $f->confidence, $f->autoload]), $scan['findings']);
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function widgets(): iterable
    {
        yield 'a named widget, lowercased as WordPress does' => [
            'class A extends WP_Widget { function __construct() { parent::__construct("Acme_Hours", "Hours"); } }',
            ['widget_acme_hours verified yes'],
        ];
        yield 'WP_Widget named outright, inside a namespace' => [
            'namespace Acme; class A extends \WP_Widget { const ID = "acme_map"; function __construct() { \WP_Widget::__construct(self::ID, "Map"); } }',
            ['widget_acme_map resolved yes'],
        ];
        yield 'no id: named after the class' => [
            'class Acme_Widget_Clock extends WP_Widget { function __construct() { parent::__construct(false, "Clock"); } }',
            ['widget_acme_clock resolved yes'],
        ];
        yield '"0" is no id either, as empty() sees it' => [
            'class Acme_Widget_Clock extends WP_Widget { function __construct() { parent::__construct("0", "Clock"); } }',
            ['widget_acme_clock resolved yes'],
        ];
        yield 'an id that only starts with "0" is one' => [
            'class Acme_Widget_Clock extends WP_Widget { function __construct($n) { parent::__construct("0" . $n, "Clock"); } }',
            ['widget_0* pattern yes'],
        ];
        yield 'an empty id' => [
            'class Acme_Widget_Clock extends WP_Widget { function __construct() { parent::__construct("", "Clock"); } }',
            ['widget_acme_clock resolved yes'],
        ];
        yield 'no id, but a subclass would change the name' => [
            'class A extends WP_Widget { function __construct() { parent::__construct("", "x"); } } class B extends A {}',
            ['- dynamic yes'],
        ];
        yield 'an unknown id never becomes widget_*' => [
            'abstract class Base extends WP_Widget { public $widget_id; function __construct() { parent::__construct($this->widget_id, "x"); } }',
            ['- dynamic yes'],
        ];
        yield 'the start of an id is kept' => [
            'class A extends WP_Widget { function __construct($n) { parent::__construct("acme_" . $n, "x"); } }',
            ['widget_acme_* pattern yes'],
        ];
        yield 'another parent class is not a widget' => [
            'class A extends Thing { function __construct() { parent::__construct("acme", "x"); } }',
            [],
        ];
    }

    /** @param list<string> $expected */
    #[DataProvider('widgets')]
    public function test_a_widget_is_the_option_wordpress_keeps_it_in(string $code, array $expected): void
    {
        self::assertSame($expected, $this->options($code));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function inserts(): iterable
    {
        yield 'literal values' => [
            '$wpdb->query("INSERT INTO $wpdb->options (option_name, option_value, autoload) VALUES (\'acme_a\', \'it\\\'s, 1\', \'no\')");',
            ['acme_a resolved no'],
        ];
        yield 'the autoload column left out, columns in another order' => [
            '$wpdb->query("REPLACE INTO `{$wpdb->options}` (`option_value`, `option_name`) VALUES (1, \'acme_b\')");',
            ['acme_b resolved yes'],
        ];
        yield 'a padded placeholder still takes its argument' => [
            '$wpdb->query($wpdb->prepare("INSERT INTO $wpdb->options (option_value, option_name) VALUES (%05d, %s)", "123", "acme_e"));',
            ['acme_e verified yes'],
        ];
        yield 'a number placeholder stores something else than it is given' => [
            '$wpdb->query($wpdb->prepare("INSERT INTO $wpdb->options (option_name, option_value) VALUES (%d, %s)", "00123", "v"));',
            ['- dynamic yes'],
        ];
        yield 'a percent sign is itself without prepare(), and doubled with it' => [
            '$wpdb->query("INSERT INTO $wpdb->options (option_name, option_value) VALUES (\'acme_%s\', 1)");'
            . '$wpdb->query($wpdb->prepare("INSERT INTO $wpdb->options (option_name, option_value) VALUES (\'acme_%%d\', %s)", 1));',
            ['acme_%s resolved yes', 'acme_%d resolved yes'],
        ];
        yield 'a doubled quote is one' => [
            '$wpdb->query("INSERT INTO $wpdb->options (option_name, option_value) VALUES (\'acme\'\'s_key\', 1)");',
            ["acme's_key resolved yes"],
        ];
        yield 'escapes are read as MySQL reads them' => [
            <<<'PHP'
            $wpdb->query("INSERT INTO $wpdb->options (option_name, option_value) VALUES ('acme\\_a\\n\\'\\\\\\q', 1)");
            PHP,
            ["acme\\_a\n'\\q resolved yes"],
        ];
        yield 'a numbered placeholder inside a value takes no turn' => [
            '$wpdb->query($wpdb->prepare("INSERT INTO $wpdb->options (option_value, option_name) VALUES (\'v%2\$s\', %s)", "acme_g", "x"));',
            ['acme_g verified yes'],
        ];
        yield 'autoload known only in part is unknown' => [
            '$wpdb->query($wpdb->prepare("INSERT INTO $wpdb->options (option_name, option_value, autoload) VALUES (\'acme_h\', 1, \'no%s\')", $x));',
            ['acme_h resolved unknown'],
        ];
        yield 'autoload listed but unreadable is unknown' => [
            '$wpdb->query("INSERT INTO $wpdb->options (option_name, option_value, autoload) VALUES (\'acme_f\', CONCAT(1, 2), \'no\')");',
            ['acme_f resolved unknown'],
        ];
        yield 'prepared, with a value nobody can know' => [
            '$wpdb->query($wpdb->prepare("INSERT IGNORE INTO $wpdb->options (option_name, option_value, autoload) VALUES (%s, %s, %s)", "acme_c", time(), "no"));',
            ['acme_c verified no'],
        ];
        yield 'prepared from one array, numbered placeholders' => [
            '$wpdb->query($wpdb->prepare("INSERT INTO $wpdb->options (option_value, option_name) VALUES (%2\$s, %1\$s)", array("acme_d", $v)));',
            ['acme_d verified yes'],
        ];
        yield 'several rows in one statement' => [
            '$wpdb->query($wpdb->prepare("INSERT INTO $wpdb->options (option_name, option_value, autoload) VALUES (%s, %s, %s), (%s, %s, %s)", "acme_on_" . $n, 1, "no", "acme_off", 0, "yes"));',
            ['acme_on_* pattern no', 'acme_off verified yes'],
        ];
        yield 'a name built around a placeholder' => [
            '$wpdb->query($wpdb->prepare("INSERT INTO $wpdb->options (option_name, option_value) VALUES (\'acme_%s\', %s)", $a, $b));',
            ['acme_* pattern yes'],
        ];
        yield 'a name cut off by a variable' => [
            '$wpdb->query("INSERT INTO $wpdb->options (option_name, option_value) VALUES (\'acme_{$id}\', 1)");',
            ['acme_* pattern yes'],
        ];
        yield 'a name nobody can know is still a write' => [
            '$wpdb->query($wpdb->prepare("INSERT INTO $wpdb->options (option_name, option_value) VALUES (%s, %s)", $name, $v));',
            ['- dynamic yes'],
        ];
        yield 'a function call before the name cannot be lined up' => [
            '$wpdb->query("INSERT INTO $wpdb->options (option_value, option_name) VALUES (CONCAT(\'a\', \'b\'), \'acme_e\')");',
            ['- dynamic yes'],
        ];
        yield 'other tables, copies and reads are left alone' => [
            '$wpdb->query("INSERT INTO {$wpdb->prefix}acme (option_name) VALUES (\'x\')");
             $wpdb->query("INSERT INTO $wpdb->options (option_name) SELECT name FROM y");
             $wpdb->query("INSERT INTO $wpdb->options VALUES (1, \'x\', 1, 1)");
             $wpdb->get_results("SELECT option_name FROM $wpdb->options");',
            [],
        ];
    }

    /** @param list<string> $expected */
    #[DataProvider('inserts')]
    public function test_an_option_row_inserted_with_raw_sql_is_an_option(string $code, array $expected): void
    {
        self::assertSame($expected, $this->options($code));
    }

    public function test_registered_settings_are_noted_but_never_counted(): void
    {
        $scan = $this->scan(<<<'PHP'
            register_setting('acme', 'acme_colour');
            register_setting('acme', 'acme[raw]');
            register_setting('acme', $unknown);
            $wp_customize->add_setting('acme_theme[logo]', array('type' => 'option', 'default' => ''));
            $wp_customize->add_setting('header_height', array('default' => 80));
            $form->add_setting('not_the_customizer');
            PHP);

        self::assertSame(['acme_colour', 'acme[raw]', 'acme_theme'], array_column($scan['settings'], 'key'));
        self::assertSame(2, $scan['settings'][0]['line']);
        self::assertSame([], $scan['findings'], 'registering a setting writes nothing');
    }
}
