<?php

declare(strict_types=1);

namespace Php\Pie\ComposerIntegration;

use Composer\Composer;
use Composer\Filter\PlatformRequirementFilter\PlatformRequirementFilterFactory;
use Composer\Installer;
use Composer\IO\IOInterface;
use Composer\Package\CompleteAliasPackage;
use Composer\Package\CompletePackageInterface;
use Composer\Package\Version\VersionSelector;
use Composer\Repository\InstalledRepositoryInterface;
use Composer\Repository\RepositorySet;
use Php\Pie\DependencyResolver\Package;
use Php\Pie\DependencyResolver\ResolvedPackageRequest;
use Php\Pie\ExtensionName;
use Php\Pie\Platform;
use Php\Pie\Platform\TargetPlatform;
use Php\Pie\Util\Emoji;
use Psr\Container\ContainerInterface;
use Webmozart\Assert\Assert;

use function array_map;
use function array_values;
use function assert;
use function file_exists;
use function is_dir;
use function sprintf;

/** @internal This is not public API for PIE, so should not be depended upon unless you accept the risk of BC breaks */
class ComposerIntegrationHandler
{
    public function __construct(
        private readonly ContainerInterface $container,
        private readonly QuieterConsoleIO $arrayCollectionIo,
        private readonly VendorCleanup $vendorCleanup,
        private readonly InstallAndBuildProcess $installAndBuildProcess,
    ) {
    }

    private function addPackageIntoPieJson(
        ResolvedPackageRequest $resolvedPackageRequest,
        PieJsonEditor $pieJsonEditor,
    ): void {
        $recommendedRequireVersion = $resolvedPackageRequest->requestedPackageAndVersion->version;

        // If user did not request a specific require version, use Composer to recommend one for the pie.json
        if ($recommendedRequireVersion === null) {
            // The recommendation is derived from the package alone, so the selector needs no repositories
            $recommendedRequireVersion = (new VersionSelector(new RepositorySet()))
                ->findRecommendedRequireVersion($resolvedPackageRequest->piePackage->composerPackage());
        }

        if ($resolvedPackageRequest->piePackage->isBundledPhpExtension()) {
            $stability       = $resolvedPackageRequest->piePackage->composerPackage()->getStability();
            $stabilitySuffix = '';
            if ($stability !== 'stable') {
                $stabilitySuffix = '@' . $stability;
            }

            $recommendedRequireVersion = '*' . $stabilitySuffix;
        }

        // Write the new requirement to pie.json; because we later essentially just do a `composer install` using that file
        $pieJsonEditor->addRequire(
            $resolvedPackageRequest->requestedPackageAndVersion->package,
            $recommendedRequireVersion !== '' ? $recommendedRequireVersion : '*',
        );
    }

