<?php

declare(strict_types=1);

namespace EnrolmentSync\Persistence;

use EnrolmentSync\Domain\NormalisedRow;

/**
 * Stages create/update rows in a session temp table and applies them set-based in
 * windows: people upsert first, then enrolments. Every statement is prepared and
 * every cell value is bound through a PostgreSQL array literal (T-3-01). No
 * statement removes or suspends enrolments (APP-07, D-01).
 */
final class ApplyRepository
{
    private const STAGE_FLUSH = 1000;
    private const WINDOW = 2000;

    private const CREATE_STAGE_SQL = <<<'SQL'
        CREATE TEMP TABLE apply_stage (
            seq bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
            line int NOT NULL,
            email text,
            first_name text,
            last_name text,
            course_code text,
            role text,
            status text,
            starts_at timestamptz,
            ends_at timestamptz,
            source_updated_at timestamptz
        ) ON COMMIT DROP
        SQL;

    private const INSERT_STAGE_SQL = <<<'SQL'
        INSERT INTO apply_stage
            (line, email, first_name, last_name, course_code, role, status,
             starts_at, ends_at, source_updated_at)
        SELECT *
        FROM unnest(
            ?::int[], ?::text[], ?::text[], ?::text[], ?::text[], ?::text[], ?::text[],
            ?::timestamptz[], ?::timestamptz[], ?::timestamptz[]
        ) AS s(line, email, first_name, last_name, course_code, role, status,
               starts_at, ends_at, source_updated_at)
        SQL;

    private const UPSERT_PEOPLE_SQL = <<<'SQL'
        INSERT INTO people (email, first_name, last_name, name_source_updated_at)
        SELECT DISTINCT ON (email) email, first_name, last_name, source_updated_at
        FROM apply_stage
        WHERE seq > ? AND seq <= ?
        ORDER BY email, source_updated_at DESC, line DESC
        ON CONFLICT (email) DO UPDATE SET
            first_name = EXCLUDED.first_name,
            last_name = EXCLUDED.last_name,
            name_source_updated_at = EXCLUDED.name_source_updated_at,
            updated_at = now()
        WHERE people.name_source_updated_at <= EXCLUDED.name_source_updated_at
          AND (people.first_name, people.last_name, people.name_source_updated_at)
              IS DISTINCT FROM (EXCLUDED.first_name, EXCLUDED.last_name, EXCLUDED.name_source_updated_at)
        SQL;

    private const UPSERT_ENROLMENTS_SQL = <<<'SQL'
        INSERT INTO enrolments
            (person_id, course_code, role, status, starts_at, ends_at, source_updated_at)
        SELECT p.id, s.course_code, s.role, s.status, s.starts_at, s.ends_at, s.source_updated_at
        FROM apply_stage s
        JOIN people p ON p.email = s.email
        WHERE s.seq > ? AND s.seq <= ?
        ON CONFLICT (person_id, course_code) DO UPDATE SET
            role = EXCLUDED.role,
            status = EXCLUDED.status,
            starts_at = EXCLUDED.starts_at,
            ends_at = EXCLUDED.ends_at,
            source_updated_at = EXCLUDED.source_updated_at,
            updated_at = now()
        WHERE enrolments.source_updated_at <= EXCLUDED.source_updated_at
          AND (enrolments.role, enrolments.status, enrolments.starts_at, enrolments.ends_at,
               enrolments.source_updated_at)
              IS DISTINCT FROM (EXCLUDED.role, EXCLUDED.status, EXCLUDED.starts_at, EXCLUDED.ends_at,
               EXCLUDED.source_updated_at)
        SQL;

    /** @var array{line: list<int>, email: list<string>, first_name: list<string>, last_name: list<string>,
     *   course_code: list<string>, role: list<string>, status: list<string>, starts_at: list<string>,
     *   ends_at: list<string>, source_updated_at: list<string>} */
    private array $buffer = [
        'line' => [],
        'email' => [],
        'first_name' => [],
        'last_name' => [],
        'course_code' => [],
        'role' => [],
        'status' => [],
        'starts_at' => [],
        'ends_at' => [],
        'source_updated_at' => [],
    ];

