<?php

declare(strict_types=1);

namespace Php\PieIntegrationTest\SelfManage\BuildTools;

use Composer\IO\BufferIO;
use Composer\Util\Filesystem;
use Php\Pie\Platform\Architecture;
use Php\Pie\Platform\OperatingSystem;
use Php\Pie\Platform\OperatingSystemFamily;
use Php\Pie\Platform\PackageManager;
use Php\Pie\Platform\TargetPhp\PhpBinaryPath;
use Php\Pie\Platform\TargetPlatform;
use Php\Pie\Platform\ThreadSafetyMode;
use Php\Pie\SelfManage\BuildTools\BinaryBuildToolFinder;
use Php\Pie\SelfManage\BuildTools\CheckAllBuildTools;
use Php\Pie\SelfManage\PieMess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function sys_get_temp_dir;
use function uniqid;

use const DIRECTORY_SEPARATOR;

#[CoversClass(CheckAllBuildTools::class)]
final class CheckAllBuildToolsTest extends TestCase
{
    private string $workingDir;

    public function setUp(): void
    {
        parent::setUp();

        $this->workingDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('pie_check_all_build_tools_test', true);
    }

    public function tearDown(): void
    {
        parent::tearDown();

        (new Filesystem())->remove($this->workingDir);
    }

    public function testInstalledBuildToolPackagesAreRecordedInPieMess(): void
    {
        $pieMess = new PieMess($this->workingDir);

        $checkAllBuildTools = new CheckAllBuildTools([
            new BinaryBuildToolFinder('pie-build-tool-that-does-not-exist', [PackageManager::Test->value => 'some-build-tool-package']),
        ], $pieMess);

        $checkAllBuildTools->check(
            new BufferIO(),
            PackageManager::Test,
            new TargetPlatform(
                OperatingSystem::NonWindows,
                OperatingSystemFamily::Linux,
                PhpBinaryPath::fromCurrentProcess(),
                Architecture::x86_64,
                ThreadSafetyMode::NonThreadSafe,
                1,
                null,
                null,
            ),
            true,
        );

        self::assertSame(['some-build-tool-package'], $pieMess->systemPackagesInstalled(PackageManager::Test));
    }
}
