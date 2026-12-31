<?php

declare(strict_types=1);

namespace Php\PieIntegrationTest\DependencyResolver\DependencyInstaller;

use Composer\Composer;
use Composer\IO\BufferIO;
use Composer\Package\CompletePackage;
use Composer\Repository\PlatformRepository;
use Composer\Semver\VersionParser;
use Composer\Util\Filesystem;
use Php\Pie\DependencyResolver\DependencyInstaller\PrescanSystemDependencies;
use Php\Pie\DependencyResolver\DependencyInstaller\SystemDependenciesDefinition;
use Php\Pie\DependencyResolver\DependencyResolver;
use Php\Pie\DependencyResolver\DependencyStatus;
use Php\Pie\DependencyResolver\FetchDependencyStatuses;
use Php\Pie\DependencyResolver\Package;
use Php\Pie\DependencyResolver\RequestedPackageAndVersion;
use Php\Pie\DependencyResolver\ResolvedPackageRequest;
use Php\Pie\Platform\PackageManager;
use Php\Pie\Platform\TargetPlatform;
use Php\Pie\SelfManage\PieMess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function sys_get_temp_dir;
use function uniqid;

use const DIRECTORY_SEPARATOR;

#[CoversClass(PrescanSystemDependencies::class)]
final class PrescanSystemDependenciesTest extends TestCase
{
    private string $workingDir;

    public function setUp(): void
    {
        parent::setUp();

        $this->workingDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('pie_prescan_system_dependencies_test', true);
    }

    public function tearDown(): void
    {
        parent::tearDown();

        (new Filesystem())->remove($this->workingDir);
    }

    public function testInstalledSystemDependencyPackagesAreRecordedInPieMess(): void
    {
        $pieMess = new PieMess($this->workingDir);

        $request         = new RequestedPackageAndVersion('foo/foo', null);
        $composerPackage = new CompletePackage('foo/foo', '1.0.0.0', '1.0.0');

        $dependencyResolver = $this->createMock(DependencyResolver::class);
        $dependencyResolver
            ->method('__invoke')
            ->willReturn(new ResolvedPackageRequest(Package::fromComposerCompletePackage($composerPackage), $request));

        $fetchDependencyStatuses = $this->createMock(FetchDependencyStatuses::class);
        $fetchDependencyStatuses
            ->method('__invoke')
            ->willReturn([
                new DependencyStatus('lib-foo', (new VersionParser())->parseConstraints('^1.0'), null),
            ]);

        $scanner = new PrescanSystemDependencies(
            $dependencyResolver,
            $fetchDependencyStatuses,
            new SystemDependenciesDefinition([
                'foo' => [PackageManager::Test->value => 'libfoo-dev'],
            ]),
            PackageManager::Test,
            new BufferIO(),
            $pieMess,
        );

        ($scanner)(
            $this->createMock(Composer::class),
            $this->createMock(TargetPlatform::class),
            $this->createMock(PlatformRepository::class),
            $request,
            true,
        );

        self::assertSame(['libfoo-dev'], $pieMess->systemPackagesInstalled(PackageManager::Test));
    }
}
