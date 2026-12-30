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
use function file_exists;
use function fnmatch;
use function implode;
use function Safe\preg_match;
use function Safe\preg_match_all;
use function Safe\realpath;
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

    private const CORE_SYSTEM_LIBRARY_PATTERNS = [
        'libc.so.*',
        'libm.so.*',
        'libpthread.so.*',
        'libdl.so.*',
        'librt.so.*',
        'libresolv.so.*',
        'libutil.so.*',
        'ld-linux*',
        'libc.musl-*',
        'ld-musl-*',
        'libgcc_s.so.*',
        'libstdc++.so.*',
    ];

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
        return $this === self::Test || $this === self::Apk || $this === self::Apt;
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
                self::Apt => self::aptLibraryPathsNeededBy($extension),
                default => throw new RuntimeException(sprintf('Finding runtime libraries with %s is not yet supported', $this->value)),
            };

            $io->writeError(
                sprintf('Extension %s needs: %s', $extension, $needed === [] ? '(nothing)' : implode(', ', $needed)),
                true,
                IOInterface::VERBOSE,
            );

            foreach ($needed as $library) {
                if (self::isCoreSystemLibrary($library)) {
                    $io->writeError(sprintf('  %s is a core system library, skipping', $library), true, IOInterface::VERBOSE);
                    continue;
                }

                $keepable = $this->keepableLibrary($io, $library);

                if ($keepable === null) {
                    continue;
                }

                $runtimeLibraries[] = $keepable;
            }
        }

        return array_values(array_unique($runtimeLibraries));
    }

    private static function isCoreSystemLibrary(string $library): bool
    {
        foreach (self::CORE_SYSTEM_LIBRARY_PATTERNS as $pattern) {
            if (fnmatch($pattern, basename($library))) {
                return true;
            }
        }

        return false;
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
     * @return list<non-empty-string>
     *
     * @throws ProcessFailedException
     */
    private static function aptLibraryPathsNeededBy(string $extension): array
    {
        $paths = [];

        foreach (explode("\n", Process::run(['ldd', $extension])) as $line) {
            if (! preg_match('#^\s*(?:\S+\s+=>\s+)?(/\S+)\s+\(#', $line, $matches)) {
                continue;
            }

            $paths[] = $matches[1];
        }

        return $paths;
    }

    /**
     * @param non-empty-string $library
     *
     * @return non-empty-string|null
     */
    private function keepableLibrary(IOInterface $io, string $library): string|null
    {
        return match ($this) {
            self::Apk => self::apkKeepableLibrary($io, $library),
            self::Apt => self::aptKeepableLibrary($io, $library),
            default => $library,
        };
    }

    /**
     * @param non-empty-string $libraryPath
     *
     * @return non-empty-string|null
     */
    private static function aptKeepableLibrary(IOInterface $io, string $libraryPath): string|null
    {
        try {
            $owners = Process::run([
                'dpkg-query',
                '--search',
                file_exists($libraryPath) ? realpath($libraryPath) : $libraryPath,
            ]);
        } catch (ProcessFailedException) {
            $owners = '';
        }

        if (! preg_match('#^([^:\s]+)(?::[^:\s]+)?: /#m', $owners, $matches)) {
            $io->writeError(sprintf('  %s is not provided by an apt package, skipping', $libraryPath), true, IOInterface::VERBOSE);

            return null;
        }

        return $matches[1];
    }

    /**
     * @param non-empty-string $library
     *
     * @return non-empty-string|null
     */
    private static function apkKeepableLibrary(IOInterface $io, string $library): string|null
    {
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
            self::Apt => ['apt-mark', 'manual', ...$packages],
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
        return match ($this) {
            self::Test => ['echo', '"fake removing ' . implode(', ', $packages) . '"'],
            self::Apk => self::apkRemoveCommand($packages),
            self::Apt => self::aptRemoveCommand($packages),
            default => throw new RuntimeException(sprintf('Removing packages with %s is not yet supported', $this->value)),
        };
    }

    /**
     * @param list<string> $packages
     *
     * @return list<string>|null
     */
    private static function aptRemoveCommand(array $packages): array|null
    {
        $alreadyRemovable = self::aptSimulatedRemovals(['apt-get', '-s', 'autoremove']);
        $wouldBeRemoved   = self::aptSimulatedRemovals(['apt-get', '-s', 'purge', '--auto-remove', ...$packages]);

        $toPurge = array_values(array_diff($wouldBeRemoved, $alreadyRemovable));

        return $toPurge === [] ? null : ['apt-get', 'purge', '-y', ...$toPurge];
    }

    /**
     * @param list<string> $simulateCommand
     *
     * @return list<string>
     */
    private static function aptSimulatedRemovals(array $simulateCommand): array
    {
        preg_match_all('/^(?:Remv|Purg) (\S+)/m', Process::run($simulateCommand), $matches);

        return $matches[1];
    }

    /**
     * @param list<string> $packages
     *
     * @return list<string>|null
     */
    private static function apkRemoveCommand(array $packages): array|null
    {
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
