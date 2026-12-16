<?php

declare(strict_types=1);

namespace EnrolmentSync\Persistence;

/**
 * Audit rows in import_runs (APP-06). `counts` is a nested jsonb shape
 * {"applied": {create, update, unchanged, skipped, conflict}, "drift": bool}.
 * Domain updated_at columns are untouched by these writes (D-12).
 */
final class ImportRunRepository
{
    private const INSERT_COMPLETED = <<<'SQL'
        INSERT INTO import_runs
            (channel, file_name, file_sha256, started_at, finished_at, status, counts, error)
        VALUES (?, ?, ?, ?, now(), 'completed', ?::jsonb, NULL)
        RETURNING id
        SQL;

    private const INSERT_FAILED = <<<'SQL'
        INSERT INTO import_runs
            (channel, file_name, file_sha256, started_at, finished_at, status, counts, error)
        VALUES (?, ?, ?, ?, now(), 'failed', NULL, ?)
        SQL;

    public function __construct(private readonly Db $db)
    {
    }

    /**
     * @param array{create: int, update: int, unchanged: int, skipped: int, conflict: int} $applied
     */
    public function recordCompleted(
        string $channel,
        ?string $fileName,
        ?string $sha256,
        \DateTimeImmutable $startedAt,
        array $applied,
        bool $drift,
    ): string {
        $counts = json_encode(
            ['applied' => $applied, 'drift' => $drift],
            JSON_THROW_ON_ERROR,
        );

        $statement = $this->db->connection()->prepare(self::INSERT_COMPLETED);
        $statement->execute([
            $channel,
            $fileName,
            $sha256,
            $startedAt->format('Y-m-d H:i:sP'),
            $counts,
        ]);

        return (string) $statement->fetchColumn();
    }

    public function recordFailed(
        string $channel,
        ?string $fileName,
        ?string $sha256,
        \DateTimeImmutable $startedAt,
        string $safeError,
    ): void {
        $statement = $this->db->connection()->prepare(self::INSERT_FAILED);
        $statement->execute([
            $channel,
            $fileName,
            $sha256,
            $startedAt->format('Y-m-d H:i:sP'),
            $safeError,
        ]);
    }
}
