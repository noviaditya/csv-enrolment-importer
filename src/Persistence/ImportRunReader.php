<?php

declare(strict_types=1);

namespace EnrolmentSync\Persistence;

use EnrolmentSync\Domain\Uuid;

/**
 * Read-only lookup of a past import run for GET /api/imports/{id} (API-05).
 * The response shape matches the apply response's counts nesting; a stored
 * failure message is never returned verbatim (T-4-02).
 */
final class ImportRunReader
{
    private const FIXED_ERROR = 'The import failed and was rolled back.';

    public function __construct(private readonly Db $db)
    {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $id): ?array
    {
        if (!Uuid::isValid($id)) {
            return null;
        }

        $statement = $this->db->connection()->prepare(
            'SELECT id, channel, status, file_name, file_sha256, started_at, finished_at,'
            . ' counts, error FROM import_runs WHERE id = ?::uuid'
        );
        $statement->execute([$id]);
        $row = $statement->fetch();
        if (!is_array($row)) {
            return null;
        }

        /** @var array<string, mixed> $row */
        $decoded = is_string($row['counts']) ? json_decode($row['counts'], true) : [];
        /** @var array<string, mixed> $counts */
        $counts = is_array($decoded) ? $decoded : [];
        $appliedRaw = $counts['applied'] ?? null;
        /** @var array<string, int> $applied */
        $applied = is_array($appliedRaw) ? $appliedRaw : [];
        $error = $row['error'];

        return [
            'run_id' => $row['id'],
            'channel' => $row['channel'],
            'status' => $row['status'],
            'file' => [
                'name' => $row['file_name'],
                'sha256' => $row['file_sha256'],
            ],
            'started_at' => self::iso($row['started_at']),
            'finished_at' => self::iso($row['finished_at']),
            'applied' => [
                'create' => (int) ($applied['create'] ?? 0),
                'update' => (int) ($applied['update'] ?? 0),
                'unchanged' => (int) ($applied['unchanged'] ?? 0),
                'skipped' => (int) ($applied['skipped'] ?? $applied['skip'] ?? 0),
                'conflict' => (int) ($applied['conflict'] ?? 0),
            ],
            'error' => is_string($error) && $error !== '' ? self::FIXED_ERROR : null,
        ];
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
