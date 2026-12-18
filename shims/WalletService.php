<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use App\Shim\MissingPackageShim;

/**
 * Stand-in for controleonline/financial (api-monitor#10): ConfigService of controleonline/common injects it
 * only for the wallets of the PDV setup (discoveryMainConfigs). Remove it if the package comes back.
 */
final class WalletService
{
    use MissingPackageShim;

    private const PACKAGE = 'controleonline/financial';
}
