<?php

declare(strict_types=1);

namespace Php\Pie\Building;

use Composer\IO\IOInterface;
use Composer\Util\Platform;
use LogicException;
use Php\Pie\ComposerIntegration\BundledPhpExtensionsRepository;
use Php\Pie\Downloading\DownloadedPackage;
use Php\Pie\Downloading\DownloadUrlMethod;
use Php\Pie\File\BinaryFile;
use Php\Pie\Platform\MakePath;
use Php\Pie\Platform\OperatingSystemFamily;
use Php\Pie\Platform\TargetPhp\PhpizePath;
use Php\Pie\Platform\TargetPlatform;
use Php\Pie\Util\Process;
use Php\Pie\Util\ProcessFailedWithLimitedOutput;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process as SymfonyProcess;

use function count;
use function file_exists;
use function implode;
use function max;
use function Safe\rename;
use function sprintf;
use function str_starts_with;
use function trim;

use const DIRECTORY_SEPARATOR;

/** @internal This is not public API for PIE, so should not be depended upon unless you accept the risk of BC breaks */
final class UnixBuild implements Build
{
    /** {@inheritDoc} */
    public function __invoke(
        DownloadedPackage $downloadedPackage,
        TargetPlatform $targetPlatform,
        array $configureOptions,
        IOInterface $io,
    ): BinaryFile {
        $selectedDownloadMethod = DownloadUrlMethod::fromDownloadedPackage($downloadedPackage);
        switch ($selectedDownloadMethod) {
            case DownloadUrlMethod::PrePackagedBinary:
                return $this->prePackagedBinary($downloadedPackage, $io);

            case DownloadUrlMethod::ComposerDefaultDownload:
            case DownloadUrlMethod::PrePackagedSourceDownload:
                return $this->buildFromSource($downloadedPackage, $targetPlatform, $configureOptions, $io);

            default:
                throw new LogicException('Unsupported download method: ' . $selectedDownloadMethod->value);
        }
    }

    private function prePackagedBinary(
        DownloadedPackage $downloadedPackage,
        IOInterface $io,
    ): BinaryFile {
        $expectedSoFile = $downloadedPackage->extractedSourcePath . '/' . $downloadedPackage->package->extensionName()->name() . '.so';

        if (! file_exists($expectedSoFile)) {
            throw ExtensionBinaryNotFound::fromPrePackagedBinary($expectedSoFile);
        }

        $io->write(sprintf(
            '<info>Pre-packaged binary found:</info> %s',
            $expectedSoFile,
        ));

        return BinaryFile::fromFileWithSha256Checksum($expectedSoFile);
    }

    /** @param list<non-empty-string> $configureOptions */
    private function buildFromSource(
        DownloadedPackage $downloadedPackage,
        TargetPlatform $targetPlatform,
        array $configureOptions,
        IOInterface $io,
    ): BinaryFile {
        $outputCallback = Process::outputCallbackForVerbosity($io, IOInterface::VERBOSE);

        $sourceDateEpoch = Platform::getEnv('SOURCE_DATE_EPOCH');
        if ($sourceDateEpoch === false) {
            $releaseDate     = $downloadedPackage->package->composerPackage()->getReleaseDate();
            $sourceDateEpoch = (string) max(0, $releaseDate?->getTimestamp() ?? 0);
        }

        $buildEnv = ['SOURCE_DATE_EPOCH' => $sourceDateEpoch];

        $phpizePath = $targetPlatform->phpizePath ?? PhpizePath::guessFrom($targetPlatform->phpBinaryPath);

        /**
         * Call a cleanup first; most of the time, we expect to be changing a
         * version (e.g. upgrade, downgrade), in which case the source is
         * already clean anyway; however, sometimes we want to rebuild the
         * current ext, so this will perform a clean first
         */
        $this->cleanup($phpizePath, $downloadedPackage, $io, $outputCallback);

        $this->phpize(
            $phpizePath,
            $downloadedPackage,
            $io,
            $outputCallback,
            $buildEnv,
        );

        $io->write('<info>phpize complete</info>.');

        $configureOptions = $this->withDetectedLibdirOption($configureOptions, $targetPlatform);
        $configureOptions = BundledPhpExtensionsRepository::augmentConfigureOptionsForPhpBundledExtensions(
            $configureOptions,
            $downloadedPackage,
            $targetPlatform,
        );

        $phpConfigPath = $targetPlatform->phpBinaryPath->phpConfigPath();
        if ($phpConfigPath !== null) {
            $configureOptions[] = '--with-php-config=' . $phpConfigPath;
        }

        $this->configure($downloadedPackage, $targetPlatform, $configureOptions, $io, $outputCallback, $buildEnv);

        $optionsOutput = count($configureOptions) ? ' with options: ' . implode(' ', $configureOptions) : '.';
        $io->write('<info>Configure complete</info>' . $optionsOutput);

        try {
            $this->make($targetPlatform, $downloadedPackage, $io, $outputCallback, $buildEnv);
        } catch (ProcessFailedException $p) {
            throw ProcessFailedWithLimitedOutput::fromProcessFailedException($p);
        }

        $expectedSoFile = $downloadedPackage->extractedSourcePath . '/modules/' . $downloadedPackage->package->extensionName()->name() . '.so';

        if (! file_exists($expectedSoFile)) {
            throw ExtensionBinaryNotFound::fromExpectedBinary($expectedSoFile);
        }

        if (
            $targetPlatform->operatingSystemFamily === OperatingSystemFamily::Linux
            && ! (bool) Platform::getEnv('PIE_DISABLE_STRIP_DEBUG')
        ) {
            $this->stripDebugSymbols($expectedSoFile, $io, $outputCallback);
        }

        $io->write(sprintf(
            '<info>Build complete:</info> %s',
            $expectedSoFile,
        ));

        return BinaryFile::fromFileWithSha256Checksum($expectedSoFile);
    }

