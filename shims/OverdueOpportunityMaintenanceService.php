<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use App\Shim\MissingPackageShim;

/**
 * Stand-in for controleonline/tasks (api-monitor#75), injected only by MaintenanceRoutineService of controleonline/common (CRM routine).
 * The monitor never runs that feature; any call fails loudly.
 */
final class OverdueOpportunityMaintenanceService
{
    use MissingPackageShim;

    private const PACKAGE = 'controleonline/tasks';
}