    /** @param list<ResolvedPackageRequest> $resolvedRequestedPackages */
    public function runInstall(
        array $resolvedRequestedPackages,
        Composer $composer,
        TargetPlatform $targetPlatform,
        bool $forceInstallPackageVersion,
        bool $runCleanup,
        bool $installFromLock = false,
    ): void {
        $pieComposerJson        = Platform::getPieJsonFilename($targetPlatform);
        $pieJsonEditor          = PieJsonEditor::fromTargetPlatform($targetPlatform);
        $originalPieJsonContent = $pieJsonEditor->currentContent();

        array_map(
            fn (ResolvedPackageRequest $resolvedPackageRequest) => $this->addPackageIntoPieJson(
                $resolvedPackageRequest,
                $pieJsonEditor,
            ),
            $resolvedRequestedPackages,
        );

        // Refresh the Composer instance so it re-reads the updated pie.json
        $composer = PieComposerFactory::recreatePieComposer($this->container, $composer);

        $resolvedPackageByName = [];
        foreach ($resolvedRequestedPackages as $resolvedPackageRequest) {
            $resolvedPackageByName[$resolvedPackageRequest->piePackage->composerPackage()->getName()] = $resolvedPackageRequest->piePackage;
        }

        $localRepository = $composer->getRepositoryManager()->getLocalRepository();

        $previouslyDownloadedPackages = $this->previouslyDownloadedPackages($resolvedRequestedPackages, $composer);
        if ($previouslyDownloadedPackages !== []) {
            $this->buildAndInstallPreviouslyDownloadedPackages($previouslyDownloadedPackages, $composer);

            if ($runCleanup) {
                ($this->vendorCleanup)($composer);
            }

            return;
        }

        $extensionPath = null;

        foreach ($localRepository->getPackages() as $localRepoPackage) {
            $extName = ExtensionName::determineFromComposerPackage($localRepoPackage);

            if ($localRepoPackage instanceof CompleteAliasPackage) {
                $localRepoPackage = $localRepoPackage->getAliasOf();
            }

            assert($localRepoPackage instanceof CompletePackageInterface);
            $piePackage            = Package::fromComposerCompletePackage($localRepoPackage);
            $installedJsonMetadata = $piePackage->installedJsonMetadata();
            $extensionPath       ??= $targetPlatform->phpBinaryPath->extensionPath();
            $status                = $piePackage->verifyPackageStatus($targetPlatform, $extensionPath);

            $this->arrayCollectionIo->write(sprintf(
                'Install status %s (%s) status=%s',
                $localRepoPackage->getName(),
                $extName->name(),
                $status->description(),
            ), verbosity: IOInterface::VERY_VERBOSE);

            $forceReinstall = $forceInstallPackageVersion
                && ($resolvedPackageByName === [] || isset($resolvedPackageByName[$localRepoPackage->getName()]));

            if ($status->isVerified() && ! $forceReinstall) {
                if ($installFromLock) {
                    $lockedRepo    = $composer->getLocker()->getLockedRepository();
                    $lockedPackage = $lockedRepo->findPackage($localRepoPackage->getName(), '*');

                    if ($lockedPackage === null) {
                        // Not in locked repo; Composer will install it anyway
                        continue;
                    }

                    if ($lockedPackage->getVersion() !== $localRepoPackage->getVersion()) {
                        $this->arrayCollectionIo->write(sprintf(
                            '%s PIE package %s (%s) is at %s but the lock requires %s, scheduling for reinstall.',
                            Emoji::WARNING,
                            $localRepoPackage->getName(),
                            $extName->name(),
                            $localRepoPackage->getPrettyVersion(),
                            $lockedPackage->getPrettyVersion(),
                        ));

                        // Locked, but the version we installed is different
                        $localRepository->removePackage($localRepoPackage);
                        continue;
                    }
                } else {
                    $resolvedPackage = $resolvedPackageByName[$localRepoPackage->getName()] ?? null;
                    if ($resolvedPackage !== null && $resolvedPackage->composerPackage()->getVersion() !== $localRepoPackage->getVersion()) {
                        $this->arrayCollectionIo->write(sprintf(
                            '%s PIE package %s (%s) is at %s but %s was installed, adding to install candidates.',
                            Emoji::WARNING,
                            $localRepoPackage->getName(),
                            $extName->name(),
                            $localRepoPackage->getPrettyVersion(),
                            $resolvedPackage->composerPackage()->getPrettyVersion(),
                        ));

                        // Resolved a different version than what's installed
                        $localRepository->removePackage($localRepoPackage);
                        continue;
                    }
                }

                $this->arrayCollectionIo->write(sprintf(
                    '%s PIE package %s (%s) is already installed and verified.',
                    Emoji::GREEN_CHECKMARK,
                    $localRepoPackage->getName(),
                    $extName->name(),
                ), verbosity: IOInterface::QUIET);
                continue;
            }

            if (! $installedJsonMetadata->isInstalled() && $installedJsonMetadata->isBuilt()) {
                $this->arrayCollectionIo->write(sprintf(
                    '%s PIE package %s (%s) was previously built but not installed.',
                    Emoji::INFO,
                    $localRepoPackage->getName(),
                    $extName->name(),
                ), verbosity: IOInterface::VERBOSE);
            }

            if (! $installedJsonMetadata->isInstalled() && ! $installedJsonMetadata->isBuilt() && $installedJsonMetadata->isDownloaded()) {
                $this->arrayCollectionIo->write(sprintf(
                    '%s PIE package %s (%s) was previously downloaded but not built.',
                    Emoji::INFO,
                    $localRepoPackage->getName(),
                    $extName->name(),
                ), verbosity: IOInterface::VERBOSE);
            }

            $this->arrayCollectionIo->write(sprintf(
                '%s Package status of %s (%s) is not yet verified, adding to install candidates: %s',
                Emoji::WARNING,
                $localRepoPackage->getName(),
                $extName->name(),
                $status->description(),
            ));
            $localRepository->removePackage($localRepoPackage);
        }

        // When no specific packages were resolved (e.g. `--from-lock`, or `upgrade`), treat every
        // package tracked in the lock file as being installed/updated by this operation.
        $extensionNames = $resolvedRequestedPackages === []
            ? array_values(array_map(ExtensionName::determineFromComposerPackage(...), $composer->getLocker()->getLockedRepository()->getPackages()))
            : ResolvedPackageRequest::extensionNames($resolvedRequestedPackages);

        $composerInstaller = PieComposerInstaller::createWithPhpBinary(
            $targetPlatform->phpBinaryPath,
            $extensionNames,
            $this->arrayCollectionIo,
            $composer,
        );
        $composerInstaller
            ->setAllowedTypes(['php-ext', 'php-ext-zend'])
            ->setInstall(true)
            ->setIgnoredTypes([])
            ->setDryRun(false)
            ->setPlatformRequirementFilter(PlatformRequirementFilterFactory::fromBoolOrList($forceInstallPackageVersion))
            ->setDownloadOnly(false);

        if (! $installFromLock && file_exists(PieComposerFactory::getLockFile($pieComposerJson))) {
            $composerInstaller->setUpdate(true);
            $composerInstaller->setUpdateAllowList(ResolvedPackageRequest::requestedPackageNames($resolvedRequestedPackages));
        }

        $resultCode = $composerInstaller->run();

        if ($resultCode !== Installer::ERROR_NONE) {
            // Revert composer.json change
            $pieJsonEditor->revert($originalPieJsonContent);

            throw ComposerRunFailed::fromExitCode($resultCode);
        }

        if (! $runCleanup) {
            return;
        }

        ($this->vendorCleanup)($composer);
    }

