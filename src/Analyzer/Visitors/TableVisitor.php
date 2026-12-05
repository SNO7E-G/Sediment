<?php

declare(strict_types=1);

namespace Sediment\Analyzer\Visitors;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Name;
use Sediment\Analyzer\Finding;
use Sediment\Analyzer\Resolution;
use Sediment\Analyzer\Sql\TableStatements;
use Sediment\Analyzer\Wpdb;

/**
 * Detects table creation (M4, §7): dbDelta() and direct CREATE TABLE via
 * $wpdb->query().
 *
 * The method the spec insists on (§12): resolve the SQL *string* first — through
 * the same symbol/interpolation/local-variable resolver, so "{$wpdb->prefix}x"
 * becomes "{prefix}x" — then read the table name(s) from the resolved string
 * with {@see TableStatements}, which anchors to each statement so it never
 * mistakes "CREATE TABLE" inside an INSERT value for a real create. One finding
 * per CREATE statement; the {prefix} token is preserved for custom-prefix sites.
 */
final class TableVisitor extends AbstractDetectionVisitor
{
    protected function inspect(Node $node): void
    {
        if ($node instanceof FuncCall) {
            $this->inspectDbDelta($node);
            $this->inspectMaybeCreateTable($node);

            return;
        }

        if ($node instanceof MethodCall) {
            $this->inspectWpdbQuery($node);
        }
    }

    private function inspectDbDelta(FuncCall $node): void
    {
        if (!$node->name instanceof Name || strtolower($node->name->toString()) !== 'dbdelta') {
            return;
        }

        // dbDelta(...) as a callable still runs a schema write — dynamic, not dropped.
        if ($this->recordFirstClassCallable($node, 'table', 'dbDelta')) {
            return;
        }

        $sql = $this->argValue($this->args($node), 0, 'queries');

        // dbDelta([$sqlA, $sqlB]) — one statement per element.
        if ($sql instanceof Array_ && $sql->items !== []) {
            foreach ($sql->items as $item) {
                $this->recordDbDelta($node, $item->value);
            }

            return;
        }

        $this->recordDbDelta($node, $sql);
    }

    private function recordDbDelta(FuncCall $node, ?Expr $sql): void
    {
        $resolution = $sql !== null ? $this->resolveKey($sql) : Resolution::dynamic();
        $names = $resolution->value !== null
            ? TableStatements::created($resolution->value, $resolution->confidence === Finding::CONFIDENCE_PATTERN)
            : [];

        if ($names === []) {
            // dbDelta is always a schema write, so record the unresolved case —
            // unless the body proves itself free of persistent tables: a fully
            // resolved string whose CREATE statements are all TEMPORARY leaves
            // no footprint, because a scratch table dies with the request.
            $provesTemporary = $resolution->value !== null
                && $resolution->confidence !== Finding::CONFIDENCE_PATTERN
                && preg_match('/CREATE\s+TEMPORARY\s+TABLE/i', $resolution->value) === 1;

            if (!$provesTemporary) {
                $this->findings[] = $this->dynamicTable('dbDelta', $node->getStartLine(), $resolution->raw);
            }

            return;
        }

        foreach ($names as $name) {
            $this->findings[] = $this->table('dbDelta', $name, $resolution->confidence, $node->getStartLine());
        }
    }

    /**
     * maybe_create_table($table_name, $create_ddl) — WordPress's own helper,
     * which names the table outright in its first argument.
     */
    private function inspectMaybeCreateTable(FuncCall $node): void
    {
        if (!$node->name instanceof Name || strtolower($node->name->toString()) !== 'maybe_create_table') {
            return;
        }

        if ($this->recordFirstClassCallable($node, 'table', 'maybe_create_table')) {
            return;
        }

        $name = $this->argValue($this->args($node), 0, 'table_name');
        $resolution = $name !== null ? $this->resolveKey($name) : Resolution::dynamic();

        $this->findings[] = $resolution->isResolved()
            ? $this->table('maybe_create_table', (string) $resolution->value, $resolution->confidence, $node->getStartLine())
            : $this->dynamicTable('maybe_create_table', $node->getStartLine(), $resolution->raw);
    }

    private function inspectWpdbQuery(MethodCall $node): void
    {
        if (!Wpdb::isMethodCall($node, 'query')) {
            return;
        }

        $sql = $this->argValue($this->args($node), 0, 'query');
        if ($sql === null) {
            return;
        }

        $resolution = $this->resolveKey($sql);
        if ($resolution->value === null) {
            return; // a dynamic query — cannot tell whether it creates a table
        }

        $truncated = $resolution->confidence === Finding::CONFIDENCE_PATTERN;
        foreach (TableStatements::created($resolution->value, $truncated) as $name) {
            $this->findings[] = $this->table('$wpdb->query', $name, $resolution->confidence, $node->getStartLine());
        }
    }

    private function table(string $function, string $name, string $confidence, int $line): Finding
    {
        // The name is fully extracted, so a partly-dynamic (pattern) SQL body
        // does not make the name itself uncertain.
        return new Finding(
            type: 'table',
            function: $function,
            key: $name,
            confidence: $confidence === Finding::CONFIDENCE_PATTERN ? Finding::CONFIDENCE_RESOLVED : $confidence,
            file: $this->file,
            line: $line,
        );
    }

    private function dynamicTable(string $function, int $line, ?string $raw): Finding
    {
        return new Finding(
            type: 'table',
            function: $function,
            key: null,
            confidence: Finding::CONFIDENCE_DYNAMIC,
            file: $this->file,
            line: $line,
            expression: $raw,
        );
    }
}
