<?php

declare(strict_types=1);

namespace Sediment\Analyzer;

use PhpParser\ErrorHandler\Collecting;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use Sediment\Analyzer\Visitors\AbstractDetectionVisitor;
use Sediment\Analyzer\Visitors\CronVisitor;
use Sediment\Analyzer\Visitors\DropinVisitor;
use Sediment\Analyzer\Visitors\FilesystemVisitor;
use Sediment\Analyzer\Visitors\MetaVisitor;
use Sediment\Analyzer\Visitors\ScheduleVisitor;
use Sediment\Analyzer\Visitors\OptionVisitor;
use Sediment\Analyzer\Visitors\RewriteVisitor;
use Sediment\Analyzer\Visitors\StructureVisitor;
use Sediment\Analyzer\Visitors\TableVisitor;
use Sediment\Analyzer\Visitors\TransientVisitor;
use Sediment\Cleanup\CleanupDiffer;
use Sediment\Cleanup\CleanupVisitor;

/**
 * Orchestrates the scan in two passes (§12):
 *  1. Parse every file, resolve namespaced names to fully-qualified ones, and
 *     harvest literal symbols into a {@see SymbolTable} — so a constant defined
 *     in one file resolves a key written in another.
 *  2. Re-walk each file with the detection and cleanup visitors, resolving keys
 *     against the symbol table, then diff creates against removals.
 *
 * Nothing ever fatals (M14): a malformed or unreadable file, or an unexpected
 * node, is recorded and skipped.
 */
final class Scanner
{
    /**
     * A single PHP file larger than this is recorded as an error entry and
     * skipped rather than parsed. Real plugins never ship files this big; a
     * minified or generated blob would spend minutes of parser time and tens
     * of megabytes of memory for keys that are almost certainly assembled at
     * runtime anyway. The limit bounds the cost of one pathological file so a
     * batch child cannot be ended by it.
     */
    public const MAX_FILE_BYTES = 8_000_000;

    private Parser $parser;

    public function __construct(
        private readonly FileWalker $walker = new FileWalker(),
        ?Parser $parser = null,
    ) {
        $this->parser = $parser ?? (new ParserFactory())->createForNewestSupportedVersion();
    }

    /**
     * @return array{
     *     files: list<string>,
     *     findings: list<Finding>,
     *     errors: list<array{file: string, message: string, code: ErrorCode::*}>,
     *     cleanup: array{has_uninstall_php: bool, has_uninstall_hook: bool, conditional: bool, condition_option: string|null, condition_default: bool|string|null}
     * }
     */
    public function scan(string $root): array
    {
        $files = $this->walker->walk($root);

        $symbols = new SymbolTable();
        $callSites = new CallSites();
        $errors = [];

        /** @var list<array{path: string, file: string, broken: bool}> $parsed files with a syntax tree, broken = only partly parsed */
        $parsed = [];

        // Pass 1 — parse, resolve names, collect symbols.
        //
        // Syntax trees are deliberately not kept between the passes. Holding them
        // all costs hundreds of megabytes on a large plugin — enough to exceed
        // PHP's default memory limit and end a batch run on the first big plugin
        // it meets. Re-reading in pass 2 costs some time and makes the footprint
        // of a scan proportional to the largest single file rather than the whole tree.
        foreach ($files as $file) {
            $relative = $this->relativePath($root, $file);
            $errorsBefore = count($errors);
            $ast = $this->parse($file, $relative, $errors);

            if ($ast === null) {
                continue;
            }

            try {
                $collector = new NodeTraverser();
                $collector->addVisitor(new SymbolCollector($symbols, $relative, $callSites));
                $collector->traverse($ast);
            } catch (\Throwable $e) {
                $errors[] = ['file' => $relative, 'message' => $e->getMessage(), 'code' => ErrorCode::INTERNAL];
                continue;
            }

            $parsed[] = ['path' => $file, 'file' => $relative, 'broken' => count($errors) > $errorsBefore];
        }

        $symbols->reconcileInheritedProperties();
        $callSites->useHierarchy($symbols);
        $resolver = new ExpressionResolver($symbols);

        // Pass 2 — detect creates and cleanup removals in one traversal per file.
        $findings = [];
        $removals = [];
        $callbacks = [];
        $deactivationCallbacks = [];
        $calls = [];
        $guards = [];
        $blankets = [];
        $requires = [];
        $hasUninstallPhp = false;

        foreach ($parsed as $entry) {
            // A file with a syntax error fatals the moment WordPress loads it,
            // so none of its cleanup ever runs. What it creates is still
            // reported; what it removes is never credited.
            $creditsCleanup = !$entry['broken'];

            if ($creditsCleanup && CleanupDiffer::isUninstallFile($entry['file'])) {
                $hasUninstallPhp = true;
            }

            // Re-read rather than held from pass 1, to keep memory bounded. Any
            // problem was recorded then, so it is not recorded twice here.
            $ignored = [];
            $ast = $this->parse($entry['path'], $entry['file'], $ignored);
            if ($ast === null) {
                continue;
            }

            $detectors = [
                new OptionVisitor($entry['file'], $resolver, $callSites),
                new TableVisitor($entry['file'], $resolver, $callSites),
                new CronVisitor($entry['file'], $resolver, $callSites),
                new TransientVisitor($entry['file'], $resolver, $callSites),
                new MetaVisitor($entry['file'], $resolver, $callSites),
                new StructureVisitor($entry['file'], $resolver, $callSites),
                new RewriteVisitor($entry['file'], $resolver, $callSites),
                new FilesystemVisitor($entry['file'], $resolver, $callSites),
                new DropinVisitor($entry['file'], $resolver, $callSites),
                new ScheduleVisitor($entry['file'], $resolver, $callSites),
            ];
            $cleanup = $creditsCleanup ? new CleanupVisitor($entry['file'], $resolver, $callSites) : null;

            try {
                $traverser = new NodeTraverser();
                foreach ($detectors as $detector) {
                    $traverser->addVisitor($detector);
                }
                if ($cleanup !== null) {
                    $traverser->addVisitor($cleanup);
                }
                $traverser->traverse($ast);
            } catch (\Throwable $e) {
                // M14 — a visitor bug or unexpected node must never abort the scan.
                $errors[] = ['file' => $entry['file'], 'message' => $e->getMessage(), 'code' => ErrorCode::INTERNAL];
                continue;
            }

            foreach ($detectors as $detector) {
                /** @var AbstractDetectionVisitor $detector */
                foreach ($detector->findings() as $finding) {
                    // A write keyed on a wrapper's parameter is replaced by the
                    // keys its callers actually pass (§0.7). Everything else
                    // comes through untouched.
                    foreach (WrapperExpander::expand($finding, $detector->expansionsAt($finding->line)) as $expanded) {
                        $findings[] = $expanded;
                    }
                }
            }
            if ($cleanup === null) {
                continue;
            }

            array_push($removals, ...$cleanup->removals());
            array_push($callbacks, ...$cleanup->uninstallCallbacks());
            array_push($deactivationCallbacks, ...$cleanup->deactivationCallbacks());
            array_push($calls, ...$cleanup->calls());
            array_push($guards, ...$cleanup->guards());
            array_push($blankets, ...$cleanup->blanketRemovals());
            array_push($requires, ...$cleanup->requires());
        }

        // Top-level code in a file uninstall.php requires runs on uninstall too,
        // so its removals credit cleanup the same way uninstall.php's own do.
        $uninstallFiles = CleanupDiffer::reachableUninstallFiles($requires);

        $scopedFunctions = CleanupDiffer::scopedFunctions($callbacks, $calls, $uninstallFiles);
        $deactivationFunctions = CleanupDiffer::reachableFunctions($deactivationCallbacks, $calls);

        $findings = CleanupDiffer::apply($findings, $removals, $scopedFunctions, $blankets, $uninstallFiles, $deactivationFunctions);
        $condition = CleanupDiffer::condition($guards, $scopedFunctions, $removals, $uninstallFiles);

        return [
            'files' => $files,
            'findings' => $findings,
            'errors' => $errors,
            'cleanup' => [
                'has_uninstall_php' => $hasUninstallPhp,
                'has_uninstall_hook' => $callbacks !== [],
                'conditional' => $condition !== null,
                'condition_option' => $condition['option'] ?? null,
                'condition_default' => $condition['default'] ?? null,
            ],
        ];
    }

