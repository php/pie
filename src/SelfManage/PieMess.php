<?php

declare(strict_types=1);

namespace Php\Pie\SelfManage;

use Composer\Json\JsonFile;
use Php\Pie\Platform\PackageManager;
use stdClass;

use function array_diff;
use function array_unique;
use function array_values;
use function file_exists;
use function json_decode;
use function json_encode;
use function rtrim;
use function Safe\file_get_contents;
use function Safe\file_put_contents;
use function Safe\mkdir;

use const DIRECTORY_SEPARATOR;
use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;

/**
 * @internal This is not public API for PIE, so should not be depended upon unless you accept the risk of BC breaks
 *
 * @phpstan-type PieMessContent = array{
 *     system_packages?: array<non-empty-string, list<non-empty-string>>,
 *     extensions?: list<non-empty-string>,
 * }
 */
class PieMess
{
    private const PIE_MESS_SCHEMA_FILE_NAME = __DIR__ . '/../../resources/pie-mess-schema.json';
    private const PIE_MESS_FILE_NAME        = 'pie-mess.json';

    public function __construct(private readonly string $pieWorkingDirectory)
    {
    }

    /** @param list<non-empty-string> $packages */
    public function recordSystemPackagesInstalled(PackageManager $packageManager, array $packages): void
    {
        $mess = $this->read();

        $alreadyTracked = $mess['system_packages'][$packageManager->value] ?? [];

        $mess['system_packages'][$packageManager->value] = array_values(array_unique([...$alreadyTracked, ...$packages]));

        $this->write($mess);
    }

    /** @return list<non-empty-string> */
    public function systemPackagesInstalled(PackageManager $packageManager): array
    {
        return $this->read()['system_packages'][$packageManager->value] ?? [];
    }

    /** @param non-empty-string $extensionPath */
    public function recordExtensionInstalled(string $extensionPath): void
    {
        $mess = $this->read();

        $mess['extensions'] = array_values(array_unique([...$mess['extensions'] ?? [], $extensionPath]));

        $this->write($mess);
    }

    /** @return list<non-empty-string> */
    public function extensionsInstalled(): array
    {
        return $this->read()['extensions'] ?? [];
    }

    /** @param list<non-empty-string> $packages */
    public function forgetSystemPackages(PackageManager $packageManager, array $packages): void
    {
        $mess           = $this->read();
        $systemPackages = $mess['system_packages'] ?? [];

        $remaining = array_values(array_diff($systemPackages[$packageManager->value] ?? [], $packages));

        if ($remaining === []) {
            unset($systemPackages[$packageManager->value]);
        } else {
            $systemPackages[$packageManager->value] = $remaining;
        }

        if ($systemPackages === []) {
            unset($mess['system_packages']);
        } else {
            $mess['system_packages'] = $systemPackages;
        }

        $this->write($mess);
    }

    /** @param non-empty-string $extensionPath */
    public function forgetExtension(string $extensionPath): void
    {
        $mess = $this->read();

        $remaining = array_values(array_diff($mess['extensions'] ?? [], [$extensionPath]));

        if ($remaining === []) {
            unset($mess['extensions']);
        } else {
            $mess['extensions'] = $remaining;
        }

        $this->write($mess);
    }

    private function pieMessFullPath(): string
    {
        $workDir = rtrim($this->pieWorkingDirectory, DIRECTORY_SEPARATOR);

        if (! file_exists($workDir)) {
            mkdir($workDir, recursive: true);
        }

        return $workDir . DIRECTORY_SEPARATOR . self::PIE_MESS_FILE_NAME;
    }

    /** @phpstan-assert PieMessContent $messBlob */
    private function validateSchema(mixed $messBlob): void
    {
        JsonFile::validateJsonSchema(
            self::PIE_MESS_FILE_NAME,
            $messBlob === [] ? new stdClass() : $messBlob,
            JsonFile::STRICT_SCHEMA,
            self::PIE_MESS_SCHEMA_FILE_NAME,
        );
    }

    /** @phpstan-return PieMessContent */
    private function read(): array
    {
        $pieMessFileName = $this->pieMessFullPath();
        if (! file_exists($pieMessFileName)) {
            return [];
        }

        $content = file_get_contents($pieMessFileName);
        if ($content === '') {
            return [];
        }

        $mess = json_decode($content, true, flags: JSON_THROW_ON_ERROR);

        $this->validateSchema($mess);

        return $mess;
    }

    /** @param array<array-key, mixed> $mess */
    private function write(array $mess): void
    {
        $this->validateSchema($mess);

        file_put_contents(
            $this->pieMessFullPath(),
            json_encode($mess === [] ? new stdClass() : $mess, flags: JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR),
        );
    }
}
