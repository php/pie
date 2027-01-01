<?php

declare(strict_types=1);

namespace Php\PieUnitTest\Platform;

use Composer\Util\Platform;
use Php\Pie\Platform\OrTools;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Filesystem\Filesystem;

use function sys_get_temp_dir;
use function uniqid;

#[CoversClass(OrTools::class)]
final class OrToolsTest extends TestCase
{
    private string $sdk;
    private Filesystem $files;
    private string|false $previousRoot;

    protected function setUp(): void
    {
        $this->sdk          = sys_get_temp_dir() . '/' . uniqid('pie-ortools-', true);
        $this->files        = new Filesystem();
        $this->previousRoot = Platform::getEnv('ORTOOLS_ROOT');
        Platform::putEnv('ORTOOLS_ROOT', $this->sdk);
    }

    protected function tearDown(): void
    {
        if ($this->previousRoot === false) {
            Platform::clearEnv('ORTOOLS_ROOT');
        } else {
            Platform::putEnv('ORTOOLS_ROOT', $this->previousRoot);
        }

        $this->files->remove($this->sdk);
    }

    public function testDetectsSdkFromEnvironmentOnlyWhenComplete(): void
    {
        $input    = new ArgvInput(['pie']);
        $metadata = $this->sdk . '/lib/cmake/ortools/ortoolsConfigVersion.cmake';
        $this->files->dumpFile($metadata, 'set(PACKAGE_VERSION "9.15.6755")');
        self::assertNull(OrTools::detect($input));
        $this->files->dumpFile($this->sdk . '/include/ortools/sat/cp_model.h', '');
        self::assertNull(OrTools::detect($input));
        $this->files->dumpFile($this->sdk . '/lib/libortools.so', '');
        self::assertSame('9.15.6755', OrTools::detect($input));
        $this->files->dumpFile($metadata, 'invalid');
        self::assertNull(OrTools::detect($input));
    }

    public function testExplicitPrefixTakesPrecedenceOverEnvironment(): void
    {
        $this->files->dumpFile($this->sdk . '/include/ortools/sat/cp_model.h', '');
        $this->files->dumpFile($this->sdk . '/lib/libortools.dylib', '');
        $this->files->dumpFile($this->sdk . '/lib/cmake/ortools/ortoolsConfigVersion.cmake', 'set(PACKAGE_VERSION "9.15")');
        self::assertNull(OrTools::detect(new ArgvInput(['pie', '--with-ortools=' . $this->sdk . '/missing'])));
        Platform::putEnv('ORTOOLS_ROOT', $this->sdk . '/missing');
        self::assertSame('9.15', OrTools::detect(new ArgvInput(['pie', '--with-ortools=' . $this->sdk])));
    }
}
