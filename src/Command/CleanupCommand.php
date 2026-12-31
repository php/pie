<?php

declare(strict_types=1);

namespace Php\Pie\Command;

use Composer\IO\IOInterface;
use Php\Pie\Platform\PackageManager;
use Php\Pie\SelfManage\PieMess;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Exception\ProcessFailedException;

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

        if (! $this->packageManager->supportsCleanup()) {
            $this->io->writeError(sprintf('%s is not yet supported for cleanup.', $this->packageManager->name));

            return Command::FAILURE;
        }

        try {
            $runtimeLibraries = $this->packageManager->runtimeLibrariesFor($this->io, $this->extensionsToBeCleaned());
        } catch (ProcessFailedException $e) {
            $this->io->writeError(sprintf(
                '<error>Could not determine runtime libraries needed by installed extensions, so nothing was removed: %s</error>',
                trim($e->getProcess()->getErrorOutput()),
            ));

            return Command::FAILURE;
        }

        if ($runtimeLibraries !== []) {
            $this->packageManager->keep($this->io, $runtimeLibraries);
        }

        $this->packageManager->remove($this->io, $systemPackagesInstalled, $this->pieMess);

        $this->io->writeError(sprintf('Removed packages installed by PIE: %s', implode(', ', $systemPackagesInstalled)));
        $this->io->writeError(
            $runtimeLibraries === []
                ? 'No runtime libraries needed to be kept.'
                : sprintf('Kept runtime libraries: %s', implode(', ', $runtimeLibraries)),
        );

        return Command::SUCCESS;
    }

    /** @return list<non-empty-string> */
    private function extensionsToBeCleaned(): array
    {
        $extensions = [];

        foreach ($this->pieMess->extensionsInstalled() as $extension) {
            if (! file_exists($extension)) {
                $this->io->writeError(sprintf('<warning>Skipping %s, as it no longer exists.</warning>', $extension), true, IOInterface::VERBOSE);
                continue;
            }

            $extensions[] = $extension;
        }

        return $extensions;
    }
}
