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

namespace MoodlePluginCI\Command;

use MoodlePluginCI\Model\GruntTaskModel;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Process\Process;

/**
 * Run grunt tasks.
 */
class GruntCommand extends AbstractMoodleCommand
{
    use EsmTrait;
    use ExecuteTrait;

    public string $backupDir;

    protected function configure(): void
    {
        parent::configure();

        $tasks = ['amd', 'yui', 'gherkinlint', 'stylelint', 'xo', 'esm'];

        $this->setName('grunt')
            ->setDescription('Run Grunt task on a plugin')
            ->addOption('tasks', 't', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'The Grunt tasks to run', $tasks)
            ->addOption('show-lint-warnings', null, InputOption::VALUE_NONE, 'Show eslint warnings')
            ->addOption('max-lint-warnings', null, InputOption::VALUE_REQUIRED, 'Maximum number of eslint warnings', '');
    }

    protected function initialize(InputInterface $input, OutputInterface $output): void
    {
        parent::initialize($input, $output);
        $this->initializeExecute($output, $this->getHelper('process'));
        $this->backupDir = $this->backupDir ?? sys_get_temp_dir() . '/moodle-plugin-ci-grunt-backup-' . bin2hex(random_bytes(8));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->outputHeading($output, 'Grunt on %s');
        $this->backupPlugin();

        $code  = 0;
        $files = new Filesystem();
        $tasks = $input->getOption('tasks');

        try {
            foreach ($tasks as $taskName) {
                $task = $this->toGruntTask($taskName);
                if ($task === null) {
                    continue; // Means plugin lacks requirements or Moodle does.
                }

                if ($taskName === 'xo') {
                    if (!$this->runXoTask($output, $task, $input)) {
                        $code = 1;
                    }
                    continue;
                }

                if ($taskName === 'esm') {
                    if (!$this->runEsmTask($output, $task)) {
                        $code = 1;
                    }
                    continue;
                }

                $cmd = array_merge(
                    ['npx', 'grunt', $task->taskName],
                    $this->lintOptions($input)
                );

                // Remove build directory, so we can detect files that should be deleted.
                if (!empty($task->buildDirectory)) {
                    $files->remove($this->plugin->directory . '/' . $task->buildDirectory);
                }

                $process = $this->execute->passThroughProcess(new Process($cmd, $task->workingDirectory, null, null, null));

                if (!$process->isSuccessful()) {
                    $code = 1;
                }
            }

            if ($code === 0) {
                $code = $this->validatePluginFiles($output);
            }
        } finally {
            $this->restorePlugin();
            $files->remove($this->backupDir);
        }

        return $code;
    }

    /**
     * Backup the plugin so we can use it for comparison and restores.
     */
    public function backupPlugin(): void
    {
        (new Filesystem())->mirror($this->plugin->directory, $this->backupDir);
    }

    /**
     * Revert any changes Grunt tasks might have done.
     */
    public function restorePlugin(): void
    {
        // Remove first rather than overriding, as copied read-only files (e.g. in .git) cannot be opened for writing.
        $filesystem = new Filesystem();
        $filesystem->remove($this->plugin->directory);
        $filesystem->mirror($this->backupDir, $this->plugin->directory);
    }

    /**
     * Verify that no plugin files were modified, need to be deleted or were added.
     *
     * Only checks JS and CSS files.
     *
     * @param OutputInterface $output
     *
     * @return int
     */
    public function validatePluginFiles(OutputInterface $output): int
    {
        $code = 0;

        // Look for modified files or files that should be deleted.
        $files = Finder::create()->files()->in($this->backupDir)->name('*.js')->name('*.js.map')->name('*.css')->getIterator();
        foreach ($files as $file) {
            $compareFile = $this->plugin->directory . '/' . $file->getRelativePathname();
            if (!file_exists($compareFile)) {
                $output->writeln(sprintf('<error>File no longer generated and likely should be deleted: %s</error>', $file->getRelativePathname()));
                $code = 1;
                continue;
            }

            if (sha1_file($file->getPathname()) !== sha1_file($compareFile)) {
                $output->writeln(sprintf('<error>File is stale and needs to be rebuilt: %s</error>', $file->getRelativePathname()));
                $code = 1;
            }
        }

        // Look for newly generated files.
        $files = Finder::create()->files()->in($this->plugin->directory)->name('*.js')->name('*.js.map')->name('*.css')->getIterator();
        foreach ($files as $file) {
            if (!file_exists($this->backupDir . '/' . $file->getRelativePathname())) {
                $output->writeln(sprintf('<error>File is newly generated and needs to be added: %s</error>', $file->getRelativePathname()));
                $code = 1;
            }
        }

        return $code;
    }

