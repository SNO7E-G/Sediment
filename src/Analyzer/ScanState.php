<?php

declare(strict_types=1);

namespace Sediment\Analyzer;

use PhpParser\Node;

/**
 * How far one scan has got, and everything it has learned so far.
 *
 * {@see Scanner} advances it one file at a time and can stop after any of
 * them. Between two files it holds only strings, numbers and small value
 * objects, so it can be serialized, stored, and picked up by another request:
 * that is what lets the analyzer read a large plugin on a host that allows
 * thirty seconds at a time. The syntax trees kept to save a second parse are
 * left out; a resumed scan reads those files again and finds the same things.
 */
final class ScanState
{
    /** Pass 1: every file is parsed and its symbols collected. */
    public const COLLECT = 'collect';

    /** Pass 2: every parsed file is read for writes and removals. */
    public const DETECT = 'detect';

    public const DONE = 'done';

    /** @var self::COLLECT|self::DETECT|self::DONE */
    public string $phase = self::COLLECT;

    /** Index of the next file: into $files while collecting, into $parsed while detecting. */
    public int $position = 0;

    /** @var list<array{path: string, file: string, broken: bool}> files with a syntax tree, broken = only partly parsed */
    public array $parsed = [];

    public SymbolTable $symbols;

    public CallSites $callSites;

    /** @var list<array{file: string, message: string, code: ErrorCode::*}> */
    public array $errors = [];

    /** @var list<Finding> */
    public array $findings = [];

    /** @var list<array{type: string, key: string, via: string, function: string|null, file: string}> */
    public array $removals = [];

    /** @var list<string> */
    public array $callbacks = [];

    /** @var list<string> */
    public array $deactivationCallbacks = [];

    /** @var list<array{from: string|null, file: string, to: string}> */
    public array $calls = [];

    /** @var list<array{option: string|null, default: bool|string|null, function: string|null, file: string, exits: bool, removes: bool, calls: list<string>}> */
    public array $guards = [];

    /** @var list<array{type: string, function: string|null, file: string}> */
    public array $blankets = [];

    /** @var list<array{from: string, to: string}> */
    public array $requires = [];

    /** @var list<array{key: string, file: string, line: int}> option names registered as settings, which is not the same as written */
    public array $settings = [];

    public bool $hasUninstallPhp = false;

    /** @var array<int, Node[]> syntax trees held from pass 1, by index into $parsed; never stored */
    public array $trees = [];

    /** Bytes of source behind $trees. */
    public int $cachedBytes = 0;

    /** @param list<string> $files absolute paths, in scan order */
    public function __construct(
        public readonly string $root,
        public readonly array $files,
    ) {
        $this->symbols = new SymbolTable();
        $this->callSites = new CallSites();
    }

    /** Files read so far over both passes, out of {@see total()}. */
    public function progress(): int
    {
        return match ($this->phase) {
            self::COLLECT => $this->position,
            self::DETECT => count($this->files) + $this->position,
            self::DONE => $this->total(),
        };
    }

    /** Every file is read twice; one that could not be parsed, only once. */
    public function total(): int
    {
        return count($this->files) + ($this->phase === self::COLLECT ? count($this->files) : count($this->parsed));
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        return [
            'root' => $this->root,
            'files' => $this->files,
            'phase' => $this->phase,
            'position' => $this->position,
            'parsed' => $this->parsed,
            'symbols' => $this->symbols,
            'callSites' => $this->callSites,
            'errors' => $this->errors,
            'findings' => $this->findings,
            'removals' => $this->removals,
            'callbacks' => $this->callbacks,
            'deactivationCallbacks' => $this->deactivationCallbacks,
            'calls' => $this->calls,
            'guards' => $this->guards,
            'blankets' => $this->blankets,
            'requires' => $this->requires,
            'settings' => $this->settings,
            'hasUninstallPhp' => $this->hasUninstallPhp,
        ];
    }

    /** @param array<string, mixed> $state */
    public function __unserialize(array $state): void
    {
        foreach ($state as $name => $value) {
            $this->{$name} = $value;
        }
    }
}
