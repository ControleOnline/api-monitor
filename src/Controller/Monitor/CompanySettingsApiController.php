<?php

namespace App\Controller\Monitor;

use App\Client\ClientCatalog;
use App\ClientDatabase\ClientServerCatalog;
use App\ClientDatabase\ServerReader;
use App\Entity\AiProvider;
use App\Entity\AlertPolicy;
use App\Entity\Channel;
use App\Entity\ClientDatabase;
use App\Entity\Company;
use App\Entity\CompanyItem;
use App\Entity\Monitor;
use App\Form\AiProviderType;
use App\Form\AlertPolicyType;
use App\Form\ChannelType;
use App\Form\ClientDatabaseType;
use App\Form\MonitorType;
use App\Monitor\HealthWarnings;
use App\Monitor\RegistrationStore;
use App\Security\Monitor\MonitorAccess;
use App\Security\SecretBox;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Company configuration (company-admins of the company and super-admins): alert policy and /health limits,
 * monitors, AIs, alert channels, registration token and registrations of the healthcheck agents, client
 * database. Secrets are write-only (never returned); every change drops the cached catalog.
 */
#[Route('/monitor/companies/{id}', requirements: ['id' => '\d+'])]
final class CompanySettingsApiController
{
    use JsonApi;

    /** Per section: entity, form, write-only secret fields (field => setter). */
    private const SECTIONS = [
        'monitors' => ['entity' => Monitor::class, 'form' => MonitorType::class, 'secrets' => []],
        'ais' => ['entity' => AiProvider::class, 'form' => AiProviderType::class, 'secrets' => ['secret' => 'setSecretEncrypted']],
        'channels' => ['entity' => Channel::class, 'form' => ChannelType::class, 'secrets' => ['botToken' => 'setBotTokenEncrypted', 'apiKey' => 'setApiKeyEncrypted']],
    ];

    public function __construct(
        private readonly MonitorAccess $access,
        private readonly EntityManagerInterface $em,
        private readonly FormFactoryInterface $forms,
        private readonly SecretBox $box,
        private readonly RegistrationStore $registrations,
        private readonly ClientCatalog $catalog,
        private readonly ClientServerCatalog $servers,
        private readonly ServerReader $reader,
    ) {
    }

    #[Route('/settings', name: 'monitor_api_settings', methods: ['GET'])]
    public function index(int $id): JsonResponse
    {
        $company = $this->access->company($id, true);
        $out = [
            'company' => CompanyApiController::company($company),
            'policy' => $this->policyArray($this->policy($company)),
            'encryption_ready' => $this->box->isConfigured(),
            'has_registration_token' => $company->hasRegistrationToken(),
            'registrations' => array_values($this->registrations->forClient($company->getSlug())),
            'database' => $this->databaseArray($company),
        ];
        foreach (self::SECTIONS as $section => $spec) {
            $out[$section] = array_map(self::item(...), $this->em->getRepository($spec['entity'])->findBy(['company' => $company], ['code' => 'ASC']));
        }

        return new JsonResponse($out);
    }

    #[Route('/policy', name: 'monitor_api_policy', methods: ['PUT', 'PATCH'])]
    public function policyUpdate(Request $request, int $id): JsonResponse
    {
        $company = $this->access->company($id, true);
        $policy = $this->policy($company);
        $data = $this->body($request);
        if (array_key_exists('health_thresholds', $data)) {
            try {
                $policy->setHealthThresholds(is_array($data['health_thresholds']) ? HealthWarnings::sanitize($data['health_thresholds']) : null);
            } catch (\InvalidArgumentException $e) {
                return $this->invalid(['health_thresholds' => [$e->getMessage()]]);
            }
            unset($data['health_thresholds']);
        }
        $form = $this->forms->create(AlertPolicyType::class, $policy, ['csrf_protection' => false]);
        $form->submit(array_intersect_key(self::camel($data), $form->all()), false);
        if (!$form->isValid()) {
            return $this->invalid($this->formErrors($form));
        }
        $this->em->persist($policy);
        $this->em->flush();
        $this->catalog->invalidate();

        return new JsonResponse($this->policyArray($policy));
    }

    /** New registration token for the agents; only its hash is stored, the plain value is returned only now. */
    #[Route('/registration-token', name: 'monitor_api_registration_token', methods: ['POST'])]
    public function registrationToken(int $id): JsonResponse
    {
        $company = $this->access->company($id, true);
        $token = $company->regenerateRegistrationToken();
        $this->em->flush();

        return new JsonResponse(['registration_token' => $token]);
    }

    #[Route('/registrations/{serviceId}', name: 'monitor_api_registration_delete', requirements: ['serviceId' => 'sdk-[a-f0-9]{12}'], methods: ['DELETE'])]
    public function deleteRegistration(int $id, string $serviceId): JsonResponse
    {
        $company = $this->access->company($id, true);
        $this->registrations->remove($company->getSlug(), $serviceId);

        return new JsonResponse(null, 204);
    }

