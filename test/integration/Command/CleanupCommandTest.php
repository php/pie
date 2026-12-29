<?php

declare(strict_types=1);

namespace Php\PieIntegrationTest\Command;

use Php\Pie\Command\CleanupCommand;
use Php\Pie\Container;
use Php\Pie\Platform;
use Php\Pie\Platform\PackageManager;
use Php\Pie\SelfManage\PieMess;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Console\Command\Command;

#[CoversClass(CleanupCommand::class)]
final class CleanupCommandTest extends IsolatedWorkingDirectoryTestCase
{
    public function testCleanupWithNothingTrackedSucceedsWithoutDoingAnything(): void
    {
        $commandTester = new CommandTester(Container::testFactory()->get(CleanupCommand::class));

        $commandTester->execute([]);

        $commandTester->assertCommandIsSuccessful();
        self::assertStringContainsString('Nothing to clean up.', $commandTester->getDisplay());
    }

    public function testCleanupRejectsUnsupportedPackageManagersAndKeepsTrackedPackages(): void
    {
        $pieMess = new PieMess(Platform::getPieBaseWorkingDirectory());
        $pieMess->recordSystemPackagesInstalled(PackageManager::Yum, ['libfoo-devel']);

        Container::testFactory();
        $commandTester = new CommandTester(new CleanupCommand(
            $pieMess,
            PackageManager::Yum,
            Container::testBuffer(),
        ));

        self::assertSame(Command::FAILURE, $commandTester->execute([]));
        self::assertStringContainsString('Yum is not yet supported for cleanup.', $commandTester->getDisplay());
        self::assertSame(['libfoo-devel'], $pieMess->systemPackagesInstalled(PackageManager::Yum));
    }
}
