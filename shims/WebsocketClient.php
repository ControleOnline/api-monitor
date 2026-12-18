<?php

declare(strict_types=1);

namespace ControleOnline\Service\Client;

use App\Shim\MissingPackageShim;

/**
 * Stand-in for controleonline/websocket-server (api-monitor#10): PrintService of controleonline/common injects
 * it only to push print spools to PDV devices. Remove it if the package comes back.
 */
final class WebsocketClient
{
    use MissingPackageShim;

    private const PACKAGE = 'controleonline/websocket-server';
}