    #[Route('/{section}', name: 'monitor_api_item_create', requirements: ['section' => 'monitors|ais|channels'], methods: ['POST'])]
    #[Route('/{section}/{code}', name: 'monitor_api_item_update', requirements: ['section' => 'monitors|ais|channels', 'code' => '[a-z0-9-]+'], methods: ['PUT', 'PATCH'])]
    public function save(Request $request, int $id, string $section, ?string $code = null): JsonResponse
    {
        $company = $this->access->company($id, true);
        $spec = self::SECTIONS[$section];
        $isNew = null === $code;
        $item = $isNew ? new $spec['entity']($company) : $this->find($company, $section, $code);
        $data = self::camel($this->body($request));
        // Standalone services: frequency in minutes and "monitored" are the minInterval and enabled of the row.
        if ('monitors' === $section) {
            if (isset($data['frequencyMinutes'])) {
                $data['minInterval'] = 60 * max(1, (int) $data['frequencyMinutes']);
            }
            if (array_key_exists('monitored', $data)) {
                $data['enabled'] = $data['monitored'];
            }
            unset($data['frequencyMinutes'], $data['monitored']);
        }
        foreach (['recipients' => "\n", 'expectedStatus' => ', '] as $field => $glue) {
            if (is_array($data[$field] ?? null)) {
                $data[$field] = implode($glue, $data[$field]);
            }
        }
        if (!$isNew) {
            unset($data['code']);
        }
        $form = $this->forms->create($spec['form'], $item, ['csrf_protection' => false, 'is_new' => $isNew]);
        $form->submit(array_intersect_key($data, $form->all()), $isNew);
        if (!$form->isValid() || !$this->applySecrets($form, $item, $spec['secrets'])) {
            if (!$isNew) {
                $this->em->refresh($item);
            }

            return $this->invalid($this->formErrors($form));
        }
        if ($isNew) {
            $this->em->persist($item);
        }
        $this->em->flush();
        $this->catalog->invalidate();

        return new JsonResponse(self::item($item), $isNew ? 201 : 200);
    }

    #[Route('/{section}/{code}', name: 'monitor_api_item_delete', requirements: ['section' => 'monitors|ais|channels', 'code' => '[a-z0-9-]+'], methods: ['DELETE'])]
    public function delete(int $id, string $section, string $code): JsonResponse
    {
        $company = $this->access->company($id, true);
        $this->em->remove($this->find($company, $section, $code));
        $this->em->flush();
        $this->catalog->invalidate();

        return new JsonResponse(null, 204);
    }

    #[Route('/database', name: 'monitor_api_database_save', methods: ['PUT'])]
    public function databaseSave(Request $request, int $id): JsonResponse
    {
        $company = $this->access->company($id, true);
        $db = $this->em->getRepository(ClientDatabase::class)->findOneBy(['company' => $company]);
        $isNew = null === $db;
        $db ??= new ClientDatabase($company);
        $data = self::camel($this->body($request));
        if (isset($data['password'])) {
            $data['plainPassword'] = $data['password'];
            unset($data['password']);
        }
        $form = $this->forms->create(ClientDatabaseType::class, $db, ['csrf_protection' => false, 'is_new' => $isNew]);
        $form->submit(array_intersect_key($data, $form->all()), $isNew);
        if (!$form->isValid()) {
            if (!$isNew) {
                $this->em->refresh($db);
            }

            return $this->invalid($this->formErrors($form));
        }
        $plain = (string) $form->get('plainPassword')->getData();
        if ('' !== $plain) {
            if (!$this->box->isConfigured()) {
                return $this->invalid('MONITOR_SECRET_KEY não configurada no servidor: não é possível guardar a senha.');
            }
            $db->setPasswordEncrypted($this->box->encrypt($plain));
        }
        $this->em->persist($db);
        $this->em->flush();
        $this->servers->invalidate($company->getSlug());

        return new JsonResponse($this->databaseArray($company));
    }

    /** Reads the client database now and refreshes the cached list of its services. */
    #[Route('/database/test', name: 'monitor_api_database_test', methods: ['POST'])]
    public function databaseTest(int $id): JsonResponse
    {
        $company = $this->access->company($id, true);
        $db = $this->em->getRepository(ClientDatabase::class)->findOneBy(['company' => $company]) ?? throw new NotFoundHttpException('Banco do cliente não configurado.');
        try {
            $services = $this->reader->read($db->toCacheArray());
            $db->recordTest(true, null);
            $this->servers->invalidate($company->getSlug());
            $this->servers->store($company->getSlug(), $services);
            $result = ['ok' => true, 'message' => sprintf('Conexão OK: %d serviço(s) encontrado(s).', count($services))];
        } catch (\Throwable $e) {
            $db->recordTest(false, ClientServerCatalog::describe($e));
            $result = ['ok' => false, 'message' => 'Falha no teste: ' . ClientServerCatalog::describe($e)];
        }
        $this->em->flush();

        return new JsonResponse($result + ['database' => $this->databaseArray($company)]);
    }

    private function policy(Company $company): AlertPolicy
    {
        return $this->em->getRepository(AlertPolicy::class)->findOneBy(['company' => $company]) ?? new AlertPolicy($company);
    }

