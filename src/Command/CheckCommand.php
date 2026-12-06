<?php

declare(strict_types=1);

namespace Sediment\Command;

use Sediment\Analyzer\Finding;
use Sediment\Analyzer\Scanner;
use Sediment\Analyzer\WordPressCore;
use Sediment\Application;
use Sediment\Manifest\Grade;
use Sediment\Manifest\Grader;
use Sediment\Source\PluginTarget;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `sediment check <path> --fail-on=<grade>` — exit non-zero when a plugin grades
 * worse than the threshold, so a plugin author can gate their own CI on the
 * database footprint the same way they gate on tests.
 *
 * `--format=github` also writes one workflow annotation per artifact left
 * behind, so the pull request shows it on the line that creates it, and
 * `--format=sarif` writes the same findings as SARIF 2.1.0 for code scanning.
 */
#[AsCommand(
    name: 'check',
    description: 'Fail (exit 1) when a plugin grades worse than a threshold.',
)]
final class CheckCommand extends Command
{
    /** Best to worst; the index is the comparison. */
    private const ORDER = ['A', 'B', 'C', 'D', 'F'];

    private const FORMATS = ['text', 'github', 'sarif'];

    protected function configure(): void
    {
        $this->addArgument('path', InputArgument::REQUIRED, 'A plugin directory, a .zip, or slug@version (slug@latest) from wordpress.org');
        $this->addOption('fail-on', null, InputOption::VALUE_REQUIRED, 'Worst grade that still passes (A, B, C, D or F)', 'D');
        $this->addOption('min-coverage', null, InputOption::VALUE_REQUIRED, 'Also fail when fewer than this percentage of write calls resolve to a key (0-100)');
        $this->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format: text, github (workflow annotations) or sarif', 'text');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $errors = $io->getErrorStyle();
        $path = (string) $input->getArgument('path');
        $threshold = strtoupper(self::stringOption($input, 'fail-on'));
        $format = strtolower(self::stringOption($input, 'format'));

        if (!in_array($threshold, self::ORDER, true)) {
            $errors->error(sprintf('Invalid --fail-on value "%s". Use one of: %s.', $threshold, implode(', ', self::ORDER)));

            return Command::INVALID;
        }

        if (!in_array($format, self::FORMATS, true)) {
            $errors->error(sprintf('Invalid --format value "%s". Use one of: %s.', $format, implode(', ', self::FORMATS)));

            return Command::INVALID;
        }

        $minCoverage = $input->getOption('min-coverage');
        if ($minCoverage !== null && (!is_string($minCoverage) || !is_numeric($minCoverage) || $minCoverage < 0 || $minCoverage > 100)) {
            $errors->error(sprintf('Invalid --min-coverage value "%s". Use a percentage from 0 to 100.', is_string($minCoverage) ? $minCoverage : '?'));

            return Command::INVALID;
        }

        // A path that is not there is a broken invocation, not a plugin that
        // failed the gate, so CI can tell the two apart (exit 2, not 1).
        try {
            $target = PluginTarget::open($path);
        } catch (\Throwable $e) {
            $errors->error($e->getMessage());

            return Command::INVALID;
        }
        $path = $target->path;

        $result = (new Scanner())->scan($path);
        $grade = (new Grader())->grade($result['findings'], $result['cleanup']);

        // SARIF is a document: stdout carries it and nothing else, so the
        // verdict a person reads goes to stderr.
        $verdict = $format === 'sarif' ? $errors : $io;
        if ($format !== 'text') {
            $leftovers = self::leftovers($result['findings']);
            $prefix = self::pathPrefix($path);
            $output->write(
                $format === 'github' ? self::githubAnnotations($leftovers, $prefix) : self::sarif($leftovers, $prefix, $grade),
                false,
                OutputInterface::OUTPUT_RAW,
            );
        }

        // A grade only covers the writes Sediment could name. A plugin whose
        // keys are all built at runtime has nothing confident to grade and
        // comes out A — so a gate that cares can demand coverage too.
        if ($minCoverage !== null) {
            $total = count($result['findings']);
            $resolved = count(array_filter($result['findings'], static fn ($f): bool => $f->isConfident()));
            $rate = $total > 0 ? $resolved / $total * 100 : 100.0;

            if ($rate < (float) $minCoverage) {
                $message = sprintf('Only %.1f%% of write calls resolved (%d of %d), below --min-coverage=%s.', $rate, $resolved, $total, (string) $minCoverage);
                $format === 'github' ? $output->writeln('::error title=Sediment coverage::' . self::escapeData($message), OutputInterface::OUTPUT_RAW) : $verdict->error($message);

                return Command::FAILURE;
            }
        }

        $worseThanThreshold = array_search($grade->letter, self::ORDER, true) > array_search($threshold, self::ORDER, true);

        if ($worseThanThreshold) {
            $message = sprintf('%s (%d/100) is worse than the --fail-on=%s threshold.', $grade->letter, $grade->score, $threshold);
            if ($format === 'github') {
                $output->writeln('::error title=Sediment grade::' . self::escapeData($message . ' ' . $grade->summary), OutputInterface::OUTPUT_RAW);
            } else {
                $verdict->error($message);
                $verdict->writeln(' ' . $grade->summary);
            }

            return Command::FAILURE;
        }

        $message = sprintf('%s (%d/100) meets the --fail-on=%s threshold.', $grade->letter, $grade->score, $threshold);
        $format === 'github' ? $output->writeln('::notice title=Sediment grade::' . self::escapeData($message), OutputInterface::OUTPUT_RAW) : $verdict->success($message);

        return Command::SUCCESS;
    }

