<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Cli;

use EnrolmentSync\Config\Config;
use EnrolmentSync\Persistence\Db;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Process-level tests for `php bin/sync create-schema` against the compose database.
 * They never alter the schema or its data: constraint probes run inside a transaction
 * that is always rolled back.
 */
final class CreateSchemaTest extends TestCase
{
    private const VALID_EMAIL = 'constraint-probe@example.test';

    /**
     * @param list<string> $args
     * @param array<string, string> $envOverrides
     * @return array{int, string, string} exit code, stdout, stderr
     */
    private static function runSync(array $args, array $envOverrides = []): array
    {
        $root = dirname(__DIR__, 2);
        $env = array_merge(getenv(), $envOverrides);

        $process = proc_open(
            array_merge(['php', 'bin/sync'], $args),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $root,
            $env,
        );
        self::assertIsResource($process);

        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }

    private static function connection(): \PDO
    {
        return (new Db(Config::fromEnvironment()))->connection();
    }

    /**
     * @return array{migrations: int, last_applied: string, columns: int}
     */
    private static function schemaSnapshot(\PDO $pdo): array
    {
        $migrations = $pdo->query('SELECT count(*) AS n, max(applied_at)::text AS last_applied FROM schema_migrations');
        self::assertInstanceOf(\PDOStatement::class, $migrations);
        $row = $migrations->fetch();
        self::assertIsArray($row);

        $columns = $pdo->query("SELECT count(*) FROM information_schema.columns WHERE table_schema = 'public'");
        self::assertInstanceOf(\PDOStatement::class, $columns);

        self::assertArrayHasKey('n', $row);
        self::assertArrayHasKey('last_applied', $row);
        self::assertIsNumeric($row['n']);
        self::assertIsString($row['last_applied']);
        $columnCount = $columns->fetchColumn();
        self::assertIsNumeric($columnCount);

        return [
            'migrations' => (int) $row['n'],
            'last_applied' => $row['last_applied'],
            'columns' => (int) $columnCount,
        ];
    }

    public function testFirstRunCreatesPeopleEnrolmentsAndImportRuns(): void
    {
        [$exit] = self::runSync(['create-schema']);

        self::assertSame(0, $exit);

        $pdo = self::connection();
        foreach (['people', 'enrolments', 'import_runs', 'schema_migrations'] as $table) {
            $statement = $pdo->prepare('SELECT to_regclass(?)');
            $statement->execute(['public.' . $table]);
            self::assertNotNull($statement->fetchColumn(), sprintf('Table %s should exist', $table));
        }
    }

    public function testSecondRunExitsZeroAndChangesNothing(): void
    {
        $pdo = self::connection();
        $before = self::schemaSnapshot($pdo);

        [$exit, $stdout] = self::runSync(['create-schema']);

        self::assertSame(0, $exit);
        self::assertStringContainsString('up to date', $stdout);
        self::assertSame($before, self::schemaSnapshot($pdo));
    }

    /**
     * @return array<string, array{string, bool, string, string}>
     */
    public static function violatingRows(): array
    {
        $enrolment = 'INSERT INTO enrolments (person_id, course_code, role, status, starts_at, ends_at,'
            . ' source_updated_at) VALUES (?, ?, ?, ?, ?, ?, now())';

        return [
            'upper-case email' => [
                'INSERT INTO people (email, first_name, last_name, name_source_updated_at)'
                    . " VALUES ('Upper@Example.Test', 'A', 'B', now())",
                false,
                '23514',
                'people_email_lower_chk',
            ],
            'role outside enum' => [
                $enrolment,
                false,
                '23514',
                'enrolments_role_chk',
            ],
            'status outside enum' => [
                $enrolment,
                false,
                '23514',
                'enrolments_status_chk',
            ],
            'ends before starts' => [
                $enrolment,
                false,
                '23514',
                'enrolments_period_chk',
            ],
            'repeated person and course' => [
                $enrolment,
                true,
                '23505',
                'enrolments_person_course_uq',
            ],
        ];
    }

    /**
     * Parameter values for the enrolment cases, keyed by the case name.
     *
     * @return list<string>
     */
    private static function enrolmentValues(string $constraint): array
    {
        return match ($constraint) {
            'enrolments_role_chk' => ['C1', 'janitor', 'active', '2026-01-01', '2026-02-01'],
            'enrolments_status_chk' => ['C1', 'student', 'frozen', '2026-01-01', '2026-02-01'],
            'enrolments_period_chk' => ['C1', 'student', 'active', '2026-02-01', '2026-01-01'],
            default => ['C1', 'student', 'active', '2026-01-01', '2026-02-01'],
        };
    }

    #[DataProvider('violatingRows')]
    public function testConstraintsRejectInvalidRows(
        string $sql,
        bool $needsExistingEnrolment,
        string $expectedSqlState,
        string $expectedConstraint,
    ): void {
        $pdo = self::connection();
        $pdo->beginTransaction();

        try {
            $person = $pdo->prepare(
                'INSERT INTO people (email, first_name, last_name, name_source_updated_at)'
                . ' VALUES (?, ?, ?, now()) RETURNING id'
            );
            $person->execute([self::VALID_EMAIL, 'Probe', 'Person']);
            $personId = (string) $person->fetchColumn();

            $params = str_starts_with($sql, 'INSERT INTO enrolments')
                ? array_merge([$personId], self::enrolmentValues($expectedConstraint))
                : [];

            if ($needsExistingEnrolment) {
                $pdo->prepare($sql)->execute($params);
            }

            // PostgreSQL aborts the whole transaction on the first error, so the violating
            // statement is isolated in its own savepoint.
            $pdo->exec('SAVEPOINT violation_probe');
            $caught = null;

            try {
                $pdo->prepare($sql)->execute($params);
            } catch (\PDOException $e) {
                $caught = $e;
            }

            $pdo->exec('ROLLBACK TO SAVEPOINT violation_probe');

            self::assertNotNull($caught, 'The invalid row should have been rejected');
            self::assertSame($expectedSqlState, $caught->errorInfo[0] ?? null);
            self::assertStringContainsString($expectedConstraint, $caught->getMessage());
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    public function testUnknownCommandExitsTwoWithoutStackTrace(): void
    {
        [$exit, , $stderr] = self::runSync(['no-such-command']);

        self::assertSame(2, $exit);
        self::assertStringContainsString('Usage:', $stderr);
        self::assertStringNotContainsString('Stack trace', $stderr);
        self::assertStringNotContainsString('#0', $stderr);
    }

    public function testUnreachableDatabaseExitsFour(): void
    {
        [$exit, , $stderr] = self::runSync(['create-schema'], ['DB_HOST' => 'nonexistent-host.invalid']);

        self::assertSame(4, $exit);
        self::assertStringContainsString('Database unavailable', $stderr);
        self::assertStringNotContainsString('Stack trace', $stderr);
    }
}
