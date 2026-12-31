<?php

declare(strict_types=1);

namespace Php\PieIntegrationTest\Command;

use Composer\IO\BufferIO;
use Php\Pie\Command\CleanupCommand;
use Php\Pie\Container;
use Php\Pie\Platform;
use Php\Pie\Platform\PackageManager;
use Php\Pie\SelfManage\PieMess;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Container\ContainerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

use function Safe\touch;
use function Safe\unlink;
use function substr_count;

use const DIRECTORY_SEPARATOR;

#[CoversClass(CleanupCommand::class)]
final class CleanupCommandTest extends IsolatedWorkingDirectoryTestCase
{
    private ContainerInterface $container;
    private PieMess $pieMess;
    /** @var non-empty-string */
    private string $extension;

    public function setUp(): void
    {
        parent::setUp();

        $this->container = Container::testFactory();

        $this->extension = Platform::getPieBaseWorkingDirectory() . DIRECTORY_SEPARATOR . 'foo.so';

        $this->pieMess = new PieMess(Platform::getPieBaseWorkingDirectory());
        $this->pieMess->recordSystemPackagesInstalled(PackageManager::Test, ['libfoo-dev', 'make']);
        $this->pieMess->recordExtensionInstalled($this->extension);
        touch($this->extension);
    }

    public function testCleanupWithNothingTrackedSucceedsWithoutDoingAnything(): void
    {
        $commandTester = new CommandTester($this->container->get(CleanupCommand::class));

        $commandTester->execute([]);

        $commandTester->assertCommandIsSuccessful();
        self::assertStringContainsString('Nothing to clean up.', $commandTester->getDisplay());
    }

    public function testCleanupRejectsUnsupportedPackageManagersAndKeepsTrackedPackages(): void
    {
        $this->pieMess->recordSystemPackagesInstalled(PackageManager::Yum, ['libfoo-devel']);

        $commandTester = new CommandTester(new CleanupCommand(
            $this->pieMess,
            PackageManager::Yum,
            Container::testBuffer(),
        ));

        self::assertSame(Command::FAILURE, $commandTester->execute([]));
        self::assertStringContainsString('Yum is not yet supported for cleanup.', $commandTester->getDisplay());
        self::assertSame(['libfoo-devel'], $this->pieMess->systemPackagesInstalled(PackageManager::Yum));
    }

    public function testCleanupKeepsRuntimeLibrariesAndRemovesTrackedPackages(): void
    {
        $io = new BufferIO();

        self::assertSame(
            Command::SUCCESS,
            (new CommandTester(new CleanupCommand($this->pieMess, PackageManager::Test, $io)))->execute([]),
        );

        $output = $io->getOutput();
        self::assertStringContainsString('Removed packages installed by PIE: libfoo-dev, make', $output);
        self::assertStringContainsString('Kept runtime libraries: test-runtime-for-foo.so', $output);
        self::assertStringNotContainsString('Running:', $output);
        self::assertStringNotContainsString('needs:', $output);

        self::assertSame([], $this->pieMess->systemPackagesInstalled(PackageManager::Test));
        self::assertSame([$this->extension], $this->pieMess->extensionsInstalled());
    }

    public function testVerboseCleanupShowsWhatEachExtensionNeedsAndTheCommandsRun(): void
    {
        $io = new BufferIO(verbosity: OutputInterface::VERBOSITY_VERBOSE);

        self::assertSame(
            Command::SUCCESS,
            (new CommandTester(new CleanupCommand($this->pieMess, PackageManager::Test, $io)))->execute([]),
        );

        $output = $io->getOutput();
        self::assertStringContainsString('Extension ' . $this->extension . ' needs: test-runtime-for-foo.so', $output);
        self::assertStringContainsString('Running: echo "fake keeping test-runtime-for-foo.so"', $output);
        self::assertStringContainsString('Running: echo "fake removing libfoo-dev, make"', $output);
        self::assertSame(1, substr_count($output, 'fake keeping test-runtime-for-foo.so'));
        self::assertSame(1, substr_count($output, 'fake removing libfoo-dev, make'));
    }

    public function testVeryVerboseCleanupShowsTheOutputOfTheCommandsRun(): void
    {
        $io = new BufferIO(verbosity: OutputInterface::VERBOSITY_VERY_VERBOSE);

        self::assertSame(
            Command::SUCCESS,
            (new CommandTester(new CleanupCommand($this->pieMess, PackageManager::Test, $io)))->execute([]),
        );

        $output = $io->getOutput();
        self::assertSame(2, substr_count($output, 'fake keeping test-runtime-for-foo.so'));
        self::assertSame(2, substr_count($output, 'fake removing libfoo-dev, make'));
    }

    public function testCleanupSkipsTrackedExtensionsThatNoLongerExist(): void
    {
        unlink($this->extension);
        $io = new BufferIO(verbosity: OutputInterface::VERBOSITY_VERBOSE);

        self::assertSame(
            Command::SUCCESS,
            (new CommandTester(new CleanupCommand($this->pieMess, PackageManager::Test, $io)))->execute([]),
        );

        $output = $io->getOutput();
        self::assertStringContainsString('Skipping ' . $this->extension . ', as it no longer exists.', $output);
        self::assertStringContainsString('No runtime libraries needed to be kept.', $output);
        self::assertStringNotContainsString('fake keeping', $output);
        self::assertSame([], $this->pieMess->systemPackagesInstalled(PackageManager::Test));
    }
}
