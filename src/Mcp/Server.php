<?php

declare(strict_types=1);

namespace EnrolmentSync\Mcp;

/**
 * Hand-rolled JSON-RPC 2.0 stdio server (MCP-01). Every byte written to the output
 * stream is a single newline-delimited JSON-RPC message, all through send(); logs
 * go to a separate error stream so stdout stays protocol only (T-6-03).
 */
final class Server
{
    private const SUPPORTED_VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];
    private const SERVER_NAME = 'enrolment-sync';
    private const INSTRUCTIONS =
        'preview_import is read-only. apply_import writes to the database and needs a token from '
        . 'preview_import that a human has reviewed and approved.';

    /**
     * @param resource $input
     * @param resource $output
     * @param resource $error
     */
    public function __construct(
        private readonly mixed $input,
        private readonly mixed $output,
        private readonly mixed $error,
        private readonly ToolCatalog $catalog,
    ) {
    }

    public function run(): void
    {
        while (($line = fgets($this->input)) !== false) {
            if (trim($line) === '') {
                continue;
            }
            $this->handleLine($line);
        }
    }

    private function handleLine(string $line): void
    {
        $decoded = json_decode($line, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->sendError(null, -32700, 'Parse error.');
            return;
        }

        $validRequest = is_array($decoded)
            && $this->isObject($decoded)
            && ($decoded['jsonrpc'] ?? null) === '2.0'
            && is_string($decoded['method'] ?? null);
        if (!$validRequest) {
            $this->sendError(null, -32600, 'Invalid Request.');
            return;
        }
        /** @var array<string, mixed> $decoded */

        $id = $decoded['id'] ?? null;
        // A message without an id is a notification: never answered.
        if (!array_key_exists('id', $decoded)) {
            return;
        }

        $method = is_string($decoded['method'] ?? null) ? $decoded['method'] : '';
        /** @var array<string, mixed> $params */
        $params = is_array($decoded['params'] ?? null) ? $decoded['params'] : [];

        try {
            $response = $this->dispatch($method, $params);
            $this->send(['jsonrpc' => '2.0', 'id' => $id, 'result' => $response]);
        } catch (InvalidParams $e) {
            $this->sendError($id, -32602, $e->getMessage());
        } catch (MethodNotFound) {
            $this->sendError($id, -32601, 'Method not found.');
        } catch (\Throwable $e) {
            $this->log('internal_error', $e::class);
            $this->sendError($id, -32603, 'Internal error.');
        }
    }

    /**
     * @param mixed $id the request id (or null)
     */
    private function sendError(mixed $id, int $code, string $message): void
    {
        $safeId = is_int($id) || is_string($id) ? $id : null;
        $this->send(['jsonrpc' => '2.0', 'id' => $safeId, 'error' => ['code' => $code, 'message' => $message]]);
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function dispatch(string $method, array $params): array
    {
        return match ($method) {
            'initialize' => $this->initialize($params),
            'tools/list' => ['tools' => $this->catalog->definitions()],
            'tools/call' => $this->toolsCall($params),
            'ping' => [],
            default => throw new MethodNotFound(),
        };
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function initialize(array $params): array
    {
        $requested = $params['protocolVersion'] ?? null;
        $version = is_string($requested) && in_array($requested, self::SUPPORTED_VERSIONS, true)
            ? $requested
            : self::SUPPORTED_VERSIONS[0];

        return [
            'protocolVersion' => $version,
            'capabilities' => ['tools' => new \stdClass()],
            'serverInfo' => ['name' => self::SERVER_NAME, 'version' => '1.0.0'],
            'instructions' => self::INSTRUCTIONS,
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function toolsCall(array $params): array
    {
        $name = $params['name'] ?? null;
        if (!is_string($name) || $name === '') {
            throw new InvalidParams('tools/call needs a tool name.');
        }
        $arguments = $params['arguments'] ?? [];
        if (!is_array($arguments) || ($arguments !== [] && $this->isList($arguments))) {
            throw new InvalidParams('tools/call arguments must be an object.');
        }
        /** @var array<string, mixed> $arguments */

        try {
            return $this->catalog->call($name, $arguments);
        } catch (\InvalidArgumentException $e) {
            throw new InvalidParams($e->getMessage());
        }
    }

    /**
     * Single output write path: one JSON line + newline, then flush.
     *
     * @param array<string, mixed> $message
     */
    private function send(array $message): void
    {
        fwrite($this->output, json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n");
        fflush($this->output);
    }

    private function log(string $event, string $class): void
    {
        $line = json_encode(
            ['event' => $event, 'error' => $class],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        );
        fwrite($this->error, $line . "\n");
    }

    /**
     * @param array<int|string, mixed> $value
     */
    private function isList(array $value): bool
    {
        return array_is_list($value);
    }

    /**
     * @param array<int|string, mixed> $value
     */
    private function isObject(array $value): bool
    {
        return $value === [] || !array_is_list($value);
    }
}
