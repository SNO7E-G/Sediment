<?php

declare(strict_types=1);

namespace Sediment\Analyzer\Visitors;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\FunctionLike;
use PhpParser\NodeVisitorAbstract;
use Sediment\Analyzer\CallSites;
use Sediment\Analyzer\ExpressionResolver;
use Sediment\Analyzer\Finding;
use Sediment\Analyzer\Resolution;
use Sediment\Analyzer\WpRoots;

/**
 * Base class for detection visitors. Provides class context (for `self::` and
 * `$this->`), the enclosing function identity (for scoping cleanup to an
 * uninstall callback), and straight-line local-variable tracking, all through
 * a {@see ScopeTracker}.
 *
 * Used on its own, a detector walks the tree itself and keeps a private
 * tracker. In a scan, a {@see DetectionPipeline} walks the tree once, keeps one
 * tracker for every detector, and calls {@see inspectNode()} — so the scope
 * bookkeeping is done once per node instead of once per detector.
 *
 * Subclasses implement {@see inspect()} and must not override enterNode/leaveNode.
 */
abstract class AbstractDetectionVisitor extends NodeVisitorAbstract
{
    /** @var list<Finding> */
    protected array $findings = [];

    private readonly ScopeTracker $scope;

    /** Whether this detector drives its own tracker (used alone) or shares one. */
    private readonly bool $ownsScope;

    /** @var array<int, array{literals: list<string>, complete: bool}> line => keys its callers supply */
    private array $expansionsByLine = [];

    public function __construct(
        protected readonly string $file,
        protected readonly ExpressionResolver $resolver,
        protected readonly ?CallSites $callSites = null,
        ?ScopeTracker $scope = null,
    ) {
        $this->ownsScope = $scope === null;
        $this->scope = $scope ?? new ScopeTracker($file, $resolver);
    }

    final public function enterNode(Node $node)
    {
        if ($this->ownsScope) {
            $this->scope->enter($node);
        }

        $this->inspect($node);

        return null;
    }

    final public function leaveNode(Node $node)
    {
        if ($this->ownsScope) {
            $this->scope->leave($node);
        }

        return null;
    }

    /** Inspect one node with the shared tracker already positioned on it. */
    final public function inspectNode(Node $node): void
    {
        $this->inspect($node);
    }

    /** Inspect a single node and record any findings. */
    abstract protected function inspect(Node $node): void;

    /**
     * The literal keys a wrapper's parameter receives at its call sites, for a
     * write whose key is simply that parameter.
     *
     * `update_option($key, ...)` inside `Options_Helper::set($key)` says nothing
     * on its own; what the plugin actually creates is whatever its callers pass.
     *
     * @return array{literals: list<string>, complete: bool}|null
     */
    protected function wrapperLiterals(Expr $expr, ?string $scope): ?array
    {
        if ($this->callSites === null || $scope === null) {
            return null;
        }

        // Only a bare `$key` — an expression built *from* a parameter is a
        // different value than the parameter, and substituting one for the other
        // would name an artifact the plugin never wrote.
        if (!$expr instanceof Variable || !is_string($expr->name)) {
            return null;
        }

        // And only while `$key` still holds what the caller passed. After
        // `$key = 'acme_' . $key` or `$key = sanitize_key($key)` the callers'
        // literals are no longer the key, and naming them would put another
        // plugin's option into a generated uninstall.php.
        if (!$this->scope->isRawParam($expr->name)) {
            return null;
        }

        return $this->callSites->forParameter($scope, $expr->name);
    }

    /**
     * Record a first-class callable write (`update_option(...)`) as one dynamic
     * finding, reporting whether it was handled.
     *
     * Such a call is a real write whose key only exists at call time; dropping
     * it silently would make the coverage report flatter than the truth. It is
     * recorded as unresolved exactly like any other key that cannot be named,
     * so the resolution rate stays an honest account of what was seen.
     */
    protected function recordFirstClassCallable(CallLike $node, string $type, string $function): bool
    {
        if (!$node->isFirstClassCallable()) {
            return false;
        }

        $this->findings[] = new Finding(
            type: $type,
            function: $function,
            key: null,
            confidence: Finding::CONFIDENCE_DYNAMIC,
            file: $this->file,
            line: $node->getStartLine(),
        );

        return true;
    }

