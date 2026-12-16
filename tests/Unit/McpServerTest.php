<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Mcp\Server;
use EnrolmentSync\Mcp\ToolCatalog;
use PHPUnit\Framework\TestCase;

final class McpServerTest extends TestCase
{
    /**
     * @param list<string> $lines
     * @return array{out: list<array<string, mixed>>, rawOut: string, err: string}
     */
    private static function exchange(array $lines, ?ToolCatalog $catalog = null): array
    {
        $catalog ??= self::fakeCatalog();
        $input = fopen('php://memory', 'r+');
        self::assertIsResource($input);
        fwrite($input, implode("\n", $lines) . "\n");
        rewind($input);

        $output = fopen('php://memory', 'r+');
        $error = fopen('php://memory', 'r+');
        self::assertIsResource($output);
        self::assertIsResource($error);

        (new Server($input, $output, $error, $catalog))->run();

        rewind($output);
        rewind($error);
        $rawOut = (string) stream_get_contents($output);
        $err = (string) stream_get_contents($error);

        $decoded = [];
        foreach (array_filter(explode("\n", $rawOut)) as $line) {
            /** @var array<string, mixed> $message */
            $message = json_decode($line, true);
            $decoded[] = $message;
        }

        return ['out' => $decoded, 'rawOut' => $rawOut, 'err' => $err];
    }

    private static function fakeCatalog(): ToolCatalog
    {
        return new class implements ToolCatalog {
            public function definitions(): array
            {
                return [
                    ['name' => 'preview_import', 'description' => 'd', 'inputSchema' => ['type' => 'object']],
                ];
            }

            public function call(string $name, array $arguments): array
            {
                if ($name === 'refuse_tool') {
                    return ['content' => [['type' => 'text', 'text' => 'refused']], 'isError' => true];
                }
                if ($name === 'boom_tool') {
                    throw new \RuntimeException('secret internal text');
                }
                if ($name === 'ok_tool') {
                    return ['content' => [['type' => 'text', 'text' => 'fine']], 'isError' => false];
                }

                throw new \InvalidArgumentException('Unknown tool: ' . $name);
            }
        };
    }

    /**
     * @param array<string, mixed> $message
     * @return array<string, mixed>
     */
    private static function resultOf(array $message): array
    {
        /** @var array<string, mixed> $result */
        $result = is_array($message['result'] ?? null) ? $message['result'] : [];

        return $result;
    }

    /**
     * @param array<string, mixed> $message
     */
    private static function errorCode(array $message): mixed
    {
        $error = is_array($message['error'] ?? null) ? $message['error'] : [];

        return $error['code'] ?? null;
    }

    public function testInitializeEchoesASupportedProtocolVersionAndAdvertisesTools(): void
    {
        $r = self::exchange([
            '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2024-11-05"}}',
        ]);

        $result = self::resultOf($r['out'][0]);
        self::assertSame('2024-11-05', $result['protocolVersion']);
        self::assertArrayHasKey('tools', (array) $result['capabilities']);
    }

    public function testNotificationsProduceNoOutput(): void
    {
        $r = self::exchange([
            '{"jsonrpc":"2.0","method":"notifications/initialized"}',
            '{"jsonrpc":"2.0","method":"notifications/something-else"}',
        ]);

        self::assertSame('', $r['rawOut']);
    }

    public function testToolsListReturnsTheCatalogDefinitions(): void
    {
        $r = self::exchange(['{"jsonrpc":"2.0","id":2,"method":"tools/list"}']);

        $result = self::resultOf($r['out'][0]);
        $tools = is_array($result['tools'] ?? null) ? $result['tools'] : [];
        $first = is_array($tools[0] ?? null) ? $tools[0] : [];
        self::assertSame('preview_import', $first['name'] ?? null);
    }

    public function testUnknownMethodReturnsMethodNotFound(): void
    {
        $r = self::exchange(['{"jsonrpc":"2.0","id":3,"method":"does/not/exist"}']);

        self::assertSame(-32601, self::errorCode($r['out'][0]));
    }

    public function testInvalidJsonReturnsParseError(): void
    {
        $r = self::exchange(['not json at all']);

        self::assertSame(-32700, self::errorCode($r['out'][0]));
        self::assertNull($r['out'][0]['id']);
    }

    public function testBatchArrayReturnsInvalidRequest(): void
    {
        $r = self::exchange(['[{"jsonrpc":"2.0","id":1,"method":"ping"}]']);

        self::assertSame(-32600, self::errorCode($r['out'][0]));
        self::assertNull($r['out'][0]['id']);
    }

    public function testToolResultIsPassedThroughAndErrorsStayToolErrors(): void
    {
        $r = self::exchange([
            '{"jsonrpc":"2.0","id":4,"method":"tools/call","params":{"name":"ok_tool","arguments":{}}}',
            '{"jsonrpc":"2.0","id":5,"method":"tools/call","params":{"name":"refuse_tool","arguments":{}}}',
        ]);

        self::assertFalse(self::resultOf($r['out'][0])['isError']);
        self::assertTrue(self::resultOf($r['out'][1])['isError']);
    }

    public function testThrowableInAToolBecomesInternalErrorWithoutLeakingItsMessage(): void
    {
        $r = self::exchange([
            '{"jsonrpc":"2.0","id":6,"method":"tools/call","params":{"name":"boom_tool","arguments":{}}}',
        ]);

        self::assertSame(-32603, self::errorCode($r['out'][0]));
        self::assertStringNotContainsString('secret internal text', $r['rawOut']);
    }

    public function testEveryOutputLineIsOneJsonRpcMessage(): void
    {
        $r = self::exchange([
            '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{}}',
            '{"jsonrpc":"2.0","id":2,"method":"ping"}',
            'not json',
            '{"jsonrpc":"2.0","id":3,"method":"tools/list"}',
        ]);

        self::assertCount(4, $r['out']);
        foreach ($r['out'] as $message) {
            self::assertSame('2.0', $message['jsonrpc']);
        }
    }

    public function testNothingIsWrittenToTheOutputStreamExceptResponses(): void
    {
        $r = self::exchange([
            '{"jsonrpc":"2.0","method":"notifications/initialized"}',
            '{"jsonrpc":"2.0","id":9,"method":"ping"}',
        ]);

        self::assertCount(1, $r['out']);
        self::assertSame([], self::resultOf($r['out'][0]));
    }
}