    /** @return array<string, mixed> */
    private function policyArray(AlertPolicy $policy): array
    {
        return [
            'confirm_failures' => $policy->getConfirmFailures(),
            'notify_recovery' => $policy->isNotifyRecovery(),
            'min_seconds_between_alerts' => $policy->getMinSecondsBetweenAlerts(),
            'health_thresholds' => HealthWarnings::limits($policy->getHealthThresholds()),
        ];
    }

    /** @return array<string, mixed>|null */
    private function databaseArray(Company $company): ?array
    {
        $db = $this->em->getRepository(ClientDatabase::class)->findOneBy(['company' => $company]);
        if (null === $db) {
            return null;
        }
        $cachedAt = $this->servers->storedAt($company->getSlug());

        return [
            'host' => $db->getHost(),
            'port' => $db->getPort(),
            'db_name' => $db->getDbName(),
            'username' => $db->getUsername(),
            'has_password' => '' !== (string) $db->getPasswordEncrypted(),
            'url_template' => $db->getUrlTemplate(),
            'only_installed' => $db->isOnlyInstalled(),
            'refresh_minutes' => $db->getRefreshMinutes(),
            'last_test_at' => $db->getLastTestAt()?->format(DATE_ATOM),
            'last_test_ok' => $db->getLastTestOk(),
            'last_error' => $db->getLastError(),
            'services_cached_at' => null === $cachedAt ? null : date(DATE_ATOM, $cachedAt),
            'services' => null === $cachedAt ? [] : array_map(static fn (array $s) => [
                'id' => $s['id'], 'name' => $s['name'], 'url' => \App\Alert\SafeText::url((string) $s['url']),
                'monitored' => $s['monitored'] ?? true, 'frequency_minutes' => (int) ($s['frequency'] ?? 1), 'type' => $s['type'] ?? null,
            ], $this->servers->forCompany($db->toCacheArray())),
        ];
    }

    private function find(Company $company, string $section, string $code): CompanyItem
    {
        return $this->em->getRepository(self::SECTIONS[$section]['entity'])->findOneBy(['company' => $company, 'code' => $code])
            ?? throw new NotFoundHttpException('Item não encontrado.');
    }

    /** @return array<string, mixed> item without secrets (only whether each one is set) */
    public static function item(CompanyItem $item): array
    {
        return match (true) {
            $item instanceof Monitor => [
                'code' => $item->getCode(), 'name' => $item->getName(), 'url' => $item->getUrl(), 'method' => $item->getMethod(),
                'timeout' => $item->getTimeout(), 'expected_status' => $item->getExpectedStatus(), 'min_interval' => $item->getMinInterval(),
                'frequency_minutes' => max(1, (int) ceil($item->getMinInterval() / 60)), 'type' => $item->getType(),
                'source' => $item->getSource(), 'contract' => $item->isContract(), 'enabled' => $item->isEnabled(), 'monitored' => $item->isEnabled(),
            ],
            $item instanceof AiProvider => [
                'code' => $item->getCode(), 'name' => $item->getName(), 'webhook_url' => $item->getWebhookUrl(),
                'has_secret' => '' !== (string) $item->getSecretEncrypted(), 'enabled' => $item->isEnabled(),
            ],
            $item instanceof Channel => [
                'code' => $item->getCode(), 'type' => $item->getType(), 'name' => $item->getName(), 'recipients' => $item->getRecipients(),
                'enabled' => $item->isEnabled(), 'provider' => $item->getProvider(), 'server_url' => $item->getServerUrl(),
                'origin_number' => $item->getOriginNumber(), 'phone_number_id' => $item->getPhoneNumberId(),
                'has_bot_token' => '' !== (string) $item->getBotTokenEncrypted(), 'has_api_key' => '' !== (string) $item->getApiKeyEncrypted(),
            ],
            default => ['code' => $item->getCode()],
        };
    }

    /**
     * Encrypts the write-only secret fields that were filled (blank keeps the stored value), then runs the
     * rules that depend on them. Returns false and adds form errors when something is wrong.
     *
     * @param array<string, string> $secrets field => setter
     */
    private function applySecrets(FormInterface $form, CompanyItem $item, array $secrets): bool
    {
        foreach ($secrets as $field => $setter) {
            $plain = (string) $form->get($field)->getData();
            if ('' === $plain) {
                continue;
            }
            if (!$this->box->isConfigured()) {
                $form->addError(new FormError('MONITOR_SECRET_KEY não configurada no servidor: não é possível guardar segredos.'));

                return false;
            }
            $item->{$setter}($this->box->encrypt($plain));
        }
        if ($item instanceof AiProvider && '' === (string) $item->getSecretEncrypted()) {
            $form->get('secret')->addError(new FormError('Informe o segredo HMAC.'));

            return false;
        }
        if ($item instanceof Channel) {
            foreach ($item->problems() as $problem) {
                $form->addError(new FormError($problem));
            }

            return [] === $item->problems();
        }

        return true;
    }

    /**
     * snake_case keys of the JSON API to the camelCase names of the form fields.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function camel(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            $out[lcfirst(str_replace('_', '', ucwords((string) $key, '_')))] = $value;
        }

        return $out;
    }
}
