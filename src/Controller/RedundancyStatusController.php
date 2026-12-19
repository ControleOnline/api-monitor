<?php

namespace App\Controller;

use App\Monitor\RedundancyStatus;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/** Public and read-only (api-monitor#12): sanitized snapshot for the redundancy hook, never cached. */
final class RedundancyStatusController
{
    #[Route('/monitor/status/public', name: 'monitor_status_public', methods: ['GET'])]
    public function __invoke(RedundancyStatus $status): JsonResponse
    {
        $response = new JsonResponse($status->get());
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
