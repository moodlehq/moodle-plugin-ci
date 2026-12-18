<?php

/*
 * This file is part of the Moodle Plugin CI package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 *
 * Copyright (c) 2026 Moodle Pty Ltd <support@moodle.com>
 * License http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace MoodlePluginCI\Command;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

class TypeScriptCommand extends AbstractMoodleCommand
{
    use EsmTrait;
    use ExecuteTrait;

    protected function configure(): void
    {
        parent::configure();
        $this->setName('typescript')
            ->setDescription('Type-check Moodle ESM sources')
            ->addOption('show-all-errors', null, InputOption::VALUE_NONE, 'Display all type errors, including those found ' .
                'outside the plugin');
    }

    protected function initialize(InputInterface $input, OutputInterface $output): void
    {
        parent::initialize($input, $output);
        $this->initializeExecute($output, $this->getHelper('process'));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->outputHeading($output, 'TypeScript check for %s');
        if (!$this->esmFiles('src', '/\.tsx?$/')) {
            return $this->outputSkip($output, 'No ESM TypeScript sources to check, free pass!');
        }

        $this->requireEsmTools(['tsconfig.json', 'node_modules/.bin/tsc']);
        $this->verifyEsmComponent();
        if (!$this->generateEsmAliases()) {
            return 1;
        }

        $moodleDir = realpath($this->moodle->directory);
        $pluginDir = realpath($this->plugin->directory);
        if ($moodleDir === false || $pluginDir === false) {
            throw new \RuntimeException('Could not resolve the Moodle or plugin directory for the TypeScript check.');
        }

        // The checkout's root tsconfig may reference composite projects (eg. a
        // jest configuration) whose includes overlap the plugin sources. A
        // plain `tsc --noEmit` at the root then stops type-checking those
        // sources (reporting TS6305 instead), so the plugin itself is never
        // checked. We therefore type-check the plugin from a temporary wrapper
        // configuration that extends the checkout root configuration, narrows
        // the program to the plugin sources, and drops the references.
        $wrapperFile = sys_get_temp_dir() . '/moodle-plugin-ci-tsconfig-' . bin2hex(random_bytes(8)) . '.json';
        $wrapper     = [
            'extends'    => $moodleDir . '/tsconfig.json',
            'include'    => [$pluginDir . '/js/esm/src/**/*'],
            'references' => [],
        ];
        file_put_contents($wrapperFile, json_encode($wrapper, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

        try {
            $process = $this->execute->capture(new Process(
                ['npx', '--no-install', 'tsc', '--noEmit', '-p', $wrapperFile],
                $moodleDir,
                ['PWD' => $moodleDir],
                null,
                null
            ));

            if ($process->isSuccessful()) {
                return 0;
            }

            // The program contains the plugin sources plus the Moodle sources
            // they import, so only report the errors that concern the plugin.
            [$pluginErrors, $otherErrors, $raw] = $this->classifyTscOutput(
                $process->getOutput() . $process->getErrorOutput(),
                $pluginDir,
                $moodleDir
            );

            if ($pluginErrors !== []) {
                foreach ($pluginErrors as $error) {
                    $output->writeln('<error>' . $error . '</error>');
                }

                $this->displayOtherErrors($input, $output, $otherErrors);

                return 1;
            }

            if ($otherErrors === []) {
                // tsc failed without reporting a type error, so the failure is
                // structural (missing tooling, bad configuration, node crash).
                $output->writeln(trim($raw));

                return 1;
            }

            // Pre-existing errors in the rest of the checkout do not fail
            // the check. They are only displayed when requested.
            $this->displayOtherErrors($input, $output, $otherErrors);

            return 0;
        } finally {
            unlink($wrapperFile);
        }
    }

    /**
     * Display the type errors found outside the plugin, when requested.
     *
     * A summary warning is displayed alongside the errors, so the caller
     * knows they do not fail the check.
     *
     * @param InputInterface  $input  The command input
     * @param OutputInterface $output The command output
     * @param string[]        $errors The error blocks found outside the plugin directory
     */
    private function displayOtherErrors(InputInterface $input, OutputInterface $output, array $errors): void
    {
        if (!$input->getOption('show-all-errors') || $errors === []) {
            return;
        }

        foreach ($errors as $error) {
            $output->writeln('<comment>' . $error . '</comment>');
        }

        $output->writeln(sprintf(
            '<comment>Warning: %d type error(s) outside %s are pre-existing in the Moodle checkout and do not fail this check.</comment>',
            count($errors),
            $this->plugin->getComponent()
        ));
    }

    /**
     * Split a tsc output into per-error blocks and classify them.
     *
     * An error block is a `path(line,col): error TS...` line plus the
     * indented explanation lines that follow it.
     *
     * @return array{0: string[], 1: string[], 2: string} The error blocks whose
     *                                                    file lies under the
     *                                                    plugin directory, the
     *                                                    error blocks found
     *                                                    elsewhere, and the
     *                                                    raw output
     */
    private function classifyTscOutput(string $output, string $pluginDir, string $moodleDir): array
    {
        $blocks = [];
        foreach (preg_split('/\R/', $output) as $line) {
            if (preg_match('/^(.+?)\(\d+,\d+\):\s*error\s+TS\d+:/', $line)) {
                $blocks[] = [$line];
            } elseif ($blocks !== []) {
                $blocks[count($blocks) - 1][] = $line;
            }
        }

        $pluginErrors = [];
        $otherErrors  = [];

        foreach ($blocks as $block) {
            preg_match('/^(.+?)\(\d+,\d+\):\s*error\s+TS\d+:/', $block[0], $match);
            $path = $match[1];
            if (strpos($path, '/') !== 0) {
                $path = $moodleDir . '/' . $path;
            }

            $block = implode("\n", array_filter($block, static function (string $line): bool {
                return trim($line) !== '';
            }));

            if (strpos($path, $pluginDir . '/') === 0) {
                $pluginErrors[] = $block;
            } else {
                $otherErrors[] = $block;
            }
        }

        return [$pluginErrors, $otherErrors, $output];
    }
}
