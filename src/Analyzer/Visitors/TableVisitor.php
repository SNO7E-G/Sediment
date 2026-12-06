<?php

declare(strict_types=1);

namespace Sediment\Analyzer\Visitors;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\InterpolatedString;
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
    /** Whether this file runs dbDelta() or $wpdb->query() at all. */
    private bool $runsSchema = false;

    /** @var array<string, int> {prefix} tables named in schema strings => line */
    private array $schemaStrings = [];

    protected function inspect(Node $node): void
    {
        if ($node instanceof FuncCall) {
            $this->inspectDbDelta($node);
            $this->inspectMaybeCreateTable($node);

            return;
        }

        if ($node instanceof MethodCall) {
            $this->inspectWpdbQuery($node);

            return;
        }

        if ($node instanceof InterpolatedString) {
            $this->inspectSchemaString($node);
        }
    }

    /**
     * Tables named in schema strings, for a file that runs schema SQL.
     *
     * The usual installer builds its SQL in a helper and hands the result on —
     * `dbDelta(self::get_schema())` — so the call's own argument says nothing.
     * The schema string itself still does: every `CREATE TABLE
     * {$wpdb->prefix}name (` statement in it names a table, even when the
     * collation between statements is only known at run time. Only names under
     * the WordPress prefix count, and only in a file that runs dbDelta() or
     * $wpdb->query(), so a backup tool writing CREATE statements into a dump
     * file is not taken for an installer.
     *
     * @return list<Finding>
     */
    public function findings(): array
    {
        $findings = parent::findings();
        if (!$this->runsSchema) {
            return $findings;
        }

        $named = [];
        foreach ($findings as $finding) {
            if ($finding->type === 'table' && $finding->key !== null) {
                $named[$finding->key] = true;
            }
        }
        foreach ($this->schemaStrings as $name => $line) {
            if (!isset($named[$name])) {
                $findings[] = $this->table('dbDelta', $name, Finding::CONFIDENCE_RESOLVED, $line);
            }
        }

        return $findings;
    }

    private function inspectSchemaString(InterpolatedString $node): void
    {
        // Most interpolated strings are not SQL; skip them before resolving anything.
        $literal = '';
        foreach ($node->parts as $part) {
            if ($part instanceof InterpolatedStringPart) {
                $literal .= $part->value;
            }
        }
        if (preg_match('/CREATE\s+TABLE/i', $literal) !== 1) {
            return;
        }

        // Unknown pieces become a marker, so each statement is still read whole
        // and a name touching an unknown piece is never taken.
        $sql = '';
        foreach ($node->parts as $part) {
            if ($part instanceof InterpolatedStringPart) {
                $sql .= $part->value;
                continue;
            }
            $resolution = $this->resolveKey($part);
            $sql .= $resolution->isResolved() && $resolution->confidence !== Finding::CONFIDENCE_PATTERN
                ? (string) $resolution->value
                : "\0";
        }

        foreach (TableStatements::created($sql, true) as $name) {
            if (str_starts_with($name, '{prefix}') && !str_contains($name, "\0") && preg_match('/^\{prefix\}\w+$/', $name) === 1) {
                $this->schemaStrings[$name] ??= $node->getStartLine();
            }
        }
    }

    private function inspectDbDelta(FuncCall $node): void
    {
        if (!$node->name instanceof Name || strtolower($node->name->toString()) !== 'dbdelta') {
            return;
        }
        $this->runsSchema = true;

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
        $this->runsSchema = true;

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
