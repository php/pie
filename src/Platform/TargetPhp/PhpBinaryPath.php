<?php

declare(strict_types=1);

namespace Php\Pie\Platform\TargetPhp;

use Composer\IO\IOInterface;
use Composer\Util\Platform;
use Php\Pie\ExtensionName;
use Php\Pie\Platform\Architecture;
use Php\Pie\Platform\DebugBuild;
use Php\Pie\Platform\OperatingSystem;
use Php\Pie\Platform\OperatingSystemFamily;
use Php\Pie\Platform\TargetPhp\Exception\ExtensionPathProblem;
use Php\Pie\Util\Process;
use RuntimeException;
use Safe\Exceptions\FilesystemException;
use Symfony\Component\Process\PhpExecutableFinder;
use Webmozart\Assert\Assert;

use function array_filter;
use function array_key_exists;
use function array_keys;
use function array_map;
use function assert;
use function count;
use function ctype_digit;
use function dirname;
use function explode;
use function file_exists;
use function implode;
use function in_array;
use function is_dir;
use function is_executable;
use function ltrim;
use function rtrim;
use function Safe\file_get_contents;
use function Safe\mkdir;
use function Safe\preg_match;
use function Safe\preg_replace;
use function sprintf;
use function strtolower;
use function trim;

use const DIRECTORY_SEPARATOR;

/**
 * @internal This is not public API for PIE, so should not be depended upon unless you accept the risk of BC breaks
 *
 * @immutable
 */
class PhpBinaryPath
{
    /**
     * @param non-empty-string      $phpBinaryPath
     * @param non-empty-string|null $phpConfigPath
     * @param non-empty-string      $versionWithExtra
     * @param non-empty-string      $machine
     */
    private function __construct(
        public readonly string $phpBinaryPath,
        private readonly string|null $phpConfigPath,
        private readonly int $majorVersion,
        private readonly int $minorVersion,
        private readonly int $releaseVersion,
        private readonly string $versionWithExtra,
        private readonly OperatingSystemFamily $osFamily,
        private readonly string $machine,
        private readonly int $intSize,
    ) {
    }

    /**
     * @param non-empty-string      $phpBinaryPath
     * @param non-empty-string|null $phpConfigPath
     */
    private static function fromValidLookingPhpBinary(string $phpBinaryPath, string|null $phpConfigPath): self
    {
        if (! file_exists($phpBinaryPath)) {
            throw Exception\InvalidPhpBinaryPath::fromNonExistentPhpBinary($phpBinaryPath);
        }

        if (! Platform::isWindows() && ! is_executable($phpBinaryPath)) {
            throw Exception\InvalidPhpBinaryPath::fromNonExecutablePhpBinary($phpBinaryPath);
        }

        // Read all INI-independent details in one process. PHP_OS_FAMILY was added in PHP 7.2.
        $output  = Process::run([
            $phpBinaryPath,
            '-n',
            '-r',
            <<<'PHP'
            if (defined('PHP_OS_FAMILY')) {
                $family = PHP_OS_FAMILY;
            } elseif ('\\' === DIRECTORY_SEPARATOR) {
                $family = 'Windows';
            } elseif (in_array(PHP_OS, array('DragonFly', 'FreeBSD', 'NetBSD', 'OpenBSD'), true)) {
                $family = 'BSD';
            } elseif (PHP_OS === 'SunOS') {
                $family = 'Solaris';
            } else {
                $family = in_array(PHP_OS, array('Darwin', 'Linux'), true) ? PHP_OS : 'Unknown';
            }

            echo PHP_MAJOR_VERSION, "\n", PHP_MINOR_VERSION, "\n", PHP_RELEASE_VERSION, "\n", PHP_VERSION, "\n",
                $family, "\n", php_uname('m'), "\n", PHP_INT_SIZE;
            PHP,
        ]);
        $details = [];
        foreach (explode("\n", self::cleanWarningAndDeprecationsFromOutput($output)) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            $details[] = $line;
        }

        $family = OperatingSystemFamily::tryFrom(strtolower($details[4] ?? ''));
        if (
            count($details) !== 7
            || ! ctype_digit($details[0])
            || ! ctype_digit($details[1])
            || ! ctype_digit($details[2])
            || $family === null
            || ! in_array($details[6], ['4', '8'], true)
        ) {
            throw Exception\InvalidPhpBinaryPath::fromInvalidPhpBinary($phpBinaryPath);
        }

        return new self(
            $phpBinaryPath,
            $phpConfigPath,
            (int) $details[0],
            (int) $details[1],
            (int) $details[2],
            $details[3],
            $family,
            $details[5],
            (int) $details[6],
        );
    }

