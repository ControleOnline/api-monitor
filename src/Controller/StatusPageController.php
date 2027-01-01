<?php

namespace App\Controller;

use App\Monitor\PublicStatus;
use App\Monitor\StatusPage;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/** Public and read-only source of the status page (WordPress plugin in wordpress-plugin/). */
final class StatusPageController
{
    #[Route('/monitor/status/page', name: 'monitor_status_page', methods: ['GET'])]
    public function __invoke(StatusPage $page): JsonResponse
    {
        $response = new JsonResponse($page->get());
        $response->setPublic();
        $response->setMaxAge(PublicStatus::CACHE_SECONDS);

        return $response;
    }
}
