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
use Sediment\Analyzer\Visitors\DetectionPipeline;
use Sediment\Analyzer\Visitors\DropinVisitor;
use Sediment\Analyzer\Visitors\FilesystemVisitor;
use Sediment\Analyzer\Visitors\MetaVisitor;
use Sediment\Analyzer\Visitors\ScheduleVisitor;
use Sediment\Analyzer\Visitors\ScopeTracker;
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

    /**
     * The most source whose syntax trees are kept from pass 1 for pass 2.
     * Parsing is most of a scan's time, so a plugin that fits is parsed once
     * instead of twice; past the budget the rest is re-read, so memory stays
     * bounded by the budget plus the largest single file. The budget actually
     * used shrinks with memory_limit — see {@see defaultCacheBudget()}.
     */
    public const AST_CACHE_BYTES = 4_000_000;

    /** A syntax tree costs roughly this many times its source in memory. */
    private const TREE_COST = 50;

    /**
     * Peak memory while parsing, as a multiple of the source size: lexing holds
     * every token at once. ~110x for ordinary code, ~280x for data files.
     */
    private const PARSE_COST = 300;

    private readonly ?int $cacheBudget;

    private Parser $parser;

    public function __construct(
        private readonly FileWalker $walker = new FileWalker(),
        ?Parser $parser = null,
        ?int $astCacheBytes = null,
    ) {
        $this->parser = $parser ?? (new ParserFactory())->createForNewestSupportedVersion();
        $this->cacheBudget = $astCacheBytes;
    }

    /**
     * The cache, sized to the memory still free when a scan starts: a quarter
     * of the headroom under memory_limit goes to syntax trees, the rest is left
     * for the findings and call graph, which grow with the plugin too. Never
     * more than AST_CACHE_BYTES of source.
     */
    private static function defaultCacheBudget(): int
    {
        $headroom = self::memoryHeadroom();

        return $headroom === null
            ? self::AST_CACHE_BYTES
            : min(self::AST_CACHE_BYTES, intdiv($headroom, 4 * self::TREE_COST));
    }

    /** Bytes still free under memory_limit, or null when there is no limit. */
    private static function memoryHeadroom(): ?int
    {
        $limit = ini_get('memory_limit');
        $bytes = $limit !== '' && $limit !== '-1' ? ini_parse_quantity((string) $limit) : -1;

        return $bytes <= 0 ? null : max(0, $bytes - memory_get_usage(true));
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

        /** @var list<array{path: string, file: string, broken: bool, ast: Node[]|null}> $parsed files with a syntax tree, broken = only partly parsed */
        $parsed = [];
        $cachedBytes = 0;
        $budget = $this->cacheBudget ?? self::defaultCacheBudget();

        // Pass 1 — parse, resolve names, collect symbols.
        //
        // Syntax trees are kept for pass 2 only up to AST_CACHE_BYTES of source.
        // Holding them all costs hundreds of megabytes on a large plugin — enough
        // to exceed PHP's default memory limit and end a batch run on the first
        // big plugin it meets — so past the budget pass 2 re-reads the file.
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

            $size = (int) @filesize($file);
            $keep = $cachedBytes + $size <= $budget;
            if ($keep) {
                $cachedBytes += $size;
            }

            $parsed[] = ['path' => $file, 'file' => $relative, 'broken' => count($errors) > $errorsBefore, 'ast' => $keep ? $ast : null];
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

        foreach ($parsed as $index => $entry) {
            // A file with a syntax error fatals the moment WordPress loads it,
            // so none of its cleanup ever runs. What it creates is still
            // reported; what it removes is never credited.
            $creditsCleanup = !$entry['broken'];

            if ($creditsCleanup && CleanupDiffer::isUninstallFile($entry['file'])) {
                $hasUninstallPhp = true;
            }

            // Held from pass 1 when it fit the budget, else re-read. Any problem
            // was recorded then, so it is not recorded twice here. The tree is
            // released as soon as this file is done.
            $ignored = [];
            $ast = $entry['ast'] ?? $this->parse($entry['path'], $entry['file'], $ignored);
            $parsed[$index]['ast'] = null;
            if ($ast === null) {
                continue;
            }

            // One tracker for every detector: the scope is worked out once per
            // node, and the pipeline walks the tree once for all of them.
            $scope = new ScopeTracker($entry['file'], $resolver);
            $detectors = [
                new OptionVisitor($entry['file'], $resolver, $callSites, $scope),
                new TableVisitor($entry['file'], $resolver, $callSites, $scope),
                new CronVisitor($entry['file'], $resolver, $callSites, $scope),
                new TransientVisitor($entry['file'], $resolver, $callSites, $scope),
                new MetaVisitor($entry['file'], $resolver, $callSites, $scope),
                new StructureVisitor($entry['file'], $resolver, $callSites, $scope),
                new RewriteVisitor($entry['file'], $resolver, $callSites, $scope),
                new FilesystemVisitor($entry['file'], $resolver, $callSites, $scope),
                new DropinVisitor($entry['file'], $resolver, $callSites, $scope),
                new ScheduleVisitor($entry['file'], $resolver, $callSites, $scope),
            ];
            $cleanup = $creditsCleanup ? new CleanupVisitor($entry['file'], $resolver, $callSites, $scope) : null;

            try {
                $traverser = new NodeTraverser();
                $traverser->addVisitor(new DetectionPipeline($scope, $cleanup !== null ? [...$detectors, $cleanup] : $detectors));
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

        // Tokens and nodes cost far more than the source they come from — up to
        // ~280 times for a file that is one huge array literal, like TCPDF's font
        // tables. A file that would need more than the memory still free is
        // skipped and recorded, rather than ending the whole scan in a fatal
        // error that loses every other file's findings with it.
        // memory_limit counts what PHP has allocated, including memory it freed
        // but kept for reuse; hand that back first so a large file is judged
        // against what is really free.
        if ($size !== false && $size > 100_000) {
            gc_mem_caches();
        }
        $headroom = self::memoryHeadroom();
        if ($size !== false && $headroom !== null && $size * self::PARSE_COST > $headroom) {
            $errors[] = [
                'file' => $relative,
                'message' => sprintf(
                    'file is %d bytes and would need about %d MB to parse, more than the %d MB memory_limit leaves free — skipped',
                    $size,
                    intdiv($size * self::PARSE_COST, 1048576),
                    intdiv($headroom, 1048576),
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
