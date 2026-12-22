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
use MoodlePluginCI\Tests\Fake\Bridge\DummyMoodle;
use MoodlePluginCI\Tests\Fake\Bridge\DummyMoodlePlugin;
use MoodlePluginCI\Tests\Fake\Process\DummyExecute;
use MoodlePluginCI\Tests\MoodleTestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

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

    public function testGruntRunsXoForEsmSource(): void
    {
        $this->xoTools();
        $this->fs->touch($this->pluginDir . '/Gruntfile.js');
        $execute = new EsmTestExecute();
        $tester  = $this->runGruntCommand($execute, [
            '--tasks'              => ['xo'],
            '--show-lint-warnings' => true,
            '--max-lint-warnings'  => '0',
        ]);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertCount(2, $execute->processes);
        $process = $execute->processes[1];
        $this->assertSame($this->moodleDir, $process->getWorkingDirectory());
        $this->assertSame($this->moodleDir, $process->getEnv()['PWD']);
        $this->assertStringContainsString("'xo' '--root=local/ci'", $process->getCommandLine());
        $this->assertStringContainsString("'--show-lint-warnings'", $process->getCommandLine());
        $this->assertStringContainsString("'--max-lint-warnings=0'", $process->getCommandLine());
    }

    public function testGruntSkipsXoWithoutEsmSources(): void
    {
        $this->fs->remove($this->pluginDir . '/js');
        $execute = new EsmTestExecute();
        $tester  = $this->runGruntCommand($execute, ['--tasks' => ['xo']]);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringNotContainsString('No ESM TypeScript sources', $tester->getDisplay());
        $this->assertCount(0, $execute->processes);
    }

    public function testGruntSilentlySkipsXoWhenMoodleTaskIsMissing(): void
    {
        $this->xoTools();
        $this->fs->remove($this->moodleDir . '/.grunt/tasks/xo.js');
        $execute = new EsmTestExecute();
        $tester  = $this->runGruntCommand($execute, ['--tasks' => ['xo']]);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringNotContainsString('Warning:', $tester->getDisplay());
        $this->assertStringNotContainsString('skipping XO', $tester->getDisplay());
        $this->assertCount(0, $execute->processes);
    }

    public function testGruntReportsMissingXoTaskInVerboseMode(): void
    {
        $this->xoTools();
        $this->fs->remove($this->moodleDir . '/.grunt/tasks/xo.js');
        $execute = new EsmTestExecute();
        $tester  = $this->runGruntCommand(
            $execute,
            ['--tasks' => ['xo']],
            ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]
        );

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringContainsString('.grunt/tasks/xo.js is missing; skipping XO.', $tester->getDisplay());
        $this->assertCount(0, $execute->processes);
    }

    public function testGruntSilentlySkipsXoWhenRequiredToolIsMissing(): void
    {
        $this->xoTools();
        $this->fs->remove($this->moodleDir . '/node_modules/.bin/xo');
        $execute = new EsmTestExecute();
        $tester  = $this->runGruntCommand($execute, ['--tasks' => ['xo']]);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringNotContainsString('Warning:', $tester->getDisplay());
        $this->assertStringNotContainsString('skipping XO', $tester->getDisplay());
        $this->assertCount(0, $execute->processes);
        $this->assertFileExists($this->pluginDir . '/js/esm/src/example.ts');
        $this->assertDirectoryDoesNotExist($this->tempDir . '/backup');
    }

    public function testGruntPropagatesXoFailure(): void
    {
        $this->xoTools();
        $source           = $this->pluginDir . '/js/esm/src/example.ts';
        $original         = file_get_contents($source);
        $execute          = new EsmTestExecute();
        $execute->failAt  = 2;
        $tester           = $this->runGruntCommand($execute, ['--tasks' => ['xo']]);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertSame($original, file_get_contents($source));
    }

    public function testGruntEsmSkipsWithoutEsmSources(): void
    {
        $this->fs->remove($this->pluginDir . '/js');
        $execute = new EsmTestExecute();
        $tester  = $this->runGruntCommand($execute, ['--tasks' => ['esm']]);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringNotContainsString('No ESM TypeScript sources', $tester->getDisplay());
        $this->assertCount(0, $execute->processes);
    }

    public function testGruntEsmTypeChecksAndBuilds(): void
    {
        $this->esmTools();
        $execute = new EsmTestExecute();
        $tester  = $this->runGruntCommand($execute, ['--tasks' => ['esm']]);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertCount(4, $execute->processes);
        $this->assertStringContainsString("'grunt' 'jsconfig'", $execute->processes[1]->getCommandLine());
        $tsc = $execute->processes[2];
        $this->assertSame($this->moodleDir, $tsc->getWorkingDirectory());
        $this->assertStringContainsString("'tsc' '--noEmit' '-p'", $tsc->getCommandLine());
        $build = $execute->processes[3];
        $this->assertSame($this->pluginDir, $build->getWorkingDirectory());
        $this->assertSame($this->moodleDir, $build->getEnv()['PWD']);
        $this->assertStringContainsString("'grunt' 'esm' '--skip-lint'", $build->getCommandLine());
    }

    public function testGruntEsmMapsToReactOnOlderBranches(): void
    {
        $this->esmTools();
        $this->fs->remove($this->moodleDir . '/.grunt/tasks/esm.js');
        $this->fs->remove($this->moodleDir . '/.grunt/tasks/jsconfig.js');
        $this->fs->remove($this->moodleDir . '/tsconfig.json');
        $this->fs->remove($this->moodleDir . '/node_modules/.bin/tsc');
        $this->fs->dumpFile($this->moodleDir . '/.grunt/tasks/react.js', '');
        $execute = new EsmTestExecute();
        $tester  = $this->runGruntCommand($execute, ['--tasks' => ['esm']]);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertCount(2, $execute->processes);
        $this->assertStringNotContainsString('Warning:', $tester->getDisplay());
        $this->assertStringNotContainsString('skipping the type check', $tester->getDisplay());
        $this->assertStringContainsString("'grunt' 'react' '--skip-lint'", $execute->processes[1]->getCommandLine());
    }

    public function testGruntEsmSilentlySkipsBuildWithoutTooling(): void
    {
        $this->esmTools();
        $this->fs->remove($this->moodleDir . '/.grunt/tasks/esm.js');
        $execute = new EsmTestExecute();
        $tester  = $this->runGruntCommand($execute, ['--tasks' => ['esm']]);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertCount(0, $execute->processes);
        $this->assertStringNotContainsString('Warning:', $tester->getDisplay());
        $this->assertStringNotContainsString('skipping the ESM check', $tester->getDisplay());
    }

    public function testGruntEsmReportsMissingBuildTaskInVerboseMode(): void
    {
        $this->esmTools();
        $this->fs->remove($this->moodleDir . '/.grunt/tasks/esm.js');
        $execute = new EsmTestExecute();
        $tester  = $this->runGruntCommand(
            $execute,
            ['--tasks' => ['esm']],
            ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]
        );

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertCount(0, $execute->processes);
        $this->assertStringContainsString('.grunt/tasks/react.js is missing; skipping the ESM check.', $tester->getDisplay());
    }

    public function testGruntEsmSilentlySkipsBuildWhenExecutableIsMissing(): void
    {
        $this->esmTools();
        $this->fs->remove($this->moodleDir . '/node_modules/.bin/grunt');
        $execute = new EsmTestExecute();
        $tester  = $this->runGruntCommand($execute, ['--tasks' => ['esm']]);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertCount(0, $execute->processes);
        $this->assertStringNotContainsString('Warning:', $tester->getDisplay());
        $this->assertStringNotContainsString('skipping the ESM check', $tester->getDisplay());
    }

    public function testGruntEsmFailsOnStaleBuild(): void
    {
        $this->esmTools();
        $buildFile = $this->pluginDir . '/js/esm/build/example.js';
        $this->fs->dumpFile($buildFile, 'committed build');
        $execute                 = new EsmTestExecute();
        $execute->rebuildFile    = $buildFile;
        $execute->rebuildContent = 'rebuilt build';
        $tester                  = $this->runGruntCommand($execute, ['--tasks' => ['esm']]);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('File is stale and needs to be rebuilt: js/esm/build/example.js', $tester->getDisplay());
        // The checkout is left as found.
        $this->assertSame('committed build', file_get_contents($buildFile));
    }

    public function testGruntEsmFailsOnBuildOutputChanges(): void
    {
        $this->esmTools();
        $this->fs->dumpFile($this->pluginDir . '/js/esm/build/example.js', 'keep');
        $this->fs->dumpFile($this->pluginDir . '/js/esm/build/removed.js', 'to be deleted');
        $execute                    = new EsmTestExecute();
        $execute->rebuildFile       = $this->pluginDir . '/js/esm/build/added.js';
        $execute->rebuildContent    = 'new output';
        $execute->rebuildDeleteFile = $this->pluginDir . '/js/esm/build/removed.js';
        $tester                     = $this->runGruntCommand($execute, ['--tasks' => ['esm']]);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('File is newly generated and needs to be added: js/esm/build/added.js', $tester->getDisplay());
        $this->assertStringContainsString('File no longer generated and likely should be deleted: js/esm/build/removed.js', $tester->getDisplay());
    }

    public function testGruntRestoresOtherComponentsAfterEsmRebuild(): void
    {
        $this->esmTools();
        $coreBuild = $this->moodleDir . '/public/lib/js/esm/build/lib.js';
        $this->fs->dumpFile($coreBuild, 'core build');
        $execute                 = new EsmTestExecute();
        $execute->rebuildFile    = $coreBuild;
        $execute->rebuildContent = 'core rebuilt';
        $tester                  = $this->runGruntCommand($execute, ['--tasks' => ['esm']]);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertSame('core build', file_get_contents($coreBuild));
    }

    public function testGruntRestoresSwizzleManifestsAfterEsmRebuild(): void
    {
        $this->esmTools();
        $coreSwizzle = $this->moodleDir . '/public/lib/js/esm/src/swizzle.json';
        $this->fs->dumpFile($coreSwizzle, '{"Lib": {}}');
        $execute                 = new EsmTestExecute();
        $execute->rebuildFile    = $coreSwizzle;
        $execute->rebuildContent = '{"Lib": {"safety": "risky/risky"}}';
        $tester                  = $this->runGruntCommand($execute, ['--tasks' => ['esm']]);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertSame('{"Lib": {}}', file_get_contents($coreSwizzle));
    }

    public function testGruntEsmUsesWrapperConfigScopedToThePlugin(): void
    {
        $this->esmTools();
        $execute = new EsmTestExecute();
        $tester  = $this->runGruntCommand($execute, ['--tasks' => ['esm']]);

        $this->assertSame(0, $tester->getStatusCode());
        $tsc = $execute->processes[2];
        $this->assertSame($this->moodleDir, $tsc->getWorkingDirectory());
        $this->assertStringContainsString("'tsc' '--noEmit' '-p'", $tsc->getCommandLine());

        $wrapper = json_decode($execute->wrapperJson, true);
        $this->assertSame(realpath($this->moodleDir) . '/tsconfig.json', $wrapper['extends']);
        $this->assertSame([realpath($this->pluginDir) . '/js/esm/src/**/*'], $wrapper['include']);
        $this->assertSame([], $wrapper['references']);
    }

    public function testGruntEsmFailsOnErrorsInsideThePlugin(): void
    {
        $this->esmTools();
        $execute                = new EsmTestExecute();
        $execute->failAt        = 3;
        $execute->processOutput = $this->pluginDir . "/js/esm/src/example.ts(1,20): error TS2322: Type 'string' is not assignable to type 'number'.\n"
            . $this->moodleDir . "/public/lib/js/esm/src/stringUtils.ts(172,41): error TS2352: Conversion of type 'Promise<any>' may be a mistake.\n";
        $tester = $this->runGruntCommand($execute, ['--tasks' => ['esm']]);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertCount(3, $execute->processes);
        $this->assertStringContainsString('example.ts(1,20): error TS2322', $tester->getDisplay());
        $this->assertStringNotContainsString('stringUtils.ts', $tester->getDisplay());
    }

    public function testGruntEsmPassesSilentlyOnErrorsOutsideThePlugin(): void
    {
        $this->esmTools();
        $execute                = new EsmTestExecute();
        $execute->failAt        = 3;
        $execute->processOutput = "public/lib/js/esm/src/stringUtils.ts(172,41): error TS2352: Conversion of type 'Promise<any>' may be a mistake.\n";
        $tester                 = $this->runGruntCommand($execute, ['--tasks' => ['esm']]);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertCount(4, $execute->processes);
        $this->assertStringContainsString("'grunt' 'esm' '--skip-lint'", $execute->processes[3]->getCommandLine());
        $this->assertStringNotContainsString('stringUtils.ts', $tester->getDisplay());
    }

    public function testGruntEsmFailsWhenTscFailsWithoutTypeErrors(): void
    {
        $this->esmTools();
        $execute                = new EsmTestExecute();
        $execute->failAt        = 3;
        $execute->processOutput = 'Fatal error: Node version not satisfied.';
        $tester                 = $this->runGruntCommand($execute, ['--tasks' => ['esm']]);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertCount(3, $execute->processes);
        $this->assertStringContainsString('Fatal error: Node version not satisfied.', $tester->getDisplay());
    }

    public function testGruntEsmAliasFailureStopsTypeCheck(): void
    {
        $this->esmTools();
        $execute         = new EsmTestExecute();
        $execute->failAt = 2;
        $tester          = $this->runGruntCommand($execute, ['--tasks' => ['esm']]);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertCount(2, $execute->processes);
    }

    public function testGruntEsmRejectsPluginOutsideMoodle(): void
    {
        $this->esmTools();
        $external = $this->tempDir . '-external';
        $this->fs->mkdir($external . '/js/esm/src');
        $this->fs->copy(
            $this->pluginDir . '/js/esm/src/example.ts',
            $external . '/js/esm/src/example.ts'
        );
        try {
            $command            = new GruntCommand();
            $command->moodle    = new DummyMoodle($this->moodleDir);
            $command->plugin    = new DummyMoodlePlugin($external);
            $command->execute   = new EsmTestExecute();
            $command->backupDir = $this->tempDir . '/backup-external';

            $application = new Application();
            $application->add($command);
            (new CommandTester($command))->execute(['plugin' => $external, '--tasks' => ['esm']]);
            $this->fail('A plugin outside Moodle should fail');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('must be installed inside', $exception->getMessage());
        } finally {
            $this->fs->remove($external);
        }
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

    public function testToGruntTaskWithEsm(): void
    {
        $command = $this->newCommand();
        $this->fs->dumpFile($this->moodleDir . '/.grunt/tasks/esm.js', '');

        $task = $command->toGruntTask('esm');
        $this->assertInstanceOf(GruntTaskModel::class, $task);
        $this->assertSame('esm', $task->taskName);
        $this->assertSame('js/esm/build', $task->buildDirectory);
        $this->assertSame($this->pluginDir, $task->workingDirectory);

        // The same build is named react on older branches.
        $this->fs->remove($this->moodleDir . '/.grunt/tasks/esm.js');
        $this->fs->dumpFile($this->moodleDir . '/.grunt/tasks/react.js', '');

        $task = $command->toGruntTask('esm');
        $this->assertInstanceOf(GruntTaskModel::class, $task);
        $this->assertSame('react', $task->taskName);

        // A plugin with its own Gruntfile is built from the Moodle root, so
        // the checkout Gruntfile (and its tasks) are the ones loaded.
        $this->fs->touch($this->pluginDir . '/Gruntfile.js');
        $task = $command->toGruntTask('esm');
        $this->assertInstanceOf(GruntTaskModel::class, $task);
        $this->assertSame($this->moodleDir, $task->workingDirectory);

        $this->fs->remove($this->pluginDir . '/js');
        $this->assertNull($command->toGruntTask('esm'));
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
     * Create the dummy ESM build tooling files in the Moodle checkout.
     */
    private function esmTools(): void
    {
        foreach ([
            'Gruntfile.js', '.grunt/components.js', '.grunt/tasks/esm.js', '.grunt/tasks/jsconfig.js',
            'node_modules/.bin/grunt', 'node_modules/.bin/tsc', 'tsconfig.json',
        ] as $path) {
            $this->fs->dumpFile($this->moodleDir . '/' . $path, '');
        }
    }

    /**
     * Create the dummy ESM tooling files, including XO, in the Moodle checkout.
     */
    private function xoTools(): void
    {
        $this->esmTools();
        foreach ([
            '.grunt/tasks/xo.js', 'node_modules/.bin/xo',
        ] as $path) {
            $this->fs->dumpFile($this->moodleDir . '/' . $path, '');
        }
    }

    /**
     * Run the grunt command with a test double recording every executed process.
     *
     * @param EsmTestExecute $execute       The test double recording the executed processes
     * @param array          $options       Extra command options
     * @param array          $testerOptions Extra CommandTester output options
     *
     * @return CommandTester
     */
    private function runGruntCommand(EsmTestExecute $execute, array $options = [], array $testerOptions = []): CommandTester
    {
        $execute->pluginDirectory = $this->pluginDir;
        $command                  = new GruntCommand();
        $command->moodle          = new DummyMoodle($this->moodleDir);
        $command->plugin          = new DummyMoodlePlugin($this->pluginDir);
        $command->execute         = $execute;
        $command->backupDir       = $this->tempDir . '/backup';

        $application = new Application();
        $application->add($command);
        $commandTester = new CommandTester($application->find('grunt'));
        $commandTester->execute(array_merge([
            'plugin'   => $this->pluginDir,
            '--moodle' => $this->moodleDir,
        ], $options), $testerOptions);

        return $commandTester;
    }
}
