<?php

declare(strict_types=1);

namespace Sediment\Analyzer\Visitors;

use PhpParser\Node;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\List_;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Param;
use PhpParser\Node\Stmt\Catch_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Do_;
use PhpParser\Node\Stmt\For_;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Global_;
use PhpParser\Node\Stmt\Static_;
use PhpParser\Node\Stmt\Unset_;
use PhpParser\Node\Stmt\While_;
use Sediment\Analyzer\ExpressionResolver;
use Sediment\Analyzer\WpRoots;

/**
 * Where a traversal is: the enclosing class and function, the locals in
 * scope, the loops around it. Every detector asks the same questions of the
 * same node, so in a scan one tracker answers for all of them; a detector
 * used on its own keeps a private one.
 *
 * Local tracking is deliberately conservative: a variable only resolves if it
 * is assigned a resolvable value and never re-bound to anything else. Bindings
 * that carry an unknowable value — function parameters, `foreach`, `global`,
 * `static`, `catch`, and list/array destructuring — poison the variable to
 * dynamic, so a single literal assignment elsewhere can never claim it.
 */
final class ScopeTracker
{
    /** A literal array longer than this is not expanded element by element. */
    private const MAX_LOOP_VALUES = 100;

    /** @var list<string> */
    private array $classStack = [];

    /** @var list<string|null> */
    private array $functionStack = [];

    /** @var list<FunctionLike> the function-like nodes behind functionStack */
    private array $functionNodes = [];

    /** @var list<array<string, string|null>> per-function local scopes (null = poisoned) */
    private array $localScopes = [[]];

    private int $loopDepth = 0;

    /** @var list<array<string, true>> per-function parameters never re-bound since entry */
    private array $rawParams = [[]];

    /** @var list<array<string, list<string>>> per-function foreach variables => every value they take */
    private array $loopValues = [[]];

    /** @var list<array<string, array{values: list<string>, keys: list<string>|null}>> per-function locals holding a literal array */
    private array $arrayLocals = [[]];

    /** @var list<array<string, true>> per-function locals holding wp_upload_dir()'s array */
    private array $uploadVars = [[]];

    public function __construct(
        private readonly string $file,
        private readonly ExpressionResolver $resolver,
    ) {
    }

    public function enter(Node $node): void
    {
        if ($node instanceof ClassLike) {
            // Fully-qualified after NameResolver (short name as fallback); anon
            // classes keyed per file+line.
            $this->classStack[] = ($node->namespacedName ?? null)?->toString()
                ?? $node->name?->toString()
                ?? ('@anon@' . $this->file . '@' . $node->getStartLine());
        }

        if ($node instanceof Foreach_ || $node instanceof For_ || $node instanceof While_ || $node instanceof Do_) {
            $this->loopDepth++;
        }

        if ($node instanceof FunctionLike) {
            $this->localScopes[] = [];
            $this->rawParams[] = [];
            $this->loopValues[] = [];
            $this->arrayLocals[] = [];
            $this->uploadVars[] = [];
            $this->functionStack[] = $this->functionIdentifier($node);
            $this->functionNodes[] = $node;
        }

        $this->trackBindings($node);
    }

    public function leave(Node $node): void
    {
        if ($node instanceof ClassLike) {
            array_pop($this->classStack);
        }

        if ($node instanceof Foreach_ || $node instanceof For_ || $node instanceof While_ || $node instanceof Do_) {
            $this->loopDepth--;
        }

        // After the loop the variable holds only the last element.
        if ($node instanceof Foreach_) {
            foreach ([$node->valueVar, $node->keyVar] as $var) {
                if ($var instanceof Variable && is_string($var->name)) {
                    unset($this->loopValues[count($this->loopValues) - 1][$var->name]);
                }
            }
        }

        if ($node instanceof FunctionLike) {
            array_pop($this->localScopes);
            array_pop($this->rawParams);
            array_pop($this->loopValues);
            array_pop($this->arrayLocals);
            array_pop($this->uploadVars);
            array_pop($this->functionStack);
            array_pop($this->functionNodes);
        }
    }

    public function currentClass(): ?string
    {
        return $this->classStack === [] ? null : $this->classStack[count($this->classStack) - 1];
    }

    /**
     * The enclosing named function ("func") or method ("Class::method"), used to
     * scope cleanup to an uninstall callback. Null inside a closure/arrow function.
     */
    public function currentFunction(): ?string
    {
        return $this->functionStack === [] ? null : $this->functionStack[count($this->functionStack) - 1];
    }

    /** The innermost function, method, or closure node being traversed. */
    public function currentFunctionNode(): ?FunctionLike
    {
        return $this->functionNodes === [] ? null : $this->functionNodes[count($this->functionNodes) - 1];
    }

    /** @return array<string, string|null> */
    public function currentLocals(): array
    {
        return $this->localScopes[count($this->localScopes) - 1];
    }

