<?php

declare(strict_types=1);

namespace Php\PieUnitTest\Installing\InstallForPhpProject;

use Composer\Composer;
use Composer\Config;
use Composer\IO\IOInterface;
use Composer\Package\CompletePackage;
use Composer\Package\CompletePackageInterface;
use Composer\Repository\ArrayRepository;
use Composer\Repository\RepositoryManager;
use Composer\Util\HttpDownloader;
use OutOfRangeException;
use Php\Pie\ExtensionName;
use Php\Pie\ExtensionType;
use Php\Pie\Installing\InstallForPhpProject\FindMatchingPackages;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(FindMatchingPackages::class)]
final class FindMatchingPackagesTest extends TestCase
{
    public function testSearchResultsAreFilteredByExtensionName(): void
    {
        $repository = new ArrayRepository([
            (static function (): CompletePackageInterface {
                $package = new CompletePackage('another/bar', '1.5.0.0', '1.5.0');
                $package->setDescription('These are not the extensions you are looking for');
                $package->setType(ExtensionType::PhpModule->value);
                $package->setPhpExt(['extension-name' => 'something_else']);

                return $package;
            })(),
            (static function (): CompletePackageInterface {
                $package = new CompletePackage('foo/bar', '1.2.3.0', '1.2.3');
                $package->setDescription('The best extension there is');
                $package->setType(ExtensionType::PhpModule->value);

                return $package;
            })(),
            (static function (): CompletePackageInterface {
                $package = new CompletePackage('foo/bar', '2.0.0.0', '2.0.0');
                $package->setDescription('The best extension there is');
                $package->setType(ExtensionType::PhpModule->value);

                return $package;
            })(),
        ]);

        $repoManager = new RepositoryManager(
            $this->createMock(IOInterface::class),
            $this->createMock(Config::class),
            $this->createMock(HttpDownloader::class),
            null,
            null,
        );
        $repoManager->addRepository($repository);

        $composer = $this->createMock(Composer::class);
        $composer->method('getRepositoryManager')->willReturn($repoManager);

        self::assertSame(
            [
                [
                    'name' => 'foo/bar',
                    'description' => 'The best extension there is',
                ],
            ],
            (new FindMatchingPackages())->bySearching($composer, 'bar'),
        );
    }

    public function testAbandonedPackageIsExcludedFromSearchResults(): void
    {
        $repository = new ArrayRepository([
            (static function (): CompletePackageInterface {
                $package = new CompletePackage('foo/bar', '1.2.3.0', '1.2.3');
                $package->setDescription('The best extension there is');
                $package->setType(ExtensionType::PhpModule->value);
                $package->setAbandoned(true);

                return $package;
            })(),
            (static function (): CompletePackageInterface {
                $package = new CompletePackage('baz/bar', '2.0.0.0', '2.0.0');
                $package->setDescription('A perfectly maintained extension');
                $package->setType(ExtensionType::PhpModule->value);

                return $package;
            })(),
        ]);

        $repoManager = new RepositoryManager(
            $this->createMock(IOInterface::class),
            $this->createMock(Config::class),
            $this->createMock(HttpDownloader::class),
            null,
            null,
        );
        $repoManager->addRepository($repository);

        $composer = $this->createMock(Composer::class);
        $composer->method('getRepositoryManager')->willReturn($repoManager);

        self::assertSame(
            [
                [
                    'name' => 'baz/bar',
                    'description' => 'A perfectly maintained extension',
                ],
            ],
            (new FindMatchingPackages())->bySearching($composer, 'bar'),
        );
    }

    public function testByProvider(): void
    {
        $package = new CompletePackage('foo/bar', '2.0.0.0', '2.0.0');
        $package->setDescription('The best extension there is');
        $package->setType(ExtensionType::PhpModule->value);

        $repository = $this->createPartialMock(ArrayRepository::class, ['getProviders']);
        $repository->addPackage($package);
        $repository->expects(self::once())
            ->method('getProviders')
            ->with('ext-bar')
            ->willReturn([
                'foo1/bar' => [
                    'name' => 'foo1/bar',
                    'description' => 'This is foo1/bar, not quite what you are looking for',
                    'type' => 'library',
                ],
                'foo/bar' => [
                    'name' => 'foo/bar',
                    'description' => 'The best extension there is',
                    'type' => 'php-ext',
                ],
            ]);

        $repoManager = new RepositoryManager(
            $this->createMock(IOInterface::class),
            $this->createMock(Config::class),
            $this->createMock(HttpDownloader::class),
            null,
            null,
        );
        $repoManager->addRepository($repository);

        $composer = $this->createMock(Composer::class);
        $composer->method('getRepositoryManager')->willReturn($repoManager);

        self::assertSame(
            [
                [
                    'name' => 'foo/bar',
                    'description' => 'The best extension there is',
                    'type' => 'php-ext',
                ],
            ],
            (new FindMatchingPackages())->byProvider($composer, ExtensionName::normaliseFromString('bar')),
        );
    }

    public function testAbandonedPackageIsExcludedFromProviderResults(): void
    {
        $package = new CompletePackage('foo/bar', '2.0.0.0', '2.0.0');
        $package->setDescription('The best extension there is');
        $package->setType(ExtensionType::PhpModule->value);
        $package->setAbandoned(true);

        $repository = $this->createPartialMock(ArrayRepository::class, ['getProviders']);
        $repository->addPackage($package);
        $repository->expects(self::once())
            ->method('getProviders')
            ->with('ext-bar')
            ->willReturn([
                'foo/bar' => [
                    'name' => 'foo/bar',
                    'description' => 'The best extension there is',
                    'type' => 'php-ext',
                ],
            ]);

        $repoManager = new RepositoryManager(
            $this->createMock(IOInterface::class),
            $this->createMock(Config::class),
            $this->createMock(HttpDownloader::class),
            null,
            null,
        );
        $repoManager->addRepository($repository);

        $composer = $this->createMock(Composer::class);
        $composer->method('getRepositoryManager')->willReturn($repoManager);

        $this->expectException(OutOfRangeException::class);

        (new FindMatchingPackages())->byProvider($composer, ExtensionName::normaliseFromString('bar'));
    }

    /** @return array<string, array{0: array{downloads?: int, favers?: int, extension-name?: string}, 1: string}> */
    public static function matchDetailsProvider(): array
    {
        return [
            'all details' => [
                ['downloads' => 147429, 'favers' => 10218, 'extension-name' => 'redis'],
                ' (💻 147,429 downloads, ⭐ 10,218 stars, provides extension: redis)',
            ],
            'zero values' => [
                ['downloads' => 0, 'favers' => 0, 'extension-name' => 'redis'],
                ' (💻 0 downloads, ⭐ 0 stars, provides extension: redis)',
            ],
            'no downloads or stars' => [
                ['extension-name' => 'redis'],
                ' (provides extension: redis)',
            ],
            'no extension name' => [
                ['downloads' => 6, 'favers' => 2],
                ' (💻 6 downloads, ⭐ 2 stars)',
            ],
            'no details' => [[], ''],
        ];
    }

    /** @param array{downloads?: int, favers?: int, extension-name?: string} $details */
    #[DataProvider('matchDetailsProvider')]
    public function testFormatMatchDetails(array $details, string $expected): void
    {
        self::assertSame(
            $expected,
            FindMatchingPackages::formatMatchDetails(['name' => 'phpredis/phpredis', 'description' => null] + $details),
        );
    }
}
