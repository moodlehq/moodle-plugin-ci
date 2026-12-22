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

use MoodlePluginCI\Process\Execute;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

class EsmTestExecute extends Execute
{
    /** @var Process[] */
    public array $processes        = [];
    public int $failAt             = 0;
    public string $pluginDirectory = '';
    public string $processOutput   = '';
    public string $wrapperJson     = '';

    /** Simulated side effects of the grunt esm/react rebuild. */
    public string $rebuildFile       = '';
    public string $rebuildContent    = '';
    public string $rebuildDeleteFile = '';

    public function passThroughProcess(Process $process): Process
    {
        return $this->record($process);
    }

    public function capture(Process $process): Process
    {
        return $this->record($process);
    }

    private function record(Process $process): Process
    {
        $this->processes[] = $process;

        if (preg_match("/'-p' '([^']+)'/", $process->getCommandLine(), $matches)) {
            $this->wrapperJson = (string) @file_get_contents($matches[1]);
        }

        // Simulate the grunt esm/react rebuild's effects on the build output.
        if (preg_match("/'grunt' '(?:esm|react)'/", $process->getCommandLine())) {
            if ($this->pluginDirectory !== '') {
                (new Filesystem())->mirror(
                    __DIR__ . '/../Fixture/moodle-local_ci/js/esm/build',
                    $this->pluginDirectory . '/js/esm/build'
                );
            }

            if ($this->rebuildDeleteFile !== '') {
                @unlink($this->rebuildDeleteFile);
            }
            if ($this->rebuildFile !== '') {
                if (!is_dir(dirname($this->rebuildFile))) {
                    mkdir(dirname($this->rebuildFile), 0777, true);
                }
                file_put_contents($this->rebuildFile, $this->rebuildContent);
            }
        }

        $result = \Mockery::mock(Process::class);
        $result->shouldReceive('isSuccessful')->andReturn(count($this->processes) !== $this->failAt);
        $result->shouldReceive('getOutput')->andReturn($this->processOutput);
        $result->shouldReceive('getErrorOutput')->andReturn('');

        return $result;
    }
}
