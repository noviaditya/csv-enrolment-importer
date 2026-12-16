<?php

declare(strict_types=1);

namespace EnrolmentSync\Mcp;

use EnrolmentSync\Import\ApplyOptions;
use EnrolmentSync\Import\ImportInProgress;
use EnrolmentSync\Import\ImportService;
use EnrolmentSync\Import\PreviewService;
use EnrolmentSync\Persistence\PreviewStore;
use EnrolmentSync\Persistence\PreviewTokenStore;
use EnrolmentSync\Upload\UploadStorage;

/**
 * The MCP tools (MCP-02, MCP-03): preview_import (read-only, returns a token) and
 * apply_import (writes, needs a token the human approved). All behaviour lives in
 * the shared ImportService/PreviewService; this class only parses arguments and
 * shapes tool results. It holds no SQL and no transactions.
 */
final class Tools implements ToolCatalog
{
    private const PROBLEM_ROW_LIMIT = 20;

    /**
     * @param callable(): int $clock epoch seconds
     * @param resource $logStream
     */
    public function __construct(
        private readonly PreviewService $previews,
        private readonly PreviewStore $store,
        private readonly PreviewTokenStore $tokenStore,
        private readonly ImportService $import,
        private readonly UploadStorage $storage,
        private readonly string $tokenSecret,
        private readonly mixed $clock,
        private readonly mixed $logStream,
    ) {
    }

