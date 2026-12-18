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

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Process\Process;

trait EsmTrait
{
    /**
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
     * @param string[] $paths
     */
    private function requireEsmTools(array $paths): void
    {
        foreach ($paths as $path) {
            if (!is_file($this->moodle->directory . '/' . $path)) {
                $message = sprintf(
                    'Moodle ESM tooling is unavailable: %s is missing. Use a supported Moodle branch '
                    . 'and install its npm dependencies.',
                    $path
                );
                throw new \RuntimeException($message);
            }
        }
    }

    /**
     * Returns the plugin path relative to the Moodle root, as registered in the checkout.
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
     * Verifies that the plugin is registered at its expected component path in the Moodle checkout.
     *
     * @return string The plugin path relative to the Moodle root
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

    /**
     * Generates the ESM aliases by running the Moodle jsconfig grunt task.
     *
     * @return bool
     */
    private function generateEsmAliases(): bool
    {
        $this->requireEsmTools(['Gruntfile.js', '.grunt/tasks/jsconfig.js', 'node_modules/.bin/grunt']);
        $process = $this->execute->passThroughProcess(new Process(
            ['npx', '--no-install', 'grunt', 'jsconfig'],
            $this->moodle->directory,
            ['PWD' => $this->moodle->directory],
            null,
            null
        ));

        return $process->isSuccessful();
    }
}