    /**
     * Create a Grunt Task Model based on the task we are trying to run.
     *
     * @param string $task
     *
     * @return GruntTaskModel|null
     */
    public function toGruntTask(string $task): ?GruntTaskModel
    {
        $workingDirectory = $this->moodle->directory;
        if (is_file($this->plugin->directory . '/Gruntfile.js')) {
            $workingDirectory = $this->plugin->directory;
        }
        $defaultTask          = new GruntTaskModel($task, $workingDirectory);
        $defaultTaskPluginDir = new GruntTaskModel($task, $this->plugin->directory);

        switch ($task) {
            case 'amd':
                $amdDir = $this->plugin->directory . '/amd';
                if (!is_dir($amdDir)) {
                    return null;
                }

                return new GruntTaskModel($task, $amdDir, 'amd/build');
            case 'shifter':
            case 'yui':
                $yuiDir = $this->plugin->directory . '/yui/src';
                if (!is_dir($yuiDir)) {
                    return null;
                }

                return new GruntTaskModel($task, $yuiDir, 'yui/build');
            case 'gherkinlint':
                if ($this->moodle->getBranch() < 33 || !$this->plugin->hasBehatFeatures()) {
                    return null;
                }

                return new GruntTaskModel($task, $this->moodle->directory);
            case 'stylelint':
                // Let stylelint task logic to determine which type of linter to run.
                return $this->plugin->hasFilesWithName('*.css') || $this->plugin->hasFilesWithName('*.scss') ? $defaultTaskPluginDir : null;
            case 'stylelint:css':
                return $this->plugin->hasFilesWithName('*.css') ? $defaultTaskPluginDir : null;
            case 'stylelint:scss':
                return $this->plugin->hasFilesWithName('*.scss') ? $defaultTaskPluginDir : null;
            case 'xo':
                return $this->esmFiles('src', '/\.tsx?$/') ? new GruntTaskModel($task, $this->moodle->directory) : null;
            case 'esm':
                if (!$this->esmFiles('src', '/\.tsx?$/')) {
                    return null;
                }

                // The components are built by the esm task on recent branches;
                // older ones build the same sources with the react task.
                $taskName = is_file($this->moodle->directory . '/.grunt/tasks/esm.js') ? 'esm' : 'react';
                // Grunt walks up from the working directory to the root Gruntfile,
                // so the plugin directory works as long as the plugin ships no
                // Gruntfile of its own, which would be loaded instead.
                $workingDirectory = is_file($this->plugin->directory . '/Gruntfile.js')
                    ? $this->moodle->directory
                    : $this->plugin->directory;

                return new GruntTaskModel($taskName, $workingDirectory, 'js/esm/build');
            default:
                return $defaultTask;
        }
    }

    /**
     * Return the Grunt lint options selected by the user.
     *
     * @return string[]
     */
    private function lintOptions(InputInterface $input): array
    {
        $options = [];
        if ($input->getOption('show-lint-warnings')) {
            $options[] = '--show-lint-warnings';
        }

        if (strlen($input->getOption('max-lint-warnings'))) {
            $options[] = '--max-lint-warnings=' . ((int) $input->getOption('max-lint-warnings'));
        }

        return $options;
    }

    /**
     * Skip a check when its Moodle tooling is unavailable.
     *
     * @param string[] $paths
     */
    private function skipIfMissingEsmTools(OutputInterface $output, array $paths, string $tooling, string $check): bool
    {
        foreach ($paths as $path) {
            if (!is_file($this->moodle->directory . '/' . $path)) {
                if ($output->isVerbose()) {
                    $output->writeln(sprintf(
                        '<comment>Moodle %s tooling is unavailable because %s is missing; skipping %s.</comment>',
                        $tooling,
                        $path,
                        $check
                    ));
                }

                return true;
            }
        }

        return false;
    }