    /** @return non-empty-string */
    public function phpApiVersion(): string
    {
        if (
            preg_match('/PHP API([ =>\t]*)(.*)/', $this->phpinfo(), $m)
            && array_key_exists(2, $m)
            && $m[2] !== ''
        ) {
            return $m[2];
        }

        throw new RuntimeException('Failed to find PHP API version...');
    }

    public function debugMode(): DebugBuild
    {
        if (
            preg_match('/Debug Build([ =>\t]*)(.*)/', $this->phpinfo(), $m)
            && $m[2] !== ''
        ) {
            return $m[2] === 'yes' ? DebugBuild::Debug : DebugBuild::NoDebug;
        }

        throw new RuntimeException('Failed to find PHP API version...');
    }

    /** @return non-empty-string */
    public function extensionPath(string|null $prefixInstallRoot = null): string
    {
        $phpinfo = $this->phpinfo();

        $extensionPath = null;

        if (
            preg_match('#^extension_dir\s+=>\s+([^=]+)\s+=>\s+([^=]+)$#m', $phpinfo, $matches)
            && trim($matches[1]) !== ''
            && trim($matches[1]) !== 'no value'
        ) {
            $extensionPath = trim($matches[1]);
            assert($extensionPath !== '');

            if (self::operatingSystem() !== OperatingSystem::Windows && $prefixInstallRoot !== null && $prefixInstallRoot !== '') {
                $extensionPath = rtrim($prefixInstallRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . ltrim($extensionPath, DIRECTORY_SEPARATOR);
            }

            if (file_exists($extensionPath) && is_dir($extensionPath)) {
                return $extensionPath;
            }

            // `extension_dir` may be a relative URL on Windows, so resolve it according to the location of PHP
            if (self::operatingSystem() === OperatingSystem::Windows) {
                $phpPath              = dirname($this->phpBinaryPath);
                $attemptExtensionPath = $phpPath . DIRECTORY_SEPARATOR . $extensionPath;

                if (file_exists($attemptExtensionPath) && is_dir($attemptExtensionPath)) {
                    return $attemptExtensionPath;
                }
            }

            // if the path is absolute, try to create it
            try {
                mkdir($extensionPath, 0777, true);
            } catch (FilesystemException) {
                throw ExtensionPathProblem::new($this, $extensionPath);
            }

            if (file_exists($extensionPath) && is_dir($extensionPath)) {
                return $extensionPath;
            }
        }

        throw ExtensionPathProblem::new($this, $extensionPath);
    }

    /** @return non-empty-string|null */
    public function phpConfigExtensionPath(): string|null
    {
        if ($this->phpConfigPath === null) {
            return null;
        }

        $extensionDir = self::cleanWarningAndDeprecationsFromOutput(Process::run([$this->phpConfigPath, '--extension-dir']));

        return $extensionDir !== '' ? $extensionDir : null;
    }

    /** @return non-empty-string|null */
    public function phpConfigLibdir(): string|null
    {
        if ($this->phpConfigPath === null) {
            return null;
        }

        $configureOptions = self::cleanWarningAndDeprecationsFromOutput(Process::run([$this->phpConfigPath, '--configure-options']));

        return self::libdirFromConfigureOptions($configureOptions);
    }

    public function phpConfigHeader(): string|null
    {
        if ($this->phpConfigPath === null) {
            return null;
        }

        $includeDir = self::cleanWarningAndDeprecationsFromOutput(Process::run([$this->phpConfigPath, '--include-dir']));

        $phpConfigHeaderPath = $includeDir . DIRECTORY_SEPARATOR . 'main' . DIRECTORY_SEPARATOR . 'php_config.h';
        if ($includeDir === '' || ! file_exists($phpConfigHeaderPath)) {
            return null;
        }

        return file_get_contents($phpConfigHeaderPath);
    }

    /** @return non-empty-string|null */
    private static function libdirFromConfigureOptions(string $configureOptions): string|null
    {
        if (! preg_match('/--with-libdir=([^\s\'"]+)/', $configureOptions, $matches)) {
            return null;
        }

        return $matches[1];
    }

    public function assertExtensionIsLoadedInRuntime(ExtensionName $extension, IOInterface|null $io = null): void
    {
        if (! in_array(strtolower($extension->name()), array_map('strtolower', array_keys($this->extensions())))) {
            throw Exception\ExtensionIsNotLoaded::fromExpectedExtension(
                $this,
                $extension,
            );
        }

        if ($io === null) {
            return;
        }

        $io->write(
            sprintf(
                'Successfully asserted that extension %s is loaded in runtime.',
                $extension->name(),
            ),
            verbosity: IOInterface::VERBOSE,
        );
    }

    /** @return non-empty-string|null */
    public function additionalIniDirectory(): string|null
    {
        if (
            preg_match('/Scan this dir for additional \.ini files([ =>\t]*)(.*)/', $this->phpinfo(), $m)
            && array_key_exists(2, $m)
            && $m[2] !== ''
            && $m[2] !== '(none)'
        ) {
            return $m[2];
        }

        return null;
    }

    /** @return non-empty-string|null */
    public function loadedIniConfigurationFile(): string|null
    {
        if (
            preg_match('/Loaded Configuration File([ =>\t]*)(.*)/', $this->phpinfo(), $m)
            && array_key_exists(2, $m)
            && $m[2] !== ''
            && $m[2] !== '(none)'
        ) {
            return $m[2];
        }

        return null;
    }

    /** @return non-empty-string|null */
    public function buildProvider(): string|null
    {
        /**
         * Newer versions of PHP will have a `PHP_BUILD_PROVIDER` constant
         * defined - {@link https://github.com/php/php-src/pull/19157}
         */
        if (
            preg_match('/Build Provider([ =>\t]*)(.*)/', $this->phpinfo(), $m)
            && array_key_exists(2, $m)
            && $m[2] !== ''
            && $m[2] !== '(none)'
        ) {
            return $m[2];
        }

        return null;
    }

    public function usesExternalPcre(): bool
    {
        return preg_match('/^Configure Command\s*=>.*--with-external-pcre\b/m', $this->phpinfo()) === 1;
    }

    /**
     * Returns a map where the key is the name of the extension and the value is the version ('0' if not defined)
     *
     * @return array<string, string>
     */
    public function extensions(): array
    {
        $extVersionsList = self::cleanWarningAndDeprecationsFromOutput(Process::run([
            $this->phpBinaryPath,
            '-r',
            <<<'PHP'
            foreach (get_loaded_extensions() as $name) {
                $version = phpversion($name);
                echo $name, ':', $version === false ? '0' : $version, "\n";
            }
            PHP,
        ]));

        $versions = [];
        foreach (explode("\n", $extVersionsList) as $row) {
            [$name, $version] = explode(':', $row, 2);
            $versions[$name]  = $version;
        }

        return $versions;
    }

    public function operatingSystem(): OperatingSystem
    {
        return $this->osFamily === OperatingSystemFamily::Windows ? OperatingSystem::Windows : OperatingSystem::NonWindows;
    }

    public function operatingSystemFamily(): OperatingSystemFamily
    {
        return $this->osFamily;
    }

    /** @return non-empty-string */
    public function version(): string
    {
        return $this->majorVersion . '.' . $this->minorVersion . '.' . $this->releaseVersion;
    }

    /** @return non-empty-string */
    public function phpVersionWithExtra(): string
    {
        return $this->versionWithExtra;
    }

    /** @return non-empty-string */
    public function majorMinorVersion(): string
    {
        return $this->majorVersion . '.' . $this->minorVersion;
    }

    public function majorVersion(): int
    {
        return $this->majorVersion;
    }

    public function minorVersion(): int
    {
        return $this->minorVersion;
    }

    public function machineType(): Architecture
    {
        /**
         * On Windows, this will be x32 or x64; should not be used on other platforms
         *
         * Based on xdebug.org wizard, copyright Derick Rethans, used under MIT licence
         *
         * @link https://github.com/xdebug/xdebug.org/blob/aff649f2c3ca303ad471e6ed9dd29c0db16d3e22/src/XdebugVersion.php#L186-L190
         */
        if (
            $this->operatingSystem() === OperatingSystem::Windows
            && preg_match('/Architecture([ =>\t]*)(x[0-9]*)/', $this->phpinfo(), $m)
        ) {
            return Architecture::parseArchitecture($m[2]);
        }

        $unameArchitecture = Architecture::parseArchitecture($this->machine);

        // If we're not on ARM, a more reliable way of determining 32-bit/64-bit is to use PHP_INT_SIZE
        if ($unameArchitecture !== Architecture::arm64) {
            return $this->phpIntSize() === 4 ? Architecture::x86 : Architecture::x86_64;
        }

        return $unameArchitecture;
    }

    public function phpIntSize(): int
    {
        return $this->intSize;
    }

    /** @return non-empty-string */
    public function phpinfo(): string
    {
        $phpInfo = self::cleanWarningAndDeprecationsFromOutput(Process::run([
            $this->phpBinaryPath,
            '-i',
        ]));

        Assert::stringNotEmpty($phpInfo, sprintf('Could not run phpinfo using %s', $this->phpBinaryPath));

        return $phpInfo;
    }

    /**
     * This will only be set if {@see self::fromPhpConfigExecutable()} is used to create this {@see self}, otherwise
     * will return `null`.
     *
     * @return non-empty-string|null
     */
    public function phpConfigPath(): string|null
    {
        return $this->phpConfigPath;
    }

    /** @param non-empty-string $phpConfig */
    public static function fromPhpConfigExecutable(string $phpConfig): self
    {
        $phpExecutable = self::cleanWarningAndDeprecationsFromOutput(Process::run([$phpConfig, '--php-binary']));
        Assert::stringNotEmpty($phpExecutable, 'Could not find path to PHP executable.');

        return self::fromValidLookingPhpBinary($phpExecutable, $phpConfig);
    }

    /** @param non-empty-string $phpBinary */
    public static function fromPhpBinaryPath(string $phpBinary): self
    {
        return self::fromValidLookingPhpBinary($phpBinary, null);
    }

    public static function fromCurrentProcess(): self
    {
        $phpExecutable = trim((string) (new PhpExecutableFinder())->find());
        Assert::stringNotEmpty($phpExecutable, 'Could not find path to PHP executable.');

        return self::guessWithPhpConfig(self::fromValidLookingPhpBinary($phpExecutable, null));
    }

    /** @param non-empty-string $phpConfigPath */
    private function withPhpConfigPath(string $phpConfigPath): self
    {
        return new self(
            $this->phpBinaryPath,
            $phpConfigPath,
            $this->majorVersion,
            $this->minorVersion,
            $this->releaseVersion,
            $this->versionWithExtra,
            $this->osFamily,
            $this->machine,
            $this->intSize,
        );
    }

    private static function guessWithPhpConfig(self $phpBinaryPath): self
    {
        $phpConfigAttempts = [];

        // Try to add `phpize` from path
        $whichPhpize = new \Symfony\Component\Process\Process(['which', 'php-config']);
        if ($whichPhpize->run() === 0) {
            $phpConfigAttempts[] = trim($whichPhpize->getOutput());
        }

        $phpConfigAttempts[] = preg_replace('((.*)php)', '$1php-config', $phpBinaryPath->phpBinaryPath);

        foreach ($phpConfigAttempts as $phpConfigAttempt) {
            assert($phpConfigAttempt !== '');
            if (! file_exists($phpConfigAttempt) || ! is_executable($phpConfigAttempt)) {
                continue;
            }

            $phpizeProcess = new \Symfony\Component\Process\Process([$phpConfigAttempt, '--php-binary']);
            if ($phpizeProcess->run() !== 0) {
                continue;
            }

            if (trim($phpizeProcess->getOutput()) !== $phpBinaryPath->phpBinaryPath) {
                continue;
            }

            $phpConfigApiVersionProcess = new \Symfony\Component\Process\Process([$phpConfigAttempt, '--phpapi']);

            // older versions of php-config did not have `--phpapi`, so we can't perform this validation
            if ($phpConfigApiVersionProcess->run() !== 0) {
                return $phpBinaryPath->withPhpConfigPath($phpConfigAttempt);
            }

            if (trim($phpConfigApiVersionProcess->getOutput()) === $phpBinaryPath->phpApiVersion()) {
                return $phpBinaryPath->withPhpConfigPath($phpConfigAttempt);
            }
        }

        return $phpBinaryPath;
    }

    private static function cleanWarningAndDeprecationsFromOutput(string $testOutput): string
    {
        // Note: xdebug can prefix `PHP ` onto warnings/deprecations, so filter them out too
        return trim(implode(
            "\n",
            array_filter(
                explode("\n", $testOutput),
                static fn (string $line) => ! preg_match('/^(Deprecated|Warning|PHP Warning|PHP Deprecated):/', $line),
            ),
        ));
    }
}
