<?php

namespace App\Controller\Monitor;

use App\Controller\Monitor\CompanyApiController;
use App\Security\Monitor\MonitorAccess;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/** The logged-in person's monitor access (from the people links): companies and what the app may show. */
final class MeController
{
    #[Route('/monitor/me', name: 'monitor_api_me', methods: ['GET'])]
    public function __invoke(MonitorAccess $access): JsonResponse
    {
        $people = $access->require();
        $super = $access->isSuperAdmin();

        return new JsonResponse([
            'people' => ['id' => $people->getId(), 'name' => $people->getName()],
            'super_admin' => $super,
            'companies' => array_map(static fn ($c) => CompanyApiController::company($c) + ['manage' => $access->canManage($c)], $access->companies()),
            'can' => ['administer_companies' => $super, 'settings' => $super],
        ]);
    }
}