    /**
     * A call's arguments, or none for a first-class callable. `getArgs()`
     * asserts on `strlen(...)`, and with assertions on that one throw used to
     * cost every finding in the file — so visitors read arguments through here.
     *
     * @return list<Arg>
     */
    protected function args(CallLike $node): array
    {
        return $node->isFirstClassCallable() ? [] : array_values($node->getArgs());
    }

    /** @return list<Finding> */
    public function findings(): array
    {
        return $this->findings;
    }

    protected function currentClass(): ?string
    {
        return $this->scope->currentClass();
    }

    /**
     * The enclosing named function ("func") or method ("Class::method"), used to
     * scope cleanup to an uninstall callback. Null inside a closure/arrow function.
     */
    protected function currentFunction(): ?string
    {
        return $this->scope->currentFunction();
    }

    /** The innermost function, method, or closure node being traversed. */
    protected function currentFunctionNode(): ?FunctionLike
    {
        return $this->scope->currentFunctionNode();
    }

    /** Inside a loop or a closure — see {@see ScopeTracker::inLoop()}. */
    protected function inLoop(): bool
    {
        return $this->scope->inLoop();
    }

    /** Resolve an expression to a key using the current class and local scope. */
    protected function resolveKey(Expr $expr): Resolution
    {
        return $this->resolver->resolve($expr, $this->currentClass(), $this->scope->currentLocals(), $this->currentFunction());
    }

    /** @return array<string, true> locals in scope holding wp_upload_dir()'s array */
    protected function uploadVars(): array
    {
        return $this->scope->uploadVars();
    }

    /**
     * Resolve a path expression, substituting a leading WP_CONTENT_DIR /
     * WP_PLUGIN_DIR / ABSPATH / uploads root with its placeholder token.
     *
     * @return Resolution|null null means: skip entirely (root alone, no path).
     */
    protected function resolvePath(Expr $expr): ?Resolution
    {
        $rooted = WpRoots::split($expr, $this->uploadVars());
        if ($rooted === null) {
            return $this->resolveKey($expr);
        }

        [$token, $remainder] = $rooted;
        if ($remainder === null) {
            return null;
        }

        $tail = $this->resolveKey($remainder);

        if ($tail->confidence === Finding::CONFIDENCE_VERIFIED || $tail->confidence === Finding::CONFIDENCE_RESOLVED) {
            if ($tail->value === '') {
                return null; // token + nothing == the root alone
            }

            $value = $token . $tail->value;

            return $tail->confidence === Finding::CONFIDENCE_VERIFIED
                ? Resolution::verified($value)
                : Resolution::resolved($value);
        }

        if ($tail->confidence === Finding::CONFIDENCE_PATTERN) {
            return Resolution::pattern($token . ($tail->value ?? ''), $this->resolveKey($expr)->raw);
        }

        // Nothing survived past the root — fall back to the plain resolution of
        // the whole expression (which degrades to dynamic) rather than reporting
        // the placeholder alone.
        return $this->resolveKey($expr);
    }

    /**
     * Resolve the *key argument* of a detected call. When the key is a
     * wrapper's parameter, the keys its callers pass are worked out now —
     * while the syntax tree and the enclosing function are both in hand — and
     * stashed under the call's start line for the scan to pick up after the
     * traversal.
     *
     * Stashed by the call, not the argument, because the call's line is what
     * the finding will carry: a multi-line call puts the two on different
     * lines, and the expansion would be lost for exactly the well-formatted
     * plugins wrapper resolution exists for. And only the key argument may
     * stash at all — a second unresolved argument of the same call (a cron
     * recurrence, a meta object type) writing to the same slot would have its
     * callers' values reported as the artifact's names.
     */
    protected function resolveFindingKey(Expr $expr, Node $call): Resolution
    {
        $resolution = $this->resolveKey($expr);

        if (!$resolution->isResolved()) {
            $expansion = $this->expandThroughCallers($expr);
            if ($expansion !== null) {
                $this->expansionsByLine[$call->getStartLine()] = $expansion;
            }
        }

        return $resolution;
    }

