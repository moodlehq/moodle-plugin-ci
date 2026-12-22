<?php

/*
 * This file is part of the Moodle Plugin CI package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 *
 * Copyright (c) 2026 Moodle Plugin CI contributors
 * License http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace MoodlePluginCI\Command;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Finder\Finder;

/**
 * Optional checks that a plugin is ready to be published in the Moodle plugins directory.
 *
 * These checks are purely mechanical (file presence and file contents), so they never need a Moodle install.
 */
class ReadinessCommand extends AbstractPluginCommand
{
    /**
     * Name patterns (case-insensitive) of a licence file in the plugin root.
     */
    private const LICENCE_FILE_PATTERN = '/^(licen[cs]e|copying)(\.(md|txt|rst))?$/i';

    /**
     * A file header must mention one of these, in the first lines of the file.
     */
    private const HEADER_PATTERN = '/This file is part of|@copyright|@license/i';

    /**
     * Number of bytes at the start of a file searched for the header.
     */
    private const HEADER_BYTES = 2048;

    /**
     * Number of files listed before the output is shortened.
     */
    private const MAX_LISTED_FILES = 10;

    protected function configure(): void
    {
        parent::configure();

        $this->setName('readiness')
            ->setDescription('Check a plugin is ready for publishing (licence file, file headers)')
            ->addOption('strict', null, InputOption::VALUE_NONE, 'Fail on warnings too (missing file headers)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->outputHeading($output, 'Readiness checks on %s');

        $failed = false;

        if ($this->hasLicenceFile()) {
            $output->writeln('<info>></info> Found a licence file in the plugin root');
        } else {
            $output->writeln('<fg=red>X Missing licence file in the plugin root (expected LICENSE, LICENSE.md, LICENSE.txt or COPYING)</>');
            $failed = true;
        }

        $missing = $this->findFilesWithoutHeader();
        if (count($missing) === 0) {
            $output->writeln('<info>></info> All PHP files have a file header');
        } else {
            $output->writeln(sprintf(
                '<comment>!</comment> %d PHP file(s) have no file header (expected "This file is part of ...", @copyright or @license in the first lines)',
                count($missing)
            ));
            foreach (array_slice($missing, 0, self::MAX_LISTED_FILES) as $file) {
                $output->writeln('  ' . $file);
            }
            if (count($missing) > self::MAX_LISTED_FILES) {
                $output->writeln(sprintf('  ... and %d more', count($missing) - self::MAX_LISTED_FILES));
            }
            $failed = $failed || $input->getOption('strict');
        }

        return $failed ? 1 : 0;
    }

    private function hasLicenceFile(): bool
    {
        $finder = Finder::create()->files()->in($this->plugin->directory)->depth(0)->name(self::LICENCE_FILE_PATTERN);

        return $finder->hasResults();
    }

    /**
     * @return string[] Paths relative to the plugin of PHP files without a header
     */
    private function findFilesWithoutHeader(): array
    {
        $missing = [];
        foreach ($this->plugin->getRelativeFiles(Finder::create()->name('*.php')) as $file) {
            $head = file_get_contents($this->plugin->directory . '/' . $file, false, null, 0, self::HEADER_BYTES);
            if ($head === false || !preg_match(self::HEADER_PATTERN, $head)) {
                $missing[] = $file;
            }
        }
        sort($missing);

        return $missing;
    }
}
