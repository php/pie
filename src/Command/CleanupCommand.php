<?php

declare(strict_types=1);

namespace Php\Pie\Command;

use Composer\IO\IOInterface;
use Php\Pie\Platform\PackageManager;
use Php\Pie\SelfManage\PieMess;
use Php\Pie\Util\Process;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Exception\ProcessFailedException;

use function array_filter;
use function array_map;
use function array_unique;
use function array_values;
use function explode;
use function file_exists;
use function implode;
use function sprintf;
use function trim;

#[AsCommand(
    name: 'cleanup',
    description: 'Clean up build dependencies and system packages that PIE installed, keeping runtime libraries needed by extensions.',
)]
final class CleanupCommand extends Command
{
    public function __construct(
        private readonly PieMess $pieMess,
        private readonly PackageManager|null $packageManager,
        private readonly IOInterface $io,
    ) {
        parent::__construct();
    }

    public function execute(InputInterface $input, OutputInterface $output): int
    {
        $systemPackagesInstalled = $this->packageManager !== null
            ? $this->pieMess->systemPackagesInstalled($this->packageManager)
            : [];

        if ($this->packageManager === null || $systemPackagesInstalled === []) {
            $this->io->writeError('Nothing to clean up.');

            return Command::SUCCESS;
        }

        switch ($this->packageManager) {
            case PackageManager::Apk:
                return $this->cleanupApk($systemPackagesInstalled);

            default:
                $this->io->writeError(sprintf('%s is not yet supported for cleanup.', $this->packageManager->name));

                return Command::FAILURE;
        }
    }

    /** @param list<non-empty-string> $trackedPackages */
    private function cleanupApk(array $trackedPackages): int
    {
        try {
            $runtimeLibraries = $this->apkRuntimeLibrariesForTrackedExtensions();
        } catch (ProcessFailedException $e) {
            $this->io->writeError(sprintf(
                '<error>Could not determine runtime libraries needed by installed extensions, so nothing was removed: %s</error>',
                trim($e->getProcess()->getErrorOutput()),
            ));

            return Command::FAILURE;
        }

        if ($runtimeLibraries !== []) {
            PackageManager::Apk->keep($this->io, $runtimeLibraries);
        }

        PackageManager::Apk->remove($this->io, $trackedPackages, $this->pieMess);

        $this->io->writeError(sprintf('Removed packages installed by PIE: %s', implode(', ', $trackedPackages)));
        $this->io->writeError(
            $runtimeLibraries === []
                ? 'No runtime libraries needed to be kept.'
                : sprintf('Kept runtime libraries: %s', implode(', ', $runtimeLibraries)),
        );

        return Command::SUCCESS;
    }

    /**
     * @return list<non-empty-string>
     *
     * @throws ProcessFailedException
     */
    private function apkRuntimeLibrariesForTrackedExtensions(): array
    {
        $runtimeLibraries = [];

        foreach ($this->pieMess->extensionsInstalled() as $extension) {
            if (! file_exists($extension)) {
                $this->io->writeError(sprintf('<warning>Skipping %s, as it no longer exists.</warning>', $extension), true, IOInterface::VERBOSE);
                continue;
            }

            $sonames = array_values(array_filter(array_map(
                trim(...),
                explode(',', Process::run(['scanelf', '--needed', '--nobanner', '--format', '%n#F', $extension])),
            )));

            $this->io->writeError(
                sprintf('Extension %s needs: %s', $extension, $sonames === [] ? '(nothing)' : implode(', ', $sonames)),
                true,
                IOInterface::VERBOSE,
            );

            foreach ($sonames as $soname) {
                try {
                    Process::run(['apk', 'info', '-e', 'so:' . $soname]);
                } catch (ProcessFailedException) {
                    $this->io->writeError(sprintf('  %s is not provided by an apk package, skipping', $soname), true, IOInterface::VERBOSE);
                    continue;
                }

                $runtimeLibraries[] = 'so:' . $soname;
            }
        }

        return array_values(array_unique($runtimeLibraries));
    }
}