    /**
     * Lint the plugin's ESM sources with Moodle's XO grunt task.
     *
     * @param OutputInterface $output
     * @param GruntTaskModel  $task
     *
     * @return bool Whether the sources are lint-clean
     */
    private function runXoTask(OutputInterface $output, GruntTaskModel $task, InputInterface $input): bool
    {
        if ($this->skipIfMissingEsmTools($output, [
            'Gruntfile.js',
            '.grunt/tasks/xo.js',
            '.grunt/components.js',
            'node_modules/.bin/grunt',
            'node_modules/.bin/xo',
        ], 'XO', 'XO')) {
            return true;
        }

        $cmd = array_merge(
            ['npx', '--no-install', 'grunt', 'xo', '--root=' . $this->verifyEsmComponent()],
            $this->lintOptions($input)
        );

        $process = $this->execute->passThroughProcess(new Process(
            $cmd,
            $task->workingDirectory,
            ['PWD' => $this->moodle->directory],
            null,
            null
        ));

        return $process->isSuccessful();
    }

    /**
     * Run the ESM checks: type-check the plugin's ESM sources, then build them
     * and leave the build output in place, for the plugin file validation.
     *
     * @param OutputInterface $output
     * @param GruntTaskModel  $task
     *
     * @return bool Whether the type check and the build passed
     */
    private function runEsmTask(OutputInterface $output, GruntTaskModel $task): bool
    {
        if ($this->skipIfMissingEsmTools($output, [
            'Gruntfile.js',
            '.grunt/tasks/' . $task->taskName . '.js',
            '.grunt/components.js',
            'node_modules/.bin/grunt',
        ], 'ESM build', 'the ESM check')) {
            return true;
        }

        $this->verifyEsmComponent();

        // Type-check first, so a broken build is not attempted.
        if (!$this->checkEsmTypes($output)) {
            return false;
        }

        return $this->buildEsm($task);
    }

    /**
     * Rebuild the ESM components, restoring the other components' outputs.
     *
     * Moodle's ESM build rebuilds every component in the checkout at once and
     * may rewrite swizzle manifests, so the other components' outputs are
     * snapshotted first and restored afterwards, leaving the checkout as
     * found. The plugin's own build directory is validated and restored by
     * the plugin backup instead.
     *
     * @param GruntTaskModel $task
     *
     * @return bool Whether the build succeeded
     */
    private function buildEsm(GruntTaskModel $task): bool
    {
        $files       = new Filesystem();
        $backupDir   = sys_get_temp_dir() . '/moodle-plugin-ci-esm-backup-' . bin2hex(random_bytes(8));
        $pluginBuild = $this->plugin->directory . '/' . $task->buildDirectory;

        // Snapshot the other components' outputs, for the restore. The plugin's
        // own build directory and swizzle manifest are handled by the plugin
        // backup and restore.
        $otherDirs = [];
        foreach ($this->esmBuildDirs() as $dir) {
            if ($dir !== $pluginBuild) {
                $otherDirs[] = $dir;
            }
        }
        $pluginSwizzle = $this->plugin->directory . '/js/esm/src/swizzle.json';
        $swizzles      = [];
        foreach ($this->esmSwizzleFiles() as $file) {
            if ($file !== $pluginSwizzle) {
                $swizzles[] = $file;
            }
        }

        // Remove the build directory, so we can detect files that should be deleted.
        $files->remove($pluginBuild);

        try {
            $this->snapshotEsmOutputs($files, $backupDir, $otherDirs, $swizzles);

            // The lint is covered by the xo task, so the build skips it.
            $process = $this->execute->passThroughProcess(new Process(
                ['npx', '--no-install', 'grunt', $task->taskName, '--skip-lint'],
                $task->workingDirectory,
                ['PWD' => $this->moodle->directory],
                null,
                null
            ));

            return $process->isSuccessful();
        } finally {
            $this->restoreEsmOutputs($files, $backupDir, $pluginBuild, $pluginSwizzle, $otherDirs, $swizzles);
            $files->remove($backupDir);
        }
    }

