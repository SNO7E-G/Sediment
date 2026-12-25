<?php

declare(strict_types=1);

namespace Sediment\Analyzer\Visitors;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use Sediment\Analyzer\CallSites;
use Sediment\Analyzer\ExpressionResolver;
use Sediment\Analyzer\Finding;
use Sediment\Analyzer\Resolution;
use Sediment\Analyzer\SymbolTable;

/**
 * Detects the option behind each classic widget. `WP_Widget` keeps a widget's
 * instances in `widget_<id base>`, and writes that row the first time the
 * widget is registered, whether or not anyone ever places it — autoloaded, so
 * it is read on every request from then on.
 *
 * The id base is the first argument a widget class hands to WP_Widget's own
 * constructor. A class further down, extending a plugin's own base widget,
 * passes whatever that base asks for, so only direct subclasses are read.
 */
final class WidgetVisitor extends AbstractDetectionVisitor
{
    private const PREFIX = 'widget_';

    public function __construct(
        string $file,
        ExpressionResolver $resolver,
        private readonly SymbolTable $symbols,
        ?CallSites $callSites = null,
        ?ScopeTracker $scope = null,
    ) {
        parent::__construct($file, $resolver, $callSites, $scope);
    }

    protected function inspect(Node $node): void
    {
        if (!$node instanceof StaticCall || !$node->class instanceof Name || !$node->name instanceof Identifier) {
            return;
        }

        $target = strtolower($node->class->toString());
        $class = $this->currentClass();
        if (
            $class === null
            || strtolower($node->name->toString()) !== '__construct'
            || ($target === 'parent' ? strtolower((string) $this->symbols->parentOf($class)) : $target) !== 'wp_widget'
        ) {
            return;
        }

        $id = $this->argValue($this->args($node), 0, 'id_base');
        if ($id === null) {
            return;
        }

        $resolution = $this->isEmpty($id)
            ? $this->fromClassName($class)
            : $this->resolveFindingKey(new Concat(new String_(self::PREFIX), $id), $node);

        // `widget_*` alone would name every widget on the site.
        if ($resolution->confidence === Finding::CONFIDENCE_PATTERN && $resolution->value === self::PREFIX) {
            $resolution = Resolution::dynamic($resolution->raw);
        }

        $key = $resolution->key();
        $this->findings[] = new Finding(
            type: 'option',
            function: 'WP_Widget',
            key: $key !== null ? strtolower($key) : null,
            confidence: $resolution->confidence,
            file: $this->file,
            line: $node->getStartLine(),
            autoload: 'yes',
            expression: $resolution->raw,
        );
    }

    /** WP_Widget lowercases the id it is given, wherever the plugin wrote it. */
    public function expansionsAt(int $line): ?array
    {
        $known = parent::expansionsAt($line);
        if ($known !== null) {
            $known['literals'] = array_map('strtolower', $known['literals']);
        }

        return $known;
    }

    /** What PHP's `empty()` says, which is what WP_Widget asks: "0" counts. */
    private function isEmpty(Expr $id): bool
    {
        if ($id instanceof ConstFetch && in_array(strtolower($id->name->toString()), ['false', 'null'], true)) {
            return true;
        }
        if ($id instanceof String_ && $id->value === '') {
            return true; // The resolver calls an empty name unknown.
        }

        $known = $this->resolveKey($id);

        return $known->isResolved() && $known->value === '0';
    }

    /** Without an id, WP_Widget makes one from the class of the object — which a subclass would change. */
    private function fromClassName(string $class): Resolution
    {
        return $this->symbols->hasSubclass($class)
            ? Resolution::dynamic()
            : Resolution::resolved(self::PREFIX . preg_replace('/(wp_)?widget_/', '', strtolower($class)));
    }
}
