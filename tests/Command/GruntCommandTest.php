<?php

/*
 * This file is part of the Moodle Plugin CI package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 *
 * Copyright (c) 2018 Blackboard Inc. (http://www.blackboard.com)
 * License http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace MoodlePluginCI\Tests\Command;

use MoodlePluginCI\Command\GruntCommand;
use MoodlePluginCI\Model\GruntTaskModel;
use MoodlePluginCI\Process\Execute;
use MoodlePluginCI\Tests\Fake\Bridge\DummyMoodle;
use MoodlePluginCI\Tests\Fake\Bridge\DummyMoodlePlugin;
use MoodlePluginCI\Tests\Fake\Process\DummyExecute;
use MoodlePluginCI\Tests\MoodleTestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\Process;

class GruntCommandTest extends MoodleTestCase
{
    protected function executeCommand()
    {
        $command            = new GruntCommand();
        $command->moodle    = new DummyMoodle($this->moodleDir);
        $command->execute   = new DummyExecute();
        $command->backupDir = $this->tempDir . '/backup';

        $application = new Application();
        $application->add($command);

        $commandTester = new CommandTester($application->find('grunt'));
        $commandTester->execute([
            'plugin'   => $this->pluginDir,
            '--moodle' => $this->moodleDir,
            '--tasks'  => ['css'],
        ]);

        return $commandTester;
    }

    protected function newCommand()
    {
        $command            = new GruntCommand();
        $command->moodle    = new DummyMoodle($this->moodleDir);
        $command->plugin    = new DummyMoodlePlugin($this->pluginDir);
        $command->backupDir = $this->tempDir . '/backup';

        return $command;
    }

    public function testExecute(): void
    {
        $commandTester = $this->executeCommand();
        $this->assertSame(0, $commandTester->getStatusCode());
    }

    public function testGruntRunsXoForNestedSourceWithComponentRoot(): void
    {
        $this->esmTools();
        $this->fs->dumpFile($this->pluginDir . '/js/esm/src/nested/component.tsx', '');
        $this->fs->touch($this->pluginDir . '/Gruntfile.js');
        $execute = new GruntTestExecute();
        $tester  = $this->runGruntCommand($execute, [
            '--tasks'             => ['xo'],
            '--max-lint-warnings' => '0',
        ]);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertCount(2, $execute->processes);
        $process = $execute->processes[1];
        $this->assertSame($this->moodleDir, $process->getWorkingDirectory());
        $this->assertSame($this->moodleDir, $process->getEnv()['PWD']);
        $this->assertStringContainsString("'xo' '--root=local/ci'", $process->getCommandLine());
        $this->assertStringNotContainsString('max-lint-warnings', $process->getCommandLine());
    }

    public function testGruntSkipsXoWithoutEsmSources(): void
    {
        $execute = new GruntTestExecute();
        $tester  = $this->runGruntCommand($execute, ['--tasks' => ['xo']]);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringContainsString('No ESM TypeScript sources to lint, skipping XO.', $tester->getDisplay());
        $this->assertCount(0, $execute->processes);
    }

    public function testGruntWarnsAndSkipsXoWhenMoodleTaskIsMissing(): void
    {
        $this->esmTools();
        $this->fs->remove($this->moodleDir . '/.grunt/tasks/xo.js');
        $this->fs->dumpFile($this->pluginDir . '/js/esm/src/example.ts', '');
        $execute = new GruntTestExecute();
        $tester  = $this->runGruntCommand($execute, ['--tasks' => ['xo']]);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringContainsString('Warning: Moodle XO tooling is unavailable', $tester->getDisplay());
        $this->assertStringContainsString('.grunt/tasks/xo.js is missing; skipping XO.', $tester->getDisplay());
        $this->assertCount(0, $execute->processes);
    }

    public function testGruntRestoresPluginWhenRequiredGruntToolIsMissing(): void
    {
        $this->fs->dumpFile($this->pluginDir . '/js/esm/src/example.ts', 'original');
        $this->fs->mkdir($this->moodleDir . '/.grunt/tasks');
        $this->fs->touch($this->moodleDir . '/.grunt/tasks/xo.js');
        $execute = new GruntTestExecute();
        try {
            $this->runGruntCommand($execute, ['--tasks' => ['xo']]);
            $this->fail('Missing XO tooling should fail');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Moodle ESM tooling is unavailable', $exception->getMessage());
        }
        $this->assertSame('original', file_get_contents($this->pluginDir . '/js/esm/src/example.ts'));
        $this->assertDirectoryDoesNotExist($this->tempDir . '/backup');
    }

    public function testGruntPropagatesXoFailure(): void
    {
        $this->esmTools();
        $this->fs->dumpFile($this->pluginDir . '/js/esm/src/example.ts', 'original');
        $execute          = new GruntTestExecute();
        $execute->failAt  = 2;
        $tester           = $this->runGruntCommand($execute, ['--tasks' => ['xo']]);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertSame('original', file_get_contents($this->pluginDir . '/js/esm/src/example.ts'));
    }

    public function testToGruntTaskWithAMD(): void
    {
        $command = $this->newCommand();

        $task = $command->toGruntTask('amd');
        $this->assertInstanceOf(GruntTaskModel::class, $task);
        $this->assertSame('amd', $task->taskName);
        $this->assertSame('amd/build', $task->buildDirectory);
        $this->assertSame($this->pluginDir . '/amd', $task->workingDirectory);

        $this->fs->remove($this->pluginDir . '/amd');

        $this->assertNull($command->toGruntTask('amd'));
    }

    public function testToGruntTaskWithYUI(): void
    {
        $command = $this->newCommand();

        $task = $command->toGruntTask('yui');
        $this->assertInstanceOf(GruntTaskModel::class, $task);
        $this->assertSame('yui', $task->taskName);
        $this->assertSame('yui/build', $task->buildDirectory);
        $this->assertSame($this->pluginDir . '/yui/src', $task->workingDirectory);

        $task = $command->toGruntTask('shifter');
        $this->assertInstanceOf(GruntTaskModel::class, $task);
        $this->assertSame('shifter', $task->taskName);
        $this->assertSame('yui/build', $task->buildDirectory);
        $this->assertSame($this->pluginDir . '/yui/src', $task->workingDirectory);

        $this->fs->remove($this->pluginDir . '/yui');

        $this->assertNull($command->toGruntTask('yui'));
        $this->assertNull($command->toGruntTask('shifter'));
    }

    public function testToGruntTaskWithLegacyYUI(): void
    {
        $command = $this->newCommand();
        $this->fs->remove($this->pluginDir . '/yui/src');
        $this->fs->touch($this->pluginDir . '/yui/examplejs');

        $this->assertNull($command->toGruntTask('yui'));
        $this->assertNull($command->toGruntTask('shifter'));
    }

    public function testToGruntTaskWithGherkin(): void
    {
        $command = $this->newCommand();

        $task = $command->toGruntTask('gherkinlint');
        $this->assertInstanceOf(GruntTaskModel::class, $task);
        $this->assertSame('gherkinlint', $task->taskName);
        $this->assertSame('', $task->buildDirectory);
        $this->assertSame($this->moodleDir, $task->workingDirectory);

        /** @var DummyMoodle $moodle */
        $moodle         = $command->moodle;
        $moodle->branch = 30;

        $this->assertNull($command->toGruntTask('gherkinlint'));

        $moodle->branch = 33;

        $this->assertInstanceOf(GruntTaskModel::class, $command->toGruntTask('gherkinlint'), 'Should work again');

        $this->fs->remove($this->pluginDir . '/tests/behat');

        $this->assertNull($command->toGruntTask('gherkinlint'));
    }

    public function testToGruntTaskWithStylesCss(): void
    {
        $command = $this->newCommand();

        $task = $command->toGruntTask('stylelint');
        $this->assertInstanceOf(GruntTaskModel::class, $task);
        $this->assertSame('stylelint', $task->taskName);
        $this->assertSame('', $task->buildDirectory);
        $this->assertSame($this->pluginDir, $task->workingDirectory);

        $task = $command->toGruntTask('stylelint:css');
        $this->assertInstanceOf(GruntTaskModel::class, $task);
        $this->assertSame('stylelint:css', $task->taskName);
        $this->assertSame('', $task->buildDirectory);
        $this->assertSame($this->pluginDir, $task->workingDirectory);

        $this->fs->remove($this->pluginDir . '/styles.css');

        $this->assertNull($command->toGruntTask('stylelint'));
        $this->assertNull($command->toGruntTask('stylelint:css'));
    }

    public function testToGruntTaskWithStylesScss(): void
    {
        $command = $this->newCommand();
        $this->fs->mkdir($this->pluginDir . '/scss');
        $this->fs->rename($this->pluginDir . '/styles.css', $this->pluginDir . '/scss/styles.scss');

        $task = $command->toGruntTask('stylelint');
        $this->assertInstanceOf(GruntTaskModel::class, $task);
        $this->assertSame('stylelint', $task->taskName);
        $this->assertSame('', $task->buildDirectory);
        $this->assertSame($this->pluginDir, $task->workingDirectory);

        $task = $command->toGruntTask('stylelint:scss');
        $this->assertInstanceOf(GruntTaskModel::class, $task);
        $this->assertSame('stylelint:scss', $task->taskName);
        $this->assertSame('', $task->buildDirectory);
        $this->assertSame($this->pluginDir, $task->workingDirectory);

        $this->fs->remove($this->pluginDir . '/scss');

        $this->assertNull($command->toGruntTask('stylelint'));
        $this->assertNull($command->toGruntTask('stylelint:scss'));
    }

    public function testToGruntTaskDefaultTask(): void
    {
        $command = $this->newCommand();

        $task = $command->toGruntTask('foo');
        $this->assertInstanceOf(GruntTaskModel::class, $task);
        $this->assertSame('foo', $task->taskName);
        $this->assertSame('', $task->buildDirectory);
        $this->assertSame($this->moodleDir, $task->workingDirectory);

        $this->fs->touch($this->pluginDir . '/Gruntfile.js');

        $task = $command->toGruntTask('foo');
        $this->assertInstanceOf(GruntTaskModel::class, $task);
        $this->assertSame('foo', $task->taskName);
        $this->assertSame('', $task->buildDirectory);
        $this->assertSame($this->pluginDir, $task->workingDirectory);
    }

    public function testToGruntTaskWithXo(): void
    {
        $command = $this->newCommand();

        $this->assertNull($command->toGruntTask('xo'));

        $this->fs->dumpFile($this->pluginDir . '/js/esm/src/example.ts', '');

        $task = $command->toGruntTask('xo');
        $this->assertInstanceOf(GruntTaskModel::class, $task);
        $this->assertSame('xo', $task->taskName);
        $this->assertSame('', $task->buildDirectory);
        $this->assertSame($this->moodleDir, $task->workingDirectory);

        $this->fs->remove($this->pluginDir . '/js');
        $this->assertNull($command->toGruntTask('xo'));
    }

    public function testValidatePluginFiles(): void
    {
        $command = $this->newCommand();
        $command->backupPlugin();

        $emptyOutput = new BufferedOutput();

        $this->assertSame(0, $command->validatePluginFiles($emptyOutput));
        $this->assertSame('', $emptyOutput->fetch());

        $this->fs->dumpFile($this->pluginDir . '/styles.css', 'changed');

        $output = new BufferedOutput();
        $this->assertSame(1, $command->validatePluginFiles($output));
        $this->assertSame("File is stale and needs to be rebuilt: styles.css\n", $output->fetch());

        $command->restorePlugin();
        $this->assertSame(0, $command->validatePluginFiles($emptyOutput));
        $this->assertSame('', $emptyOutput->fetch());

        $this->fs->remove($this->pluginDir . '/amd/build/keys.min.js');

        $output = new BufferedOutput();
        $this->assertSame(1, $command->validatePluginFiles($output));
        $this->assertSame("File no longer generated and likely should be deleted: amd/build/keys.min.js\n", $output->fetch());

        $command->restorePlugin();
        $this->assertSame(0, $command->validatePluginFiles($emptyOutput));
        $this->assertSame('', $emptyOutput->fetch());

        $this->fs->touch($this->pluginDir . '/amd/build/new.min.js');

        $output = new BufferedOutput();
        $this->assertSame(1, $command->validatePluginFiles($output));
        $this->assertSame("File is newly generated and needs to be added: amd/build/new.min.js\n", $output->fetch());

        $command->restorePlugin();
        $this->assertSame(0, $command->validatePluginFiles($emptyOutput));
        $this->assertSame('', $emptyOutput->fetch());

        $this->fs->remove($this->pluginDir . '/amd/build/keys.min.js.map');

        $output = new BufferedOutput();
        $this->assertSame(1, $command->validatePluginFiles($output));
        $this->assertSame("File no longer generated and likely should be deleted: amd/build/keys.min.js.map\n", $output->fetch());

        $command->restorePlugin();
        $this->assertSame(0, $command->validatePluginFiles($emptyOutput));
        $this->assertSame('', $emptyOutput->fetch());

        $this->fs->touch($this->pluginDir . '/amd/build/new.min.js.map');

        $output = new BufferedOutput();
        $this->assertSame(1, $command->validatePluginFiles($output));
        $this->assertSame("File is newly generated and needs to be added: amd/build/new.min.js.map\n", $output->fetch());
    }

    public function testRestorePluginWithReadOnlyFiles(): void
    {
        $file = $this->pluginDir . '/.git/objects/ab/cdef';
        $this->fs->dumpFile($file, 'original');
        chmod($file, 0444);

        $command = $this->newCommand();
        $command->backupPlugin();

        $this->assertFileExists($command->backupDir . '/.git/objects/ab/cdef');

        $command->restorePlugin();

        $this->assertSame('original', file_get_contents($file));
    }

    /**
     * Create the dummy ESM tooling files the XO task expects in the Moodle checkout.
     */
    private function esmTools(): void
    {
        foreach ([
            'Gruntfile.js', '.grunt/components.js', '.grunt/tasks/xo.js',
            'node_modules/.bin/grunt', 'node_modules/.bin/xo',
        ] as $path) {
            $this->fs->dumpFile($this->moodleDir . '/' . $path, '');
        }
    }

    /**
     * Run the grunt command with a test double recording every executed process.
     *
     * @param GruntTestExecute $execute The test double recording the executed processes
     * @param array            $options Extra command options
     *
     * @return CommandTester
     */
    private function runGruntCommand(GruntTestExecute $execute, array $options = []): CommandTester
    {
        $command            = new GruntCommand();
        $command->moodle    = new DummyMoodle($this->moodleDir);
        $command->plugin    = new DummyMoodlePlugin($this->pluginDir);
        $command->execute   = $execute;
        $command->backupDir = $this->tempDir . '/backup';

        $application = new Application();
        $application->add($command);
        $commandTester = new CommandTester($application->find('grunt'));
        $commandTester->execute(array_merge([
            'plugin'   => $this->pluginDir,
            '--moodle' => $this->moodleDir,
        ], $options));

        return $commandTester;
    }
}

class GruntTestExecute extends Execute
{
    /** @var Process[] */
    public array $processes = [];
    public int $failAt      = 0;

    public function passThroughProcess(Process $process): Process
    {
        $this->processes[] = $process;

        $result = \Mockery::mock(Process::class);
        $result->shouldReceive('isSuccessful')->andReturn(count($this->processes) !== $this->failAt);
        $result->shouldReceive('getOutput')->andReturn('');
        $result->shouldReceive('getErrorOutput')->andReturn('');

        return $result;
    }
}