    /**
     * @param list<non-empty-string> $configureOptions
     *
     * @return list<non-empty-string>
     */
    private function withDetectedLibdirOption(array $configureOptions, TargetPlatform $targetPlatform): array
    {
        if ($this->hasLibdirOption($configureOptions)) {
            return $configureOptions;
        }

        $phpConfigLibdir = $targetPlatform->phpBinaryPath->phpConfigLibdir();
        if ($phpConfigLibdir !== null) {
            $configureOptions[] = '--with-libdir=' . $phpConfigLibdir;
        }

        return $configureOptions;
    }

    /** @param list<non-empty-string> $configureOptions */
    private function hasLibdirOption(array $configureOptions): bool
    {
        foreach ($configureOptions as $configureOption) {
            if (str_starts_with($configureOption, '--with-libdir')) {
                return true;
            }
        }

        return false;
    }

    private function renamesToConfigM4(DownloadedPackage $downloadedPackage, IOInterface $io): void
    {
        $configM4 = $downloadedPackage->extractedSourcePath . DIRECTORY_SEPARATOR . 'config.m4';
        if (file_exists($configM4)) {
            return;
        }

        $io->write('config.m4 does not exist; checking alternatives', verbosity: IOInterface::VERY_VERBOSE);
        foreach (['config0.m4', 'config9.m4'] as $alternateConfigM4) {
            $fullPathToAlternate = $downloadedPackage->extractedSourcePath . DIRECTORY_SEPARATOR . $alternateConfigM4;
            if (file_exists($fullPathToAlternate)) {
                $io->write(sprintf('Renaming %s to config.m4', $alternateConfigM4), verbosity: IOInterface::VERY_VERBOSE);
                rename($fullPathToAlternate, $configM4);

                return;
            }
        }
    }

    /**
     * @param callable(SymfonyProcess::ERR|SymfonyProcess::OUT, string): void|null $outputCallback
     * @param array<string, string>                                                $buildEnv
     */
    private function phpize(
        PhpizePath $phpize,
        DownloadedPackage $downloadedPackage,
        IOInterface $io,
        callable|null $outputCallback,
        array $buildEnv,
    ): void {
        $phpizeCommand = [$phpize->phpizeBinaryPath];

        $io->write(
            '<comment>Running phpize step using: ' . implode(' ', $phpizeCommand) . '</comment>',
            verbosity: IOInterface::VERBOSE,
        );

        $this->renamesToConfigM4($downloadedPackage, $io);

        Process::run(
            $phpizeCommand,
            $downloadedPackage->extractedSourcePath,
            outputCallback: $outputCallback,
            env: $buildEnv,
        );
    }

