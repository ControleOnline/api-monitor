<?php

namespace App\Mcp;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Minimal MCP JSON-RPC server of the monitor (api-monitor#75): initialize, ping, tools/list, tools/call and
 * resources/list over the tools of the registered providers (monitor_*). No package of api-community is needed.
 */
final class MonitorMcpServer
{
    private const PROTOCOL_VERSION = '2024-11-05';
    private const SERVER_NAME = 'controleonline-mcp';
    private const SERVER_VERSION = '1.0.0';

    /** @param iterable<McpToolProviderInterface> $toolProviders */
    public function __construct(
        #[AutowireIterator('monitor.mcp_tool_provider')]
        private readonly iterable $toolProviders = [],
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function discovery(): array
    {
        return [
            'name' => self::SERVER_NAME,
            'version' => self::SERVER_VERSION,
            'protocolVersion' => self::PROTOCOL_VERSION,
            'capabilities' => ['tools' => new \stdClass(), 'resources' => new \stdClass()],
            'endpoint' => '/mcp',
            'transport' => 'http',
        ];
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    public function handle(array $payload): array
    {
        $id = $payload['id'] ?? null;
        $method = $payload['method'] ?? null;
        $params = is_array($payload['params'] ?? null) ? $payload['params'] : [];
        if (!is_string($method) || '' === $method) {
            return self::error($id, -32600, 'Invalid Request');
        }
        if ('notifications/initialized' === $method) {
            return ['jsonrpc' => '2.0'];
        }

        try {
            $result = match ($method) {
                'initialize' => [
                    'protocolVersion' => self::PROTOCOL_VERSION,
                    'capabilities' => ['tools' => new \stdClass(), 'resources' => new \stdClass()],
                    'serverInfo' => ['name' => self::SERVER_NAME, 'version' => self::SERVER_VERSION],
                    'instructions' => 'C3PO monitor MCP server. Use tools/list then tools/call.',
                ],
                'ping' => new \stdClass(),
                'tools/list' => ['tools' => $this->tools()],
                'tools/call' => $this->call($params),
                'resources/list' => ['resources' => [[
                    'uri' => 'controleonline://mcp/discovery',
                    'name' => 'MCP Discovery',
                    'description' => 'Server discovery document',
                    'mimeType' => 'application/json',
                ]]],
                default => throw new \InvalidArgumentException("Method not found: {$method}"),
            };
        } catch (\InvalidArgumentException $e) {
            return self::error($id, -32601, $e->getMessage());
        } catch (\Throwable $e) {
            // Keep database, tenant and entity details out of MCP responses.
            $this->logger?->error('MCP request failed', ['method' => $method, 'exception_class' => $e::class]);

            return self::error($id, -32603, 'Internal server error');
        }

        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /** @return list<array<string, mixed>> */
    private function tools(): array
    {
        $tools = [];
        foreach ($this->toolProviders as $provider) {
            array_push($tools, ...$provider->definitions(true));
        }

        return $tools;
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function call(array $params): array
    {
        $name = is_string($params['name'] ?? null) ? $params['name'] : '';
        $arguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
        foreach ($this->toolProviders as $provider) {
            if (!in_array($name, array_column($provider->definitions(true), 'name'), true)) {
                continue;
            }
            try {
                $content = $provider->call($name, $arguments, true);
            } catch (\InvalidArgumentException $e) {
                return ['content' => [['type' => 'text', 'text' => $e->getMessage()]], 'isError' => true];
            }

            return [
                'content' => [['type' => 'text', 'text' => json_encode($content, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]],
                'isError' => false,
            ];
        }

        throw new \InvalidArgumentException("Unknown tool: {$name}");
    }

    /** @return array<string, mixed> */
    private static function error(mixed $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
