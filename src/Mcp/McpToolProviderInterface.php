<?php

namespace App\Mcp;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/** Tools of the /mcp server. Each provider returns only the tools the current user may call. */
#[AutoconfigureTag('monitor.mcp_tool_provider')]
interface McpToolProviderInterface
{
    /** @return list<array{name: string, description: string, inputSchema: array<string, mixed>}> */
    public function definitions(bool $writeEnabled): array;

    /**
     * @param array<string, mixed> $arguments
     *
     * @throws \InvalidArgumentException with a message for the caller
     */
    public function call(string $name, array $arguments, bool $writeEnabled): mixed;
}
