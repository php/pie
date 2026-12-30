<?php

declare(strict_types=1);

namespace Php\Pie\Platform;

use Composer\IO\IOInterface;
use Php\Pie\File\Sudo;
use Php\Pie\Platform;
use Php\Pie\SelfManage\PieMess;
use Php\Pie\Util\Process;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\ExecutableFinder;

use function array_diff;
use function array_filter;
use function array_map;
use function array_unique;
use function array_unshift;
use function array_values;
use function basename;
use function explode;
use function implode;
use function sprintf;
use function trim;

/** @internal This is not public API for PIE, so should not be depended upon unless you accept the risk of BC breaks */
enum PackageManager: string
{
    case Test     = 'test';
    case Apt      = 'apt-get';
    case Apk      = 'apk';
    case Dnf      = 'dnf';
    case Microdnf = 'microdnf';
    case Brew     = 'brew';

    /** @deprecated Use `dnf` instead of `yum` */
    case Yum = 'yum';

    private const APK_VIRTUAL_PACKAGE         = '.php-pie-deps';
    private const APK_RUNTIME_VIRTUAL_PACKAGE = '.php-pie-runtime-deps';

    public static function detect(): self|null
    {
        $executableFinder = new ExecutableFinder();

        foreach (self::cases() as $packageManager) {
            if ($packageManager === self::Test) {
                continue;
            }

            if ($executableFinder->find($packageManager->value) !== null) {
                return $packageManager;
            }
        }

        return null;
    }

    /**
     * @param list<string> $packages
     *
     * @return list<string>
     */
    public function installCommand(array $packages, string $apkVirtualPackage = self::APK_VIRTUAL_PACKAGE): array
    {
        return match ($this) {
            self::Test => ['echo', '"fake installing ' . implode(', ', $packages) . '"'],
            self::Apt => ['apt-get', 'install', '-y', '--no-install-recommends', '--no-install-suggests', ...$packages],
            self::Apk => [
                'apk',
                'add',
                '--no-cache',
                '--virtual',
                $apkVirtualPackage,
                // Re-using a virtual package name replaces its dependencies, so keep the ones it already has
                ...array_values(array_unique([...self::apkVirtualPackageDependencies($apkVirtualPackage) ?? [], ...$packages])),
            ],
            self::Dnf => ['dnf', 'install', '-y', ...$packages],
            self::Microdnf => ['microdnf', 'install', '-y', ...$packages],
            self::Yum => ['yum', 'install', '-y', ...$packages],
            self::Brew => ['brew', 'install', ...$packages],
        };
    }

    public function supportsCleanup(): bool
    {
        return $this === self::Test || $this === self::Apk;
    }

    /**
     * @param list<non-empty-string> $extensions
     *
     * @return list<non-empty-string>
     *
     * @throws ProcessFailedException
     */
    public function runtimeLibrariesFor(IOInterface $io, array $extensions): array
    {
        $runtimeLibraries = [];

        foreach ($extensions as $extension) {
            $needed = match ($this) {
                self::Test => ['test-runtime-for-' . basename($extension)],
                self::Apk => self::apkSonamesNeededBy($extension),
                default => throw new RuntimeException(sprintf('Finding runtime libraries with %s is not yet supported', $this->value)),
            };

            $io->writeError(
                sprintf('Extension %s needs: %s', $extension, $needed === [] ? '(nothing)' : implode(', ', $needed)),
                true,
                IOInterface::VERBOSE,
            );

            foreach ($needed as $library) {
                $keepable = $this->keepableLibrary($io, $library);

                if ($keepable === null) {
                    continue;
                }

                $runtimeLibraries[] = $keepable;
            }
        }

        return array_values(array_unique($runtimeLibraries));
    }

    /**
     * @return list<non-empty-string>
     *
     * @throws ProcessFailedException
     */
    private static function apkSonamesNeededBy(string $extension): array
    {
        return array_values(array_filter(array_map(
            trim(...),
            explode(',', Process::run(['scanelf', '--needed', '--nobanner', '--format', '%n#F', $extension])),
        )));
    }

