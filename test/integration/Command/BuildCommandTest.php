<?php

declare(strict_types=1);

namespace Php\PieIntegrationTest\Command;

use Composer\Util\Http\ProxyManager;
use Composer\Util\Platform;
use Php\Pie\Command\BuildCommand;
use Php\Pie\Command\DownloadCommand;
use Php\Pie\Container;
use PHPUnit\Framework\Attributes\CoversClass;

use function str_contains;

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
}
