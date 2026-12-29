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

use function sprintf;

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
        if ($this->packageManager === null || $this->pieMess->systemPackagesInstalled($this->packageManager) === []) {
            $this->io->writeError('Nothing to clean up.');

            return Command::SUCCESS;
        }

        switch ($this->packageManager) {
            default:
                $this->io->writeError(sprintf('%s is not yet supported for cleanup.', $this->packageManager->name));

                return Command::FAILURE;
        }
    }
}
