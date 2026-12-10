<?php

namespace App\Controller\Monitor;

use App\Security\Monitor\MonitorAccess;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/** The logged-in user's monitor access: role, company and what the app may show. */
final class MeController
{
    #[Route('/monitor/me', name: 'monitor_api_me', methods: ['GET'])]
    public function __invoke(MonitorAccess $access): JsonResponse
    {
        $me = $access->require();

        return new JsonResponse($me->toArray() + [
            'can' => [
                'administer_companies' => $me->isSuperAdmin(),
                'manage_users' => $me->isSuperAdmin() || $me->isCompanyAdmin(),
                'manage_company' => $me->isSuperAdmin() || $me->isCompanyAdmin(),
                'settings' => $me->isSuperAdmin(),
            ],
        ]);
    }
}
