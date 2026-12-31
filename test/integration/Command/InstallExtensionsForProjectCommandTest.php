<?php

declare(strict_types=1);

namespace Php\PieIntegrationTest\Command;

use Composer\Composer;
use Composer\IO\IOInterface;
use Composer\Package\Link;
use Composer\Package\RootPackage;
use Composer\Repository\InstalledArrayRepository;
use Composer\Repository\RepositoryManager;
use Composer\Semver\Constraint\Constraint;
use Composer\Semver\Constraint\MatchAllConstraint;
use Composer\Semver\Constraint\MultiConstraint;
use Composer\Util\HttpDownloader;
use DateTimeZone;
use Php\Pie\Command\InstallExtensionsForProjectCommand;
use Php\Pie\ComposerIntegration\MinimalHelperSet;
use Php\Pie\ComposerIntegration\PieJsonEditor;
use Php\Pie\ComposerIntegration\QuieterConsoleIO;
use Php\Pie\Container;
use Php\Pie\DependencyResolver\RequestedPackageAndVersion;
use Php\Pie\ExtensionType;
use Php\Pie\Installing\InstallForPhpProject\CachedPackageMap;
use Php\Pie\Installing\InstallForPhpProject\CheckExtensionStatus;
use Php\Pie\Installing\InstallForPhpProject\ComposerFactoryForProject;
use Php\Pie\Installing\InstallForPhpProject\DetermineExtensionsRequired;
use Php\Pie\Installing\InstallForPhpProject\ExtensionToPackageSelections;
use Php\Pie\Installing\InstallForPhpProject\FetchReferencePackageMap;
use Php\Pie\Installing\InstallForPhpProject\FindMatchingPackages;
use Php\Pie\Installing\InstallForPhpProject\InstallPiePackageFromPath;
use Php\Pie\Installing\InstallForPhpProject\InstallSelectedPackage;
use Php\Pie\Installing\InstallForPhpProject\SelectPackageForExtension;
use Php\Pie\Platform\InstalledPiePackages;
use Php\Pie\Platform\PiePackageList;
use Php\Pie\Settings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\HelperSet;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\BufferedOutput;

use function Safe\getcwd;

#[CoversClass(InstallExtensionsForProjectCommand::class)]
final class InstallExtensionsForProjectCommandTest extends TestCase
{
    private CommandTester $commandTester;
    private ComposerFactoryForProject&MockObject $composerFactoryForProject;
    private FindMatchingPackages&MockObject $findMatchingPackages;
    private InstalledPiePackages&MockObject $installedPiePackages;
    private InstallSelectedPackage&MockObject $installSelectedPackage;
    private QuestionHelper&MockObject $questionHelper;
    private InstallPiePackageFromPath&MockObject $installPiePackage;

    public function setUp(): void
    {
        parent::setUp();

        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->willReturnCallback(
            /** @param class-string $service */
            function (string $service): mixed {
                /** @var class-string $service */
                return match ($service) {
                    QuieterConsoleIO::class => new QuieterConsoleIO(
                        new ArrayInput([]),
                        new BufferedOutput(),
                        new MinimalHelperSet(['question' => new QuestionHelper()]),
                    ),
                    default => $this->createMock($service),
                };
            },
        );

        $this->composerFactoryForProject = $this->createMock(ComposerFactoryForProject::class);
        $this->findMatchingPackages      = $this->createMock(FindMatchingPackages::class);
        $this->installedPiePackages      = $this->createMock(InstalledPiePackages::class);
        $this->installSelectedPackage    = $this->createMock(InstallSelectedPackage::class);
        $this->installPiePackage         = $this->createMock(InstallPiePackageFromPath::class);
        $this->questionHelper            = $this->createMock(QuestionHelper::class);

        $clock    = new MockClock('2026-10-20 15:00:00', new DateTimeZone('UTC'));
        $settings = $this->createMock(Settings::class);
        $settings->method('packageMap')->willReturn(new CachedPackageMap(
            ExtensionToPackageSelections::fromArrayMap([]),
            '"etag123"',
            $clock->now()->modify('+1 hour'),
        ));

        Container::testFactory();
        $cmd = new InstallExtensionsForProjectCommand(
            $this->composerFactoryForProject,
            new DetermineExtensionsRequired(),
            $this->installedPiePackages,
            new CheckExtensionStatus(Container::testBuffer()),
            new SelectPackageForExtension($this->findMatchingPackages, Container::testBuffer()),
            $this->installSelectedPackage,
            $this->installPiePackage,
            new FetchReferencePackageMap($this->createMock(HttpDownloader::class), $settings, $clock),
            $container,
            Container::testBuffer(),
        );
        $cmd->setHelperSet(new HelperSet([
            'question' => $this->questionHelper,
        ]));
        $this->commandTester = new CommandTester($cmd);
    }

