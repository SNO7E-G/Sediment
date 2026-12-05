<?php

declare(strict_types=1);

namespace Sediment\Analyzer;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;

/**
 * The WordPress root constants, rewritten to portable placeholder tokens (A8's
 * trick generalized). A finding that stores `WP_CONTENT_DIR . '/logs'` as
 * `{content_dir}/logs` survives on installs whose layout differs, exactly the
 * way `$wpdb->prefix` becomes `{prefix}`.
 *
 * Shared by every visitor that reads paths, so a root added here is understood
 * everywhere at once.
 */
final class WpRoots
{
    /** Root constant name (case-sensitive) => portable placeholder token */
    public const MAP = [
        'WP_CONTENT_DIR' => '{content_dir}',
        'WPMU_PLUGIN_DIR' => '{mu_plugins}',
        'WP_PLUGIN_DIR' => '{plugin_dir}',
        'ABSPATH' => '{abspath}',
    ];

    /** The uploads directory, which a site can move anywhere. */
    public const UPLOADS = '{uploads}';

    /** Functions returning the uploads array whose 'basedir' is the uploads root. */
    private const UPLOAD_DIR_FUNCTIONS = ['wp_upload_dir' => true, 'wp_get_upload_dir' => true];

    /**
     * Split a path expression into its leading root token and the expression
     * for whatever follows.
     *
     * @param array<string, true> $uploadVars locals known to hold wp_upload_dir()'s array
     * @return array{0: string, 1: Expr|null}|null the token and the remainder
     *         (null = nothing follows the root), or null when the expression
     *         is not rooted at a known constant.
     */
    public static function split(Expr $expr, array $uploadVars = []): ?array
    {
        if (!$expr instanceof Concat) {
            $token = self::rootToken($expr, $uploadVars);

            // An interpolated string never starts with a root: neither a
            // constant nor a function call can be interpolated.
            return $token !== null ? [$token, null] : null;
        }

        $leaves = ExpressionResolver::concatOperands($expr);
        if ($leaves === null) {
            return null;
        }

        $token = self::rootToken($leaves[0], $uploadVars);
        if ($token === null) {
            return null;
        }

        $rest = array_slice($leaves, 1);
        $remainder = array_reduce(
            array_slice($rest, 1),
            static fn (Expr $carry, Expr $next): Expr => new Concat($carry, $next),
            $rest[0],
        );

        return [$token, $remainder];
    }

    /** Whether a call returns the uploads array (`wp_upload_dir()`). */
    public static function isUploadDirCall(Expr $expr): bool
    {
        return $expr instanceof FuncCall
            && $expr->name instanceof Name
            && isset(self::UPLOAD_DIR_FUNCTIONS[strtolower($expr->name->toString())]);
    }

    /**
     * @param array<string, true> $uploadVars
     */
    private static function rootToken(Expr $leaf, array $uploadVars): ?string
    {
        if ($leaf instanceof ConstFetch) {
            return self::MAP[$leaf->name->toString()] ?? null;
        }

        // wp_upload_dir()['basedir'], or $uploads['basedir'] after
        // $uploads = wp_upload_dir() — the directory most plugins write into.
        if (
            $leaf instanceof ArrayDimFetch
            && $leaf->dim instanceof String_
            && $leaf->dim->value === 'basedir'
            && (
                self::isUploadDirCall($leaf->var)
                || ($leaf->var instanceof Variable && is_string($leaf->var->name) && isset($uploadVars[$leaf->var->name]))
            )
        ) {
            return self::UPLOADS;
        }

        return null;
    }
}