    /**
     * @param list<ResolvedPackageRequest> $resolvedRequestedPackages
     *
     * @return list<CompletePackageInterface>
     */
    private function previouslyDownloadedPackages(array $resolvedRequestedPackages, Composer $composer): array
    {
        $localRepository     = $composer->getRepositoryManager()->getLocalRepository();
        $installationManager = $composer->getInstallationManager();
        $packages            = [];

        foreach ($resolvedRequestedPackages as $resolvedRequestedPackage) {
            $resolvedComposerPackage = $resolvedRequestedPackage->piePackage->composerPackage();
            if (! $resolvedComposerPackage->getRepository() instanceof InstalledRepositoryInterface) {
                return [];
            }

            $localPackage = $localRepository->findPackage($resolvedComposerPackage->getName(), $resolvedComposerPackage->getVersion());
            if (! $localPackage instanceof CompletePackageInterface || ! is_dir((string) $installationManager->getInstallPath($localPackage))) {
                return [];
            }

            $packages[] = $localPackage;
        }

        return $packages;
    }

    /** @param list<CompletePackageInterface> $previouslyDownloadedPackages */
    private function buildAndInstallPreviouslyDownloadedPackages(array $previouslyDownloadedPackages, Composer $composer): void
    {
        $composerRequest = $composer->getConfig()->get('__PIE_REQUEST__');
        Assert::isInstanceOf($composerRequest, PieComposerRequest::class);

        $installationManager = $composer->getInstallationManager();

        foreach ($previouslyDownloadedPackages as $previouslyDownloadedPackage) {
            ($this->installAndBuildProcess)(
                $composer,
                $composerRequest,
                $previouslyDownloadedPackage,
                (string) $installationManager->getInstallPath($previouslyDownloadedPackage),
            );
        }

        $composer->getRepositoryManager()->getLocalRepository()->write(false, $installationManager);
    }

    /** @param list<ResolvedPackageRequest> $resolvedPackagesToRemove */
    public function runUninstall(
        array $resolvedPackagesToRemove,
        Composer $composer,
        TargetPlatform $targetPlatform,
    ): void {
        // Write the new requirement to pie.json; because we later essentially just do a `composer install` using that file
        $pieComposerJson        = Platform::getPieJsonFilename($targetPlatform);
        $pieJsonEditor          = PieJsonEditor::fromTargetPlatform($targetPlatform);
        $originalPieJsonContent = $pieJsonEditor->currentContent();

        foreach ($resolvedPackagesToRemove as $resolvedPackageRequest) {
            $pieJsonEditor->removeRequire($resolvedPackageRequest->requestedPackageAndVersion->package);
        }

        // Refresh the Composer instance so it re-reads the updated pie.json
        $composer = PieComposerFactory::recreatePieComposer($this->container, $composer);

        $composerInstaller = PieComposerInstaller::createWithPhpBinary(
            $targetPlatform->phpBinaryPath,
            ResolvedPackageRequest::extensionNames($resolvedPackagesToRemove),
            $this->arrayCollectionIo,
            $composer,
        );
        $composerInstaller
            ->setAllowedTypes(['php-ext', 'php-ext-zend'])
            ->setInstall(true)
            ->setIgnoredTypes([])
            ->setDryRun(false)
            ->setDownloadOnly(false);

        if (file_exists(PieComposerFactory::getLockFile($pieComposerJson))) {
            $composerInstaller->setUpdate(true);
            $composerInstaller->setUpdateAllowList(ResolvedPackageRequest::requestedPackageNames($resolvedPackagesToRemove));
        }

        $resultCode = $composerInstaller->run();

        if ($resultCode !== Installer::ERROR_NONE) {
            // Revert composer.json change
            $pieJsonEditor->revert($originalPieJsonContent);

            throw ComposerRunFailed::fromExitCode($resultCode);
        }
    }
}
