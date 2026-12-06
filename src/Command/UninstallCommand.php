<?php

declare(strict_types=1);

namespace Sediment\Command;

use Sediment\Analyzer\Scanner;
use Sediment\Generator\UninstallGenerator;
use Sediment\Source\PluginTarget;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `sediment uninstall <path>` — print a generated uninstall.php to stdout, so it
 * can be redirected straight to a file:
 *
 *     sediment uninstall ./my-plugin > uninstall.php
 *
 * Only stdout carries the PHP; any notice goes to stderr, keeping the redirect
 * clean.
 */
#[AsCommand(
    name: 'uninstall',
    description: 'Generate an uninstall.php covering what a plugin leaves behind.',
)]
final class UninstallCommand extends Command
{
    protected function configure(): void
    {
        $this->addArgument('path', InputArgument::REQUIRED, 'The plugin to generate an uninstall.php for: a directory, a .zip, or slug@version');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $path = (string) $input->getArgument('path');
        $stderr = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;

        try {
            $target = PluginTarget::open($path);
        } catch (\Throwable $e) {
            $stderr->writeln('<error>' . OutputFormatter::escape($e->getMessage()) . '</error>');

            return Command::FAILURE;
        }

        $result = (new Scanner())->scan($target->path);
        $code = (new UninstallGenerator())->generate($result['findings'], $target->name());

        $output->write($code, false, OutputInterface::OUTPUT_RAW);

        return Command::SUCCESS;
    }

}
