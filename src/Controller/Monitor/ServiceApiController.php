<?php

namespace App\Controller\Monitor;

use App\Monitor\ReadModel;
use App\Monitor\ServiceVisibilityStore;
use App\Security\Monitor\MonitorAccess;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Services of a company: checked ones (status, frequency, type, warnings), not monitored ones
 * (tenancies.monitored = 0), the detail of one service with its /health server details and warnings,
 * a check right now, and the Paperclip incidents.
 */
#[Route('/monitor/companies/{id}', requirements: ['id' => '\d+'])]
final class ServiceApiController
{
    use JsonApi;

    public function __construct(
        private readonly MonitorAccess $access,
        private readonly ReadModel $read,
        private readonly ServiceVisibilityStore $visibility,
    ) {
    }

    /** Publishes a service on the Controle Online status page or takes it off; super-admins only. */
    #[Route('/services/{serviceId}/visibility', name: 'monitor_api_service_visibility', requirements: ['serviceId' => '[A-Za-z0-9_.-]+'], methods: ['PUT'])]
    public function visibility(Request $request, int $id, string $serviceId): JsonResponse
    {
        $this->access->requireSuperAdmin();
        $company = $this->access->company($id);
        $visibility = $this->body($request)['visibility'] ?? null;
        if (!in_array($visibility, ['public', 'internal'], true)) {
            return $this->invalid('Informe visibility: public ou internal.');
        }
        if (null === $this->read->service($company, $serviceId)) {
            throw new NotFoundHttpException('Serviço não encontrado.');
        }
        $this->visibility->set($company, $serviceId, 'public' === $visibility);

        return new JsonResponse(['id' => $serviceId, 'visibility' => $visibility]);
    }

    #[Route('/services', name: 'monitor_api_services', methods: ['GET'])]
    public function index(Request $request, int $id): JsonResponse
    {
        $company = $this->access->company($id);
        $tab = 'unmonitored' === $request->query->get('tab') ? 'unmonitored' : 'monitored';

        return new JsonResponse([
            'tab' => $tab,
            'items' => 'unmonitored' === $tab ? $this->read->unmonitored($company) : $this->read->services($company),
        ]);
    }

    #[Route('/services/{serviceId}', name: 'monitor_api_service', requirements: ['serviceId' => '[A-Za-z0-9_.-]+'], methods: ['GET'])]
    public function show(int $id, string $serviceId): JsonResponse
    {
        $company = $this->access->company($id);

        return new JsonResponse($this->read->service($company, $serviceId) ?? throw new NotFoundHttpException('Serviço não encontrado.'));
    }

    /** Checks the service now; the state, alerts and incidents follow on the next /monitor/run. */
    #[Route('/services/{serviceId}/check', name: 'monitor_api_service_check', requirements: ['serviceId' => '[A-Za-z0-9_.-]+'], methods: ['POST'])]
    public function check(int $id, string $serviceId): JsonResponse
    {
        $company = $this->access->company($id);

        return new JsonResponse($this->read->checkNow($company, $serviceId) ?? throw new NotFoundHttpException('Serviço não monitorado.'));
    }

    #[Route('/incidents', name: 'monitor_api_company_incidents', methods: ['GET'])]
    public function incidents(int $id): JsonResponse
    {
        return new JsonResponse(['items' => $this->read->incidents($this->access->company($id))]);
    }
}