    /** @return array{literals: list<string>, complete: bool}|null */
    public function expansionsAt(int $line): ?array
    {
        return $this->expansionsByLine[$line] ?? null;
    }

    /**
     * The keys an unresolvable expression takes once the callers are known.
     *
     * Handles a bare parameter (`update_option($key, ...)`) and a parameter
     * joined to something already resolvable (`self::$meta_prefix . $key`), which
     * is how the large plugins in the corpus actually write: a prefix the class
     * knows, plus a name the caller supplies.
     *
     * @return array{literals: list<string>, complete: bool}|null
     */
    private function expandThroughCallers(Expr $expr): ?array
    {
        $scope = $this->currentFunction();

        if ($expr instanceof Concat) {
            $locals = $this->scope->currentLocals();
            $left = $this->resolver->evaluate($expr->left, $this->currentClass(), $locals, $scope);
            $right = $this->resolver->evaluate($expr->right, $this->currentClass(), $locals, $scope);

            // Exactly one side must be the caller-supplied part; if both are
            // unknown there is nothing to anchor the key to.
            if ($left->isResolved() && !$right->isResolved()) {
                return self::prefixed((string) $left->value, $this->knownValues($expr->right, $scope), '');
            }

            if ($right->isResolved() && !$left->isResolved()) {
                return self::prefixed('', $this->knownValues($expr->left, $scope), (string) $right->value);
            }

            return null;
        }

        return $this->knownValues($expr, $scope);
    }

    /**
     * Every value a variable takes: each element of the literal array a
     * foreach is walking, or else the keys a wrapper's callers pass.
     *
     * @return array{literals: list<string>, complete: bool}|null
     */
    private function knownValues(Expr $expr, ?string $scope): ?array
    {
        if ($expr instanceof Variable && is_string($expr->name)) {
            $values = $this->scope->loopValuesOf($expr->name);
            if ($values !== null) {
                return ['literals' => $values, 'complete' => true];
            }
        }

        return $this->wrapperLiterals($expr, $scope);
    }

    /**
     * @param array{literals: list<string>, complete: bool}|null $known
     * @return array{literals: list<string>, complete: bool}|null
     */
    private static function prefixed(string $prefix, ?array $known, string $suffix): ?array
    {
        if ($known === null) {
            return null;
        }

        return [
            'literals' => array_map(static fn (string $k): string => $prefix . $k . $suffix, $known['literals']),
            'complete' => $known['complete'],
        ];
    }

    /**
     * Was a non-empty arguments array passed at this position? An empty array
     * literal counts as no arguments, matching WordPress — and how an event is
     * scheduled decides which call can actually clear it.
     *
     * @param list<Arg> $args
     */
    protected function passesArgs(array $args, int $index, string $parameter): bool
    {
        $value = $this->argValue($args, $index, $parameter);

        if ($value === null) {
            return false;
        }

        return !($value instanceof Array_ && $value->items === []);
    }

    /**
     * The value of an argument by position OR by PHP 8 named argument.
     *
     * @param list<Arg> $args
     */
    protected function argValue(array $args, int $index, string $name): ?Expr
    {
        $arg = $this->positionalArg($args, $index) ?? $this->namedArg($args, $name);

        return $arg?->value;
    }

    /** @param list<Arg> $args */
    protected function positionalArg(array $args, int $index): ?Arg
    {
        $arg = $args[$index] ?? null;

        return ($arg !== null && $arg->name === null) ? $arg : null;
    }

    /** @param list<Arg> $args */
    protected function namedArg(array $args, string $name): ?Arg
    {
        foreach ($args as $arg) {
            if ($arg->name !== null && $arg->name->toString() === $name) {
                return $arg;
            }
        }

        return null;
    }
}
