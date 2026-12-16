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

namespace MoodlePluginCI\Tests\Command;

use MoodlePluginCI\Command\JestCommand;
use MoodlePluginCI\Tests\Fake\Bridge\DummyMoodle;
use MoodlePluginCI\Tests\Fake\Bridge\DummyMoodlePlugin;
use MoodlePluginCI\Tests\MoodleTestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Yaml\Yaml;

class JestCommandTest extends MoodleTestCase
{
    private function tools(): void
    {
        foreach ([
            'Gruntfile.js', '.grunt/components.js', '.grunt/tasks/jsconfig.js',
            'node_modules/.bin/grunt', 'node_modules/.bin/jest',
            'jest.config.js',
        ] as $path) {
            $this->fs->dumpFile($this->moodleDir . '/' . $path, '');
        }
    }

    private function runCommand(Command $command, EsmTestExecute $execute): CommandTester
    {
        $command->moodle  = new DummyMoodle($this->moodleDir);
        $command->plugin  = new DummyMoodlePlugin($this->pluginDir);
        $command->execute = $execute;

        $application = new Application();
        $application->add($command);
        $tester = new CommandTester($command);
        $tester->execute(['plugin' => $this->pluginDir]);

        return $tester;
    }

    public function testSkipsWithoutJestTests(): void
    {
        $this->fs->remove($this->pluginDir . '/js/esm/tests');
        $execute = new EsmTestExecute();
        $tester  = $this->runCommand(new JestCommand(), $execute);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringContainsString('free pass', $tester->getDisplay());
        $this->assertCount(0, $execute->processes);
    }

    public function testRunsFixtureTestAndPropagatesFailure(): void
    {
        $this->tools();
        $test            = $this->pluginDir . '/js/esm/tests/example.test.ts';
        $execute         = new EsmTestExecute();
        $execute->failAt = 3;
        $tester          = $this->runCommand(new JestCommand(), $execute);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertCount(3, $execute->processes);
        $cmd = $execute->processes[2]->getCommandLine();
        $this->assertStringContainsString("'--runTestsByPath' '" . $test . "'", $cmd);
        $this->assertSame($this->moodleDir, $execute->processes[2]->getWorkingDirectory());
    }

    public function testHonorsConfiguredFilters(): void
    {
        $this->tools();
        $this->fs->mkdir($this->pluginDir . '/js/esm/tests/excluded');
        $this->fs->dumpFile($this->pluginDir . '/js/esm/tests/excluded/skipme.test.ts', '');
        $config = ['filter' => ['notPaths' => ['js/esm/tests/excluded']]];
        $this->fs->dumpFile($this->pluginDir . '/.moodle-plugin-ci.yml', Yaml::dump($config));

        $execute         = new EsmTestExecute();
        $execute->failAt = 3;
        $tester          = $this->runCommand(new JestCommand(), $execute);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertCount(3, $execute->processes);
        $cmd  = $execute->processes[2]->getCommandLine();
        $kept = $this->pluginDir . '/js/esm/tests/example.test.ts';
        $this->assertStringContainsString("'" . $kept . "'", $cmd);
        $this->assertStringNotContainsString('skipme.test.ts', $cmd);
    }

    public function testRunsAllBatchesWhenOneFails(): void
    {
        $this->tools();
        for ($i = 0; $i < 65; ++$i) {
            $this->fs->dumpFile($this->pluginDir . '/js/esm/tests/test' . $i . '.test.ts', '');
        }
        $execute         = new EsmTestExecute();
        $execute->failAt = 3;
        $tester          = $this->runCommand(new JestCommand(), $execute);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertCount(4, $execute->processes);
        $this->assertStringContainsString('--runTestsByPath', $execute->processes[3]->getCommandLine());
    }

    public function testAliasFailureStopsJest(): void
    {
        $this->tools();
        $execute         = new EsmTestExecute();
        $execute->failAt = 2;
        $tester          = $this->runCommand(new JestCommand(), $execute);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertCount(2, $execute->processes);
    }
}