    public function testInstallingExtensionsForPhpProject(): void
    {
        $rootPackage = new RootPackage('my/project', '1.2.3.0', '1.2.3');
        $rootPackage->setRequires([
            'ext-standard' => new Link('my/project', 'ext-standard', new MatchAllConstraint(), Link::TYPE_REQUIRE, '*'),
            'ext-spl' => new Link('my/project', 'ext-spl', new MatchAllConstraint(), Link::TYPE_REQUIRE, '*'),
            'ext-foobar' => new Link('my/project', 'ext-foobar', new MultiConstraint([
                new Constraint('>=', '1.2.0.0-dev'),
                new Constraint('<', '2.0.0.0-dev'),
            ]), Link::TYPE_REQUIRE, '^1.2'),
        ]);
        $this->composerFactoryForProject->method('rootPackage')->willReturn($rootPackage);

        $installedRepository = new InstalledArrayRepository([$rootPackage]);

        $repositoryManager = $this->createMock(RepositoryManager::class);
        $repositoryManager->method('getLocalRepository')->willReturn($installedRepository);

        $composer = $this->createMock(Composer::class);
        $composer->method('getPackage')->willReturn($rootPackage);
        $composer->method('getRepositoryManager')->willReturn($repositoryManager);

        $this->composerFactoryForProject->method('composer')->willReturn($composer);

        $this->findMatchingPackages->method('byProvider')->willReturn([
            ['name' => 'vendor1/foobar', 'description' => 'The official foobar implementation'],
        ]);

        $this->questionHelper->method('ask')->willReturn('vendor1/foobar: The official foobar implementation');

        $this->installSelectedPackage->expects(self::once())
            ->method('withSubCommand')
            ->with(
                [
                    new RequestedPackageAndVersion(
                        'vendor1/foobar',
                        '^1.2',
                    ),
                ],
                self::isInstanceOf(Command::class),
                self::isInstanceOf(InputInterface::class),
            )
            ->willReturn(0);

        $this->installedPiePackages->method('allPiePackages')->willReturn(new PiePackageList([]));

        $this->commandTester->execute(
            ['--select' => ['foobar=vendor1/foobar']],
            ['verbosity' => BufferedOutput::VERBOSITY_VERY_VERBOSE],
        );

        $outputString = $this->commandTester->getDisplay();

        $this->commandTester->assertCommandIsSuccessful($outputString);
        self::assertStringContainsString('Checking extensions for your project my/project', $outputString);
        self::assertStringContainsString('requires: ext-standard:* ✅ Already installed', $outputString);
        self::assertStringContainsString('requires: ext-spl:* ✅ Already installed', $outputString);
        self::assertStringContainsString('requires: ext-foobar:^1.2 🚫 Missing', $outputString);
    }

    public function testInstallingExtensionsForPhpProjectIncludesDevRequiresByDefault(): void
    {
        $rootPackage = new RootPackage('my/project', '1.2.3.0', '1.2.3');
        $rootPackage->setRequires([
            'ext-standard' => new Link('my/project', 'ext-standard', new MatchAllConstraint(), Link::TYPE_REQUIRE, '*'),
        ]);
        $rootPackage->setDevRequires([
            'ext-foobar' => new Link('my/project', 'ext-foobar', new MatchAllConstraint(), Link::TYPE_DEV_REQUIRE, '*'),
        ]);
        $this->composerFactoryForProject->method('rootPackage')->willReturn($rootPackage);

        $installedRepository = new InstalledArrayRepository([$rootPackage]);

        $repositoryManager = $this->createMock(RepositoryManager::class);
        $repositoryManager->method('getLocalRepository')->willReturn($installedRepository);

        $composer = $this->createMock(Composer::class);
        $composer->method('getPackage')->willReturn($rootPackage);
        $composer->method('getRepositoryManager')->willReturn($repositoryManager);

        $this->composerFactoryForProject->method('composer')->willReturn($composer);

        $this->installedPiePackages->method('allPiePackages')->willReturn(new PiePackageList([]));

        $this->commandTester->execute(
            [],
            ['verbosity' => BufferedOutput::VERBOSITY_VERY_VERBOSE],
        );

        $outputString = $this->commandTester->getDisplay();

        self::assertStringContainsString('Checking extensions for your project my/project', $outputString);
        self::assertStringContainsString('requires: ext-standard:* ✅ Already installed', $outputString);
        self::assertStringContainsString('ext-foobar:* 🚫 Missing', $outputString);
    }

