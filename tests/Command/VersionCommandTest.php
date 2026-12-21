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

namespace MoodlePluginCI\Tests\Command;

use MoodlePluginCI\Command\VersionCommand;
use MoodlePluginCI\Tests\FilesystemTestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

class VersionCommandTest extends FilesystemTestCase
{
    private function versionFile(string $dir, string $body): string
    {
        return $this->dumpFile($dir . '/version.php', "<?php\n" . $body);
    }

    private function plugin(int $version): string
    {
        $this->versionFile('plugin', "\$plugin->version = {$version};\n\$plugin->component = 'mod_example';\n");

        return $this->tempDir . '/plugin';
    }

    private function execute(array $input): CommandTester
    {
        $application = new Application();
        $application->add(new VersionCommand());

        $commandTester = new CommandTester($application->find('version'));
        $commandTester->execute($input);

        return $commandTester;
    }

    // A new plugin with no reference plugin dir passes.
    public function testNewPluginPasses(): void
    {
        $commandTester = $this->execute(['plugin' => $this->plugin(2022060100)]);

        $this->assertSame(0, $commandTester->getStatusCode());
    }

    // A version higher than the reference passes.
    public function testIncreaseFromReferencePluginDirPasses(): void
    {
        $this->versionFile('base', "\$plugin->version = 2022060100;\n");

        $commandTester = $this->execute([
            'plugin'                => $this->plugin(2022060101),
            '--reference-plugin-dir' => $this->tempDir . '/base',
            '--version-policy'      => 'latest',
        ]);

        $this->assertSame(0, $commandTester->getStatusCode());
    }

    // A version equal to the reference fails with the reference message.
    public function testNoIncreaseFromReferencePluginDirFails(): void
    {
        $this->versionFile('base', "\$plugin->version = 2022060101;\n");

        $commandTester = $this->execute([
            'plugin'                => $this->plugin(2022060101),
            '--reference-plugin-dir' => $this->tempDir . '/base',
            '--version-policy'      => 'latest',
        ]);

        $this->assertSame(1, $commandTester->getStatusCode());
        $this->assertStringContainsString('reference 2022060101 - $plugin->version is not higher than the reference', $commandTester->getDisplay());
    }

    // A trailing slash on --reference-plugin-dir is accepted.
    public function testTrailingSlashOnReferencePluginDirIsAccepted(): void
    {
        $this->versionFile('base', "\$plugin->version = 2022060100;\n");

        $commandTester = $this->execute([
            'plugin'                => $this->plugin(2022060101),
            '--reference-plugin-dir' => $this->tempDir . '/base/',
            '--version-policy'      => 'latest',
        ]);

        $this->assertSame(0, $commandTester->getStatusCode());
    }

    // A reference plugin dir without a version.php throws.
    public function testReferencePluginDirWithoutVersionFileThrows(): void
    {
        $this->fs->mkdir($this->tempDir . '/base');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('--reference-plugin-dir has no version.php');

        $this->execute([
            'plugin'                => $this->plugin(2022060101),
            '--reference-plugin-dir' => $this->tempDir . '/base',
            '--version-policy'      => 'latest',
        ]);
    }

    // A reference version that is not an integer literal throws.
    public function testReferenceVersionMustBeIntegerLiteralThrows(): void
    {
        $this->versionFile('base', "\$plugin->version = '2022060100';\n");

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must be an integer literal');

        $this->execute([
            'plugin'                => $this->plugin(2022060101),
            '--reference-plugin-dir' => $this->tempDir . '/base',
            '--version-policy'      => 'latest',
        ]);
    }

    // --reference-plugin-dir without --version-policy throws.
    public function testReferencePluginDirWithoutPolicyThrows(): void
    {
        $this->versionFile('base', "\$plugin->version = 2022060100;\n");

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must be given together');

        $this->execute([
            'plugin'                => $this->plugin(2022060101),
            '--reference-plugin-dir' => $this->tempDir . '/base',
        ]);
    }

    // --version-policy without --reference-plugin-dir throws.
    public function testPolicyWithoutReferencePluginDirThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must be given together');

        $this->execute([
            'plugin'           => $this->plugin(2022060101),
            '--version-policy' => 'latest',
        ]);
    }

    // An unknown --version-policy value throws.
    public function testInvalidPolicyThrows(): void
    {
        $this->versionFile('base', "\$plugin->version = 2022060100;\n");

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must be "latest" or "frozen"');

        $this->execute([
            'plugin'                => $this->plugin(2022060101),
            '--reference-plugin-dir' => $this->tempDir . '/base',
            '--version-policy' => 'bogus',
        ]);
    }
}