    /**
     * Inside a loop or a closure — where a per-object call plausibly runs over
     * every object (`foreach (get_users() ...)`, `array_map(fn ...)`).
     * ponytail: structural only; a loop over a single id still counts.
     */
    public function inLoop(): bool
    {
        return $this->loopDepth > 0
            || ($this->functionStack !== [] && $this->functionStack[count($this->functionStack) - 1] === null);
    }

    /** @return array<string, true> locals in scope holding wp_upload_dir()'s array */
    public function uploadVars(): array
    {
        return $this->uploadVars[count($this->uploadVars) - 1];
    }

    /** Whether a parameter still holds exactly what the caller passed. */
    public function isRawParam(string $name): bool
    {
        return isset($this->rawParams[count($this->rawParams) - 1][$name]);
    }

    /**
     * Every value a foreach variable takes, when it walks a literal array.
     *
     * @return list<string>|null
     */
    public function loopValuesOf(string $name): ?array
    {
        return $this->loopValues[count($this->loopValues) - 1][$name] ?? null;
    }

    private function functionIdentifier(FunctionLike $node): ?string
    {
        if ($node instanceof Function_) {
            return ($node->namespacedName ?? null)?->toString() ?? $node->name->toString();
        }

        if ($node instanceof ClassMethod) {
            $class = $this->currentClass();

            return $class !== null ? $class . '::' . $node->name->toString() : $node->name->toString();
        }

        return null; // closure / arrow function
    }

    /**
     * A branch that picks among a parameter's values — `$key === 'x'`,
     * `substr($key, 0, 1) === '_'`, `in_array($key, ...)` — means a write after
     * it may run for only some of the callers' keys. Static analysis cannot
     * tell which, so the parameter stops expanding to all of them. Checks that
     * only reject a missing value (`if (!$key) return;`) do not count.
     */
    private const VALUE_TESTS = [
        'substr' => true, 'str_starts_with' => true, 'str_ends_with' => true, 'str_contains' => true,
        'strpos' => true, 'stripos' => true, 'strncmp' => true, 'strcmp' => true, 'strcasecmp' => true,
        'preg_match' => true, 'in_array' => true, 'array_key_exists' => true, 'array_search' => true,
    ];

    private function unrawParamsTestedIn(Node $condition): void
    {
        $raw = $this->rawParams[count($this->rawParams) - 1];
        if ($raw === []) {
            return;
        }

        $tests = (new \PhpParser\NodeFinder())->find($condition, static fn (Node $n): bool => $n instanceof Node\Expr\BinaryOp\Identical
            || $n instanceof Node\Expr\BinaryOp\NotIdentical
            || $n instanceof Node\Expr\BinaryOp\Equal
            || $n instanceof Node\Expr\BinaryOp\NotEqual
            || ($n instanceof Node\Expr\FuncCall && $n->name instanceof Node\Name && isset(self::VALUE_TESTS[strtolower($n->name->toString())])));

        foreach ($tests as $test) {
            foreach ((new \PhpParser\NodeFinder())->findInstanceOf($test, Variable::class) as $variable) {
                if (is_string($variable->name) && isset($raw[$variable->name])) {
                    unset($this->rawParams[count($this->rawParams) - 1][$variable->name]);
                }
            }
        }
    }

    private function trackBindings(Node $node): void
    {
        if (
            $node instanceof Node\Stmt\If_
            || $node instanceof Node\Stmt\ElseIf_
            || $node instanceof Node\Stmt\Switch_
            || $node instanceof Node\Expr\Ternary
            || $node instanceof Node\Expr\Match_
        ) {
            $this->unrawParamsTestedIn($node->cond);
        }

        if ($node instanceof Assign || $node instanceof AssignOp) {
            $this->recordAssignment($node);
        } elseif ($node instanceof AssignRef) {
            $this->poisonTarget($node->var);
        } elseif ($node instanceof Param) {
            $this->poisonTarget($node->var); // caller-supplied
            if ($node->var instanceof Variable && is_string($node->var->name)) {
                $this->rawParams[count($this->rawParams) - 1][$node->var->name] = true;
            }
        } elseif ($node instanceof Unset_) {
            foreach ($node->vars as $var) {
                $this->poisonTarget($var);
            }
        } elseif ($node instanceof Foreach_) {
            $this->poisonTarget($node->valueVar);
            if ($node->keyVar !== null) {
                $this->poisonTarget($node->keyVar);
            }
            $this->bindLoopValues($node);
        } elseif ($node instanceof Global_) {
            foreach ($node->vars as $var) {
                $this->poisonTarget($var);
            }
        } elseif ($node instanceof Static_) {
            foreach ($node->vars as $staticVar) {
                $this->poisonTarget($staticVar->var);
            }
        } elseif ($node instanceof Catch_ && $node->var !== null) {
            $this->poisonTarget($node->var);
        }
    }

