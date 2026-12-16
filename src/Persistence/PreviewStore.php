<?php

declare(strict_types=1);

namespace EnrolmentSync\Persistence;

use EnrolmentSync\Domain\Uuid;
use EnrolmentSync\Import\RejectPolicy;
use EnrolmentSync\Import\RowsQuery;

/**
 * All SQL for import_previews and preview_rows (API-01, API-02, API-03, API-07).
 * Uses its own dedicated Db connection, separate from the one ImportService puts
 * into a read-only transaction during preview, so writes here never clash.
 *
 * @phpstan-type PreviewShape array{id: string, file_path: string, file_name: string,
 *     file_size: int, file_sha256: string, summary: array<string, mixed>, created_at: ?string,
 *     expires_at: ?string, applied_run_id: ?string, apply_result: ?array<string, mixed>,
 *     purged_at: ?string, expired: bool}
 */
final class PreviewStore
{
    private const INSERT_BATCH = 500;

    public function __construct(private readonly Db $db)
    {
    }

    public function begin(): void
    {
        $this->db->connection()->beginTransaction();
    }

    public function commit(): void
    {
        $pdo = $this->db->connection();
        if ($pdo->inTransaction()) {
            $pdo->commit();
        }
    }

    public function rollBack(): void
    {
        $pdo = $this->db->connection();
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }

    public function create(
        string $id,
        string $path,
        string $sha256,
        string $name,
        int $size,
        int $ttlSeconds,
    ): void {
        $statement = $this->db->connection()->prepare(
            'INSERT INTO import_previews'
            . ' (id, file_path, file_sha256, file_name, file_size, expires_at)'
            . " VALUES (?, ?, ?, ?, ?, now() + make_interval(secs => ?))"
        );
        $statement->execute([$id, $path, $sha256, $name, $size, $ttlSeconds]);
    }

    /**
     * @param list<array{line: int, action: string, reason: string, problems: list<array<string, mixed>>,
     *   email: ?string, course_code: ?string, role: ?string, changes: ?array<string, mixed>}> $rows
     */
    public function insertRows(string $previewId, array $rows): void
    {
        foreach (array_chunk($rows, self::INSERT_BATCH) as $batch) {
            $placeholders = [];
            $params = [];
            foreach ($batch as $row) {
                $placeholders[] = '(?::uuid, ?::int, ?::text, ?::text, ?::jsonb, ?::text, ?::text, ?::text, ?::jsonb)';
                $params[] = $previewId;
                $params[] = $row['line'];
                $params[] = $row['action'];
                $params[] = $row['reason'];
                $params[] = json_encode($row['problems'], JSON_THROW_ON_ERROR);
                $params[] = $row['email'];
                $params[] = $row['course_code'];
                $params[] = $row['role'];
                $params[] = $row['changes'] === null
                    ? null
                    : json_encode($row['changes'], JSON_THROW_ON_ERROR);
            }

            $sql = 'INSERT INTO preview_rows'
                . ' (preview_id, line, action, reason, problems, email, course_code, role, changes)'
                . ' VALUES ' . implode(', ', $placeholders);
            $this->db->connection()->prepare($sql)->execute($params);
        }
    }

    /**
     * @param array<string, mixed> $summary
     */
    public function finish(string $id, array $summary): void
    {
        $statement = $this->db->connection()->prepare(
            'UPDATE import_previews SET summary = ?::jsonb WHERE id = ?::uuid'
        );
        $statement->execute([json_encode($summary, JSON_THROW_ON_ERROR), $id]);
    }

    /**
     * @return PreviewShape|null
     */
    public function find(string $id): ?array
    {
        return $this->selectOne($id, false);
    }

    /**
     * @return PreviewShape|null
     */
    public function findForUpdate(string $id): ?array
    {
        return $this->selectOne($id, true);
    }

    /**
     * @param array<string, mixed> $result
     */
    public function markApplied(string $id, string $runId, array $result): void
    {
        $statement = $this->db->connection()->prepare(
            'UPDATE import_previews SET applied_run_id = ?::uuid, apply_result = ?::jsonb'
            . ' WHERE id = ?::uuid'
        );
        $statement->execute([$runId, json_encode($result, JSON_THROW_ON_ERROR), $id]);
    }