    public function definitions(): array
    {
        return [
            [
                'name' => 'preview_import',
                'description' => 'Classify a CSV read-only (nothing written to domain tables) and '
                    . 'return the summary, the first problem rows and a token a human must approve '
                    . 'before apply_import.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'file' => ['type' => 'string', 'description' => 'CSV path inside the api container'],
                    ],
                    'required' => ['file'],
                ],
            ],
            [
                'name' => 'apply_import',
                'description' => 'Apply the previewed file to the database. Writes data. Call only '
                    . 'with a token the human reviewed and approved after seeing the preview. Tokens '
                    . 'are single use.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'file' => ['type' => 'string'],
                        'token' => ['type' => 'string'],
                    ],
                    'required' => ['file', 'token'],
                ],
            ],
        ];
    }

    public function call(string $name, array $arguments): array
    {
        return match ($name) {
            'preview_import' => $this->previewImport($arguments),
            'apply_import' => $this->applyImport($arguments),
            default => throw new \InvalidArgumentException(sprintf('Unknown tool: %s', $name)),
        };
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array{content: list<array{type: string, text: string}>, isError: bool}
     */
    private function previewImport(array $arguments): array
    {
        $file = $arguments['file'] ?? null;
        if (!is_string($file) || $file === '' || !is_file($file) || !is_readable($file)) {
            return $this->error('preview_import needs a readable CSV file path in "file".');
        }
        $sha256 = hash_file('sha256', $file);
        if ($sha256 === false) {
            return $this->error('The file could not be read.');
        }

        try {
            $created = $this->previews->createFromPath($file, basename($file));
        } catch (\Throwable $e) {
            $this->log('import.failed', $e::class);
            return $this->error('The preview could not be created: ' . $this->safeMessage($e));
        }

        $previewId = is_string($created['id'] ?? null) ? $created['id'] : '';
        $expiresAt = is_string($created['expires_at'] ?? null) ? $created['expires_at'] : '';
        $expiresEpoch = (int) (new \DateTimeImmutable($expiresAt, new \DateTimeZone('UTC')))->getTimestamp();

        $problemRows = $this->store->problemRows($previewId, self::PROBLEM_ROW_LIMIT);

        $payload = [
            'preview_id' => $previewId,
            'file' => [
                'name' => is_array($created['file'] ?? null) ? ($created['file']['name'] ?? '') : '',
                'size' => is_array($created['file'] ?? null) ? ($created['file']['size'] ?? 0) : 0,
                'sha256' => $sha256,
            ],
            'summary' => $created['summary'] ?? [],
            'problem_rows' => $problemRows['rows'],
            'problem_rows_truncated' => $problemRows['truncated'],
            'expires_at' => $expiresAt,
            'token' => PreviewToken::issue($previewId, $sha256, $expiresEpoch, $this->tokenSecret),
        ];

        return [
            'content' => [['type' => 'text', 'text' => json_encode($payload, JSON_THROW_ON_ERROR)]],
            'isError' => false,
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array{content: list<array{type: string, text: string}>, isError: bool}
     */
    private function applyImport(array $arguments): array
    {
        $token = $arguments['token'] ?? null;
        if (!is_string($token) || $token === '') {
            return $this->error(
                'apply_import needs the token from preview_import; ask the human to review the '
                . 'preview and provide it.',
            );
        }
        $file = $arguments['file'] ?? null;
        if (!is_string($file) || $file === '' || !is_file($file) || !is_readable($file)) {
            return $this->error('apply_import needs the readable CSV file path that was previewed.');
        }
        $currentSha = hash_file('sha256', $file);
        if ($currentSha === false) {
            return $this->error('The file could not be read.');
        }

        $now = ($this->clock)();

        try {
            $previewId = PreviewToken::verify($token, $currentSha, $this->tokenSecret, $now);
        } catch (TokenRefused $e) {
            return $this->error($e->getMessage());
        }

        $preview = $this->tokenStore->find($previewId);
        if ($preview === null) {
            return $this->error('The preview was not found; run preview_import again.');
        }
        if ($preview['purged']) {
            return $this->error('The preview has expired and its file was purged; run preview_import again.');
        }
        if ($preview['file_sha256'] !== $currentSha) {
            return $this->error('The file has changed since the preview; run preview_import again.');
        }
        if ($preview['expires_at'] <= $now) {
            return $this->error('The token has expired; run preview_import again.');
        }
        if ($preview['applied_run_id'] !== null || $preview['mcp_token_used_at'] !== null) {
            return $this->error('This token was already used.');
        }

        if (!$this->tokenStore->claim($previewId, $now)) {
            return $this->error('This token was already used or the preview expired; preview the file again.');
        }

        try {
            $resolved = $this->storage->resolve($preview['file_path']);
        } catch (\RuntimeException $e) {
            $this->tokenStore->release($previewId);
            return $this->error('The preview file is no longer available; run preview_import again.');
        }

        try {
            $result = $this->import->apply(
                $resolved,
                new ApplyOptions('mcp', $preview['file_name'], $preview['by_action']),
            );
        } catch (ImportInProgress $e) {
            $this->tokenStore->release($previewId);
            return $this->error('Another import is running; the token is still valid, retry.');
        } catch (\Throwable $e) {
            $this->tokenStore->release($previewId);
            $this->log('import.failed', $e::class);
            return $this->error('The import could not be applied and nothing was written.');
        }

        $payload = [
            'run_id' => $result->runId,
            'applied' => $result->applied,
            'drift' => $result->drift,
            'duration_ms' => $result->durationMs,
        ];

        try {
            $this->store->markApplied($previewId, $result->runId, $payload);
        } catch (\Throwable $e) {
            // Data is already written; do not release the claim. Log and still report success.
            $this->log('mcp.mark_applied_failed', $e::class);
        }

        return [
            'content' => [['type' => 'text', 'text' => json_encode($payload, JSON_THROW_ON_ERROR)]],
            'isError' => false,
        ];
    }

    /**
     * @return array{content: list<array{type: string, text: string}>, isError: bool}
     */
    private function error(string $message): array
    {
        return ['content' => [['type' => 'text', 'text' => $message]], 'isError' => true];
    }

    private function safeMessage(\Throwable $e): string
    {
        // Only our own typed messages are safe to echo; anything else gets fixed text.
        if ($e instanceof \EnrolmentSync\Csv\FileError) {
            return $e->getMessage();
        }
        return 'the file could not be previewed.';
    }

    private function log(string $event, string $class): void
    {
        $line = json_encode(['event' => $event, 'error' => $class], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        fwrite($this->logStream, $line . "\n");
    }
}
