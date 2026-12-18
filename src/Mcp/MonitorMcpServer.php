<?php

declare(strict_types=1);

namespace App\Mcp;

use ControleOnline\Service\McpServerService;

/**
 * /mcp of the monitor (api-monitor#10): only the monitor_* tools of App\Mcp\MonitorMcpTools (api-monitor#20: the base tools
 * of controleonline/mcp are not exposed either). The package also lists business tools (business datasets, LinkedIn, Mercado Livre,
 * marketing) that serve packages not installed in the monitor; they are neither listed nor callable here.
 */
class MonitorMcpServer extends McpServerService
{
    /** Tools of the package kept besides monitor_*: none (api-monitor#20). */
    public const BASE_TOOLS = [];

    /** Prefix of the tools of the monitor provider. */
    public const MONITOR_TOOL_PREFIX = 'monitor_';

    public static function isExposed(string $name): bool
    {
        return in_array($name, self::BASE_TOOLS, true) || str_starts_with($name, self::MONITOR_TOOL_PREFIX);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function handle(array $payload): array
    {
        $method = $payload['method'] ?? null;

        if ('tools/call' === $method) {
            $name = is_array($payload['params'] ?? null) ? ($payload['params']['name'] ?? null) : null;
            if (is_string($name) && '' !== $name && !self::isExposed($name)) {
                // Same answer the package gives to a tool it does not know.
                return [
                    'jsonrpc' => '2.0',
                    'id' => $payload['id'] ?? null,
                    'error' => ['code' => -32601, 'message' => "Unknown tool: {$name}"],
                ];
            }
        }

        $response = parent::handle($payload);

        if ('tools/list' === $method && is_array($response['result']['tools'] ?? null)) {
            $response['result']['tools'] = array_values(array_filter(
                $response['result']['tools'],
                static fn (array $tool): bool => self::isExposed((string) ($tool['name'] ?? '')),
            ));
        }

        return $response;
    }
}
