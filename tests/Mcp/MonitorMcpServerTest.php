<?php

namespace App\Tests\Mcp;

use App\Mcp\McpToolProviderInterface;
use App\Mcp\MonitorMcpServer;
use App\Mcp\MonitorMcpTools;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** /mcp of the monitor serves only the tools of its providers (api-monitor#75). */
final class MonitorMcpServerTest extends KernelTestCase
{
    protected static function getKernelClass(): string
    {
        return \App\Kernel::class;
    }

    public function testListsAndCallsProviderTools(): void
    {
        $server = new MonitorMcpServer([$this->provider()]);

        self::assertSame(['monitor_list_services'], array_column($server->handle(['id' => 1, 'method' => 'tools/list'])['result']['tools'], 'name'));
        $response = $server->handle(['id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'monitor_list_services']]);
        self::assertFalse($response['result']['isError']);
        self::assertSame(['services' => []], json_decode($response['result']['content'][0]['text'], true));
    }

    public function testUnknownToolsAndMethodsAreRefused(): void
    {
        $server = new MonitorMcpServer([$this->provider()]);

        foreach (['query_business_data', 'health_check', 'list_my_companies'] as $tool) {
            $response = $server->handle(['id' => 7, 'method' => 'tools/call', 'params' => ['name' => $tool]]);
            self::assertSame(['code' => -32601, 'message' => "Unknown tool: {$tool}"], $response['error'], $tool);
        }
        self::assertSame(-32601, $server->handle(['id' => 1, 'method' => 'prompts/list'])['error']['code']);
        self::assertSame(-32600, $server->handle(['id' => 1])['error']['code']);
    }

    public function testContainerWiresOnlyTheMonitorProvider(): void
    {
        $server = self::getContainer()->get(MonitorMcpServer::class);

        $providers = iterator_to_array((new \ReflectionProperty($server, 'toolProviders'))->getValue($server), false);
        self::assertSame([MonitorMcpTools::class], array_map(get_class(...), $providers));
        // No authenticated user here, so nothing is listed.
        self::assertSame([], $server->handle(['id' => 1, 'method' => 'tools/list'])['result']['tools']);
    }

    private function provider(): McpToolProviderInterface
    {
        return new class implements McpToolProviderInterface {
            public function definitions(bool $writeEnabled): array
            {
                return [['name' => 'monitor_list_services', 'description' => 'C3PO', 'inputSchema' => ['type' => 'object']]];
            }

            public function call(string $name, array $arguments, bool $writeEnabled): mixed
            {
                return ['services' => []];
            }
        };
    }
}
