<?php

declare(strict_types=1);

namespace Php\Pie\Platform;

use Composer\IO\IOInterface;
use Php\Pie\File\Sudo;
use Php\Pie\Platform;
use Php\Pie\SelfManage\PieMess;
use Php\Pie\Util\Process;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\ExecutableFinder;

use function array_filter;
use function array_map;
use function array_unique;
use function array_unshift;
use function array_values;
use function explode;
use function implode;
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

    private const APK_VIRTUAL_PACKAGE = '.php-pie-deps';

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
    public function installCommand(array $packages): array
    {
        return match ($this) {
            self::Test => ['echo', '"fake installing ' . implode(', ', $packages) . '"'],
            self::Apt => ['apt-get', 'install', '-y', '--no-install-recommends', '--no-install-suggests', ...$packages],
            self::Apk => [
                'apk',
                'add',
                '--no-cache',
                '--virtual',
                self::APK_VIRTUAL_PACKAGE,
                // Re-using a virtual package name replaces its dependencies, so keep the ones it already has
                ...array_values(array_unique([...self::apkVirtualPackageDependencies(), ...$packages])),
            ],
            self::Dnf => ['dnf', 'install', '-y', ...$packages],
            self::Microdnf => ['microdnf', 'install', '-y', ...$packages],
            self::Yum => ['yum', 'install', '-y', ...$packages],
            self::Brew => ['brew', 'install', ...$packages],
        };
    }

    /** @return list<non-empty-string> */
    private static function apkVirtualPackageDependencies(): array
    {
        try {
            $dependencies = Process::run(['apk', 'info', '--quiet', '--depends', self::APK_VIRTUAL_PACKAGE]);
        } catch (ProcessFailedException) {
            return [];
        }

        return array_values(array_filter(array_map(trim(...), explode("\n", $dependencies))));
    }

    /** @param list<non-empty-string> $packages */
    public function install(IOInterface $io, array $packages, PieMess $pieMess): void
    {
        if ($this === self::Yum) {
            $io->writeError('<warning>Usage of `yum` in PIE is deprecated in favour of `dnf`, and will be removed in a future release of PIE.</warning>');
        }

        $outputCallback = Process::outputCallbackForVerbosity($io, IOInterface::VERY_VERBOSE);

        $cmd = self::installCommand($packages);

        try {
            Process::run($cmd, outputCallback: $outputCallback);
            $pieMess->recordSystemPackagesInstalled($this, $packages);

            return;
        } catch (ProcessFailedException $e) {
            if (Platform::isInteractive() && Process::processProbablyPermissionDenied($e)) {
                array_unshift($cmd, Sudo::find());

                Process::run($cmd, outputCallback: $outputCallback);
                $pieMess->recordSystemPackagesInstalled($this, $packages);

                return;
            }

            throw $e;
        }
    }
}
