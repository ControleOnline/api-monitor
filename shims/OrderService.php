<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use App\Shim\MissingPackageShim;

/**
 * Stand-in for controleonline/orders (api-monitor#10): HydratedReadProvider of controleonline/common injects it
 * only to normalize Order items, and there is no Order entity in the monitor. Remove it if the package comes back.
 */
final class OrderService
{
    use MissingPackageShim;

    private const PACKAGE = 'controleonline/orders';
}
