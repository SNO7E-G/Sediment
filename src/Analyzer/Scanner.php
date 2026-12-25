<?php

declare(strict_types=1);

namespace Sediment\Analyzer;

use PhpParser\ErrorHandler\Collecting;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use Sediment\Analyzer\Visitors\CronVisitor;
use Sediment\Analyzer\Visitors\DetectionPipeline;
use Sediment\Analyzer\Visitors\DropinVisitor;
use Sediment\Analyzer\Visitors\FilesystemVisitor;
use Sediment\Analyzer\Visitors\MetaVisitor;
use Sediment\Analyzer\Visitors\ScheduleVisitor;
use Sediment\Analyzer\Visitors\ScopeTracker;
use Sediment\Analyzer\Visitors\OptionVisitor;
use Sediment\Analyzer\Visitors\RewriteVisitor;
use Sediment\Analyzer\Visitors\SettingVisitor;
use Sediment\Analyzer\Visitors\StructureVisitor;
use Sediment\Analyzer\Visitors\TableVisitor;
use Sediment\Analyzer\Visitors\TransientVisitor;
use Sediment\Analyzer\Visitors\WidgetVisitor;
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
 * {@see scan()} does it all in one call. start(), advance() and finish() are the
 * same scan in pieces, for a host that only allows a few seconds at a time.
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
     * Peak bytes of memory per token while parsing. What a file costs follows
     * its tokens, not its size: measured at 170 to 290 for real plugin code and
     * about 420 for data files, while the same figures against source size run
     * from 3x for a file of long strings to 660x for one of tiny numbers.
     */
    private const TOKEN_COST = 500;

    /** No file costs more than this many times its source, so one this small is not worth counting. */
    private const MAX_PARSE_COST = 700;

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
        $bytes = $limit !== '' && $limit !== '-1' ? self::bytes((string) $limit) : -1;

        return $bytes <= 0 ? null : max(0, $bytes - memory_get_usage(true));
    }

    /** php.ini shorthand such as "256M" in bytes. ini_parse_quantity() needs PHP 8.2; the engine runs on 8.1. */
    private static function bytes(string $quantity): int
    {
        return (int) $quantity * match (strtolower(substr(trim($quantity), -1))) {
            'g' => 1 << 30,
            'm' => 1 << 20,
            'k' => 1 << 10,
            default => 1,
        };
    }

    /**
     * Scan a plugin from start to finish.
     *
     * @return array{
     *     files: list<string>,
     *     findings: list<Finding>,
     *     errors: list<array{file: string, message: string, code: ErrorCode::*}>,
     *     settings: list<array{key: string, file: string, line: int}>,
     *     cleanup: array{has_uninstall_php: bool, has_uninstall_hook: bool, conditional: bool, condition_option: string|null, condition_default: bool|string|null}
     * }
     */
    public function scan(string $root): array
    {
        $state = $this->start($root);
        $this->advance($state);

        return $this->finish($state);
    }

    /** List a plugin's files, ready for {@see advance()}. */
    public function start(string $root): ScanState
    {
        $unreadable = [];
        $state = new ScanState($root, $this->walker->walk($root, $unreadable));
        foreach ($unreadable as $directory) {
            $state->errors[] = ['file' => $this->relativePath($root, $directory), 'message' => 'unreadable directory', 'code' => ErrorCode::IO];
        }

        return $state;
    }

    /**
     * Read files until the scan has seen them all, or until the deadline. At
     * least one file is read whatever the deadline, so a scan always moves.
     *
     * @param float|null $deadline as microtime(true) counts; null to go to the end
     * @return bool whether every file has been read
     */
    public function advance(ScanState $state, ?float $deadline = null): bool
    {
        $budget = $this->cacheBudget ?? self::defaultCacheBudget();
        $resolver = null;
        $this->turnPhase($state);

        while ($state->phase !== ScanState::DONE) {
            if ($state->phase === ScanState::COLLECT) {
                $this->collect($state, $state->files[$state->position], $budget);
            } else {
                $resolver ??= new ExpressionResolver($state->symbols);
                $this->detect($state, $state->position, $resolver);
            }

            $state->position++;
            $this->turnPhase($state);

            if ($deadline !== null && microtime(true) >= $deadline) {
                // The caller is about to store the scan, which needs memory of
                // its own; the trees are not part of what is stored.
                $state->trees = [];
                $state->cachedBytes = 0;
                break;
            }
        }

        return $state->phase === ScanState::DONE;
    }

    /**
     * Pass over the next file and record that it was not read. For a caller
     * whose last attempt at this file ended the whole process — out of memory
     * or time, which no exception handler sees.
     */
    public function skip(ScanState $state): void
    {
        $file = match ($state->phase) {
            ScanState::COLLECT => $this->relativePath($state->root, $state->files[$state->position] ?? $state->root),
            ScanState::DETECT => $state->parsed[$state->position]['file'] ?? null,
            ScanState::DONE => null,
        };
        if ($file === null) {
            return;
        }

        $state->errors[] = ['file' => $file, 'message' => 'reading it used up the memory or time allowed — skipped', 'code' => ErrorCode::SIZE];
        $state->position++;
        $this->turnPhase($state);
    }

    /** Move on to the next pass once this one has read its last file. */
    private function turnPhase(ScanState $state): void
    {
        if ($state->phase === ScanState::COLLECT && $state->position >= count($state->files)) {
            $state->symbols->reconcileInheritedProperties();
            $state->callSites->useHierarchy($state->symbols);
            $state->phase = ScanState::DETECT;
            $state->position = 0;
        }

        if ($state->phase === ScanState::DETECT && $state->position >= count($state->parsed)) {
            $state->phase = ScanState::DONE;
        }
    }

    /**
     * Pass 1 — parse, resolve names, collect symbols.
     *
     * Syntax trees are kept for pass 2 only up to AST_CACHE_BYTES of source.
     * Holding them all costs hundreds of megabytes on a large plugin — enough
     * to exceed PHP's default memory limit and end a batch run on the first
     * big plugin it meets — so past the budget pass 2 re-reads the file.
     */
    private function collect(ScanState $state, string $file, int $budget): void
    {
        $relative = $this->relativePath($state->root, $file);
        $errorsBefore = count($state->errors);
        $ast = $this->parse($file, $relative, $state->errors, $state);

        if ($ast === null) {
            return;
        }

        try {
            $collector = new NodeTraverser();
            $collector->addVisitor(new SymbolCollector($state->symbols, $relative, $state->callSites));
            $collector->traverse($ast);
        } catch (\Throwable $e) {
            $state->errors[] = ['file' => $relative, 'message' => $e->getMessage(), 'code' => ErrorCode::INTERNAL];

            return;
        }

        $size = (int) @filesize($file);
        if ($state->cachedBytes + $size <= $budget) {
            $state->cachedBytes += $size;
            $state->trees[count($state->parsed)] = $ast;
        }

        $state->parsed[] = ['path' => $file, 'file' => $relative, 'broken' => count($state->errors) > $errorsBefore];
    }

    /** Pass 2 — detect creates and cleanup removals in one traversal per file. */
    private function detect(ScanState $state, int $index, ExpressionResolver $resolver): void
    {
        $entry = $state->parsed[$index];

        // A file with a syntax error fatals the moment WordPress loads it,
        // so none of its cleanup ever runs. What it creates is still
        // reported; what it removes is never credited.
        $creditsCleanup = !$entry['broken'];

        if ($creditsCleanup && CleanupDiffer::isUninstallFile($entry['file'])) {
            $state->hasUninstallPhp = true;
        }

        // Held from pass 1 when it fit the budget, else re-read. Any problem
        // was recorded then, so it is not recorded twice here. The tree is
        // released as soon as this file is done.
        $rereadErrors = [];
        $ast = $state->trees[$index] ?? $this->parse($entry['path'], $entry['file'], $rereadErrors, $state);
        unset($state->trees[$index]);
        if ($ast === null) {
            // It parsed in pass 1 and cannot be read now: memory ran short or
            // the file changed. What it writes is missing, so say so.
            array_push($state->errors, ...$rereadErrors);

            return;
        }

        // One tracker for every detector: the scope is worked out once per
        // node, and the pipeline walks the tree once for all of them.
        $scope = new ScopeTracker($entry['file'], $resolver);
        $detectors = [
            new OptionVisitor($entry['file'], $resolver, $state->callSites, $scope),
            new TableVisitor($entry['file'], $resolver, $state->callSites, $scope),
            new CronVisitor($entry['file'], $resolver, $state->callSites, $scope),
            new TransientVisitor($entry['file'], $resolver, $state->callSites, $scope),
            new MetaVisitor($entry['file'], $resolver, $state->callSites, $scope),
            new StructureVisitor($entry['file'], $resolver, $state->callSites, $scope),
            new RewriteVisitor($entry['file'], $resolver, $state->callSites, $scope),
            new FilesystemVisitor($entry['file'], $resolver, $state->callSites, $scope),
            new DropinVisitor($entry['file'], $resolver, $state->callSites, $scope),
            new ScheduleVisitor($entry['file'], $resolver, $state->callSites, $scope),
            new WidgetVisitor($entry['file'], $resolver, $state->symbols, $state->callSites, $scope),
            $settings = new SettingVisitor($entry['file'], $resolver, $state->callSites, $scope),
        ];
        $cleanup = $creditsCleanup ? new CleanupVisitor($entry['file'], $resolver, $state->callSites, $scope) : null;

        try {
            $traverser = new NodeTraverser();
            $traverser->addVisitor(new DetectionPipeline($scope, $cleanup !== null ? [...$detectors, $cleanup] : $detectors));
            $traverser->traverse($ast);
        } catch (\Throwable $e) {
            // M14 — a visitor bug or unexpected node must never abort the scan.
            $state->errors[] = ['file' => $entry['file'], 'message' => $e->getMessage(), 'code' => ErrorCode::INTERNAL];

            return;
        }

        foreach ($detectors as $detector) {
            foreach ($detector->findings() as $finding) {
                // A write keyed on a wrapper's parameter is replaced by the
                // keys its callers actually pass (§0.7). Everything else
                // comes through untouched.
                foreach (WrapperExpander::expand($finding, $detector->expansionsAt($finding->line)) as $expanded) {
                    $state->findings[] = $expanded;
                }
            }
        }
        array_push($state->settings, ...$settings->settings());
        if ($cleanup === null) {
            return;
        }

        array_push($state->removals, ...$cleanup->removals());
        array_push($state->callbacks, ...$cleanup->uninstallCallbacks());
        array_push($state->deactivationCallbacks, ...$cleanup->deactivationCallbacks());
        array_push($state->calls, ...$cleanup->calls());
        array_push($state->guards, ...$cleanup->guards());
        array_push($state->blankets, ...$cleanup->blanketRemovals());
        array_push($state->requires, ...$cleanup->requires());
    }

    /**
     * Set what the plugin creates against what it removes, once every file has
     * been read.
     *
     * @return array{
     *     files: list<string>,
     *     findings: list<Finding>,
     *     errors: list<array{file: string, message: string, code: ErrorCode::*}>,
     *     settings: list<array{key: string, file: string, line: int}>,
     *     cleanup: array{has_uninstall_php: bool, has_uninstall_hook: bool, conditional: bool, condition_option: string|null, condition_default: bool|string|null}
     * }
     */
    public function finish(ScanState $state): array
    {
        if ($state->phase !== ScanState::DONE) {
            throw new \LogicException('A scan can only be finished once every file has been read.');
        }

        // Top-level code in a file uninstall.php requires runs on uninstall too,
        // so its removals credit cleanup the same way uninstall.php's own do.
        $uninstallFiles = CleanupDiffer::reachableUninstallFiles($state->requires);

        $scopedFunctions = CleanupDiffer::scopedFunctions($state->callbacks, $state->calls, $uninstallFiles);
        $deactivationFunctions = CleanupDiffer::reachableFunctions($state->deactivationCallbacks, $state->calls);

        $findings = CleanupDiffer::apply($state->findings, $state->removals, $scopedFunctions, $state->blankets, $uninstallFiles, $deactivationFunctions);
        $condition = CleanupDiffer::condition($state->guards, $scopedFunctions, $state->removals, $uninstallFiles);

        return [
            'files' => $state->files,
            'findings' => $findings,
            'errors' => $state->errors,
            'settings' => $state->settings,
            'cleanup' => [
                'has_uninstall_php' => $state->hasUninstallPhp,
                'has_uninstall_hook' => $state->callbacks !== [],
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
    private function parse(string $path, string $relative, array &$errors, ScanState $state): ?array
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

        // Tokens and nodes cost far more than the source they come from — over
        // 400 times for a file that is one huge array literal, like TCPDF's font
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
        $cost = 0;
        if ($size !== false && $headroom !== null && $size * self::MAX_PARSE_COST > $headroom) {
            $cost = self::countTokens($path) * self::TOKEN_COST;
            if ($cost > $headroom && $state->trees !== []) {
                // Trees kept to save a second parse can be parsed again; a
                // skipped file is lost.
                $state->trees = [];
                $state->cachedBytes = 0;
                gc_mem_caches();
                $headroom = self::memoryHeadroom();
            }
        }
        if ($headroom !== null && $cost > $headroom) {
            $errors[] = [
                'file' => $relative,
                'message' => sprintf(
                    'file is %d bytes and would need about %d MB to parse, more than the %d MB memory_limit leaves free — skipped',
                    $size,
                    intdiv($cost, 1048576),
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
     * About how many tokens a file holds, without tokenizing it into memory:
     * comments and spacing dropped, every word counted as one.
     */
    private static function countTokens(string $path): int
    {
        $code = (string) @php_strip_whitespace($path);

        return strlen((string) preg_replace(['/\w+/', '/\s+/'], ['a', ' '], $code));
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
