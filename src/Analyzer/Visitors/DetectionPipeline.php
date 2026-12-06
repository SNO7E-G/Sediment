<?php

declare(strict_types=1);

namespace Sediment\Analyzer\Visitors;

use PhpParser\Node;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Stmt\If_;
use PhpParser\NodeVisitorAbstract;

/**
 * Runs every detector in one walk of the tree.
 *
 * Registered as twelve visitors, the detectors were each called for every one
 * of a file's nodes and each redid the same scope bookkeeping — on a large
 * plugin that was most of a scan. Here the tracker is updated once per node and
 * a detector is only shown the nodes any detector reads: calls, plus the `if`,
 * assignment, and include statements the cleanup reader follows, and the
 * interpolated strings the table reader takes schema SQL from.
 */
final class DetectionPipeline extends NodeVisitorAbstract
{
    /**
     * @param list<AbstractDetectionVisitor> $detectors built with this same tracker
     */
    public function __construct(
        private readonly ScopeTracker $scope,
        private readonly array $detectors,
    ) {
    }

    public function enterNode(Node $node)
    {
        $this->scope->enter($node);

        if (
            $node instanceof FuncCall
            || $node instanceof MethodCall
            || $node instanceof StaticCall
            || $node instanceof NullsafeMethodCall
            || $node instanceof Assign
            || $node instanceof If_
            || $node instanceof Include_
            || $node instanceof InterpolatedString
        ) {
            foreach ($this->detectors as $detector) {
                $detector->inspectNode($node);
            }
        }

        return null;
    }

    public function leaveNode(Node $node)
    {
        $this->scope->leave($node);

        return null;
    }
}
