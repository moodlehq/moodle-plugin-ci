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
use Symfony\Component\Process\Process;

class EsmTestExecute extends Execute
{
    /** @var Process[] */
    public array $processes      = [];
    public int $failAt           = 0;
    public string $processOutput = '';
    public string $wrapperJson   = '';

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

        $result = \Mockery::mock(Process::class);
        $result->shouldReceive('isSuccessful')->andReturn(count($this->processes) !== $this->failAt);
        $result->shouldReceive('getOutput')->andReturn($this->processOutput);
        $result->shouldReceive('getErrorOutput')->andReturn('');

        return $result;
    }
}
