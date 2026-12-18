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

use MoodlePluginCI\Command\TypeScriptCommand;
use MoodlePluginCI\Tests\Fake\Bridge\DummyMoodle;
use MoodlePluginCI\Tests\Fake\Bridge\DummyMoodlePlugin;
use MoodlePluginCI\Tests\MoodleTestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class TypeScriptCommandTest extends MoodleTestCase
{
    private function tools(): void
    {
        foreach ([
            'Gruntfile.js', '.grunt/components.js', '.grunt/tasks/jsconfig.js',
            'node_modules/.bin/grunt', 'node_modules/.bin/tsc', 'tsconfig.json',
        ] as $path) {
            $this->fs->dumpFile($this->moodleDir . '/' . $path, '');
        }
    }

    private function runCommand(Command $command, EsmTestExecute $execute, array $options = []): CommandTester
    {
        $command->moodle  = new DummyMoodle($this->moodleDir);
        $command->plugin  = new DummyMoodlePlugin($this->pluginDir);
        $command->execute = $execute;

        $application = new Application();
        $application->add($command);
        $tester = new CommandTester($command);
        $tester->execute(array_merge(['plugin' => $this->pluginDir], $options));

        return $tester;
    }

    public function testSkipsWithoutTypeScriptSources(): void
    {
        $this->fs->remove($this->pluginDir . '/js/esm/src');
        $execute = new EsmTestExecute();
        $tester  = $this->runCommand(new TypeScriptCommand(), $execute);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringContainsString('free pass', $tester->getDisplay());
        $this->assertCount(0, $execute->processes);
    }

    public function testRunsAfterAliasesAndPropagatesFailure(): void
    {
        $this->tools();
        $execute         = new EsmTestExecute();
        $execute->failAt = 3;
        $tester          = $this->runCommand(new TypeScriptCommand(), $execute);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertCount(3, $execute->processes);
        $this->assertStringContainsString("'grunt' 'jsconfig'", $execute->processes[1]->getCommandLine());
        $this->assertStringContainsString("'tsc' '--noEmit'", $execute->processes[2]->getCommandLine());
        $this->assertSame($this->moodleDir, $execute->processes[2]->getWorkingDirectory());
    }

    public function testUsesWrapperConfigScopedToThePlugin(): void
    {
        $this->tools();
        $execute = new EsmTestExecute();
        $tester  = $this->runCommand(new TypeScriptCommand(), $execute);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertCount(3, $execute->processes);
        $tsc = $execute->processes[2];
        $this->assertSame($this->moodleDir, $tsc->getWorkingDirectory());
        $this->assertStringContainsString("'tsc' '--noEmit' '-p'", $tsc->getCommandLine());

        $wrapper = json_decode($execute->wrapperJson, true);
        $this->assertSame(realpath($this->moodleDir) . '/tsconfig.json', $wrapper['extends']);
        $this->assertSame([realpath($this->pluginDir) . '/js/esm/src/**/*'], $wrapper['include']);
        $this->assertSame([], $wrapper['references']);
    }

    public function testFailsOnErrorsInsideThePlugin(): void
    {
        $this->tools();
        $execute                = new EsmTestExecute();
        $execute->failAt        = 3;
        $execute->processOutput = $this->pluginDir . "/js/esm/src/example.ts(1,20): error TS2322: Type 'string' is not assignable to type 'number'.\n"
            . $this->moodleDir . "/public/lib/js/esm/src/stringUtils.ts(172,41): error TS2352: Conversion of type 'Promise<any>' may be a mistake.\n";
        $tester = $this->runCommand(new TypeScriptCommand(), $execute);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('example.ts(1,20): error TS2322', $tester->getDisplay());
        $this->assertStringNotContainsString('stringUtils.ts', $tester->getDisplay());
    }

    public function testPassesSilentlyOnErrorsOutsideThePlugin(): void
    {
        $this->tools();
        $execute                = new EsmTestExecute();
        $execute->failAt        = 3;
        $execute->processOutput = "public/lib/js/esm/src/stringUtils.ts(172,41): error TS2352: Conversion of type 'Promise<any>' may be a mistake.\n";
        $tester                 = $this->runCommand(new TypeScriptCommand(), $execute);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringNotContainsString('Warning', $tester->getDisplay());
        $this->assertStringNotContainsString('stringUtils.ts', $tester->getDisplay());
    }

    public function testShowsAllErrorsWithOption(): void
    {
        $this->tools();
        $execute                = new EsmTestExecute();
        $execute->failAt        = 3;
        $execute->processOutput = "public/lib/js/esm/src/stringUtils.ts(172,41): error TS2352: Conversion of type 'Promise<any>' may be a mistake.\n";
        $tester                 = $this->runCommand(new TypeScriptCommand(), $execute, ['--show-all-errors' => true]);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringContainsString('stringUtils.ts(172,41): error TS2352', $tester->getDisplay());
        $this->assertStringContainsString('Warning: 1 type error(s) outside', $tester->getDisplay());
    }

    public function testShowsAllErrorsAlongsidePluginErrors(): void
    {
        $this->tools();
        $execute                = new EsmTestExecute();
        $execute->failAt        = 3;
        $execute->processOutput = $this->pluginDir . "/js/esm/src/example.ts(1,20): error TS2322: Type 'string' is not assignable to type 'number'.\n"
            . "public/lib/js/esm/src/stringUtils.ts(172,41): error TS2352: Conversion of type 'Promise<any>' may be a mistake.\n";
        $tester                 = $this->runCommand(new TypeScriptCommand(), $execute, ['--show-all-errors' => true]);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('example.ts(1,20): error TS2322', $tester->getDisplay());
        $this->assertStringContainsString('stringUtils.ts(172,41): error TS2352', $tester->getDisplay());
    }

    public function testFailsWhenTscFailsWithoutTypeErrors(): void
    {
        $this->tools();
        $execute                = new EsmTestExecute();
        $execute->failAt        = 3;
        $execute->processOutput = 'Fatal error: Node version not satisfied.';
        $tester                 = $this->runCommand(new TypeScriptCommand(), $execute);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('Fatal error: Node version not satisfied.', $tester->getDisplay());
    }

    public function testAliasFailureStopsTypeScript(): void
    {
        $this->tools();
        $execute         = new EsmTestExecute();
        $execute->failAt = 2;
        $tester          = $this->runCommand(new TypeScriptCommand(), $execute);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertCount(2, $execute->processes);
    }

    public function testPluginOutsideMoodleIsRejected(): void
    {
        $this->tools();
        $external = $this->tempDir . '-external';
        $this->fs->mkdir($external . '/js/esm/src');
        $this->fs->touch($external . '/js/esm/src/test.ts');
        try {
            $command          = new TypeScriptCommand();
            $command->moodle  = new DummyMoodle($this->moodleDir);
            $command->plugin  = new DummyMoodlePlugin($external);
            $command->execute = new EsmTestExecute();
            $application      = new Application();
            $application->add($command);
            (new CommandTester($command))->execute(['plugin' => $external]);
            $this->fail('A plugin outside Moodle should fail');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('must be installed inside', $exception->getMessage());
        } finally {
            $this->fs->remove($external);
        }
    }
}
