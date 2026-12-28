<?php

declare(strict_types=1);

namespace Php\PieUnitTest\Platform;

use Composer\IO\BufferIO;
use Composer\Util\Filesystem;
use Php\Pie\Platform\PackageManager;
use Php\Pie\SelfManage\PieMess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Exception\ProcessFailedException;

use function sys_get_temp_dir;
use function uniqid;

use const DIRECTORY_SEPARATOR;

#[CoversClass(PackageManager::class)]
final class PackageManagerTest extends TestCase
{
    public function testInstallCommand(): void
    {
        self::assertSame(
            ['echo', '"fake installing a, b"'],
            PackageManager::Test->installCommand(['a', 'b']),
        );
        self::assertSame(
            ['apt-get', 'install', '-y', '--no-install-recommends', '--no-install-suggests', 'a', 'b'],
            PackageManager::Apt->installCommand(['a', 'b']),
        );
        self::assertSame(
            ['apk', 'add', '--no-cache', '--virtual', '.php-pie-deps', 'a', 'b'],
            PackageManager::Apk->installCommand(['a', 'b']),
        );
        self::assertSame(
            ['dnf', 'install', '-y', 'a', 'b'],
            PackageManager::Dnf->installCommand(['a', 'b']),
        );
        self::assertSame(
            ['microdnf', 'install', '-y', 'a', 'b'],
            PackageManager::Microdnf->installCommand(['a', 'b']),
        );
        self::assertSame(
            ['yum', 'install', '-y', 'a', 'b'],
            PackageManager::Yum->installCommand(['a', 'b']),
        );
        self::assertSame(
            ['brew', 'install', 'a', 'b'],
            PackageManager::Brew->installCommand(['a', 'b']),
        );
    }

    public function testInstallWithYumWritesDeprecationWarning(): void
    {
        $io = new BufferIO();

        try {
            PackageManager::Yum->install($io, ['some-package-that-does-not-exist'], $this->createMock(PieMess::class));
        } catch (ProcessFailedException) {
            // Expected
        }

        self::assertStringContainsString('deprecated', $io->getOutput());
    }

    public function testSuccessfulInstallIsRecordedInPieMess(): void
    {
        $workingDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('pie_package_manager_test', true);
        $mess       = new PieMess($workingDir);

        try {
            PackageManager::Test->install(new BufferIO(), ['a', 'b'], $mess);

            self::assertSame(['a', 'b'], $mess->systemPackagesInstalled(PackageManager::Test));
        } finally {
            (new Filesystem())->remove($workingDir);
        }
    }

    public function testFailedInstallIsNotRecordedInPieMess(): void
    {
        $workingDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('pie_package_manager_test', true);
        $mess       = new PieMess($workingDir);

        try {
            try {
                PackageManager::Yum->install(new BufferIO(), ['some-package-that-does-not-exist'], $mess);
            } catch (ProcessFailedException) {
                // Expected
            }

            self::assertSame([], $mess->systemPackagesInstalled(PackageManager::Yum));
        } finally {
            (new Filesystem())->remove($workingDir);
        }
    }
}
