<?php

declare(strict_types=1);

namespace Php\Pie\DependencyResolver;

use Composer\Composer;
use Composer\Downloader\TransportException;
use Composer\Filter\PlatformRequirementFilter\PlatformRequirementFilterFactory;
use Composer\IO\IOInterface;
use Composer\Package\CompletePackageInterface;
use Composer\Package\PackageInterface;
use Composer\Package\Version\VersionSelector;
use Composer\Repository\PlatformRepository;
use Php\Pie\ComposerIntegration\QuieterConsoleIO;
use Php\Pie\ComposerIntegration\VersionSelectorFactory;
use Php\Pie\ExtensionType;
use Php\Pie\Platform\TargetPlatform;
use Php\Pie\Platform\ThreadSafetyMode;

use function in_array;
use function Safe\preg_match;
use function sprintf;
use function str_ends_with;

/** @internal This is not public API for PIE, so should not be depended upon unless you accept the risk of BC breaks */
final class ResolveDependencyWithComposer implements DependencyResolver
{
    public function __construct(
        private readonly IOInterface $io,
        private readonly QuieterConsoleIO $arrayCollectionIo,
    ) {
    }

    public function __invoke(
        Composer $composer,
        TargetPlatform $targetPlatform,
        PlatformRepository $platformRepository,
        RequestedPackageAndVersion $requestedPackageAndVersion,
        bool $forceInstallPackageVersion,
        bool $onlyPreviouslyDownloaded = false,
    ): ResolvedPackageRequest {
        $findBestCandidate = fn (VersionSelector $versionSelector): PackageInterface|false => $versionSelector->findBestCandidate(
            $requestedPackageAndVersion->package,
            $requestedPackageAndVersion->version,
            platformRequirementFilter: PlatformRequirementFilterFactory::fromBoolOrList($forceInstallPackageVersion),
            io: $this->arrayCollectionIo,
        );

        try {
            $package = $findBestCandidate(
                $onlyPreviouslyDownloaded
                    ? VersionSelectorFactory::makeForLocalRepository($composer, $requestedPackageAndVersion, $platformRepository)
                    : VersionSelectorFactory::make($composer, $requestedPackageAndVersion, $platformRepository),
            );
        } catch (TransportException $transportException) {
            $package = $findBestCandidate(VersionSelectorFactory::makeForLocalRepository($composer, $requestedPackageAndVersion, $platformRepository));

            if ($package === false) {
                throw $transportException;
            }

            $this->io->writeError(sprintf(
                '<warning>Could not reach package repositories (%s); using previously downloaded %s</warning>',
                $transportException->getMessage(),
                $package->getPrettyName() . ':' . $package->getPrettyVersion(),
            ));
        }

        if (! $package instanceof CompletePackageInterface && $onlyPreviouslyDownloaded) {
            throw PackageNotPreviouslyDownloaded::forRequest($requestedPackageAndVersion);
        }

        if (! $package instanceof CompletePackageInterface) {
            throw UnableToResolveRequirement::fromRequirement($requestedPackageAndVersion, $this->arrayCollectionIo);
        }

        /**
         * If a specific commit hash is requested, override the references in the package. This is approximately what
         * Composer does anyway:
         *
         * > ArrayLoader::parseLinks is in charge of this, it drops commit refs, for package resolution purposes we
         * > only use dev-main, but we ensure in the PoolBuilder that root references (#...) are set so the dev-main
         * > package has its source and dist refs overridden to be whatever you specify and that applies at install
         * > time then but package metadata is only read from the branch's head
         */
        if ($requestedPackageAndVersion->version !== null && preg_match('/#([a-f0-9]{40})$/', $requestedPackageAndVersion->version, $matches)) {
            $package->setSourceDistReferences($matches[1]);
        }

        if (! ExtensionType::isValid($package->getType())) {
            throw UnableToResolveRequirement::toPhpOrZendExtension($package, $requestedPackageAndVersion);
        }

        $piePackage = Package::fromComposerCompletePackage($package);

        $this->assertBuildProviderProvidersBundledExtensions($targetPlatform, $piePackage, $forceInstallPackageVersion);

        if (! $forceInstallPackageVersion) {
            $this->assertCompatibleOsFamily($targetPlatform, $piePackage);
            $this->assertCompatibleThreadSafetyMode($targetPlatform->threadSafety, $piePackage);
        }

        return new ResolvedPackageRequest($piePackage, $requestedPackageAndVersion);
    }

