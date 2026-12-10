<?php

namespace App\Mcp;

use App\Controller\Monitor\CompanyApiController;
use App\Controller\Monitor\CompanySettingsApiController;
use App\Entity\Monitor;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use App\Controller\Monitor\PaperclipApiController;
use App\Monitor\ReadModel;
use App\Security\Monitor\MonitorAccess;
use ControleOnline\Service\McpBusinessTools;
use ControleOnline\Service\McpCompanyScopeProviderInterface;
use ControleOnline\Service\McpServerService;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * MCP of the api-monitor: the controleonline/mcp server (same /mcp endpoint, OAuth and discovery) plus the
 * monitor tools. Tools follow the monitor access of the user (MonitorAccess): everybody with access lists
 * companies, services, details and incidents of the companies they see and can check a service now;
 * company-admins and super-admins edit the standalone services of the company (monitor_monitors: URL, type,
 * frequency, monitored); only super-admins see and test the Paperclip settings. Users without monitor access see no monitor tool.
 */
class MonitorMcpServer extends McpServerService
{
    public function __construct(
        private readonly MonitorAccess $access,
        private readonly ReadModel $read,
        private readonly PaperclipApiController $paperclip,
        private readonly CompanySettingsApiController $settings,
        private readonly EntityManagerInterface $em,
        bool $readOnly = true,
        ?McpCompanyScopeProviderInterface $companyScopeProvider = null,
        ?McpBusinessTools $businessTools = null,
        ?LoggerInterface $logger = null,
    ) {
        parent::__construct($readOnly, $companyScopeProvider, $businessTools, $logger);
    }

