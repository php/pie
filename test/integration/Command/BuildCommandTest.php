<?php

declare(strict_types=1);

namespace Php\PieIntegrationTest\Command;

use Composer\Util\Http\ProxyManager;
use Composer\Util\Platform;
use Php\Pie\Command\BuildCommand;
use Php\Pie\Command\DownloadCommand;
use Php\Pie\Container;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Process\Process;

use function Safe\file_get_contents;
use function Safe\file_put_contents;
use function Safe\preg_match;
use function str_contains;
use function str_replace;
use function trim;

use const PHP_BINARY;

#[CoversClass(BuildCommand::class)]
class BuildCommandTest extends IsolatedWorkingDirectoryTestCase
{
    private const TEST_PACKAGE = 'asgrim/example-pie-extension';

    private CommandTester $commandTester;

    public function setUp(): void
    {
        parent::setUp();

        $this->commandTester = new CommandTester(Container::testFactory()->get(BuildCommand::class));
    }

    protected function tearDown(): void
    {
        foreach (['http_proxy', 'https_proxy', 'COMPOSER_CACHE_DIR'] as $envName) {
            Platform::clearEnv($envName);
        }

        ProxyManager::reset();

        parent::tearDown();
    }

    public function testBuildCommandWillBuildTheExtension(): void
    {
        $this->commandTester->execute(['requested-package-and-version' => [self::TEST_PACKAGE]]);

        $this->commandTester->assertCommandIsSuccessful();

        $outputString = $this->commandTester->getDisplay();

        if (Platform::isWindows()) {
            self::assertStringContainsString('Found prebuilt archive', $outputString);

            return;
        }

        if (str_contains($outputString, 'Found prebuilt archive')) {
            self::assertStringContainsString('Found prebuilt archive', $outputString);
            self::assertStringContainsString('Pre-packaged binary found', $outputString);

            return;
        }

        self::assertStringContainsString('phpize complete.', $outputString);
        self::assertStringContainsString('Configure complete', $outputString);
        self::assertStringContainsString('Build complete:', $outputString);
    }

    public function testBuildCommandBuildsPreviouslyDownloadedExtensionWhenRepositoriesAreUnreachable(): void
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

        Platform::putEnv('http_proxy', 'http://127.0.0.1:9');
        Platform::putEnv('https_proxy', 'http://127.0.0.1:9');
        ProxyManager::reset();

        $this->commandTester->execute(['requested-package-and-version' => [self::TEST_PACKAGE . ':2.0.5']]);

        $this->commandTester->assertCommandIsSuccessful();
        self::assertStringContainsString('Build complete:', $this->commandTester->getDisplay());
    }

    public function testBuildCommandWithNoDownloadBuildsFromPreviouslyDownloadedSource(): void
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
        ]);

        $this->commandTester->assertCommandIsSuccessful();
        if (! preg_match('/Build complete: (.+)$/m', $this->commandTester->getDisplay(), $builtMatches)) {
            self::fail('Could not find the built extension path in the build output');
        }

        $phpProcess = new Process([PHP_BINARY, '-n', '-d', 'extension=' . trim($builtMatches[1]), '-r', 'echo phpversion("example_pie_extension");']);
        $phpProcess->mustRun();
        self::assertSame('2.0.5-patched', $phpProcess->getOutput());
    }

    public function testBuildCommandWithNoDownloadFailsClearlyWhenNothingWasDownloaded(): void
    {
        $this->commandTester->execute([
            'requested-package-and-version' => [self::TEST_PACKAGE . ':2.0.5'],
            '--no-download' => true,
        ]);

        self::assertNotSame(0, $this->commandTester->getStatusCode());
        self::assertStringContainsString(
            self::TEST_PACKAGE . ':2.0.5 has not been downloaded; run "pie download ' . self::TEST_PACKAGE . ':2.0.5" first',
            $this->commandTester->getDisplay(),
        );
    }
}