    /**
     * @param non-empty-string $library
     *
     * @return non-empty-string|null
     */
    private function keepableLibrary(IOInterface $io, string $library): string|null
    {
        if ($this !== self::Apk) {
            return $library;
        }

        try {
            Process::run(['apk', 'info', '-e', 'so:' . $library]);
        } catch (ProcessFailedException) {
            $io->writeError(sprintf('  %s is not provided by an apk package, skipping', $library), true, IOInterface::VERBOSE);

            return null;
        }

        return 'so:' . $library;
    }

    /**
     * @param list<string> $packages
     *
     * @return list<string>
     */
    public function keepCommand(array $packages): array
    {
        return match ($this) {
            self::Test => ['echo', '"fake keeping ' . implode(', ', $packages) . '"'],
            self::Apk => $this->installCommand($packages, self::APK_RUNTIME_VIRTUAL_PACKAGE),
            default => throw new RuntimeException(sprintf('Keeping packages with %s is not yet supported', $this->value)),
        };
    }

    /**
     * @param list<string> $packages
     *
     * @return list<string>|null
     */
    public function removeCommand(array $packages): array|null
    {
        if ($this === self::Test) {
            return ['echo', '"fake removing ' . implode(', ', $packages) . '"'];
        }

        if ($this !== self::Apk) {
            throw new RuntimeException(sprintf('Removing packages with %s is not yet supported', $this->value));
        }

        $dependencies = self::apkVirtualPackageDependencies(self::APK_VIRTUAL_PACKAGE);
        if ($dependencies === null) {
            return null;
        }

        $remaining = array_values(array_diff($dependencies, $packages));

        return $remaining === []
            ? ['apk', 'del', '--no-cache', self::APK_VIRTUAL_PACKAGE]
            : ['apk', 'add', '--no-cache', '--virtual', self::APK_VIRTUAL_PACKAGE, ...$remaining];
    }

    /** @return list<non-empty-string>|null */
    private static function apkVirtualPackageDependencies(string $virtualPackage): array|null
    {
        try {
            $dependencies = Process::run(['apk', 'info', '--quiet', '--depends', $virtualPackage]);
        } catch (ProcessFailedException) {
            return null;
        }

        return array_values(array_filter(array_map(trim(...), explode("\n", $dependencies))));
    }

    /** @param list<non-empty-string> $packages */
    public function install(IOInterface $io, array $packages, PieMess $pieMess): void
    {
        if ($this === self::Yum) {
            $io->writeError('<warning>Usage of `yum` in PIE is deprecated in favour of `dnf`, and will be removed in a future release of PIE.</warning>');
        }

        self::run($io, self::installCommand($packages));
        $pieMess->recordSystemPackagesInstalled($this, $packages);
    }

    /** @param list<non-empty-string> $packages */
    public function keep(IOInterface $io, array $packages): void
    {
        self::run($io, $this->keepCommand($packages));
    }

    /** @param list<non-empty-string> $packages */
    public function remove(IOInterface $io, array $packages, PieMess $pieMess): void
    {
        $command = $this->removeCommand($packages);

        if ($command !== null) {
            self::run($io, $command);
        }

        $pieMess->forgetSystemPackages($this, $packages);
    }

    /**
     * @param list<string> $command
     *
     * @throws ProcessFailedException
     */
    private static function run(IOInterface $io, array $command): void
    {
        $io->writeError(sprintf('Running: %s', implode(' ', $command)), true, IOInterface::VERBOSE);

        $outputCallback = Process::outputCallbackForVerbosity($io, IOInterface::VERY_VERBOSE);

        try {
            Process::run($command, outputCallback: $outputCallback);
        } catch (ProcessFailedException $e) {
            if (! Platform::isInteractive() || ! Process::processProbablyPermissionDenied($e)) {
                throw $e;
            }

            array_unshift($command, Sudo::find());
            Process::run($command, outputCallback: $outputCallback);
        }
    }
}