    /**
     * One entry per artifact the plugin leaves behind — confidently attributed,
     * not WordPress core, not cleaned — at the first place the source creates it.
     *
     * @param list<Finding> $findings
     * @return list<Finding>
     */
    private static function leftovers(array $findings): array
    {
        $first = [];
        $cleaned = [];
        foreach ($findings as $finding) {
            if ($finding->key === null || !$finding->isConfident() || WordPressCore::isCore($finding)) {
                continue;
            }

            $id = $finding->type . ':' . $finding->key;
            // Like the grade: cleaned only when every write of it is cleaned.
            $cleaned[$id] = ($cleaned[$id] ?? true) && $finding->cleaned === true;
            $current = $first[$id] ?? null;
            if ($current === null || [$finding->file, $finding->line] < [$current->file, $current->line]) {
                $first[$id] = $finding;
            }
        }

        ksort($first);

        return array_values(array_filter($first, static fn (Finding $f): bool => !$cleaned[$f->type . ':' . $f->key]));
    }

    private static function message(Finding $finding): string
    {
        return sprintf(
            '%s "%s" is created here but not removed when the plugin is uninstalled.',
            ucfirst(str_replace('_', ' ', $finding->type)),
            (string) $finding->key,
        );
    }

    /**
     * Findings carry plugin-relative paths; annotations need repository-relative
     * ones, so the path `check` was given is put back in front.
     */
    private static function pathPrefix(string $path): string
    {
        $path = trim(str_replace('\\', '/', $path), '/');
        if (is_file($path)) {
            $path = dirname($path);
        }

        return $path === '' || $path === '.' ? '' : preg_replace('#^\./#', '', $path) . '/';
    }

    /**
     * @param list<Finding> $leftovers
     */
    private static function githubAnnotations(array $leftovers, string $prefix): string
    {
        $lines = '';
        foreach ($leftovers as $finding) {
            $lines .= sprintf(
                "::warning file=%s,line=%d,title=%s::%s\n",
                self::escapeProperty($prefix . $finding->file),
                $finding->line,
                self::escapeProperty('Sediment: ' . str_replace('_', ' ', $finding->type) . ' left behind'),
                self::escapeData(self::message($finding)),
            );
        }

        return $lines;
    }

    /**
     * @param list<Finding> $leftovers
     */
    private static function sarif(array $leftovers, string $prefix, Grade $grade): string
    {
        $types = array_values(array_unique(array_map(static fn (Finding $f): string => $f->type, $leftovers)));
        sort($types);

        $rules = array_map(static fn (string $type): array => [
            'id' => 'leftover-' . $type,
            'shortDescription' => ['text' => ucfirst(str_replace('_', ' ', $type)) . ' left behind on uninstall'],
            'helpUri' => 'https://github.com/SNO7E-G/Sediment/blob/main/docs/grading.md',
        ], $types);

        $results = array_map(static fn (Finding $f): array => [
            'ruleId' => 'leftover-' . $f->type,
            'level' => 'warning',
            'message' => ['text' => self::message($f)],
            'locations' => [[
                'physicalLocation' => [
                    'artifactLocation' => ['uri' => $prefix . $f->file],
                    'region' => ['startLine' => max(1, $f->line)],
                ],
            ]],
            'partialFingerprints' => ['sedimentArtifact' => $f->type . ':' . $f->key],
        ], $leftovers);

        $document = [
            '$schema' => 'https://json.schemastore.org/sarif-2.1.0.json',
            'version' => '2.1.0',
            'runs' => [[
                'tool' => ['driver' => [
                    'name' => 'Sediment',
                    'version' => Application::VERSION,
                    'informationUri' => 'https://github.com/SNO7E-G/Sediment',
                    'rules' => $rules,
                ]],
                'results' => $results,
                'properties' => ['grade' => $grade->letter, 'score' => $grade->score],
            ]],
        ];

        return json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n";
    }

    private static function stringOption(InputInterface $input, string $name): string
    {
        $value = $input->getOption($name);

        return is_string($value) ? $value : '';
    }

    /** Workflow-command message escaping. */
    private static function escapeData(string $value): string
    {
        return str_replace(['%', "\r", "\n"], ['%25', '%0D', '%0A'], $value);
    }

    /** Workflow-command property escaping: also `:` and `,`, which delimit properties. */
    private static function escapeProperty(string $value): string
    {
        return str_replace([':', ','], ['%3A', '%2C'], self::escapeData($value));
    }
}
