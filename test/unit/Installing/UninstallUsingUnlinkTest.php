<?php

declare(strict_types=1);

namespace Php\PieUnitTest\Installing;

use Composer\Package\CompletePackageInterface;
use Composer\Util\Filesystem;
use Php\Pie\ComposerIntegration\InstalledJsonMetadata;
use Php\Pie\DependencyResolver\Package;
use Php\Pie\ExtensionName;
use Php\Pie\ExtensionType;
use Php\Pie\Installing\PackageMetadataMissing;
use Php\Pie\Installing\UninstallUsingUnlink;
use Php\Pie\Platform\Architecture;
use Php\Pie\Platform\OperatingSystem;
use Php\Pie\Platform\OperatingSystemFamily;
use Php\Pie\Platform\TargetPhp\PhpBinaryPath;
use Php\Pie\Platform\TargetPlatform;
use Php\Pie\Platform\ThreadSafetyMode;
use Php\Pie\SelfManage\PieMess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function getenv;
use function Safe\file_put_contents;
use function Safe\hash_file;
use function Safe\mkdir;
use function Safe\putenv;
use function sys_get_temp_dir;
use function uniqid;

use const DIRECTORY_SEPARATOR;

#[CoversClass(UninstallUsingUnlink::class)]
final class UninstallUsingUnlinkTest extends TestCase
{
    public function testMissingMetadataThrowsException(): void
    {
        $phpBinaryPath = $this->createMock(PhpBinaryPath::class);
        $phpBinaryPath->expects(self::any())
            ->method('extensionPath')
            ->willReturn('/foo/bar');

        $targetPlatform = new TargetPlatform(
            OperatingSystem::NonWindows,
            OperatingSystemFamily::Linux,
            $phpBinaryPath,
            Architecture::x86,
            ThreadSafetyMode::ThreadSafe,
            1,
            null,
            null,
        );

        $composerPackage = $this->createMock(CompletePackageInterface::class);
        $composerPackage
            ->method('getExtra')
            ->willReturn([]);

        $package = new Package(
            $composerPackage,
            ExtensionType::PhpModule,
            ExtensionName::normaliseFromString('foobar'),
            'foobar/foobar',
            '1.2.3',
            null,
        );

        $pieMess = $this->createMock(PieMess::class);
        $pieMess->expects(self::never())->method('forgetExtension');

        $this->expectException(PackageMetadataMissing::class);
        $this->expectExceptionMessage('PIE metadata was missing for package foobar/foobar. Missing metadata keys: pie-installed-binary, pie-installed-binary-checksum');
        (new UninstallUsingUnlink($pieMess))($targetPlatform, $package);
    }

    public function testBinaryFileIsRemoved(): void
    {
        $fakeExtensionPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('pie_uninstall_binary_test_', true);
        mkdir($fakeExtensionPath, recursive: true);
        $extensionFile = $fakeExtensionPath . DIRECTORY_SEPARATOR . 'foobar.so';
        file_put_contents($extensionFile, 'test content');
        $testHash = hash_file('sha256', $extensionFile);

        $phpBinaryPath = $this->createMock(PhpBinaryPath::class);
        $phpBinaryPath->expects(self::any())
            ->method('extensionPath')
            ->willReturn($fakeExtensionPath);

        $targetPlatform = new TargetPlatform(
            OperatingSystem::NonWindows,
            OperatingSystemFamily::Linux,
            $phpBinaryPath,
            Architecture::x86,
            ThreadSafetyMode::ThreadSafe,
            1,
            null,
            null,
        );

        $composerPackage = $this->createMock(CompletePackageInterface::class);
        $composerPackage
            ->method('getExtra')
            ->willReturn([
                InstalledJsonMetadata::KEY_INSTALLED_BINARY => $extensionFile,
                InstalledJsonMetadata::KEY_BINARY_CHECKSUM => $testHash,
            ]);

        $package = new Package(
            $composerPackage,
            ExtensionType::PhpModule,
            ExtensionName::normaliseFromString('foobar'),
            'foobar/foobar',
            '1.2.3',
            null,
        );

        $pieMess = $this->createMock(PieMess::class);
        $pieMess->expects(self::once())->method('forgetExtension')->with($extensionFile);

        $uninstalled = (new UninstallUsingUnlink($pieMess))($targetPlatform, $package);

        self::assertSame($extensionFile, $uninstalled->filePath);
        self::assertFileDoesNotExist($extensionFile);
        (new Filesystem())->remove($fakeExtensionPath);
    }

