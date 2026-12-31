<?php

declare(strict_types=1);

namespace Php\PieUnitTest\SelfManage;

use Composer\Util\Filesystem;
use Php\Pie\Platform\PackageManager;
use Php\Pie\SelfManage\PieMess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function Safe\file_get_contents;
use function sys_get_temp_dir;
use function uniqid;

use const DIRECTORY_SEPARATOR;

#[CoversClass(PieMess::class)]
final class PieMessTest extends TestCase
{
    private string $workingDir;

    public function setUp(): void
    {
        parent::setUp();

        $this->workingDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('pie_mess_test', true) . DIRECTORY_SEPARATOR;
    }

    public function tearDown(): void
    {
        parent::tearDown();

        (new Filesystem())->remove($this->workingDir);
    }

    public function testNoSystemPackagesAreTrackedWhenFileDoesNotExist(): void
    {
        self::assertSame([], (new PieMess($this->workingDir))->systemPackagesInstalled(PackageManager::Apk));
    }

    public function testSystemPackagesInstalledAreRecordedPerPackageManager(): void
    {
        $mess = new PieMess($this->workingDir);

        $mess->recordSystemPackagesInstalled(PackageManager::Apk, ['build-base', 'libsodium-dev']);
        $mess->recordSystemPackagesInstalled(PackageManager::Apt, ['gcc']);

        self::assertSame(['build-base', 'libsodium-dev'], $mess->systemPackagesInstalled(PackageManager::Apk));
        self::assertSame(['gcc'], $mess->systemPackagesInstalled(PackageManager::Apt));
        self::assertSame([], $mess->systemPackagesInstalled(PackageManager::Dnf));

        self::assertJsonStringEqualsJsonString(
            '{"system_packages": {"apk": ["build-base", "libsodium-dev"], "apt-get": ["gcc"]}}',
            file_get_contents($this->workingDir . 'pie-mess.json'),
        );
    }

    public function testRecordingAlreadyTrackedSystemPackagesDoesNotDuplicateThem(): void
    {
        $mess = new PieMess($this->workingDir);

        $mess->recordSystemPackagesInstalled(PackageManager::Apk, ['build-base', 'libsodium-dev']);
        $mess->recordSystemPackagesInstalled(PackageManager::Apk, ['libsodium-dev', 'libzip-dev']);

        self::assertSame(['build-base', 'libsodium-dev', 'libzip-dev'], $mess->systemPackagesInstalled(PackageManager::Apk));
    }

    public function testNoExtensionsAreTrackedWhenFileDoesNotExist(): void
    {
        self::assertSame([], (new PieMess($this->workingDir))->extensionsInstalled());
    }

    public function testExtensionsInstalledAreRecordedAlongsideSystemPackages(): void
    {
        $mess = new PieMess($this->workingDir);

        $mess->recordSystemPackagesInstalled(PackageManager::Apk, ['libsodium-dev']);
        $mess->recordExtensionInstalled('/usr/lib/php85/modules/sodium.so');
        $mess->recordExtensionInstalled('/opt/php/lib/php/extensions/no-debug-non-zts-20240924/zip.so');

        self::assertSame(
            ['/usr/lib/php85/modules/sodium.so', '/opt/php/lib/php/extensions/no-debug-non-zts-20240924/zip.so'],
            $mess->extensionsInstalled(),
        );
        self::assertSame(['libsodium-dev'], $mess->systemPackagesInstalled(PackageManager::Apk));

        self::assertJsonStringEqualsJsonString(
            '{"system_packages": {"apk": ["libsodium-dev"]}, "extensions": ["/usr/lib/php85/modules/sodium.so", "/opt/php/lib/php/extensions/no-debug-non-zts-20240924/zip.so"]}',
            file_get_contents($this->workingDir . 'pie-mess.json'),
        );
    }

    public function testRecordingAlreadyTrackedExtensionDoesNotDuplicateIt(): void
    {
        $mess = new PieMess($this->workingDir);

        $mess->recordExtensionInstalled('/usr/lib/php85/modules/sodium.so');
        $mess->recordExtensionInstalled('/usr/lib/php85/modules/sodium.so');

        self::assertSame(['/usr/lib/php85/modules/sodium.so'], $mess->extensionsInstalled());
    }

    public function testForgettingSystemPackagesOnlyRemovesThoseGiven(): void
    {
        $mess = new PieMess($this->workingDir);

        $mess->recordSystemPackagesInstalled(PackageManager::Apk, ['build-base', 'libsodium-dev', 'libzip-dev']);
        $mess->recordSystemPackagesInstalled(PackageManager::Apt, ['gcc']);

        $mess->forgetSystemPackages(PackageManager::Apk, ['build-base', 'libzip-dev', 'never-tracked']);

        self::assertSame(['libsodium-dev'], $mess->systemPackagesInstalled(PackageManager::Apk));
        self::assertSame(['gcc'], $mess->systemPackagesInstalled(PackageManager::Apt));
    }

    public function testForgettingExtensionOnlyRemovesThatExtension(): void
    {
        $mess = new PieMess($this->workingDir);

        $mess->recordExtensionInstalled('/usr/lib/php85/modules/sodium.so');
        $mess->recordExtensionInstalled('/usr/lib/php85/modules/zip.so');

        $mess->forgetExtension('/usr/lib/php85/modules/sodium.so');

        self::assertSame(['/usr/lib/php85/modules/zip.so'], $mess->extensionsInstalled());
    }

    public function testForgettingEverythingLeavesAValidEmptyFile(): void
    {
        $mess = new PieMess($this->workingDir);

        $mess->recordSystemPackagesInstalled(PackageManager::Apk, ['libsodium-dev']);
        $mess->recordExtensionInstalled('/usr/lib/php85/modules/sodium.so');

        $mess->forgetSystemPackages(PackageManager::Apk, ['libsodium-dev']);
        $mess->forgetExtension('/usr/lib/php85/modules/sodium.so');

        self::assertJsonStringEqualsJsonString('{}', file_get_contents($this->workingDir . 'pie-mess.json'));

        $reloadedMess = new PieMess($this->workingDir);
        self::assertSame([], $reloadedMess->systemPackagesInstalled(PackageManager::Apk));
        self::assertSame([], $reloadedMess->extensionsInstalled());
    }
}
