<?php

declare(strict_types=1);

namespace EnrolmentSync\Mcp;

/**
 * The MCP tool surface (MCP-01). The server owns the JSON-RPC envelope; the
 * catalog owns the tool definitions and the tool handling.
 */
interface ToolCatalog
{
    /**
     * @return list<array{name: string, description: string, inputSchema: array<string, mixed>}>
     */
    public function definitions(): array;

    /**
     * @param array<string, mixed> $arguments
     * @return array{content: list<array{type: string, text: string}>, isError: bool}
     */
    public function call(string $name, array $arguments): array;
}
