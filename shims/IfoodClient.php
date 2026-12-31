<?php

declare(strict_types=1);

namespace ControleOnline\Service\Client;

use App\Shim\MissingPackageShim;

/**
 * Stand-in for controleonline/integration (api-monitor#75), injected only by iFoodConnectController of controleonline/users (marketplace login).
 * The monitor never runs that feature; any call fails loudly.
 */
final class IfoodClient
{
    use MissingPackageShim;

    private const PACKAGE = 'controleonline/integration';
}
