<?php

namespace App\Controller\Monitor;

use App\Entity\PaperclipSettings;
use App\Monitor\ReadModel;
use App\Paperclip\PaperclipClient;
use App\Paperclip\PaperclipException;
use App\Security\Monitor\MonitorAccess;
use App\Security\SecretBox;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Settings → Paperclip (super-admins): URL, API credential (write-only), company and responsible agent,
 * enabled; connection test; incidents opened as issues. Company and agent ids are accepted only when present
 * in the lists read from Paperclip (names come from there).
 */
#[Route('/monitor/settings/paperclip')]
final class PaperclipApiController
{
    use JsonApi;

    public function __construct(
        private readonly MonitorAccess $access,
        private readonly EntityManagerInterface $em,
        private readonly PaperclipClient $paperclip,
        private readonly SecretBox $box,
        private readonly ReadModel $read,
    ) {
    }

    #[Route('', name: 'monitor_api_paperclip', methods: ['GET'])]
    public function show(): JsonResponse
    {
        $this->access->requireSuperAdmin();
        $settings = $this->settings();
        [$companies, $agents, $error] = $this->lists($settings);

        return new JsonResponse($this->toArray($settings) + [
            'companies' => self::options($companies),
            'agents' => self::options($agents),
            'list_error' => $error,
            'encryption_ready' => $this->box->isConfigured(),
            'incidents' => $this->read->incidents(),
        ]);
    }

    #[Route('', name: 'monitor_api_paperclip_save', methods: ['PUT'])]
    public function save(Request $request): JsonResponse
    {
        $this->access->requireSuperAdmin();
        $data = $this->body($request);
        $settings = $this->settings();
        $previousUrl = $settings->getBaseUrl();
        $url = trim((string) ($data['base_url'] ?? $settings->getBaseUrl()));
        if (!preg_match('~^https?://[^\s/?#]+(:\d+)?(/[^\s?#]*)?$~i', $url)) {
            return $this->invalid(['base_url' => ['Informe a URL base do Paperclip, por exemplo ' . PaperclipSettings::DEFAULT_BASE_URL . '.']]);
        }
        $settings->setBaseUrl($url);
        $key = trim((string) ($data['api_key'] ?? ''));
        if ('' !== $key) {
            if (!$this->box->isConfigured()) {
                return $this->invalid('MONITOR_SECRET_KEY não configurada no servidor: não é possível guardar a credencial.');
            }
            $settings->setApiKeyEncrypted($this->box->encrypt($key));
        }
        if ('' !== $key || $previousUrl !== $settings->getBaseUrl()) {
            $settings->recordTest(false, 'Conexão ainda não testada com os dados novos.');
        }
        $companyId = (string) ($data['company_id'] ?? $settings->getCompanyId() ?? '');
        $agentId = (string) ($data['agent_id'] ?? $settings->getAgentId() ?? '');
        [$companies, , $error] = $this->lists($settings, false);
        if (null === $error) {
            if ('' === $companyId || isset($companies[$companyId])) {
                if ($companyId !== (string) $settings->getCompanyId()) {
                    $settings->setAgent(null, null); // agents belong to a company
                }
                $settings->setCompany($companyId ?: null, $companies[$companyId] ?? null);
            }
            if (null !== $settings->getCompanyId() && $companyId === $settings->getCompanyId()) {
                try {
                    $agents = $this->paperclip->agents($settings->getBaseUrl(), $this->key($settings), $settings->getCompanyId());
                    if ('' === $agentId || isset($agents[$agentId])) {
                        $settings->setAgent($agentId ?: null, $agents[$agentId] ?? null);
                    }
                } catch (PaperclipException $e) {
                    $error = $e->getMessage();
                }
            }
        }
        if (array_key_exists('enabled', $data)) {
            $settings->setEnabled((bool) $data['enabled']);
        }
        $this->em->persist($settings);
        $this->em->flush();
        $message = match (true) {
            null !== $error && $settings->hasApiKey() => 'Configuração salva, mas não foi possível ler empresas/agentes: ' . $error,
            $settings->isEnabled() && !$settings->isReady() => 'Configuração salva. Para abrir issues, escolha a empresa e o agente responsável.',
            default => 'Configuração salva.',
        };

        return new JsonResponse($this->toArray($settings) + ['message' => $message]);
    }

    #[Route('/test', name: 'monitor_api_paperclip_test', methods: ['POST'])]
    public function test(): JsonResponse
    {
        $this->access->requireSuperAdmin();
        $settings = $this->settings();
        if (!$settings->hasApiKey()) {
            return $this->invalid('Salve a credencial de API antes de testar.');
        }
        try {
            $companies = $this->paperclip->companies($settings->getBaseUrl(), $this->key($settings));
            $message = sprintf('Conexão OK: %d empresa(s) visível(is).', count($companies));
            if (null !== $settings->getCompanyId()) {
                $agents = $this->paperclip->agents($settings->getBaseUrl(), $this->key($settings), $settings->getCompanyId());
                $message .= sprintf(' %d agente(s) em %s.', count($agents), $settings->getCompanyName());
                if (null !== $settings->getAgentId() && !isset($agents[$settings->getAgentId()])) {
                    throw new PaperclipException('O agente escolhido não está mais ativo nesta empresa.');
                }
            }
            $settings->recordTest(true, null);
            $ok = true;
        } catch (PaperclipException $e) {
            $settings->recordTest(false, $e->getMessage());
            $message = $e->getMessage();
            $ok = false;
        }
        $this->em->flush();

        return new JsonResponse(['ok' => $ok, 'message' => $message] + $this->toArray($settings));
    }

    /** @return array<string, mixed> without the credential */
    private function toArray(PaperclipSettings $s): array
    {
        return [
            'base_url' => $s->getBaseUrl(),
            'has_api_key' => $s->hasApiKey(),
            'company_id' => $s->getCompanyId(),
            'company_name' => $s->getCompanyName(),
            'agent_id' => $s->getAgentId(),
            'agent_name' => $s->getAgentName(),
            'enabled' => $s->isEnabled(),
            'ready' => $s->isReady(),
            'last_test_at' => $s->getLastTestAt()?->format(DATE_ATOM),
            'last_test_ok' => $s->getLastTestOk(),
            'last_error' => $s->getLastError(),
        ];
    }

    /** @return array{0: array<string, string>, 1: array<string, string>, 2: ?string} companies, agents, error */
    private function lists(PaperclipSettings $settings, bool $withAgents = true): array
    {
        if (!$settings->hasApiKey() || !$this->box->isConfigured()) {
            return [[], [], null];
        }
        try {
            $companies = $this->paperclip->companies($settings->getBaseUrl(), $this->key($settings));
            $agents = $withAgents && null !== $settings->getCompanyId()
                ? $this->paperclip->agents($settings->getBaseUrl(), $this->key($settings), $settings->getCompanyId())
                : [];

            return [$companies, $agents, null];
        } catch (PaperclipException $e) {
            return [[], [], $e->getMessage()];
        }
    }

    /** @param array<string, string> $list @return list<array{id: string, name: string}> */
    private static function options(array $list): array
    {
        return array_map(static fn ($id, $name) => ['id' => (string) $id, 'name' => $name], array_keys($list), $list);
    }

    private function key(PaperclipSettings $settings): string
    {
        return $this->box->reveal((string) $settings->getApiKeyEncrypted());
    }

    private function settings(): PaperclipSettings
    {
        return $this->em->getRepository(PaperclipSettings::class)->findOneBy([]) ?? new PaperclipSettings();
    }
}
