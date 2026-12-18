<?php

namespace App\Tests\Mcp;

use App\Mcp\MonitorMcpServer;
use App\Mcp\MonitorMcpTools;
use ControleOnline\Service\McpBusinessTools;
use ControleOnline\Service\McpLinkedInProviderInterface;
use ControleOnline\Service\McpMarketingProviderInterface;
use ControleOnline\Service\McpMercadoLivreProviderInterface;
use ControleOnline\Service\McpReadQueryProviderInterface;
use ControleOnline\Service\McpServerService;
use ControleOnline\Service\McpToolProviderInterface;
use ControleOnline\Service\McpWriteOperationProviderInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * /mcp of the monitor exposes only the monitor_* tools (api-monitor#10, #20).
 */
final class MonitorMcpServerTest extends KernelTestCase
{
    protected static function getKernelClass(): string
    {
        return \App\Kernel::class;
    }

    public function testListsOnlyMonitorToolsEvenWithEveryBusinessProvider(): void
    {
        $server = $this->serverWithBusinessTools();

        $names = array_column($server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])['result']['tools'], 'name');

        self::assertSame(['monitor_list_services'], $names);
        foreach ($names as $name) {
            self::assertTrue(in_array($name, MonitorMcpServer::BASE_TOOLS, true) || str_starts_with($name, 'monitor_'), $name);
        }
    }

    public function testBusinessToolsAreNotCallable(): void
    {
        $server = $this->serverWithBusinessTools();

        foreach (['query_business_data', 'write_business_data', 'linkedin_status', 'mercadolivre_get_item', 'other_tool'] as $tool) {
            $response = $server->handle(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => []]]);

            self::assertSame(['code' => -32601, 'message' => "Unknown tool: {$tool}"], $response['error'], $tool);
            self::assertSame(7, $response['id']);
        }
    }

    public function testMonitorToolsAreStillCalledAndBaseToolsAreNot(): void
    {
        $server = $this->serverWithBusinessTools();

        $monitor = $server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'monitor_list_services', 'arguments' => []]]);
        self::assertFalse($monitor['result']['isError']);
        self::assertSame(['services' => []], json_decode($monitor['result']['content'][0]['text'], true));

        // The base tools of the package are not exposed anymore (api-monitor#20).
        foreach (['health_check', 'list_my_companies', 'list_capabilities'] as $tool) {
            $response = $server->handle(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => []]]);
            self::assertSame("Unknown tool: {$tool}", $response['error']['message'], $tool);
        }
    }

    public function testContainerServesTheMonitorServerWithoutBusinessTools(): void
    {
        $server = self::getContainer()->get(McpServerService::class);

        self::assertInstanceOf(MonitorMcpServer::class, $server);
        $providers = iterator_to_array((new \ReflectionProperty(McpServerService::class, 'toolProviders'))->getValue($server), false);
        self::assertSame([MonitorMcpTools::class], array_map(get_class(...), $providers));
        // No authenticated user here, so the monitor provider lists nothing: nothing is listed.
        $names = array_column($server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])['result']['tools'], 'name');
        self::assertSame([], $names);
    }

    private function serverWithBusinessTools(): MonitorMcpServer
    {
        $businessTools = new McpBusinessTools(
            $this->createStub(McpReadQueryProviderInterface::class),
            $this->createStub(McpWriteOperationProviderInterface::class),
            $this->createStub(McpLinkedInProviderInterface::class),
            $this->createStub(McpMercadoLivreProviderInterface::class),
            $this->createStub(McpMarketingProviderInterface::class),
        );
        $monitorTools = new class implements McpToolProviderInterface {
            public function definitions(bool $writeEnabled): array
            {
                return [['name' => 'monitor_list_services', 'description' => 'C3PO', 'inputSchema' => ['type' => 'object']]];
            }

            public function call(string $name, array $arguments, bool $writeEnabled): mixed
            {
                return ['services' => []];
            }
        };

        return new MonitorMcpServer(readOnly: false, businessTools: $businessTools, toolProviders: [$monitorTools]);
    }
}
