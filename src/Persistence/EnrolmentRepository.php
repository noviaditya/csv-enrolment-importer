<?php

declare(strict_types=1);

namespace EnrolmentSync\Persistence;

use EnrolmentSync\Domain\Role;
use EnrolmentSync\Domain\Status;

/**
 * Read-only batched lookup of stored enrolments. Every value is bound as a
 * parameter through an array literal; the SQL text is fixed and never built
 * from file data (spec section 11 item 4).
 */
final class EnrolmentRepository
{
    private const LOOKUP_SQL = <<<'SQL'
        SELECT p.email,
               e.course_code,
               p.first_name,
               p.last_name,
               p.name_source_updated_at,
               e.role,
               e.status,
               e.starts_at,
               e.ends_at,
               e.source_updated_at
        FROM unnest(?::text[], ?::text[]) AS k(email, course_code)
        JOIN people p ON p.email = k.email
        JOIN enrolments e ON e.person_id = p.id AND e.course_code = k.course_code
        SQL;

    public function __construct(private readonly Db $db)
    {
    }

    public function beginReadOnly(): void
    {
        $pdo = $this->db->connection();

        try {
            $pdo->beginTransaction();
            $pdo->prepare('SET TRANSACTION READ ONLY')->execute();
        } catch (\PDOException $e) {
            throw DatabaseUnavailable::because($e);
        }
    }

    public function rollback(): void
    {
        try {
            $pdo = $this->db->connection();
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        } catch (\PDOException $e) {
            throw DatabaseUnavailable::because($e);
        }
    }

    /**
     * @param list<array{email: string, course: string}> $keys
     * @return array<string, StoredEnrolment> keyed by email NUL course
     */
    public function findStored(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        $emails = array_map(static fn (array $k): string => $k['email'], $keys);
        $courses = array_map(static fn (array $k): string => $k['course'], $keys);

        try {
            $statement = $this->db->connection()->prepare(self::LOOKUP_SQL);
            $statement->execute([self::literal($emails), self::literal($courses)]);
            $rows = $statement->fetchAll();
        } catch (\PDOException $e) {
            throw DatabaseUnavailable::because($e);
        }

        /** @var array<string, StoredEnrolment> $stored */
        $stored = [];
        foreach ($rows as $row) {
            /** @var array{email: string, course_code: string, first_name: string, last_name: string,
             * name_source_updated_at: string, role: string, status: string, starts_at: string,
             * ends_at: string, source_updated_at: string} $row */
            $enrolment = new StoredEnrolment(
                $row['email'],
                $row['course_code'],
                $row['first_name'],
                $row['last_name'],
                new \DateTimeImmutable($row['name_source_updated_at'], new \DateTimeZone('UTC')),
                Role::from($row['role']),
                Status::from($row['status']),
                new \DateTimeImmutable($row['starts_at'], new \DateTimeZone('UTC')),
                new \DateTimeImmutable($row['ends_at'], new \DateTimeZone('UTC')),
                new \DateTimeImmutable($row['source_updated_at'], new \DateTimeZone('UTC')),
            );
            $stored[StoredEnrolment::key($enrolment->email, $enrolment->courseCode)] = $enrolment;
        }

        return $stored;
    }

    /**
     * Encode a list of strings as a PostgreSQL array literal. Every element is
     * wrapped in double quotes with backslash and double quote escaped, so hostile
     * values are always data.
     *
     * @param list<string> $values
     */
    private static function literal(array $values): string
    {
        $encoded = array_map(
            static fn (string $value): string => '"'
                . str_replace(['\\', '"'], ['\\\\', '\\"'], $value)
                . '"',
            $values,
        );

        return '{' . implode(',', $encoded) . '}';
    }
}