    public function testInstallingExtensionsForPhpProjectExcludesDevRequiresWhenNoDevOptionSet(): void
    {
        $rootPackage = new RootPackage('my/project', '1.2.3.0', '1.2.3');
        $rootPackage->setRequires([
            'ext-standard' => new Link('my/project', 'ext-standard', new MatchAllConstraint(), Link::TYPE_REQUIRE, '*'),
        ]);
        $rootPackage->setDevRequires([
            'ext-foobar' => new Link('my/project', 'ext-foobar', new MatchAllConstraint(), Link::TYPE_DEV_REQUIRE, '*'),
        ]);
        $this->composerFactoryForProject->method('rootPackage')->willReturn($rootPackage);

        $installedRepository = new InstalledArrayRepository([$rootPackage]);

        $repositoryManager = $this->createMock(RepositoryManager::class);
        $repositoryManager->method('getLocalRepository')->willReturn($installedRepository);

        $composer = $this->createMock(Composer::class);
        $composer->method('getPackage')->willReturn($rootPackage);
        $composer->method('getRepositoryManager')->willReturn($repositoryManager);

        $this->composerFactoryForProject->method('composer')->willReturn($composer);

        $this->installedPiePackages->method('allPiePackages')->willReturn(new PiePackageList([]));

        $this->commandTester->execute(
            ['--no-dev' => true],
            ['verbosity' => BufferedOutput::VERBOSITY_VERY_VERBOSE],
        );

        $outputString = $this->commandTester->getDisplay();

        $this->commandTester->assertCommandIsSuccessful($outputString);
        self::assertStringContainsString('Checking extensions for your project my/project', $outputString);
        self::assertStringContainsString('requires: ext-standard:* ✅ Already installed', $outputString);
        self::assertStringNotContainsString('ext-foobar', $outputString);
    }

    public function testInstallingExtensionsForPhpProjectWithMultipleMatches(): void
    {
        $rootPackage = new RootPackage('my/project', '1.2.3.0', '1.2.3');
        $rootPackage->setRequires([
            'ext-standard' => new Link('my/project', 'ext-standard', new MatchAllConstraint(), Link::TYPE_REQUIRE, '*'),
            'ext-foobar' => new Link('my/project', 'ext-foobar', new MultiConstraint([
                new Constraint('>=', '1.2.0.0-dev'),
                new Constraint('<', '2.0.0.0-dev'),
            ]), Link::TYPE_REQUIRE, '^1.2'),
        ]);
        $this->composerFactoryForProject->method('rootPackage')->willReturn($rootPackage);

        $installedRepository = new InstalledArrayRepository([$rootPackage]);

        $repositoryManager = $this->createMock(RepositoryManager::class);
        $repositoryManager->method('getLocalRepository')->willReturn($installedRepository);

        $composer = $this->createMock(Composer::class);
        $composer->method('getPackage')->willReturn($rootPackage);
        $composer->method('getRepositoryManager')->willReturn($repositoryManager);

        $this->composerFactoryForProject->method('composer')->willReturn($composer);

        $this->findMatchingPackages->method('byProvider')->willReturn([
            ['name' => 'vendor1/foobar', 'description' => 'The official foobar implementation', 'downloads' => 147429, 'favers' => 10218],
            ['name' => 'vendor2/afoobar', 'description' => 'An improved async foobar extension'],
        ]);

        $this->questionHelper->method('ask')->willReturn('vendor1/foobar: The official foobar implementation');

        $this->installSelectedPackage->expects(self::never())
            ->method('withSubCommand');

        $this->installedPiePackages->method('allPiePackages')->willReturn(new PiePackageList([]));

        $this->commandTester->execute(
            [],
            ['verbosity' => BufferedOutput::VERBOSITY_VERY_VERBOSE],
        );

        $outputString = $this->commandTester->getDisplay();

        self::assertSame(Command::FAILURE, $this->commandTester->getStatusCode());
        self::assertStringContainsString('Checking extensions for your project my/project', $outputString);
        self::assertStringContainsString('requires: ext-standard:* ✅ Already installed', $outputString);
        self::assertStringContainsString('requires: ext-foobar:^1.2 🚫 Missing', $outputString);
        self::assertStringContainsString('No package selections were made for ext-foobar; you MUST specify a package selection', $outputString);
        self::assertStringContainsString('--select=foobar=vendor1/foobar (💻 147,429 downloads, ⭐ 10,218 stars)', $outputString);
        self::assertStringContainsString('--select=foobar=vendor2/afoobar', $outputString);
    }

    public function testInstallingExtensionsForPieProject(): void
    {
        $rootPackage = new RootPackage('my/project', '1.2.3.0', '1.2.3');
        $rootPackage->setType(ExtensionType::PhpModule->value);
        $this->composerFactoryForProject->method('rootPackage')->willReturn($rootPackage);

        $this->installPiePackage
            ->expects(self::once())
            ->method('__invoke')
            ->with(
                self::isInstanceOf(InstallExtensionsForProjectCommand::class),
                getcwd(),
                $rootPackage,
                self::isInstanceOf(PieJsonEditor::class),
                self::isInstanceOf(InputInterface::class),
                self::isInstanceOf(IOInterface::class),
            )
            ->willReturn(Command::SUCCESS);

        $this->commandTester->execute(
            [],
            ['verbosity' => BufferedOutput::VERBOSITY_VERY_VERBOSE],
        );

        $this->commandTester->assertCommandIsSuccessful();
    }
}