    /**
     * @param list<non-empty-string>                                               $configureOptions
     * @param callable(SymfonyProcess::ERR|SymfonyProcess::OUT, string): void|null $outputCallback
     * @param array<string, string>                                                $buildEnv
     */
    private function configure(
        DownloadedPackage $downloadedPackage,
        TargetPlatform $targetPlatform,
        array $configureOptions,
        IOInterface $io,
        callable|null $outputCallback,
        array $buildEnv,
    ): void {
        $configureCommand = ['./configure', ...$configureOptions];

        $pcreCompilerFlags = PcreCompilerFlags::forTargetPlatform($targetPlatform);
        if ($pcreCompilerFlags !== null) {
            $buildEnv['CPPFLAGS'] = trim(Platform::getEnv('CPPFLAGS') . ' ' . $pcreCompilerFlags);

            $io->write(
                '<comment>PHP uses an external PCRE library, adding to CPPFLAGS: ' . $pcreCompilerFlags . '</comment>',
                verbosity: IOInterface::VERBOSE,
            );
        }

        $io->write(
            '<comment>Running configure step with: ' . implode(' ', $configureCommand) . '</comment>',
            verbosity: IOInterface::VERBOSE,
        );

        Process::run(
            $configureCommand,
            $downloadedPackage->extractedSourcePath,
            outputCallback: $outputCallback,
            env: $buildEnv,
        );
    }

    /**
     * @param callable(SymfonyProcess::ERR|SymfonyProcess::OUT, string): void|null $outputCallback
     * @param array<string, string>                                                $buildEnv
     */
    private function make(
        TargetPlatform $targetPlatform,
        DownloadedPackage $downloadedPackage,
        IOInterface $io,
        callable|null $outputCallback,
        array $buildEnv,
    ): void {
        $makeCommand = [MakePath::guess()];

        if ($targetPlatform->makeParallelJobs === 1) {
            $io->write('Running make without parallelization - try providing -jN to PIE where N is the number of cores you have.');
        } else {
            $makeCommand[] = sprintf('-j%d', $targetPlatform->makeParallelJobs);
        }

        $makeCommand = BundledPhpExtensionsRepository::augmentMakeCommandForPhpBundledExtensions(
            $makeCommand,
            $downloadedPackage,
        );

        $io->write(
            '<comment>Running make step with: ' . implode(' ', $makeCommand) . '</comment>',
            verbosity: IOInterface::VERBOSE,
        );

        Process::run(
            $makeCommand,
            $downloadedPackage->extractedSourcePath,
            outputCallback: $outputCallback,
            env: $buildEnv,
        );
    }

    /** @param callable(SymfonyProcess::ERR|SymfonyProcess::OUT, string): void|null $outputCallback */
    private function stripDebugSymbols(string $soFile, IOInterface $io, callable|null $outputCallback): void
    {
        $stripCommand = ['strip', '--strip-debug', $soFile];

        $io->write(
            '<comment>Stripping debug symbols with: ' . implode(' ', $stripCommand) . '</comment>',
            verbosity: IOInterface::VERBOSE,
        );

        try {
            Process::run($stripCommand, outputCallback: $outputCallback);
        } catch (ProcessFailedException $e) {
            $io->writeError(sprintf(
                '<warning>Could not strip debug symbols from %s, continuing with unstripped binary: %s</warning>',
                $soFile,
                trim($e->getProcess()->getErrorOutput()),
            ));
        }
    }

    /** @param callable(SymfonyProcess::ERR|SymfonyProcess::OUT, string): void|null $outputCallback */
    private function cleanup(
        PhpizePath $phpize,
        DownloadedPackage $downloadedPackage,
        IOInterface $io,
        callable|null $outputCallback,
    ): void {
        /**
         * A basic, but fallible check to see if we should clean first. This
         * should work "most" of the time, unless someone has removed the
         * configure script manually...
         */
        if (! file_exists($downloadedPackage->extractedSourcePath . '/configure')) {
            $io->write(
                '<comment>Skipping phpize --clean, configure does not exist</comment>',
                verbosity: IOInterface::VERBOSE,
            );

            return;
        }

        $phpizeCleanCommand = [$phpize->phpizeBinaryPath, '--clean'];

        $io->write(
            '<comment>Running phpize --clean step using: ' . implode(' ', $phpizeCleanCommand) . '</comment>',
            verbosity: IOInterface::VERBOSE,
        );

        Process::run(
            $phpizeCleanCommand,
            $downloadedPackage->extractedSourcePath,
            outputCallback: $outputCallback,
        );

        $io->write('<info>Build files cleaned up.</info>');
    }
}
