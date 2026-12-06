<?php

declare(strict_types=1);

namespace Sediment\Analyzer\Visitors;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use Sediment\Analyzer\Finding;
use Sediment\Analyzer\Resolution;
use Sediment\Analyzer\Sql\TableStatements;
use Sediment\Analyzer\Wpdb;

/**
 * Detects option writes (M3): add_option, update_option, and their site
 * variants — capturing the key, its confidence, and the autoload flag.
 *
 * Autoload matters because an orphaned *autoloaded* option loads on every
 * request and is the whole basis of grade D, so it is captured explicitly:
 *  - add_option($key, $value, $deprecated, $autoload) — 4th arg, defaults to yes
 *  - update_option($key, $value, $autoload)           — 3rd arg, defaults to unknown
 *  - add_site_option / update_site_option             — network scope, not autoloaded
 *
 * Rows written straight into the options table with `$wpdb->insert()` or
 * `$wpdb->replace()` are options too, read from the `option_name` and
 * `autoload` columns of the data array.
 *
 * register_setting is intentionally excluded: it registers a setting with the
 * Settings API but does not itself write an option row, so counting it would
 * manufacture false positives.
 */
final class OptionVisitor extends AbstractDetectionVisitor
{
    /**
     * function => autoload arg index (key is always arg 0 / 'option').
     *
     * The network variants take the network id first, so their key sits at a
     * different position and is handled separately below.
     */
    private const FUNCTIONS = [
        'add_option'         => 3,
        'update_option'      => 2,
        'add_site_option'    => null,
        'update_site_option' => null,
    ];

    /**
     * add_network_option($network_id, $option, $value) and its update twin — the
     * modern multisite API that add_site_option now delegates to. Network options
     * live in the sitemeta table and are never autoloaded.
     */
    private const NETWORK_FUNCTIONS = ['add_network_option', 'update_network_option'];

    /**
     * add_blog_option($blog_id, $option, $value) and its update twin write one
     * site's options table on a network, through add_option()/update_option(),
     * so they autoload the way those do.
     */
    private const BLOG_FUNCTIONS = ['add_blog_option' => 'add_option', 'update_blog_option' => 'update_option'];

    private const AUTOLOAD_YES = 'yes';
    private const AUTOLOAD_NO = 'no';
    private const AUTOLOAD_UNKNOWN = 'unknown';

    protected function inspect(Node $node): void
    {
        if ($node instanceof MethodCall) {
            $this->inspectWpdbWrite($node);

            return;
        }

        if (!$node instanceof FuncCall || !$node->name instanceof Name) {
            return;
        }

        $function = strtolower($node->name->toString());
        $isNetwork = in_array($function, self::NETWORK_FUNCTIONS, true);
        $blogTwin = self::BLOG_FUNCTIONS[$function] ?? null;
        if (!$isNetwork && $blogTwin === null && !array_key_exists($function, self::FUNCTIONS)) {
            return;
        }

        // `update_option(...)` handed around as a callable is a real write with
        // a call-time key — recorded, never dropped.
        if ($this->recordFirstClassCallable($node, 'option', $function)) {
            return;
        }

        $args = $this->args($node);
        $keyValue = $this->argValue($args, $isNetwork || $blogTwin !== null ? 1 : 0, 'option');
        $resolution = $keyValue !== null ? $this->resolveFindingKey($keyValue, $node) : Resolution::dynamic();

        if ($isNetwork) {
            $this->findings[] = new Finding(
                type: 'option',
                function: $function,
                key: $resolution->key(),
                confidence: $resolution->confidence,
                file: $this->file,
                line: $node->getStartLine(),
                autoload: null, // network options are never autoloaded
                expression: $resolution->raw,
            );

            return;
        }

        $this->findings[] = new Finding(
            type: 'option',
            function: $function,
            key: $resolution->key(),
            confidence: $resolution->confidence,
            file: $this->file,
            line: $node->getStartLine(),
            // The blog variants take no autoload argument, so they get the
            // default their single-site twin applies.
            autoload: $blogTwin !== null
                ? $this->autoloadFor($blogTwin, self::FUNCTIONS[$blogTwin], [])
                : $this->autoloadFor($function, self::FUNCTIONS[$function], $args),
            expression: $resolution->raw,
        );
    }

    /**
     * `$wpdb->insert($wpdb->options, ['option_name' => 'acme_x', ...])` and
     * `replace()`: a write that skips the options API but leaves the same row.
     */
    private function inspectWpdbWrite(MethodCall $node): void
    {
        $method = Wpdb::isMethodCall($node, 'insert') ? 'insert' : (Wpdb::isMethodCall($node, 'replace') ? 'replace' : null);
        if ($method === null) {
            return;
        }

        $args = $this->args($node);
        $table = $this->argValue($args, 0, 'table');
        $data = $this->argValue($args, 1, 'data');
        if ($table === null || !$data instanceof Array_) {
            return;
        }
        $tableName = $this->resolveKey($table);
        if (!$tableName->isResolved() || TableStatements::keyColumn((string) $tableName->value)[1] !== 'option') {
            return;
        }

        $key = null;
        $autoload = self::AUTOLOAD_YES; // the column's default
        foreach ($data->items as $item) {
            $column = $item->key !== null ? $this->resolveKey($item->key) : null;
            if ($column === null || !$column->isResolved()) {
                continue;
            }
            if ($column->value === 'option_name') {
                $key = $item->value;
            } elseif ($column->value === 'autoload') {
                $autoload = $this->readAutoloadValue($item->value);
            }
        }
        if ($key === null) {
            return;
        }

        $resolution = $this->resolveFindingKey($key, $node);
        $this->findings[] = new Finding(
            type: 'option',
            function: '$wpdb->' . $method,
            key: $resolution->key(),
            confidence: $resolution->confidence,
            file: $this->file,
            line: $node->getStartLine(),
            autoload: $autoload,
            expression: $resolution->raw,
        );
    }

    /**
     * @param list<\PhpParser\Node\Arg> $args
     */
    private function autoloadFor(string $function, ?int $autoloadIndex, array $args): ?string
    {
        if ($autoloadIndex === null) {
            return null; // site/network options are not autoloaded
        }

        $value = $this->argValue($args, $autoloadIndex, 'autoload');

        if ($value === null) {
            // add_option defaults autoload to 'yes'; update_option leaves it unchanged.
            return $function === 'add_option' ? self::AUTOLOAD_YES : self::AUTOLOAD_UNKNOWN;
        }

        return $this->readAutoloadValue($value);
    }

    private function readAutoloadValue(Expr $value): string
    {
        if ($value instanceof ConstFetch) {
            return match (strtolower($value->name->toString())) {
                'true'  => self::AUTOLOAD_YES,
                'false' => self::AUTOLOAD_NO,
                default => self::AUTOLOAD_UNKNOWN,
            };
        }

        if ($value instanceof String_) {
            return match (strtolower($value->value)) {
                'no', 'off', 'false', 'auto-off' => self::AUTOLOAD_NO,
                'yes', 'on', 'true', 'auto', 'auto-on' => self::AUTOLOAD_YES,
                default => self::AUTOLOAD_UNKNOWN,
            };
        }

        return self::AUTOLOAD_UNKNOWN;
    }
}