    /**
     * Atomically claim up to $limit expired previews for cleanup (API-07). The
     * UPDATE ... RETURNING marks purged_at so two workers never purge one twice.
     *
     * @return list<array{id: string, file_path: string}>
     */
    public function claimExpired(int $limit): array
    {
        $statement = $this->db->connection()->prepare(
            'UPDATE import_previews SET purged_at = now()'
            . ' WHERE id IN ('
            . '   SELECT id FROM import_previews'
            . '   WHERE expires_at < now() AND purged_at IS NULL'
            . '   ORDER BY expires_at LIMIT ?::int'
            . '   FOR UPDATE SKIP LOCKED'
            . ' ) RETURNING id, file_path'
        );
        $statement->execute([$limit]);

        $claimed = [];
        foreach ($statement->fetchAll() as $row) {
            /** @var array{id: string, file_path: string} $row */
            $claimed[] = ['id' => $row['id'], 'file_path' => $row['file_path']];
        }

        return $claimed;
    }

    public function deleteRows(string $previewId): void
    {
        $statement = $this->db->connection()->prepare(
            'DELETE FROM preview_rows WHERE preview_id = ?::uuid'
        );
        $statement->execute([$previewId]);
    }

    /**
     * Keyset-paged iterator over the reject lines of a preview, ordered by line
     * (API-04, D-13). The filter is built only from RejectPolicy constants.
     *
     * @return \Generator<int, array{line: int, reason: string, problems: list<array<string, mixed>>}>
     */
    public function rejectLines(string $previewId): \Generator
    {
        $actions = RejectPolicy::INCLUDED_ACTIONS;
        $excluded = RejectPolicy::EXCLUDED_REASONS;

        $actionPlaceholders = implode(', ', array_fill(0, count($actions), '?'));
        $reasonPlaceholders = implode(', ', array_fill(0, count($excluded), '?'));

        $sql = 'SELECT line, reason, problems FROM preview_rows'
            . ' WHERE preview_id = ?::uuid'
            . ' AND action IN (' . $actionPlaceholders . ')'
            . ' AND reason NOT IN (' . $reasonPlaceholders . ')'
            . ' AND line > ?::int'
            . ' ORDER BY line ASC LIMIT 1000';
        $statement = $this->db->connection()->prepare($sql);

        $lastLine = 0;
        while (true) {
            $statement->execute(array_merge([$previewId], $actions, $excluded, [$lastLine]));
            $rows = $statement->fetchAll();
            if ($rows === []) {
                return;
            }
            foreach ($rows as $row) {
                /** @var array{line: int|string, reason: string, problems: string} $row */
                $lastLine = (int) $row['line'];
                $problems = json_decode($row['problems'], true);
                /** @var list<array<string, mixed>> $problemsList */
                $problemsList = is_array($problems) ? array_values($problems) : [];
                yield [
                    'line' => $lastLine,
                    'reason' => $row['reason'],
                    'problems' => $problemsList,
                ];
            }
            if (count($rows) < 1000) {
                return;
            }
        }
    }

    /**
     * First $limit rows needing attention (skip and conflict), ordered by line,
     * for the MCP preview_import result. Returns the rows plus whether more exist.
     *
     * @return array{rows: list<array{line: int, action: string, reason: string,
     *   problems: list<array<string, mixed>>, email: ?string, course_code: ?string}>, truncated: bool}
     */
    public function problemRows(string $previewId, int $limit): array
    {
        $statement = $this->db->connection()->prepare(
            'SELECT line, action, reason, problems, email, course_code FROM preview_rows'
            . " WHERE preview_id = ?::uuid AND action IN ('skip', 'conflict')"
            . ' ORDER BY line ASC LIMIT ?::int'
        );
        $statement->execute([$previewId, $limit + 1]);
        $rows = $statement->fetchAll();

        $truncated = count($rows) > $limit;
        if ($truncated) {
            $rows = array_slice($rows, 0, $limit);
        }

        $result = [];
        foreach ($rows as $row) {
            /** @var array<string, mixed> $row */
            $problems = is_string($row['problems']) ? json_decode($row['problems'], true) : [];
            /** @var list<array<string, mixed>> $problemsList */
            $problemsList = is_array($problems) ? array_values($problems) : [];
            $result[] = [
                'line' => self::toInt($row['line']),
                'action' => is_string($row['action']) ? $row['action'] : '',
                'reason' => is_string($row['reason']) ? $row['reason'] : '',
                'problems' => $problemsList,
                'email' => is_string($row['email']) ? $row['email'] : null,
                'course_code' => is_string($row['course_code']) ? $row['course_code'] : null,
            ];
        }

        return ['rows' => $result, 'truncated' => $truncated];
    }

