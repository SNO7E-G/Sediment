<?php

declare(strict_types=1);

namespace Sediment\Analyzer\Visitors;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;

/**
 * Notes the option names a plugin registers as settings: `register_setting()`,
 * and Customizer settings kept as options.
 *
 * Registering writes nothing. The row appears only once somebody saves the
 * form, and WordPress does the saving, so these are not findings: they are
 * never graded and never put in a manifest. They say whose a row is when it is
 * already known to exist, which is what the WordPress plugin uses them for.
 *
 * A Customizer setting without `'type' => 'option'` is a theme mod. It lives in
 * the active theme's own row and is left alone.
 */
final class SettingVisitor extends AbstractDetectionVisitor
{
    /** @var list<array{key: string, file: string, line: int}> */
    private array $settings = [];

    /** @return list<array{key: string, file: string, line: int}> */
    public function settings(): array
    {
        return $this->settings;
    }

    protected function inspect(Node $node): void
    {
        if ($node instanceof FuncCall && $node->name instanceof Name && strtolower($node->name->toString()) === 'register_setting') {
            $this->note($this->argValue($this->args($node), 1, 'option_name'), $node, false);
        } elseif ($node instanceof MethodCall && $node->name instanceof Identifier && strtolower($node->name->toString()) === 'add_setting') {
            $args = $this->args($node);
            if (self::isOption($this->argValue($args, 1, 'args'))) {
                $this->note($this->argValue($args, 0, 'id'), $node, true);
            }
        }
    }

    private function note(?Expr $name, Node $node, bool $customizer): void
    {
        $resolution = $name !== null ? $this->resolveKey($name) : null;
        if ($resolution === null || !$resolution->isResolved()) {
            return;
        }

        // To the Customizer, `acme[color]` is the entry "color" inside the option "acme".
        $key = $customizer ? explode('[', (string) $resolution->value, 2)[0] : (string) $resolution->value;
        if ($key !== '') {
            $this->settings[] = ['key' => $key, 'file' => $this->file, 'line' => $node->getStartLine()];
        }
    }

    private static function isOption(?Expr $args): bool
    {
        if (!$args instanceof Array_) {
            return false;
        }
        foreach ($args->items as $item) {
            if ($item->key instanceof String_ && $item->key->value === 'type') {
                return $item->value instanceof String_ && $item->value->value === 'option';
            }
        }

        return false;
    }
}
