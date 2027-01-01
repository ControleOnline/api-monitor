<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use App\Shim\MissingPackageShim;

/**
 * Stand-in for controleonline/integration (api-monitor#75), injected only by MaintenanceRoutineService of controleonline/common (integration queue routines).
 * The monitor never runs that feature; any call fails loudly.
 */
final class IntegrationService
{
    use MissingPackageShim;

    private const PACKAGE = 'controleonline/integration';
}