    /**
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function pageRows(string $previewId, RowsQuery $q): array
    {
        $pdo = $this->db->connection();
        [$where, $params] = $this->rowsFilter($previewId, $q);

        $count = $pdo->prepare('SELECT count(*) FROM preview_rows WHERE ' . $where);
        $count->execute($params);
        $total = (int) $count->fetchColumn();

        $offset = ($q->page - 1) * $q->perPage;
        $list = $pdo->prepare(
            'SELECT line, action, reason, problems, email, course_code, role, changes'
            . ' FROM preview_rows WHERE ' . $where
            . ' ORDER BY line ASC LIMIT ?::int OFFSET ?::int'
        );
        $list->execute(array_merge($params, [$q->perPage, $offset]));

        $rows = [];
        foreach ($list->fetchAll() as $row) {
            /** @var array<string, mixed> $row */
            $rows[] = [
                'line' => self::toInt($row['line']),
                'action' => $row['action'],
                'reason' => $row['reason'],
                'problems' => is_string($row['problems']) ? json_decode($row['problems'], true) : [],
                'email' => $row['email'],
                'course_code' => $row['course_code'],
                'role' => $row['role'],
                'changes' => is_string($row['changes']) ? json_decode($row['changes'], true) : null,
            ];
        }

        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * @return array{0: string, 1: list<string>}
     */
    private function rowsFilter(string $previewId, RowsQuery $q): array
    {
        $conditions = ['preview_id = ?::uuid'];
        /** @var list<string> $params */
        $params = [$previewId];

        if ($q->action !== null) {
            $conditions[] = 'action = ?';
            $params[] = $q->action;
        }
        if ($q->reason !== null) {
            $conditions[] = 'reason = ?';
            $params[] = $q->reason;
        }
        if ($q->q !== null) {
            $like = '%' . self::escapeLike($q->q) . '%';
            $substring = "email ILIKE ? ESCAPE '\\' OR course_code ILIKE ? ESCAPE '\\'";
            if (preg_match('/^[0-9]+$/', $q->q) === 1) {
                $conditions[] = "(line = ?::int OR {$substring})";
                $params[] = $q->q;
            } else {
                $conditions[] = "({$substring})";
            }
            $params[] = $like;
            $params[] = $like;
        }

        return [implode(' AND ', $conditions), $params];
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    /**
     * @return PreviewShape|null
     */
    private function selectOne(string $id, bool $forUpdate): ?array
    {
        if (!Uuid::isValid($id)) {
            return null;
        }

        $sql = 'SELECT id, file_path, file_name, file_size, file_sha256, summary,'
            . ' created_at, expires_at, applied_run_id, apply_result, purged_at,'
            . ' (expires_at < now()) AS expired'
            . ' FROM import_previews WHERE id = ?::uuid';
        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }

        $statement = $this->db->connection()->prepare($sql);
        $statement->execute([$id]);
        $row = $statement->fetch();
        if (!is_array($row)) {
            return null;
        }

        /** @var array<string, mixed> $row */
        $summary = is_string($row['summary']) ? json_decode($row['summary'], true) : [];
        /** @var array<string, mixed> $summaryDecoded */
        $summaryDecoded = is_array($summary) ? $summary : [];
        $applyResult = is_string($row['apply_result']) ? json_decode($row['apply_result'], true) : null;
        /** @var array<string, mixed>|null $applyResultDecoded */
        $applyResultDecoded = is_array($applyResult) ? $applyResult : null;
        $appliedRunId = is_string($row['applied_run_id']) ? $row['applied_run_id'] : null;
        $purgedAt = is_string($row['purged_at']) ? $row['purged_at'] : null;

        return [
            'id' => is_string($row['id']) ? $row['id'] : '',
            'file_path' => is_string($row['file_path']) ? $row['file_path'] : '',
            'file_name' => is_string($row['file_name']) ? $row['file_name'] : '',
            'file_size' => self::toInt($row['file_size']),
            'file_sha256' => is_string($row['file_sha256']) ? $row['file_sha256'] : '',
            'summary' => $summaryDecoded,
            'created_at' => self::iso($row['created_at']),
            'expires_at' => self::iso($row['expires_at']),
            'applied_run_id' => $appliedRunId,
            'apply_result' => $applyResultDecoded,
            'purged_at' => $purgedAt,
            'expired' => (bool) $row['expired'],
        ];
    }

    private static function toInt(mixed $value): int
    {
        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : 0);
    }

    private static function iso(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        $instant = new \DateTimeImmutable($value, new \DateTimeZone('UTC'));

        return $instant->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
