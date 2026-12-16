<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Cli;

use EnrolmentSync\Mcp\PreviewToken;
use EnrolmentSync\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

/**
 * MCP process tests over stdio (MCP-04, T15) against the scratch sync_test database
 * (DB_NAME override), never the dev database. Each test speaks JSON-RPC lines to
 * `php bin/mcp` and asserts the token rules and stdout purity.
 */
final class McpProcessTest extends TestCase
{
    private const SECRET = 'mcp-process-test-secret';

    private string $uploadDir;
    /** @var list<string> */
    private array $tempFiles = [];
    private string $tag;
    /** @var array{people: int, enrolments: int, runs: int} */
    private array $snapshot = ['people' => 0, 'enrolments' => 0, 'runs' => 0];

    protected function setUp(): void
    {
        TestDatabase::reset();
        $this->tag = bin2hex(random_bytes(4));
        $this->uploadDir = sys_get_temp_dir() . '/mcp-uploads-' . $this->tag;
        mkdir($this->uploadDir, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        $this->tempFiles = [];
        $this->deleteTree($this->uploadDir);
    }

    private function deleteTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->deleteTree($path) : unlink($path);
        }
        rmdir($dir);
    }

    private function tempCsv(string $name, string $content): string
    {
        $path = sys_get_temp_dir() . '/mcp-test-' . $this->tag . '-' . $name;
        file_put_contents($path, $content);
        $this->tempFiles[] = $path;

        return $path;
    }

    private function validCsv(string $email): string
    {
        return "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at,notes\n"
            . "{$email},Test,Person,CSV101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,"
            . "2026-02-11T08:00:00,\n";
    }

    /**
     * Start bin/mcp and exchange the given JSON lines, returning parsed responses.
     *
     * @param list<array<string, mixed>> $messages
     * @return list<array<string, mixed>>
     */
    private function speak(array $messages): array
    {
        $root = dirname(__DIR__, 2);
        $env = array_merge(getenv(), [
            'DB_NAME' => 'sync_test',
            'UPLOAD_DIR' => $this->uploadDir,
            'MCP_TOKEN_SECRET' => self::SECRET,
        ]);

        $process = proc_open(
            ['php', 'bin/mcp'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $root,
            $env,
        );
        self::assertIsResource($process, 'Could not start bin/mcp');

        $input = '';
        foreach ($messages as $message) {
            $input .= json_encode($message, JSON_THROW_ON_ERROR) . "\n";
        }
        fwrite($pipes[0], $input);
        fclose($pipes[0]);

        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        $responses = [];
        foreach (array_filter(explode("\n", $stdout)) as $line) {
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            $responses[] = $decoded;
        }

        return $responses;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private static function jsonRpc(int $id, string $method, array $params = []): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params];
    }

    private function assertCountsUnchanged(): void
    {
        // Called right before and after an action: compare against a captured snapshot.
        $after = TestDatabase::state();
        self::assertSame($this->snapshot['people'], $after['people']);
        self::assertSame($this->snapshot['enrolments'], $after['enrolments']);
        self::assertSame($this->snapshot['runs'], $after['runs']);
    }

    private function captureCounts(): void
    {
        $state = TestDatabase::state();
        $this->snapshot = [
            'people' => $state['people'],
            'enrolments' => $state['enrolments'],
            'runs' => $state['runs'],
        ];
    }

    /**
     * @param array<string, mixed> $response
     * @return array<string, mixed>
     */
    private static function resultOf(array $response): array
    {
        /** @var array<string, mixed> $result */
        $result = is_array($response['result'] ?? null) ? $response['result'] : [];

        return $result;
    }

    /**
     * @param array<string, mixed> $response
     */
    private static function isError(array $response): bool
    {
        return self::resultOf($response)['isError'] === true;
    }

    /**
     * @param array<string, mixed> $response
     */
    private static function resultText(array $response): string
    {
        $content = self::resultOf($response)['content'] ?? null;
        if (!is_array($content) || !is_array($content[0] ?? null)) {
            return '';
        }
        $text = $content[0]['text'] ?? '';

        return is_string($text) ? $text : '';
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function strOf(array $payload, string $key): string
    {
        return is_string($payload[$key] ?? null) ? $payload[$key] : '';
    }

    /**
     * @param array<string, mixed> $response
     * @return array<string, mixed>
     */
    private static function resultPayload(array $response): array
    {
        $decoded = json_decode(self::resultText($response), true);

        /** @var array<string, mixed> $payload */
        $payload = is_array($decoded) ? $decoded : [];

        return $payload;
    }

    /**
     * Preview a file and return its preview payload (contains token and preview_id).
     *
     * @return array<string, mixed>
     */
    private function preview(string $file): array
    {
        $responses = $this->speak([
            self::jsonRpc(1, 'tools/call', ['name' => 'preview_import', 'arguments' => ['file' => $file]]),
        ]);

        return self::resultPayload($responses[0]);
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function apply(array $arguments): array
    {
        $responses = $this->speak([
            self::jsonRpc(2, 'tools/call', ['name' => 'apply_import', 'arguments' => $arguments]),
        ]);

        return $responses[0];
    }

    public function testApplyWithoutATokenIsRefusedAndWritesNothing(): void
    {
        $this->captureCounts();
        $file = $this->tempCsv('notoken.csv', $this->validCsv('mcp-test-' . $this->tag . '@example.test'));

        $noToken = $this->apply(['file' => $file]);
        $emptyToken = $this->apply(['file' => $file, 'token' => '']);

        self::assertTrue(self::isError($noToken));
        self::assertTrue(self::isError($emptyToken));
        $this->assertCountsUnchanged();
    }

    public function testTokenForADifferentFileIsRefused(): void
    {
        $fileA = $this->tempCsv('a.csv', $this->validCsv('mcp-test-' . $this->tag . '-a@example.test'));
        $fileB = $this->tempCsv('b.csv', $this->validCsv('mcp-test-' . $this->tag . '-b@example.test'));
        $payload = $this->preview($fileA);
        $token = $payload['token'];

        $this->captureCounts();
        $response = $this->apply(['file' => $fileB, 'token' => $token]);

        self::assertTrue(self::isError($response));
        $this->assertCountsUnchanged();
    }

    public function testTokenIsRefusedWhenTheFileChangedAfterPreview(): void
    {
        $file = $this->tempCsv('changed.csv', $this->validCsv('mcp-test-' . $this->tag . '@example.test'));
        $payload = $this->preview($file);
        $token = $payload['token'];

        file_put_contents($file, $this->validCsv('mcp-test-' . $this->tag . '-2@example.test'), FILE_APPEND);

        $this->captureCounts();
        $response = $this->apply(['file' => $file, 'token' => $token]);

        self::assertTrue(self::isError($response));
        $this->assertCountsUnchanged();
    }

    public function testReusedTokenIsRefused(): void
    {
        $file = $this->tempCsv('reuse.csv', $this->validCsv('mcp-test-' . $this->tag . '@example.test'));
        $token = $this->preview($file)['token'];

        $first = $this->apply(['file' => $file, 'token' => $token]);
        self::assertFalse(self::isError($first));

        $runsAfterFirst = TestDatabase::state()['runs'];
        $second = $this->apply(['file' => $file, 'token' => $token]);

        self::assertTrue(self::isError($second));
        self::assertStringContainsStringIgnoringCase('already used', self::resultText($second));
        self::assertSame($runsAfterFirst, TestDatabase::state()['runs']);
    }

    public function testExpiredTokenIsRefused(): void
    {
        $file = $this->tempCsv('expired.csv', $this->validCsv('mcp-test-' . $this->tag . '@example.test'));
        $payload = $this->preview($file);
        $sha = hash_file('sha256', $file);
        self::assertIsString($sha);
        $token = PreviewToken::issue(self::strOf($payload, 'preview_id'), $sha, 1, self::SECRET);

        $this->captureCounts();
        $response = $this->apply(['file' => $file, 'token' => $token]);

        self::assertTrue(self::isError($response));
        self::assertStringContainsStringIgnoringCase('expired', self::resultText($response));
        $this->assertCountsUnchanged();
    }

    public function testAlteredTokenIsRefused(): void
    {
        $file = $this->tempCsv('altered.csv', $this->validCsv('mcp-test-' . $this->tag . '@example.test'));
        $token = self::strOf($this->preview($file), 'token');
        $altered = substr($token, 0, -1) . (str_ends_with($token, 'a') ? 'b' : 'a');

        $this->captureCounts();
        $response = $this->apply(['file' => $file, 'token' => $altered]);

        self::assertTrue(self::isError($response));
        $this->assertCountsUnchanged();
    }

    public function testApplyWithTheMatchingTokenAppliesTheFileAndReportsCounts(): void
    {
        $file = $this->tempCsv('apply.csv', $this->validCsv('mcp-test-' . $this->tag . '@example.test'));
        $token = self::strOf($this->preview($file), 'token');

        $response = $this->apply(['file' => $file, 'token' => $token]);
        $result = self::resultPayload($response);

        self::assertFalse(self::isError($response));
        $applied = is_array($result['applied'] ?? null) ? $result['applied'] : [];
        self::assertSame(1, $applied['create'] ?? null);

        $second = $this->preview($file);
        $summary = is_array($second['summary'] ?? null) ? $second['summary'] : [];
        $byAction = is_array($summary['by_action'] ?? null) ? $summary['by_action'] : [];
        self::assertSame(1, $byAction['unchanged'] ?? 0);
    }

    public function testEveryStdoutLineIsAJsonRpcMessage(): void
    {
        $file = $this->tempCsv('purity.csv', $this->validCsv('mcp-test-' . $this->tag . '@example.test'));
        $responses = $this->speak([
            self::jsonRpc(1, 'initialize', ['protocolVersion' => '2024-11-05']),
            self::jsonRpc(2, 'tools/list'),
            self::jsonRpc(3, 'tools/call', ['name' => 'preview_import', 'arguments' => ['file' => $file]]),
            self::jsonRpc(4, 'ping'),
        ]);

        self::assertCount(4, $responses);
        foreach ($responses as $message) {
            self::assertSame('2.0', $message['jsonrpc']);
        }
    }

    public function testAppliedRunRecordsTheOriginalFileNameAndMcpChannel(): void
    {
        $file = $this->tempCsv('display.csv', $this->validCsv('mcp-test-' . $this->tag . '@example.test'));
        $display = basename($file);
        $payload = $this->preview($file);

        $this->apply(['file' => $file, 'token' => $payload['token']]);

        $pdo = TestDatabase::connection();
        $run = $pdo->prepare('SELECT channel, file_name FROM import_runs ORDER BY started_at DESC LIMIT 1');
        $run->execute();
        $row = $run->fetch();
        self::assertIsArray($row);
        self::assertSame('mcp', $row['channel']);
        self::assertSame($display, $row['file_name']);

        $preview = $pdo->prepare('SELECT applied_run_id, apply_result FROM import_previews WHERE id = ?::uuid');
        $preview->execute([self::strOf($payload, 'preview_id')]);
        $prow = $preview->fetch();
        self::assertIsArray($prow);
        self::assertNotNull($prow['applied_run_id']);
        self::assertNotNull($prow['apply_result']);
    }

    public function testPurgedPreviewIsRefusedAsExpired(): void
    {
        $file = $this->tempCsv('purged.csv', $this->validCsv('mcp-test-' . $this->tag . '@example.test'));
        $payload = $this->preview($file);

        $pdo = TestDatabase::connection();
        $pdo->prepare('UPDATE import_previews SET purged_at = now() WHERE id = ?::uuid')
            ->execute([self::strOf($payload, 'preview_id')]);

        $this->captureCounts();
        $response = $this->apply(['file' => $file, 'token' => $payload['token']]);

        self::assertTrue(self::isError($response));
        self::assertStringContainsStringIgnoringCase('expired', self::resultText($response));
        $this->assertCountsUnchanged();
    }
}
