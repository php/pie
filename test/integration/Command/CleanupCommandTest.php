<?php

declare(strict_types=1);

namespace Php\PieIntegrationTest\Command;

use Php\Pie\Command\CleanupCommand;
use Php\Pie\Container;
use PHPUnit\Framework\Attributes\CoversClass;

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
}
