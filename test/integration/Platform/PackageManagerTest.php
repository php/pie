<?php

declare(strict_types=1);

namespace Php\PieIntegrationTest\Platform;

use Composer\IO\BufferIO;
use Php\Pie\Platform\PackageManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Exception\ProcessFailedException;

use function getenv;
use function Safe\realpath;

use const PATH_SEPARATOR;

#[CoversClass(PackageManager::class)]
#[RequiresOperatingSystemFamily('Linux')]
final class PackageManagerTest extends TestCase
{
    private const FAKE_APK_PATH = __DIR__ . '/../../assets/fake-apk/';
    private const FAKE_APT_PATH = __DIR__ . '/../../assets/fake-apt/';

    /** @var array<array-key, mixed> */
    private array $oldEnv;

    public function setUp(): void
    {
        $this->oldEnv = $_ENV;
    }

    protected function tearDown(): void
    {
        $_ENV = $this->oldEnv;
    }

    public function testApkInstallCommandKeepsExistingVirtualPackageDependencies(): void
    {
        $this->useFakeBinaries(self::FAKE_APK_PATH . 'virtual-packages-installed');

        self::assertSame(
            ['apk', 'add', '--no-cache', '--virtual', '.php-pie-deps', 'libfoo-dev', 'make', 'libbar-dev', 'libnew-dev'],
            PackageManager::Apk->installCommand(['libnew-dev']),
        );
    }

    public function testApkKeepCommandKeepsExistingRuntimeDependencies(): void
    {
        $this->useFakeBinaries(self::FAKE_APK_PATH . 'virtual-packages-installed');

        self::assertSame(
            ['apk', 'add', '--no-cache', '--virtual', '.php-pie-runtime-deps', 'so:libexisting.so.1', 'so:libnew.so.1'],
            PackageManager::Apk->keepCommand(['so:libnew.so.1']),
        );
    }

    public function testApkRemoveCommandRebuildsVirtualPackageWithUntrackedDependencies(): void
    {
        $this->useFakeBinaries(self::FAKE_APK_PATH . 'virtual-packages-installed');

        self::assertSame(
            ['apk', 'add', '--no-cache', '--virtual', '.php-pie-deps', 'libbar-dev'],
            PackageManager::Apk->removeCommand(['libfoo-dev', 'make']),
        );
    }

    public function testApkRemoveCommandDeletesVirtualPackageWhenNothingIsLeft(): void
    {
        $this->useFakeBinaries(self::FAKE_APK_PATH . 'virtual-packages-installed');

        self::assertSame(
            ['apk', 'del', '--no-cache', '.php-pie-deps'],
            PackageManager::Apk->removeCommand(['libfoo-dev', 'make', 'libbar-dev']),
        );
    }

    public function testApkRemoveCommandDoesNothingWhenVirtualPackageIsNotInstalled(): void
    {
        $this->useFakeBinaries(self::FAKE_APK_PATH . 'virtual-packages-not-installed');

        self::assertNull(PackageManager::Apk->removeCommand(['libfoo-dev', 'make']));
    }

    public function testApkRuntimeLibrariesOnlyIncludeLibrariesProvidedByApkPackages(): void
    {
        $this->useFakeBinaries(self::FAKE_APK_PATH . 'virtual-packages-installed');
        $io = new BufferIO(verbosity: OutputInterface::VERBOSITY_VERBOSE);

        self::assertSame(
            ['so:libfoo.so.1'],
            PackageManager::Apk->runtimeLibrariesFor($io, ['/path/to/foo.so']),
        );

        $output = $io->getOutput();
        self::assertStringContainsString('Extension /path/to/foo.so needs: libfoo.so.1, libunpackaged.so.1, libc.musl-x86_64.so.1', $output);
        self::assertStringContainsString('libunpackaged.so.1 is not provided by an apk package, skipping', $output);
    }

    public function testApkRuntimeLibrariesSkipCoreSystemLibraries(): void
    {
        $this->useFakeBinaries(self::FAKE_APK_PATH . 'virtual-packages-installed');
        $io = new BufferIO(verbosity: OutputInterface::VERBOSITY_VERBOSE);

        self::assertNotContains(
            'so:libc.musl-x86_64.so.1',
            PackageManager::Apk->runtimeLibrariesFor($io, ['/path/to/foo.so']),
        );
        self::assertStringContainsString('libc.musl-x86_64.so.1 is a core system library, skipping', $io->getOutput());
    }

    public function testApkRuntimeLibrariesFailsWhenScanelfFails(): void
    {
        $this->useFakeBinaries(self::FAKE_APK_PATH . 'scanelf-fails');

        $this->expectException(ProcessFailedException::class);
        PackageManager::Apk->runtimeLibrariesFor(new BufferIO(), ['/path/to/foo.so']);
    }

    public function testAptRuntimeLibrariesOnlyIncludePackagesOwningTheLibraries(): void
    {
        $this->useFakeBinaries(self::FAKE_APT_PATH . 'packages-installed');
        $io = new BufferIO(verbosity: OutputInterface::VERBOSITY_VERBOSE);

        self::assertSame(
            ['libfoo1'],
            PackageManager::Apt->runtimeLibrariesFor($io, ['/path/to/foo.so']),
        );

        $output = $io->getOutput();
        self::assertStringContainsString(
            'Extension /path/to/foo.so needs: /fake/lib/libfoo.so.1, /fake/lib/libc.so.6, /fake/lib64/ld-fake.so.2',
            $output,
        );
        self::assertStringContainsString('/fake/lib64/ld-fake.so.2 is not provided by an apt package, skipping', $output);
    }

    public function testAptRuntimeLibrariesSkipCoreSystemLibraries(): void
    {
        $this->useFakeBinaries(self::FAKE_APT_PATH . 'packages-installed');
        $io = new BufferIO(verbosity: OutputInterface::VERBOSITY_VERBOSE);

        self::assertNotContains(
            'libc6',
            PackageManager::Apt->runtimeLibrariesFor($io, ['/path/to/foo.so']),
        );
        self::assertStringContainsString('/fake/lib/libc.so.6 is a core system library, skipping', $io->getOutput());
    }

    public function testAptRuntimeLibrariesFailsWhenLddFails(): void
    {
        $this->useFakeBinaries(self::FAKE_APT_PATH . 'ldd-fails');

        $this->expectException(ProcessFailedException::class);
        PackageManager::Apt->runtimeLibrariesFor(new BufferIO(), ['/path/to/foo.so']);
    }

    public function testAptRemoveCommandOnlyPurgesPackagesOrphanedByRemovingTrackedPackages(): void
    {
        $this->useFakeBinaries(self::FAKE_APT_PATH . 'packages-installed');

        self::assertSame(
            ['apt-get', 'purge', '-y', 'libfoo-dev', 'make', 'libfoo-common'],
            PackageManager::Apt->removeCommand(['libfoo-dev', 'make']),
        );
    }

    public function testAptRemoveCommandDoesNothingWhenNothingWouldBeRemoved(): void
    {
        $this->useFakeBinaries(self::FAKE_APT_PATH . 'nothing-to-remove');

        self::assertNull(PackageManager::Apt->removeCommand(['libfoo-dev', 'make']));
    }

    private function useFakeBinaries(string $path): void
    {
        $_ENV['PATH'] = realpath($path) . PATH_SEPARATOR . getenv('PATH');
    }
}
