<?php

namespace App\Controller;

use App\Monitor\PublicStatus;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/** Public and read-only: only the sanitized document of PublicStatus, cached for 60 s. */
final class PublicStatusController
{
    #[Route('/monitor/status', name: 'monitor_status', methods: ['GET'])]
    public function __invoke(PublicStatus $status): JsonResponse
    {
        $response = new JsonResponse($status->get());
        $response->setPublic();
        $response->setMaxAge(PublicStatus::CACHE_SECONDS);

        return $response;
    }
}
