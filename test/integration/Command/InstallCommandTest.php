<?php

declare(strict_types=1);

namespace Php\PieIntegrationTest\Command;

use Composer\Util\Platform;
use Php\Pie\Command\DownloadCommand;
use Php\Pie\Command\InstallCommand;
use Php\Pie\Container;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Process\Process;

use function array_combine;
use function array_filter;
use function array_key_exists;
use function array_map;
use function array_unshift;
use function file_exists;
use function is_executable;
use function is_writable;
use function Safe\file_get_contents;
use function Safe\file_put_contents;
use function Safe\preg_match;
use function str_replace;
use function trim;

use const PHP_BINARY;

#[CoversClass(InstallCommand::class)]
class InstallCommandTest extends IsolatedWorkingDirectoryTestCase
{
    private const TEST_PACKAGE = 'asgrim/example-pie-extension';

    private CommandTester $commandTester;
    private string|null $lastInstalledBinary = null;

    public function setUp(): void
    {
        parent::setUp();

        $this->commandTester = new CommandTester(Container::testFactory()->get(InstallCommand::class));
    }

    protected function tearDown(): void
    {
        if ($this->lastInstalledBinary !== null && file_exists($this->lastInstalledBinary)) {
            $rmCommand = ['rm', $this->lastInstalledBinary];
            if (! is_writable($this->lastInstalledBinary)) {
                array_unshift($rmCommand, 'sudo');
            }

            (new Process($rmCommand))->run();
        }

        parent::tearDown();
    }

    /** @return array<string, array{0: string}> */
    public static function phpPathProvider(): array
    {
        // data providers cannot return empty, even if the test is skipped
        if (Platform::isWindows()) {
            return ['skip' => ['skip']];
        }

        $possiblePhpConfigPaths = array_filter(
            [
                '/usr/bin/php-config',
                '/usr/bin/php-config8.5',
                '/usr/bin/php-config8.4',
                '/usr/bin/php-config8.3',
                '/usr/bin/php-config8.2',
                '/usr/bin/php-config8.1',
                '/usr/bin/php-config8.0',
                '/usr/bin/php-config7.4',
                '/usr/local/bin/php-config',
            ],
            static fn (string $phpConfigPath) => file_exists($phpConfigPath)
                && is_executable($phpConfigPath),
        );

        return array_combine(
            $possiblePhpConfigPaths,
            array_map(static fn (string $phpConfigPath) => [$phpConfigPath], $possiblePhpConfigPaths),
        );
    }

    #[DataProvider('phpPathProvider')]
    public function testInstallCommandWillInstallCompatibleExtensionNonWindows(string $phpConfigPath): void
    {
        if (Platform::isWindows()) {
            self::markTestSkipped('This test can only run on non-Windows systems');
        }

        $this->commandTester->execute(
            [
                'requested-package-and-version' => [self::TEST_PACKAGE],
                '--with-php-config' => $phpConfigPath,
                '--skip-enable-extension' => true,
            ],
            ['verbosity' => BufferedOutput::VERBOSITY_VERY_VERBOSE],
        );

        $this->commandTester->assertCommandIsSuccessful();

        $outputString = $this->commandTester->getDisplay();

        if (
            preg_match('#^Install complete: (.*)$#m', $outputString, $matches)
            && array_key_exists(1, $matches)
            && $matches[1] !== ''
        ) {
            $this->lastInstalledBinary = $matches[1];
        }

        self::assertStringContainsString('Install complete: ', $outputString);
        self::assertStringNotContainsString('You must now add "extension=example_pie_extension" to your php.ini', $outputString);
    }

    #[RequiresOperatingSystemFamily('Windows')]
    public function testInstallCommandWillInstallCompatibleExtensionWindows(): void
    {
        $this->commandTester->execute([
            'requested-package-and-version' => [self::TEST_PACKAGE],
            '--skip-enable-extension' => true,
        ]);

        $this->commandTester->assertCommandIsSuccessful();

        $outputString = $this->commandTester->getDisplay();

        if (
            preg_match('#^Copied DLL to: (.*)$#m', $outputString, $matches)
            && array_key_exists(1, $matches)
            && $matches[1] !== ''
        ) {
            $this->lastInstalledBinary = $matches[1];
        }

        self::assertStringContainsString('Copied DLL to: ', $outputString);
        self::assertStringNotContainsString('You must now add "extension=example_pie_extension" to your php.ini', $outputString);
    }

    public function testInstallCommandWithNoDownloadInstallsFromPreviouslyDownloadedSource(): void
    {
        if (Platform::isWindows()) {
            self::markTestSkipped('Windows uses pre-packaged binaries rather than building from the downloaded source');
        }

        $downloadCommandTester = new CommandTester(Container::testFactory()->get(DownloadCommand::class));
        $downloadCommandTester->execute([
            'requested-package-and-version' => [self::TEST_PACKAGE . ':2.0.5'],
            '--no-cache' => true,
        ]);
        $downloadCommandTester->assertCommandIsSuccessful();
        if (! preg_match('/Extracted .* source to: (.+)$/m', $downloadCommandTester->getDisplay(), $extractedMatches)) {
            self::fail('Could not find the extracted source path in the download output');
        }

        $headerFile = trim($extractedMatches[1]) . '/php_example_pie_extension.h';
        file_put_contents($headerFile, str_replace('"2.0.5"', '"2.0.5-patched"', file_get_contents($headerFile)));

        $this->commandTester->execute([
            'requested-package-and-version' => [self::TEST_PACKAGE . ':2.0.5'],
            '--no-download' => true,
            '--skip-enable-extension' => true,
        ]);

        $this->commandTester->assertCommandIsSuccessful();
        if (! preg_match('/^Install complete: (.+)$/m', $this->commandTester->getDisplay(), $installedMatches)) {
            self::fail('Could not find the installed extension path in the install output');
        }

        $this->lastInstalledBinary = trim($installedMatches[1]);

        $phpProcess = new Process([PHP_BINARY, '-n', '-d', 'extension=' . $this->lastInstalledBinary, '-r', 'echo phpversion("example_pie_extension");']);
        $phpProcess->mustRun();
        self::assertSame('2.0.5-patched', $phpProcess->getOutput());
    }

    public function testInstallCommandWithNoDownloadFailsClearlyWhenNothingWasDownloaded(): void
    {
        $this->commandTester->execute([
            'requested-package-and-version' => [self::TEST_PACKAGE . ':2.0.5'],
            '--no-download' => true,
            '--skip-enable-extension' => true,
        ]);

        self::assertNotSame(0, $this->commandTester->getStatusCode());
        self::assertStringContainsString(
            self::TEST_PACKAGE . ':2.0.5 has not been downloaded; run "pie download ' . self::TEST_PACKAGE . ':2.0.5" first',
            $this->commandTester->getDisplay(),
        );
    }
}