    public function handle(array $payload): array
    {
        $method = $payload['method'] ?? null;
        $params = is_array($payload['params'] ?? null) ? $payload['params'] : [];
        $name = (string) ($params['name'] ?? '');

        if ('tools/call' === $method && str_starts_with($name, 'monitor_')) {
            $id = $payload['id'] ?? null;
            try {
                $content = $this->call($name, is_array($params['arguments'] ?? null) ? $params['arguments'] : []);
                $result = ['content' => [['type' => 'text', 'text' => json_encode($content, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]], 'isError' => false];
            } catch (HttpExceptionInterface|\InvalidArgumentException $e) {
                $result = ['content' => [['type' => 'text', 'text' => $e->getMessage()]], 'isError' => true];
            }

            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
        }

        $response = parent::handle($payload);
        if ('tools/list' === $method && isset($response['result']['tools'])) {
            $response['result']['tools'] = [...$response['result']['tools'], ...$this->definitions()];
        }

        return $response;
    }

    /** @return list<array<string, mixed>> monitor tools the current user may call */
    public function definitions(): array
    {
        $me = $this->access->current();
        if (null === $me) {
            return [];
        }
        $company = ['company_id' => ['type' => 'integer', 'description' => 'Id da empresa (monitor_list_companies).']];
        $service = $company + ['service_id' => ['type' => 'string', 'description' => 'Id do serviço (monitor_list_services).']];
        $tools = [
            self::tool('monitor_list_companies', 'C3PO: lista as empresas monitoradas que você vê, com total de serviços e quantos estão fora do ar.', []),
            self::tool('monitor_list_services', 'C3PO: serviços de uma empresa com status, tipo, frequência (min) e avisos do servidor; tab=unmonitored lista os não monitorados.', $company + ['tab' => ['type' => 'string', 'enum' => ['monitored', 'unmonitored']]], ['company_id']),
            self::tool('monitor_get_service', 'C3PO: detalhe de um serviço: último check, histórico, alertas, incidente no Paperclip e detalhes do servidor pelo /health (disco, I/O, memória, carga, logs, idade dos dados) com avisos por limite.', $service, ['company_id', 'service_id']),
            self::tool('monitor_list_incidents', 'C3PO: incidentes (serviço fora do ar) abertos como issue no Paperclip, abertos primeiro; company_id opcional.', $company),
            self::tool('monitor_check_service', 'C3PO: checa um serviço agora e devolve o resultado (o estado e os alertas seguem no próximo ciclo do monitor).', $service, ['company_id', 'service_id']),
        ];
        if ($me->isSuperAdmin() || $me->isCompanyAdmin()) {
            $standalone = $company + [
                'code' => ['type' => 'string', 'description' => 'Identificador do serviço avulso (a-z, 0-9, -).'],
                'name' => ['type' => 'string'],
                'url' => ['type' => 'string', 'description' => 'URL checada; caminho /health valida o contrato do healthcheck.'],
                'type' => ['type' => 'string', 'description' => 'Tipo (ex.: api, site, wiki, n8n).'],
                'frequency_minutes' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Intervalo mínimo entre checks, em minutos.'],
                'monitored' => ['type' => 'boolean'],
            ];
            $tools[] = self::tool('monitor_list_standalone_services', 'C3PO: serviços avulsos da empresa (cadastrados no próprio C3PO, não vêm do banco do cliente): URL, tipo, frequência e monitorado.', $company, ['company_id']);
            $tools[] = self::tool('monitor_save_standalone_service', 'C3PO: cria ou altera um serviço avulso da empresa (só os campos enviados mudam; na criação informe url).', $standalone, ['company_id', 'code']);
            $tools[] = self::tool('monitor_delete_standalone_service', 'C3PO: remove um serviço avulso da empresa.', $company + ['code' => ['type' => 'string']], ['company_id', 'code']);
        }
        if ($me->isSuperAdmin()) {
            $tools[] = self::tool('monitor_paperclip_settings', 'C3PO: configuração da integração com o Paperclip (sem a credencial), empresas/agentes disponíveis e incidentes.', []);
            $tools[] = self::tool('monitor_paperclip_test', 'C3PO: testa a conexão com o Paperclip usando a configuração salva.', []);
        }

        return $tools;
    }

    /** @param array<string, mixed> $args */
    private function call(string $name, array $args): mixed
    {
        $me = $this->access->require();
        $company = fn () => $this->access->company((int) ($args['company_id'] ?? 0));
        $serviceId = static fn () => is_string($args['service_id'] ?? null) && '' !== $args['service_id'] ? $args['service_id'] : throw new \InvalidArgumentException('Informe service_id.');

        return match ($name) {
            'monitor_list_companies' => ['companies' => array_map(static fn ($c) => CompanyApiController::company($c), $this->access->companies())],
            'monitor_list_services' => ['services' => 'unmonitored' === ($args['tab'] ?? null) ? $this->read->unmonitored($company()) : $this->read->services($company())],
            'monitor_get_service' => $this->read->service($company(), $serviceId()) ?? throw new \InvalidArgumentException('Serviço não encontrado.'),
            'monitor_list_incidents' => ['incidents' => $this->read->incidents(isset($args['company_id']) ? $company() : ($me->isSuperAdmin() || $me->isSystem() ? null : $me->getCompany()))],
            'monitor_check_service' => $this->read->checkNow($company(), $serviceId()) ?? throw new \InvalidArgumentException('Serviço não monitorado.'),
            'monitor_list_standalone_services' => json_decode((string) $this->settings->index((int) $company()->getId())->getContent(), true)['monitors'] ?? [],
            'monitor_save_standalone_service' => $this->saveStandalone($company(), $args),
            'monitor_delete_standalone_service' => $this->deleteStandalone($company(), $args),
            'monitor_paperclip_settings' => json_decode((string) $this->paperclip->show()->getContent(), true),
            'monitor_paperclip_test' => json_decode((string) $this->paperclip->test()->getContent(), true),
            default => throw new \InvalidArgumentException('Ferramenta desconhecida: ' . $name),
        };
    }

    /** @param array<string, mixed> $args */
    private function saveStandalone(\App\Entity\Company $company, array $args): array
    {
        $code = (string) ($args['code'] ?? '');
        $exists = null !== $this->em->getRepository(Monitor::class)->findOneBy(['company' => $company, 'code' => $code]);
        $data = array_intersect_key($args, array_flip(['name', 'url', 'type', 'frequency_minutes', 'monitored']));
        if (!$exists) {
            $data += ['code' => $code, 'method' => 'GET', 'timeout' => 10, 'expected_status' => '200', 'source' => 'manual', 'frequency_minutes' => 1, 'monitored' => true];
            $data['contract'] = '/health' === rtrim((string) parse_url((string) ($data['url'] ?? ''), PHP_URL_PATH), '/');
        }
        $request = new Request(content: (string) json_encode($data));
        $response = $exists
            ? $this->settings->save($request, (int) $company->getId(), 'monitors', $code)
            : $this->settings->save($request, (int) $company->getId(), 'monitors');
        $body = json_decode((string) $response->getContent(), true);
        if ($response->getStatusCode() >= 400) {
            throw new \InvalidArgumentException('Não salvo: ' . json_encode($body['errors'] ?? $body, JSON_UNESCAPED_UNICODE));
        }

        return $body;
    }

    /** @param array<string, mixed> $args */
    private function deleteStandalone(\App\Entity\Company $company, array $args): array
    {
        $this->settings->delete((int) $company->getId(), 'monitors', (string) ($args['code'] ?? ''));

        return ['deleted' => (string) $args['code']];
    }

    /**
     * @param array<string, mixed> $properties
     * @param list<string> $required
     *
     * @return array<string, mixed>
     */
    private static function tool(string $name, string $description, array $properties, array $required = []): array
    {
        $schema = ['type' => 'object', 'properties' => $properties ?: new \stdClass(), 'additionalProperties' => false];
        if ($required) {
            $schema['required'] = $required;
        }

        return ['name' => $name, 'description' => $description, 'inputSchema' => $schema];
    }
}
