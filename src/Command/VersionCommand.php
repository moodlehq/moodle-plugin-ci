<?php

/*
 * This file is part of the Moodle Plugin CI package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 *
 * Copyright (c) 2026 Catalyst IT Australia
 * License http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace MoodlePluginCI\Command;

use MoodlePluginCI\PluginValidate\Version\MoodleBranches;
use MoodlePluginCI\PluginValidate\Version\VersionFileReader;
use MoodlePluginCI\PluginValidate\Version\VersionValidator;
use PhpParser\Node\Scalar\Int_;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Check version.php values without needing a Moodle install.
 */
class VersionCommand extends AbstractPluginCommand
{
    protected function configure(): void
    {
        parent::configure();

        $this->setName('version')
            ->setDescription('Check version.php values without a Moodle install')
            ->setHelp('Checks the documented properties of <comment>version.php</comment> statically. When <comment>--reference-plugin-dir</comment> is given, '
                . 'the plugin version must also increase relative to the <comment>version.php</comment> in that directory, according to <comment>--version-policy</comment>.')
            ->addOption('reference-plugin-dir', null, InputOption::VALUE_REQUIRED, 'Copy of the plugin to compare the version against. Its version.php is the reference the plugin version must increase from. This is usually the previous release on the same branch, but can be a copy from another branch, such as the latest branch when checking a frozen branch. Omit for a new plugin.')
            ->addOption('version-policy', null, InputOption::VALUE_REQUIRED, 'Either "latest" or "frozen"; required with --reference-plugin-dir. This is used when multiple branches or versions of a plugin are maintained. The "latest" policy is used on the latest branch/version and enforces that the date must increase. The "frozen" policy is used on all other branches, and enforces that only minor version bumps occur. This stops the older "frozen" branches from overtaking the "latest" branch\'s version number which can cause issues when upgrading.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln('<bg=green;fg=white;> RUN </> <fg=blue>Checking version.php</>');

        $referenceDir = $input->getOption('reference-plugin-dir');
        $policy       = $input->getOption('version-policy');

        if (($referenceDir === null) !== ($policy === null)) {
            throw new \InvalidArgumentException('--reference-plugin-dir and --version-policy must be given together.');
        }

        if ($policy !== null && !in_array($policy, [VersionValidator::POLICY_LATEST, VersionValidator::POLICY_FROZEN], true)) {
            throw new \InvalidArgumentException('--version-policy must be "latest" or "frozen".');
        }

        $referenceVersion = $referenceDir === null ? null : $this->readReferenceVersion($referenceDir);

        $result = (new VersionValidator(MoodleBranches::fromApi()))->verify($this->plugin->directory . '/version.php', $referenceVersion, $policy);

        $output->writeln($result->messages);

        return $result->isValid ? 0 : 1;
    }

    private function readReferenceVersion(string $dir): int
    {
        $path = rtrim($dir, '/') . '/version.php';
        if (!is_file($path)) {
            throw new \InvalidArgumentException(sprintf('--reference-plugin-dir has no version.php: %s', $path));
        }

        $version = (new VersionFileReader())->read($path)['properties']['version'] ?? null;
        if (!$version instanceof Int_) {
            throw new \InvalidArgumentException(sprintf('Reference $plugin->version must be an integer literal: %s', $path));
        }

        return $version->value;
    }
}
