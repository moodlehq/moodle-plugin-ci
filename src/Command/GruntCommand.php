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
    use ExecuteTrait;

    public string $backupDir;

    protected function configure(): void
    {
        parent::configure();

        $tasks = ['amd', 'yui', 'gherkinlint', 'stylelint', 'xo'];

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
        $this->backupDir = $this->backupDir ?? sys_get_temp_dir() . '/moodle-plugin-ci-grunt-backup-' . time();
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
                    if ($taskName === 'xo') {
                        $output->writeln('<info>No ESM TypeScript sources to lint, skipping XO.</info>');
                    }
                    continue; // Means plugin lacks requirements or Moodle does.
                }

                $cmd = [
                    'npx', 'grunt',
                    $task->taskName,
                ];

                if ($taskName === 'xo') {
                    if (!is_file($this->moodle->directory . '/.grunt/tasks/xo.js')) {
                        $output->writeln('<comment>Warning: Moodle XO tooling is unavailable because .grunt/tasks/xo.js is missing; skipping XO.</comment>');
                        continue;
                    }

                    $this->requireEsmTools(['Gruntfile.js', '.grunt/tasks/xo.js', 'node_modules/.bin/grunt', 'node_modules/.bin/xo']);
                    $cmd = ['npx', '--no-install', 'grunt', 'xo', '--root=' . $this->verifyEsmComponent()];
                } else {
                    if ($input->getOption('show-lint-warnings')) {
                        $cmd[] = '--show-lint-warnings';
                    }

                    if (strlen($input->getOption('max-lint-warnings'))) {
                        $cmd[] = '--max-lint-warnings=' . ((int) $input->getOption('max-lint-warnings'));
                    }
                }

                // Remove build directory, so we can detect files that should be deleted.
                if (!empty($task->buildDirectory)) {
                    $files->remove($this->plugin->directory . '/' . $task->buildDirectory);
                }

                $env     = $taskName === 'xo' ? ['PWD' => $this->moodle->directory] : null;
                $process = $this->execute->passThroughProcess(new Process($cmd, $task->workingDirectory, $env, null, null));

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
            default:
                return $defaultTask;
        }
    }

    /**
     * Find the plugin's ESM source files matching the given name pattern.
     *
     * @param string $directory Directory inside the plugin's js/esm folder
     * @param string $pattern   File name pattern
     *
     * @return string[]
     */
    private function esmFiles(string $directory, string $pattern): array
    {
        $directory = $this->plugin->directory . '/js/esm/' . $directory;
        if (!is_dir($directory)) {
            return [];
        }

        $files = [];
        foreach (Finder::create()->files()->in($directory)->name($pattern)->sortByName() as $file) {
            $files[] = $file->getPathname();
        }

        return $files;
    }

    /**
     * Fail early when the Moodle checkout lacks the ESM tooling a task needs.
     *
     * @param string[] $paths Paths relative to the Moodle directory
     */
    private function requireEsmTools(array $paths): void
    {
        foreach ($paths as $path) {
            if (!is_file($this->moodle->directory . '/' . $path)) {
                throw new \RuntimeException(sprintf('Moodle ESM tooling is unavailable: %s is missing. Use a supported Moodle branch and install its npm dependencies.', $path));
            }
        }
    }

    /**
     * Return the plugin's path relative to the Moodle checkout.
     *
     * @return string
     */
    private function esmComponentPath(): string
    {
        $moodle = realpath($this->moodle->directory);
        $plugin = realpath($this->plugin->directory);
        if ($moodle === false || $plugin === false || strpos($plugin, $moodle . DIRECTORY_SEPARATOR) !== 0) {
            throw new \RuntimeException('The plugin must be installed inside the selected Moodle checkout for ESM checks.');
        }

        return rtrim((new Filesystem())->makePathRelative($plugin, $moodle), '/\\');
    }

    /**
     * Verify the plugin is registered as an ESM component and return its relative path.
     *
     * @return string
     */
    private function verifyEsmComponent(): string
    {
        $this->requireEsmTools(['.grunt/components.js']);
        $path   = $this->esmComponentPath();
        $script = <<<'JS'
const components = require('./.grunt/components.js').fetchComponentData().components;
if (components[process.argv[1].replace(/\\/g, '/')] !== process.argv[2]) {
    console.error('The plugin is not registered at its expected Moodle component path: ' + process.argv[1]);
    process.exit(1);
}
JS;
        $process = $this->execute->passThroughProcess(new Process(
            ['node', '-e', $script, $path, $this->plugin->getComponent()],
            $this->moodle->directory,
            ['PWD' => $this->moodle->directory],
            null,
            null
        ));
        if (!$process->isSuccessful()) {
            throw new \RuntimeException('Could not verify the plugin component in Moodle.');
        }

        return $path;
    }
}