    private int $staged = 0;
    private int $expectedEnrolmentWrites = 0;

    public function __construct(private readonly Db $db)
    {
    }

    public function beginStage(): void
    {
        $this->db->connection()->prepare(self::CREATE_STAGE_SQL)->execute();
    }

    public function stage(int $line, NormalisedRow $row, bool $expectsEnrolmentWrite): void
    {
        $this->buffer['line'][] = $line;
        $this->buffer['email'][] = $row->email;
        $this->buffer['first_name'][] = $row->firstName;
        $this->buffer['last_name'][] = $row->lastName;
        $this->buffer['course_code'][] = $row->courseCode;
        $this->buffer['role'][] = $row->role->value;
        $this->buffer['status'][] = $row->status->value;
        $this->buffer['starts_at'][] = self::utcIso($row->startsAt);
        $this->buffer['ends_at'][] = self::utcIso($row->endsAt);
        $this->buffer['source_updated_at'][] = self::utcIso($row->sourceUpdatedAt);

        if ($expectsEnrolmentWrite) {
            $this->expectedEnrolmentWrites++;
        }
        $this->staged++;

        if (count($this->buffer['line']) >= self::STAGE_FLUSH) {
            $this->flush();
        }
    }

    public function expectedEnrolmentWrites(): int
    {
        return $this->expectedEnrolmentWrites;
    }

    public function finishStaging(): int
    {
        $this->flush();

        return $this->staged;
    }

    /**
     * @return array{people: int, enrolments: int}
     */
    public function applyStaged(): array
    {
        $people = 0;
        $enrolments = 0;

        for ($from = 0; $from < $this->staged; $from += self::WINDOW) {
            $to = min($from + self::WINDOW, $this->staged);

            $peopleStatement = $this->db->connection()->prepare(self::UPSERT_PEOPLE_SQL);
            $peopleStatement->execute([$from, $to]);
            $people += $peopleStatement->rowCount();

            $enrolmentStatement = $this->db->connection()->prepare(self::UPSERT_ENROLMENTS_SQL);
            $enrolmentStatement->execute([$from, $to]);
            $enrolments += $enrolmentStatement->rowCount();
        }

        return ['people' => $people, 'enrolments' => $enrolments];
    }

    private function flush(): void
    {
        if ($this->buffer['line'] === []) {
            return;
        }

        $statement = $this->db->connection()->prepare(self::INSERT_STAGE_SQL);
        $statement->execute($this->encodeBuffer());

        $this->buffer = [
            'line' => [],
            'email' => [],
            'first_name' => [],
            'last_name' => [],
            'course_code' => [],
            'role' => [],
            'status' => [],
            'starts_at' => [],
            'ends_at' => [],
            'source_updated_at' => [],
        ];
    }

    /**
     * @return list<string>
     */
    private function encodeBuffer(): array
    {
        return [
            self::intArray($this->buffer['line']),
            PgArray::literal($this->buffer['email']),
            PgArray::literal($this->buffer['first_name']),
            PgArray::literal($this->buffer['last_name']),
            PgArray::literal($this->buffer['course_code']),
            PgArray::literal($this->buffer['role']),
            PgArray::literal($this->buffer['status']),
            PgArray::literal($this->buffer['starts_at']),
            PgArray::literal($this->buffer['ends_at']),
            PgArray::literal($this->buffer['source_updated_at']),
        ];
    }

    /**
     * @param list<int> $values
     */
    private static function intArray(array $values): string
    {
        return '{' . implode(',', $values) . '}';
    }

    private static function utcIso(\DateTimeImmutable $instant): string
    {
        return $instant->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