    public function testBinaryFileIsRemovedOnWindows(): void
    {
        $fakeExtensionPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('pie_uninstall_binary_test_', true);
        mkdir($fakeExtensionPath, recursive: true);
        $extensionFile = $fakeExtensionPath . DIRECTORY_SEPARATOR . 'php_foobar.dll';
        file_put_contents($extensionFile, 'test content');
        $testHash = hash_file('sha256', $extensionFile);

        $phpBinaryPath = $this->createMock(PhpBinaryPath::class);
        $phpBinaryPath->expects(self::any())
            ->method('extensionPath')
            ->willReturn($fakeExtensionPath);

        $targetPlatform = new TargetPlatform(
            OperatingSystem::Windows,
            OperatingSystemFamily::Windows,
            $phpBinaryPath,
            Architecture::x86_64,
            ThreadSafetyMode::ThreadSafe,
            1,
            null,
            null,
        );

        $composerPackage = $this->createMock(CompletePackageInterface::class);
        $composerPackage
            ->method('getExtra')
            ->willReturn([
                InstalledJsonMetadata::KEY_INSTALLED_BINARY => $extensionFile,
                InstalledJsonMetadata::KEY_BINARY_CHECKSUM => $testHash,
            ]);

        $package = new Package(
            $composerPackage,
            ExtensionType::PhpModule,
            ExtensionName::normaliseFromString('foobar'),
            'foobar/foobar',
            '1.2.3',
            null,
        );

        $pieMess = $this->createMock(PieMess::class);
        $pieMess->expects(self::once())->method('forgetExtension')->with($extensionFile);

        $uninstalled = (new UninstallUsingUnlink($pieMess))($targetPlatform, $package);

        self::assertSame($extensionFile, $uninstalled->filePath);
        self::assertFileDoesNotExist($extensionFile);
        (new Filesystem())->remove($fakeExtensionPath);
    }

    public function testBinaryFileIsRemovedWhenInstallRootUsed(): void
    {
        $installRoot    = '/tmp/' . uniqid('pie-test-install-root-', true);
        $oldInstallRoot = getenv('INSTALL_ROOT');
        putenv('INSTALL_ROOT=' . $installRoot);

        $fakeExtensionPath = $installRoot . DIRECTORY_SEPARATOR . 'exts';
        mkdir($fakeExtensionPath, recursive: true);
        $extensionFile = $fakeExtensionPath . DIRECTORY_SEPARATOR . 'foobar.so';
        file_put_contents($extensionFile, 'test content');
        $testHash = hash_file('sha256', $extensionFile);

        $phpBinaryPath = $this->createMock(PhpBinaryPath::class);
        $phpBinaryPath->expects(self::any())
            ->method('extensionPath')
            ->willReturn($fakeExtensionPath);

        $targetPlatform = new TargetPlatform(
            OperatingSystem::NonWindows,
            OperatingSystemFamily::Linux,
            $phpBinaryPath,
            Architecture::x86,
            ThreadSafetyMode::ThreadSafe,
            1,
            null,
            null,
        );

        $composerPackage = $this->createMock(CompletePackageInterface::class);
        $composerPackage
            ->method('getExtra')
            ->willReturn([
                InstalledJsonMetadata::KEY_INSTALLED_BINARY => $extensionFile,
                InstalledJsonMetadata::KEY_BINARY_CHECKSUM => $testHash,
            ]);

        $package = new Package(
            $composerPackage,
            ExtensionType::PhpModule,
            ExtensionName::normaliseFromString('foobar'),
            'foobar/foobar',
            '1.2.3',
            null,
        );

        $pieMess = $this->createMock(PieMess::class);
        $pieMess->expects(self::once())->method('forgetExtension')->with($extensionFile);

        $uninstalled = (new UninstallUsingUnlink($pieMess))($targetPlatform, $package);

        self::assertSame($extensionFile, $uninstalled->filePath);
        self::assertFileDoesNotExist($extensionFile);
        (new Filesystem())->remove($fakeExtensionPath);

        (new Filesystem())->remove($installRoot);
        putenv('INSTALL_ROOT=' . $oldInstallRoot);
    }

    public function testExtensionPathInMetadataNotMatchingConventionWillThrowException(): void
    {
        $fakeExtensionPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('pie_uninstall_binary_test_', true);
        mkdir($fakeExtensionPath, recursive: true);
        $extensionFile = $fakeExtensionPath . DIRECTORY_SEPARATOR . 'foobar.so';
        file_put_contents($extensionFile, 'test content');
        $testHash = hash_file('sha256', $extensionFile);

        $phpBinaryPath = $this->createMock(PhpBinaryPath::class);
        $phpBinaryPath->expects(self::any())
            ->method('extensionPath')
            ->willReturn('/different/expected/ext/path');

        $targetPlatform = new TargetPlatform(
            OperatingSystem::NonWindows,
            OperatingSystemFamily::Linux,
            $phpBinaryPath,
            Architecture::x86,
            ThreadSafetyMode::ThreadSafe,
            1,
            null,
            null,
        );

        $composerPackage = $this->createMock(CompletePackageInterface::class);
        $composerPackage
            ->method('getExtra')
            ->willReturn([
                InstalledJsonMetadata::KEY_INSTALLED_BINARY => $extensionFile,
                InstalledJsonMetadata::KEY_BINARY_CHECKSUM => $testHash,
            ]);

        $package = new Package(
            $composerPackage,
            ExtensionType::PhpModule,
            ExtensionName::normaliseFromString('foobar'),
            'foobar/foobar',
            '1.2.3',
            null,
        );

        $pieMess = $this->createMock(PieMess::class);
        $pieMess->expects(self::never())->method('forgetExtension');

        try {
            (new UninstallUsingUnlink($pieMess))($targetPlatform, $package);
            self::fail('Expected exception was NOT thrown');
        } catch (RuntimeException $e) {
            self::assertSame(
                'Stored metadata path "' . $extensionFile . '" did not match expected path "/different/expected/ext/path' . DIRECTORY_SEPARATOR . 'foobar.so"',
                $e->getMessage(),
            );
        }

        self::assertFileExists($extensionFile);
        (new Filesystem())->remove($fakeExtensionPath);
    }
}
