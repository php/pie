<?php

declare(strict_types=1);

namespace Php\Pie\Platform;

use Composer\Util\Platform;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputInterface;

use function is_file;
use function is_readable;
use function is_string;
use function Safe\file_get_contents;
use function Safe\preg_match;
use function str_contains;

/** @internal */
final class OrTools
{
    /** The upstream C++ SDK ships CMake package metadata without an ortools.pc file. */
    public static function detect(InputInterface $input = new ArgvInput()): string|null
    {
        // Dependency resolution runs before extension-specific options are bound.
        $prefix = $input->getParameterOption('--with-ortools', Platform::getEnv('ORTOOLS_ROOT'), true);
        if (is_string($prefix) && $prefix !== '') {
            return self::versionAt($prefix);
        }

        $brew = Platform::getEnv('HOMEBREW_PREFIX');
        foreach (
            [
                $brew ? $brew . '/opt/or-tools' : '/opt/homebrew/opt/or-tools',
                '/usr/local/opt/or-tools',
                '/home/linuxbrew/.linuxbrew/opt/or-tools',
                '/usr/local',
                '/usr',
                '/opt/ortools',
            ] as $candidate
        ) {
            $version = self::versionAt($candidate);
            if ($version !== null) {
                return $version;
            }
        }

        return null;
    }

    private static function versionAt(string $root): string|null
    {
        if (str_contains($root, '://') || ! is_file($root . '/include/ortools/sat/cp_model.h')) {
            return null;
        }

        if (! is_file($root . '/lib/libortools.dylib') && ! is_file($root . '/lib/libortools.so')) {
            return null;
        }

        $metadata = $root . '/lib/cmake/ortools/ortoolsConfigVersion.cmake';
        if (! is_file($metadata) || ! is_readable($metadata)) {
            return null;
        }

        if (! preg_match('/^\s*set\(PACKAGE_VERSION\s+"(\d+\.\d+(?:\.\d+)?)"\)/m', file_get_contents($metadata), $matches)) {
            return null;
        }

        return $matches[1];
    }
}
