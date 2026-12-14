<?php

declare(strict_types=1);

namespace Php\Pie\DependencyResolver;

use RuntimeException;

use function sprintf;

/** @internal This is not public API for PIE, so should not be depended upon unless you accept the risk of BC breaks */
class PackageNotPreviouslyDownloaded extends RuntimeException
{
    public static function forRequest(RequestedPackageAndVersion $requestedPackageAndVersion): self
    {
        return new self(sprintf(
            '%s has not been downloaded; run "pie download %s" first',
            $requestedPackageAndVersion->prettyNameAndVersion(),
            $requestedPackageAndVersion->prettyNameAndVersion(),
        ));
    }
}