    /**
     * Read and parse one file, with names resolved to their fully-qualified form.
     * Returns null when the file cannot be read or parsed, recording why — a
     * malformed file never ends a scan (M14).
     *
     * A syntax error is recorded but does not cost the file: the parser
     * recovers what it can, so one bad line in a large file still leaves the
     * rest of it to detect.
     *
     * @param list<array{file: string, message: string, code: ErrorCode::*}> $errors
     * @return Node[]|null
     */
    private function parse(string $path, string $relative, array &$errors): ?array
    {
        $size = filesize($path);
        if ($size !== false && $size > self::MAX_FILE_BYTES) {
            $errors[] = [
                'file' => $relative,
                'message' => sprintf(
                    'file is %d bytes, over the %d byte limit — skipped',
                    $size,
                    self::MAX_FILE_BYTES,
                ),
                'code' => ErrorCode::SIZE,
            ];

            return null;
        }

        $code = @file_get_contents($path);
        if ($code === false) {
            $errors[] = ['file' => $relative, 'message' => 'unreadable', 'code' => ErrorCode::IO];

            return null;
        }

        try {
            $syntax = new Collecting();
            $ast = $this->parser->parse($code, $syntax);

            $first = $syntax->getErrors()[0] ?? null;
            if ($first !== null) {
                $errors[] = ['file' => $relative, 'message' => $first->getMessage(), 'code' => ErrorCode::PARSE];
            }

            return $ast === null ? null : $this->resolveNames($ast);
        } catch (\Throwable $e) {
            $errors[] = ['file' => $relative, 'message' => $e->getMessage(), 'code' => ErrorCode::PARSE];

            return null;
        }
    }

    /**
     * @param Node[] $ast
     * @return Node[]
     */
    private function resolveNames(array $ast): array
    {
        $traverser = new NodeTraverser();
        $traverser->addVisitor(new NameResolver(null, ['preserveOriginalNames' => false]));

        // The name resolver knows which namespace it is in; __NAMESPACE__ needs
        // that same fact, so it is written onto the node in the same pass.
        $traverser->addVisitor(new class () extends \PhpParser\NodeVisitorAbstract {
            private string $namespace = '';

            public function enterNode(Node $node)
            {
                if ($node instanceof Node\Stmt\Namespace_) {
                    $this->namespace = $node->name?->toString() ?? '';
                } elseif ($node instanceof Node\Scalar\MagicConst\Namespace_) {
                    $node->setAttribute(ExpressionResolver::NAMESPACE_ATTRIBUTE, $this->namespace);
                }

                return null;
            }
        });

        return $traverser->traverse($ast);
    }

    private function relativePath(string $root, string $file): string
    {
        $root = rtrim($root, "/\\");

        if (is_file($root)) {
            return basename($file);
        }

        return str_replace('\\', '/', ltrim(substr($file, strlen($root)), "/\\"));
    }
}