    private function assertCompatibleThreadSafetyMode(ThreadSafetyMode $threadSafetyMode, Package $resolvedPackage): void
    {
        if ($threadSafetyMode === ThreadSafetyMode::NonThreadSafe && ! $resolvedPackage->supportNts()) {
            throw IncompatibleThreadSafetyMode::ztsExtensionOnNtsPlatform();
        }

        if ($threadSafetyMode === ThreadSafetyMode::ThreadSafe && ! $resolvedPackage->supportZts()) {
            throw IncompatibleThreadSafetyMode::ntsExtensionOnZtsPlatform();
        }
    }

    private function assertCompatibleOsFamily(TargetPlatform $targetPlatform, Package $resolvedPackage): void
    {
        if ($resolvedPackage->compatibleOsFamilies() !== null && ! in_array($targetPlatform->operatingSystemFamily, $resolvedPackage->compatibleOsFamilies(), true)) {
            throw IncompatibleOperatingSystemFamily::notInCompatibleOperatingSystemFamilies(
                $resolvedPackage->compatibleOsFamilies(),
                $targetPlatform->operatingSystemFamily,
            );
        }

        if ($resolvedPackage->incompatibleOsFamilies() !== null && in_array($targetPlatform->operatingSystemFamily, $resolvedPackage->incompatibleOsFamilies(), true)) {
            throw IncompatibleOperatingSystemFamily::inIncompatibleOperatingSystemFamily(
                $resolvedPackage->incompatibleOsFamilies(),
                $targetPlatform->operatingSystemFamily,
            );
        }
    }

    private function assertBuildProviderProvidersBundledExtensions(TargetPlatform $targetPlatform, Package $piePackage, bool $forceInstallPackageVersion): void
    {
        if (! $piePackage->isBundledPhpExtension()) {
            return;
        }

        if (str_ends_with($targetPlatform->phpBinaryPath->phpVersionWithExtra(), '-dev')) {
            throw BundledPhpExtensionRefusal::forPhpExtraVersion($targetPlatform->phpBinaryPath);
        }

        $buildProvider = $targetPlatform->phpBinaryPath->buildProvider();
        if (! $buildProvider) {
            return;
        }

        $identifiedBuildProvider = false;
        $note                    = '<options=bold,underscore;fg=red>Note:</> ';

        if ($buildProvider === 'https://github.com/docker-library/php') {
            $identifiedBuildProvider = true;
            $this->io->write(sprintf(
                '<comment>%sYou should probably use "docker-php-ext-install %s" instead</comment>',
                $note,
                $piePackage->extensionName()->name(),
            ));
        }

        $aptProviders = [
            'Debian',
            'Ubuntu',
        ];
        foreach ($aptProviders as $aptProvider) {
            if ($buildProvider === $aptProvider) {
                $identifiedBuildProvider = true;
                $this->io->write(sprintf(
                    '<comment>%sYou should probably use "apt install php%s-%s" or "apt install php-%s" (or similar) instead</comment>',
                    $note,
                    $targetPlatform->phpBinaryPath->majorMinorVersion(),
                    $piePackage->extensionName()->name(),
                    $piePackage->extensionName()->name(),
                ));
                break;
            }
        }

        $rpmProviders = [
            'AlmaLinux',
            'CentOS',
            'Fedora Project',
            'Red Hat, Inc.',
            '|^Remi\'s RPM repository <https://rpms.remirepo.net/>|',
            'Rocky Enterprise Software Foundation',
        ];
        foreach ($rpmProviders as $rpmProvider) {
            if ($buildProvider === $rpmProvider || ($rpmProvider[0] === '|' && preg_match($rpmProvider, $buildProvider))) {
                $identifiedBuildProvider = true;
                $this->io->write(sprintf(
                    '<comment>%sYou should probably use "dnf install php-%s" instead</comment>',
                    $note,
                    $piePackage->extensionName()->name(),
                ));
                break;
            }
        }

        if ($buildProvider === 'Homebrew') {
            $identifiedBuildProvider = true;
            $this->io->write(sprintf(
                '<comment>%sThe bundled extension %s is likely already installed with Homebrew, and you should use that version.</comment>',
                $note,
                $piePackage->extensionName()->name(),
            ));
        }

        if ($identifiedBuildProvider && ! $forceInstallPackageVersion) {
            throw BundledPhpExtensionRefusal::forPackage($piePackage);
        }
    }
}
