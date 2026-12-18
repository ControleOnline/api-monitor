<?php

declare(strict_types=1);

namespace App\Shim;

/**
 * Behaviour of the stand-ins in shims/ (api-monitor#10): classes of packages that are not installed in the
 * monitor but that the kept controleonline packages type-hint in constructors. The monitor never reaches
 * the features that use them; any call fails loudly instead of silently doing nothing.
 */
trait MissingPackageShim
{
    /** @param array<mixed> $arguments */
    public function __call(string $name, array $arguments): never
    {
        throw new \LogicException(sprintf('%s::%s() needs %s, which is not installed in api-monitor.', self::class, $name, self::PACKAGE));
    }
}
