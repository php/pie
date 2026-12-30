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
        $this->useFakeApk('virtual-packages-installed');

        self::assertSame(
            ['apk', 'add', '--no-cache', '--virtual', '.php-pie-deps', 'libfoo-dev', 'make', 'libbar-dev', 'libnew-dev'],
            PackageManager::Apk->installCommand(['libnew-dev']),
        );
    }

    public function testApkKeepCommandKeepsExistingRuntimeDependencies(): void
    {
        $this->useFakeApk('virtual-packages-installed');

        self::assertSame(
            ['apk', 'add', '--no-cache', '--virtual', '.php-pie-runtime-deps', 'so:libexisting.so.1', 'so:libnew.so.1'],
            PackageManager::Apk->keepCommand(['so:libnew.so.1']),
        );
    }

    public function testApkRemoveCommandRebuildsVirtualPackageWithUntrackedDependencies(): void
    {
        $this->useFakeApk('virtual-packages-installed');

        self::assertSame(
            ['apk', 'add', '--no-cache', '--virtual', '.php-pie-deps', 'libbar-dev'],
            PackageManager::Apk->removeCommand(['libfoo-dev', 'make']),
        );
    }

    public function testApkRemoveCommandDeletesVirtualPackageWhenNothingIsLeft(): void
    {
        $this->useFakeApk('virtual-packages-installed');

        self::assertSame(
            ['apk', 'del', '--no-cache', '.php-pie-deps'],
            PackageManager::Apk->removeCommand(['libfoo-dev', 'make', 'libbar-dev']),
        );
    }

    public function testApkRemoveCommandDoesNothingWhenVirtualPackageIsNotInstalled(): void
    {
        $this->useFakeApk('virtual-packages-not-installed');

        self::assertNull(PackageManager::Apk->removeCommand(['libfoo-dev', 'make']));
    }

    public function testApkRuntimeLibrariesOnlyIncludeLibrariesProvidedByApkPackages(): void
    {
        $this->useFakeApk('virtual-packages-installed');
        $io = new BufferIO(verbosity: OutputInterface::VERBOSITY_VERBOSE);

        self::assertSame(
            ['so:libfoo.so.1'],
            PackageManager::Apk->runtimeLibrariesFor($io, ['/path/to/foo.so']),
        );

        $output = $io->getOutput();
        self::assertStringContainsString('Extension /path/to/foo.so needs: libfoo.so.1, libc.musl-x86_64.so.1', $output);
        self::assertStringContainsString('libc.musl-x86_64.so.1 is not provided by an apk package, skipping', $output);
    }

    public function testApkRuntimeLibrariesFailsWhenScanelfFails(): void
    {
        $this->useFakeApk('scanelf-fails');

        $this->expectException(ProcessFailedException::class);
        PackageManager::Apk->runtimeLibrariesFor(new BufferIO(), ['/path/to/foo.so']);
    }

    private function useFakeApk(string $scenario): void
    {
        $_ENV['PATH'] = realpath(self::FAKE_APK_PATH . $scenario) . PATH_SEPARATOR . getenv('PATH');
    }
}
