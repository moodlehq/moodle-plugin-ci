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

namespace MoodlePluginCI\Tests\Command;

use MoodlePluginCI\Command\ReadinessCommand;
use MoodlePluginCI\Tests\FilesystemTestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

class ReadinessCommandTest extends FilesystemTestCase
{
    private const HEADER = "<?php\n// This file is part of Moodle - https://moodle.org/\n\n";

    protected function executeCommand(array $options = []): CommandTester
    {
        $this->dumpFile('version.php', self::HEADER . "\$plugin->component = 'local_ready';\n");

        $command = new ReadinessCommand();

        $application = new Application();
        $application->add($command);

        $commandTester = new CommandTester($application->find('readiness'));
        $commandTester->execute(['plugin' => $this->tempDir] + $options);

        return $commandTester;
    }

    public function testExecute(): void
    {
        $this->dumpFile('LICENSE', 'Some licence');
        $this->dumpFile('lib.php', self::HEADER);

        $commandTester = $this->executeCommand();

        $this->assertSame(0, $commandTester->getStatusCode());
        $this->assertStringContainsString('Found a licence file', $commandTester->getDisplay());
        $this->assertStringContainsString('All PHP files have a file header', $commandTester->getDisplay());
    }

    /**
     * @dataProvider licenceFileNameProvider
     */
    public function testAcceptedLicenceFileNames(string $name): void
    {
        $this->dumpFile($name, 'Some licence');

        $this->assertSame(0, $this->executeCommand()->getStatusCode());
    }

    public static function licenceFileNameProvider(): array
    {
        return [['LICENSE'], ['LICENSE.md'], ['license.txt'], ['LICENCE'], ['COPYING'], ['COPYING.txt']];
    }

    public function testMissingLicenceFile(): void
    {
        $commandTester = $this->executeCommand();

        $this->assertSame(1, $commandTester->getStatusCode());
        $this->assertStringContainsString('Missing licence file', $commandTester->getDisplay());
    }

    public function testLicenceFileInSubdirectoryIsNotEnough(): void
    {
        $this->dumpFile('docs/LICENSE', 'Some licence');

        $this->assertSame(1, $this->executeCommand()->getStatusCode());
    }

    public function testMissingHeaderIsWarning(): void
    {
        $this->dumpFile('LICENSE', 'Some licence');
        $this->dumpFile('classes/helper.php', "<?php\nnamespace local_ready;\n");

        $commandTester = $this->executeCommand();

        $this->assertSame(0, $commandTester->getStatusCode());
        $this->assertStringContainsString('1 PHP file(s) have no file header', $commandTester->getDisplay());
        $this->assertStringContainsString('classes/helper.php', $commandTester->getDisplay());
    }

    public function testMissingHeaderFailsInStrictMode(): void
    {
        $this->dumpFile('LICENSE', 'Some licence');
        $this->dumpFile('classes/helper.php', "<?php\nnamespace local_ready;\n");

        $this->assertSame(1, $this->executeCommand(['--strict' => true])->getStatusCode());
    }

    public function testNonGplHeaderIsAccepted(): void
    {
        $this->dumpFile('LICENSE', 'Some licence');
        $this->dumpFile('lib.php', "<?php\n/**\n * Helpers.\n *\n * @copyright 2026 Someone\n * @license   See LICENSE file\n */\n");

        $commandTester = $this->executeCommand(['--strict' => true]);

        $this->assertSame(0, $commandTester->getStatusCode());
    }

    public function testThirdPartyLibrariesAreIgnored(): void
    {
        $this->dumpFile('LICENSE', 'Some licence');
        $this->dumpFile('thirdpartylibs.xml', "<?xml version=\"1.0\"?>\n<libraries><library><location>vendor</location></library></libraries>\n");
        $this->dumpFile('vendor/lib.php', "<?php\necho 'no header';\n");

        $this->assertSame(0, $this->executeCommand(['--strict' => true])->getStatusCode());
    }

    public function testLongListIsShortened(): void
    {
        $this->dumpFile('LICENSE', 'Some licence');
        for ($i = 1; $i <= 12; ++$i) {
            $this->dumpFile(sprintf('classes/c%02d.php', $i), "<?php\nnamespace local_ready;\n");
        }

        $this->assertStringContainsString('... and 2 more', $this->executeCommand()->getDisplay());
    }
}
