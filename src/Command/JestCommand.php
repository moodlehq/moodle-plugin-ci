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
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Process\Process;

class JestCommand extends AbstractMoodleCommand
{
    use EsmTrait;
    use ExecuteTrait;

    protected function configure(): void
    {
        parent::configure();
        $this->setName('jest')->setDescription('Run Jest tests for a plugin');
    }

    protected function initialize(InputInterface $input, OutputInterface $output): void
    {
        parent::initialize($input, $output);
        $this->initializeExecute($output, $this->getHelper('process'));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->outputHeading($output, 'Jest tests for %s');
        // Discover the tests through getFiles(), so configured filters (filter/filter-jest,
        // thirdpartylibs.xml) are honored, as they are for the other test commands.
        $tests = $this->plugin->getFiles(
            Finder::create()
                ->path('/^js\/esm\/tests\//')
                ->name('/\.test\.tsx?$/')
                ->sortByName()
        );
        if (!$tests) {
            return $this->outputSkip($output, 'No ESM Jest tests to run, free pass!');
        }

        $this->requireEsmTools(['jest.config.js', 'node_modules/.bin/jest']);
        $this->verifyEsmComponent();
        if (!$this->generateEsmAliases()) {
            return 1;
        }

        $result = 0;
        foreach (array_chunk($tests, 64) as $batch) {
            $cmd     = array_merge(['npx', '--no-install', 'jest', '--runTestsByPath'], $batch);
            $process = $this->execute->passThroughProcess(new Process(
                $cmd,
                $this->moodle->directory,
                ['PWD' => $this->moodle->directory],
                null,
                null
            ));
            if (!$process->isSuccessful()) {
                $result = 1;
            }
        }

        return $result;
    }
}