    /**
     * Type-check the plugin's ESM sources with the checkout's TypeScript configuration.
     *
     * The checkout may lack the TypeScript tooling on older branches, in which
     * case the check is skipped silently and the build still runs.
     *
     * @param OutputInterface $output
     *
     * @return bool Whether the sources pass the type check, or the check was skipped
     */
    private function checkEsmTypes(OutputInterface $output): bool
    {
        if ($this->skipIfMissingEsmTools($output, [
            'tsconfig.json',
            'node_modules/.bin/tsc',
            'Gruntfile.js',
            '.grunt/tasks/jsconfig.js',
            'node_modules/.bin/grunt',
        ], 'TypeScript', 'the type check')) {
            return true;
        }

        if (!$this->generateEsmAliases()) {
            return false;
        }

        $moodleDir = realpath($this->moodle->directory);
        $pluginDir = realpath($this->plugin->directory);
        if ($moodleDir === false || $pluginDir === false) {
            throw new \RuntimeException('Could not resolve the Moodle or plugin directory for the ESM type check.');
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
                return true;
            }

            // The program contains the plugin sources plus the Moodle sources
            // they import, so only the errors that concern the plugin fail
            // the check.
            [$pluginErrors, $otherErrors, $raw] = $this->classifyTscOutput(
                $process->getOutput() . $process->getErrorOutput(),
                $pluginDir,
                $moodleDir
            );

            if ($pluginErrors !== []) {
                foreach ($pluginErrors as $error) {
                    $output->writeln('<error>' . $error . '</error>');
                }

                return false;
            }

            if ($otherErrors === []) {
                // tsc failed without reporting a type error, so the failure is
                // structural (missing tooling, bad configuration, node crash).
                $output->writeln(trim($raw));

                return false;
            }

            // Pre-existing errors in the rest of the checkout do not fail
            // the check.
            return true;
        } finally {
            unlink($wrapperFile);
        }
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

    /**
     * Find the build directories of every ESM component in the checkout.
     *
     * @return string[] Absolute paths
     */
    private function esmBuildDirs(): array
    {
        $dirs = [];
        foreach (Finder::create()->directories()->in($this->moodle->directory)->name('build')->path('#/js/esm/build$#')->exclude(['node_modules', 'vendor']) as $dir) {
            $dirs[] = $dir->getPathname();
        }

        return $dirs;
    }

    /**
     * Find the swizzle manifests of every ESM component in the checkout.
     *
     * @return string[] Absolute paths
     */
    private function esmSwizzleFiles(): array
    {
        $files = [];
        foreach (Finder::create()->files()->in($this->moodle->directory)->name('swizzle.json')->path('#/js/esm/src/#')->exclude(['node_modules', 'vendor']) as $file) {
            $files[] = $file->getPathname();
        }

        return $files;
    }

    /**
     * Copy the given build directories and swizzle manifests into the backup.
     *
     * @param Filesystem $files
     * @param string     $backupDir
     * @param string[]   $buildDirs The other components' build directories
     * @param string[]   $swizzles  The other components' swizzle manifests
     */
    private function snapshotEsmOutputs(Filesystem $files, string $backupDir, array $buildDirs, array $swizzles): void
    {
        foreach ($buildDirs as $index => $dir) {
            $files->mkdir($backupDir . '/build/' . $index);
            $files->mirror($dir, $backupDir . '/build/' . $index);
        }

        foreach ($swizzles as $index => $file) {
            $target = $backupDir . '/swizzle/' . $index;
            $files->mkdir(dirname($target));
            $files->copy($file, $target, true);
        }
    }

    /**
     * Revert the full ESM rebuild for the other components, leaving the
     * checkout as found.
     *
     * The plugin's own build directory and swizzle manifest are managed by
     * the plugin backup and restore.
     *
     * @param Filesystem $files
     * @param string     $backupDir
     * @param string     $pluginBuild   The plugin's build directory
     * @param string     $pluginSwizzle The plugin's swizzle manifest
     * @param string[]   $buildDirs     The other components' build directories
     * @param string[]   $swizzles      The other components' swizzle manifests
     */
    private function restoreEsmOutputs(Filesystem $files, string $backupDir, string $pluginBuild, string $pluginSwizzle, array $buildDirs, array $swizzles): void
    {
        // Restore the other components' build directories.
        foreach ($buildDirs as $index => $dir) {
            $files->remove($dir);
            $files->mirror($backupDir . '/build/' . $index, $dir);
        }

        // Remove build directories the rebuild created for components that had none.
        foreach ($this->esmBuildDirs() as $dir) {
            if ($dir !== $pluginBuild && !in_array($dir, $buildDirs, true)) {
                $files->remove($dir);
            }
        }

        // Restore the swizzle manifests, and remove any the rebuild created.
        foreach ($swizzles as $index => $file) {
            $files->copy($backupDir . '/swizzle/' . $index, $file, true);
        }

        foreach ($this->esmSwizzleFiles() as $file) {
            if ($file !== $pluginSwizzle && !in_array($file, $swizzles, true)) {
                $files->remove($file);
            }
        }
    }
}