    private function recordAssignment(Assign|AssignOp $node): void
    {
        // Destructuring targets get unknowable per-element values.
        if ($node->var instanceof List_ || $node->var instanceof Array_) {
            $this->poisonTarget($node->var);

            return;
        }

        // `$key['x'] = ...` changes `$key` too, so it is no longer the raw parameter.
        // ponytail: by-reference arguments (`preg_match(..., $key)`) and
        // `use (&$key)` closures are not tracked; add when a corpus plugin needs it.
        $target = $node->var;
        while ($target instanceof ArrayDimFetch || $target instanceof PropertyFetch) {
            $target = $target->var;
        }
        if ($target !== $node->var && $target instanceof Variable && is_string($target->name)) {
            $this->poisonLocal($target->name);

            return;
        }

        if (!$node->var instanceof Variable || !is_string($node->var->name)) {
            return;
        }

        $value = null;
        if ($node instanceof Assign) {
            if ($node->expr instanceof Array_) {
                $array = $this->literalArray($node->expr);
                $this->bindLocal($node->var->name, null);
                if ($array !== null) {
                    $this->arrayLocals[count($this->arrayLocals) - 1][$node->var->name] = $array;
                }

                return;
            }

            // `$uploads = wp_upload_dir();` — so `$uploads['basedir']` later
            // reads as the uploads root.
            if (WpRoots::isUploadDirCall($node->expr)) {
                $this->bindLocal($node->var->name, null);
                $this->uploadVars[count($this->uploadVars) - 1][$node->var->name] = true;

                return;
            }

            $resolution = $this->resolver->evaluate($node->expr, $this->currentClass(), $this->currentLocals(), $this->currentFunction());
            $value = $resolution->isResolved() ? $resolution->value : null;
        }

        $this->bindLocal($node->var->name, $value);
    }

    private function poisonTarget(Node $target): void
    {
        if ($target instanceof Variable && is_string($target->name)) {
            $this->poisonLocal($target->name);
        } elseif ($target instanceof List_ || $target instanceof Array_) {
            foreach ($target->items as $item) {
                if ($item instanceof ArrayItem) {
                    $this->poisonTarget($item->value);
                }
            }
        }
    }

    /**
     * `foreach (['a', 'b'] as $o)` — or over a local holding that literal, or
     * over `$defaults as $k => $v` — binds the loop variables to every value
     * they take, so `add_option($o)` inside reads as two keys, not one unknown.
     */
    private function bindLoopValues(Foreach_ $node): void
    {
        $array = null;
        if ($node->expr instanceof Array_) {
            $array = $this->literalArray($node->expr);
        } elseif ($node->expr instanceof Variable && is_string($node->expr->name)) {
            $array = $this->arrayLocals[count($this->arrayLocals) - 1][$node->expr->name] ?? null;
        }

        if ($array === null) {
            return;
        }

        $scope = count($this->loopValues) - 1;
        if ($node->valueVar instanceof Variable && is_string($node->valueVar->name) && $array['values'] !== []) {
            $this->loopValues[$scope][$node->valueVar->name] = $array['values'];
        }
        if ($node->keyVar instanceof Variable && is_string($node->keyVar->name) && $array['keys'] !== null) {
            $this->loopValues[$scope][$node->keyVar->name] = $array['keys'];
        }
    }

    /**
     * Every value (and string key) of an array literal, or null when the array
     * is too long or any element cannot be resolved. Values that are not all
     * strings yield an empty value list rather than a partial one.
     *
     * @return array{values: list<string>, keys: list<string>|null}|null
     */
    private function literalArray(Array_ $array): ?array
    {
        if ($array->items === [] || count($array->items) > self::MAX_LOOP_VALUES) {
            return null;
        }

        $values = [];
        $keys = [];
        foreach ($array->items as $item) {
            if ($item->unpack || $item->byRef) {
                return null;
            }

            $value = $this->resolver->evaluate($item->value, $this->currentClass(), $this->currentLocals(), $this->currentFunction());
            $values[] = $value->isResolved() ? (string) $value->value : null;

            $key = $item->key !== null ? $this->resolver->evaluate($item->key, $this->currentClass(), $this->currentLocals(), $this->currentFunction()) : null;
            $keys[] = $key !== null && $key->isResolved() ? (string) $key->value : null;
        }

        return [
            'values' => in_array(null, $values, true) ? [] : array_values(array_filter($values, 'is_string')),
            'keys' => in_array(null, $keys, true) ? null : array_values(array_filter($keys, 'is_string')),
        ];
    }

    private function poisonLocal(string $name): void
    {
        $index = count($this->localScopes) - 1;
        unset($this->rawParams[$index][$name], $this->loopValues[$index][$name], $this->arrayLocals[$index][$name], $this->uploadVars[$index][$name]);
        $this->localScopes[$index][$name] = null;
    }

    private function bindLocal(string $name, ?string $value): void
    {
        $index = count($this->localScopes) - 1;
        unset($this->rawParams[$index][$name], $this->loopValues[$index][$name], $this->arrayLocals[$index][$name], $this->uploadVars[$index][$name]);

        if (!array_key_exists($name, $this->localScopes[$index])) {
            $this->localScopes[$index][$name] = $value;
        } elseif ($this->localScopes[$index][$name] !== $value) {
            $this->localScopes[$index][$name] = null; // conflicting re-binding
        }
    }
}
