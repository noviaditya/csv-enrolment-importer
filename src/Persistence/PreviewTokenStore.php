<?php

declare(strict_types=1);

namespace EnrolmentSync\Persistence;

use EnrolmentSync\Domain\Uuid;

/**
 * Token-check and single-use claim for MCP apply_import (MCP-03). Runs on the
 * non-read-only connection B (autocommit), so a claim is committed before apply
 * starts. Every statement is prepared with bound parameters.
 */
final class PreviewTokenStore
{
    public function __construct(private readonly Db $db)
    {
    }

    /**
     * Preview row data needed for the token and apply checks. Reads purged rows
     * too (the row survives a purge) so the caller can answer "expired".
     *
     * @return array{id: string, file_path: string, file_name: string, file_sha256: string,
     *   by_action: array<string, int>, expires_at: int, purged: bool,
     *   applied_run_id: ?string, mcp_token_used_at: ?string}|null
     */
    public function find(string $previewId): ?array
    {
        if (!Uuid::isValid($previewId)) {
            return null;
        }

        $statement = $this->db->connection()->prepare(
            'SELECT id, file_path, file_name, file_sha256, summary,'
            . ' extract(epoch from expires_at)::bigint AS expires_epoch,'
            . ' (purged_at IS NOT NULL) AS purged, applied_run_id, mcp_token_used_at'
            . ' FROM import_previews WHERE id = ?::uuid'
        );
        $statement->execute([$previewId]);
        $row = $statement->fetch();
        if (!is_array($row)) {
            return null;
        }

        /** @var array<string, mixed> $row */
        $summary = is_string($row['summary']) ? json_decode($row['summary'], true) : [];
        /** @var array<string, mixed> $summaryDecoded */
        $summaryDecoded = is_array($summary) ? $summary : [];
        $byActionRaw = $summaryDecoded['by_action'] ?? [];
        /** @var array<string, int> $byAction */
        $byAction = is_array($byActionRaw) ? $byActionRaw : [];

        return [
            'id' => is_string($row['id']) ? $row['id'] : '',
            'file_path' => is_string($row['file_path']) ? $row['file_path'] : '',
            'file_name' => is_string($row['file_name']) ? $row['file_name'] : '',
            'file_sha256' => is_string($row['file_sha256']) ? $row['file_sha256'] : '',
            'by_action' => $byAction,
            'expires_at' => is_numeric($row['expires_epoch']) ? (int) $row['expires_epoch'] : 0,
            'purged' => (bool) $row['purged'],
            'applied_run_id' => is_string($row['applied_run_id']) ? $row['applied_run_id'] : null,
            'mcp_token_used_at' => is_string($row['mcp_token_used_at']) ? $row['mcp_token_used_at'] : null,
        ];
    }

    /**
     * Atomically consume the token: true only when exactly one row changed.
     * Requires the preview be unused, unapplied, un-purged and unexpired.
     */
    public function claim(string $previewId, int $now): bool
    {
        $statement = $this->db->connection()->prepare(
            'UPDATE import_previews SET mcp_token_used_at = to_timestamp(?::bigint)'
            . ' WHERE id = ?::uuid'
            . ' AND mcp_token_used_at IS NULL'
            . ' AND applied_run_id IS NULL'
            . ' AND purged_at IS NULL'
            . ' AND expires_at > to_timestamp(?::bigint)'
        );
        $statement->execute([$now, $previewId, $now]);

        return $statement->rowCount() === 1;
    }

    /**
     * Release a claim after an apply that threw (apply is one atomic transaction,
     * so nothing was written). Only clears the marker while no apply was recorded.
     */
    public function release(string $previewId): void
    {
        $statement = $this->db->connection()->prepare(
            'UPDATE import_previews SET mcp_token_used_at = NULL'
            . ' WHERE id = ?::uuid AND applied_run_id IS NULL'
        );
        $statement->execute([$previewId]);
    }
}
