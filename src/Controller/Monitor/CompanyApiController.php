<?php

namespace App\Controller\Monitor;

use App\Client\ClientCatalog;
use App\Entity\Company;
use App\Form\CompanyType;
use App\Monitor\CompanyPeople;
use App\Monitor\ReadModel;
use App\Monitor\StateStore;
use App\Security\Monitor\MonitorAccess;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/** Companies: everybody lists the ones they see; only super-admins create, edit and disable them. */
#[Route('/monitor/companies')]
final class CompanyApiController
{
    use JsonApi;

    public function __construct(
        private readonly MonitorAccess $access,
        private readonly EntityManagerInterface $em,
        private readonly FormFactoryInterface $forms,
        private readonly ClientCatalog $catalog,
        private readonly ReadModel $read,
        private readonly CompanyPeople $people,
    ) {
    }

    #[Route('', name: 'monitor_api_companies', methods: ['GET'])]
    public function index(Request $request): JsonResponse
    {
        $q = mb_strtolower(trim((string) $request->query->get('q')));
        $out = [];
        foreach ($this->access->companies() as $company) {
            if ('' !== $q && !str_contains(mb_strtolower($company->getName() . ' ' . $company->getSlug()), $q)) {
                continue;
            }
            $statuses = array_count_values(array_column($this->read->services($company), 'status'));
            $out[] = self::company($company) + ['services' => [
                'total' => array_sum($statuses),
                'down' => $statuses[StateStore::DOWN] ?? 0,
                'up' => $statuses[StateStore::UP] ?? 0,
            ]];
        }

        return new JsonResponse(['items' => $out]);
    }

    #[Route('/{id}', name: 'monitor_api_company', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(int $id): JsonResponse
    {
        return new JsonResponse(self::company($this->access->company($id)));
    }

    #[Route('', name: 'monitor_api_company_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $this->access->requireSuperAdmin();
        $company = new Company();
        $form = $this->forms->create(CompanyType::class, $company, ['csrf_protection' => false]);
        $form->submit(array_intersect_key($this->body($request) + ['active' => true], $form->all()));
        if (!$form->isValid()) {
            return $this->invalid($this->formErrors($form));
        }
        // Every company gets its registration token on creation; the plain value is returned only now.
        $token = $company->regenerateRegistrationToken();
        $this->people->attach($company);
        $this->em->persist($company);
        $this->em->flush();
        $this->catalog->invalidate();

        return new JsonResponse(self::company($company) + ['registration_token' => $token], 201);
    }

    #[Route('/{id}', name: 'monitor_api_company_update', requirements: ['id' => '\d+'], methods: ['PUT', 'PATCH'])]
    public function update(Request $request, int $id): JsonResponse
    {
        $this->access->requireSuperAdmin();
        $company = $this->access->company($id);
        // The slug is the client id the agents send and the key of the state files: fixed after creation.
        $form = $this->forms->create(CompanyType::class, $company, ['csrf_protection' => false, 'slug_locked' => true]);
        $data = $this->body($request);
        unset($data['slug']);
        $form->submit(array_intersect_key($data, $form->all()), false);
        if (!$form->isValid()) {
            $this->em->refresh($company);

            return $this->invalid($this->formErrors($form));
        }
        $this->people->rename($company);
        $this->em->flush();
        $this->catalog->invalidate();

        return new JsonResponse(self::company($company));
    }

    /** @return array<string, mixed> */
    public static function company(Company $company): array
    {
        return ['id' => $company->getId(), 'name' => $company->getName(), 'slug' => $company->getSlug(), 'active' => $company->isActive(), 'people_id' => $company->getPeople()?->getId()];
    }
}
