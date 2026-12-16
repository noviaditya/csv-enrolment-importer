<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

use EnrolmentSync\Config\Config;
use EnrolmentSync\Persistence\Db;

/**
 * Creates and resets the scratch sync_test database and runs the CLI against it.
 * Refuses any database name other than sync_test so a test can never truncate the
 * development database.
 */
final class TestDatabase
{
    private const TEST_DB = 'sync_test';

    public static function connection(): \PDO
    {
        self::guard();

        return new \PDO(
            sprintf(
                'pgsql:host=%s;port=%s;dbname=%s',
                self::env('DB_HOST'),
                self::env('DB_PORT'),
                self::TEST_DB,
            ),
            self::env('DB_USER'),
            self::env('DB_PASSWORD'),
            [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_EMULATE_PREPARES => false,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            ],
        );
    }

    public static function ensure(): void
    {
        self::guard();

        $maintenance = new \PDO(
            sprintf('pgsql:host=%s;port=%s;dbname=postgres', self::env('DB_HOST'), self::env('DB_PORT')),
            self::env('DB_USER'),
            self::env('DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );

        $exists = $maintenance->prepare('SELECT 1 FROM pg_database WHERE datname = ?');
        $exists->execute([self::TEST_DB]);
        if ($exists->fetchColumn() === false) {
            $maintenance->exec('CREATE DATABASE ' . self::TEST_DB);
        }

        self::runCli(['create-schema']);
    }

    public static function reset(): void
    {
        self::ensure();
        self::connection()->exec(
            'TRUNCATE enrolments, people, import_runs, import_previews, preview_rows'
            . ' RESTART IDENTITY CASCADE'
        );
    }

    public static function seedPerson(
        string $email,
        string $firstName,
        string $lastName,
        string $nameSourceUpdatedAt,
    ): int {
        $statement = self::connection()->prepare(
            'INSERT INTO people (email, first_name, last_name, name_source_updated_at)'
            . ' VALUES (?, ?, ?, ?) RETURNING id'
        );
        $statement->execute([$email, $firstName, $lastName, $nameSourceUpdatedAt]);

        return (int) $statement->fetchColumn();
    }

    public static function seedEnrolment(
        int $personId,
        string $courseCode,
        string $role,
        string $status,
        string $startsAt,
        string $endsAt,
        string $sourceUpdatedAt,
    ): void {
        $statement = self::connection()->prepare(
            'INSERT INTO enrolments (person_id, course_code, role, status, starts_at, ends_at,'
            . ' source_updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $statement->execute([$personId, $courseCode, $role, $status, $startsAt, $endsAt, $sourceUpdatedAt]);
    }

    public static function snapshot(): string
    {
        $pdo = self::connection();
        $statement = $pdo->prepare(
            "SELECT (SELECT count(*) FROM people)||':'||(SELECT count(*) FROM enrolments)"
            . "||':'||(SELECT count(*) FROM import_runs)"
            . "||':'||(SELECT coalesce(md5(string_agg(updated_at::text, ',' ORDER BY id)), '') FROM people)"
            . "||':'||(SELECT coalesce(md5(string_agg(updated_at::text, ',' ORDER BY id)), '') FROM enrolments)"
        );
        $statement->execute();

        return (string) $statement->fetchColumn();
    }

    /**
     * Row counts plus an md5 digest over every column of people and enrolments
     * (ids, created_at and updated_at included) so any rewritten row is detected.
     *
     * @return array{people: int, enrolments: int, runs: int, digest: string}
     */
    public static function state(): array
    {
        self::guard();
        $pdo = self::connection();

        $counts = $pdo->prepare(
            'SELECT (SELECT count(*) FROM people) AS people,'
            . ' (SELECT count(*) FROM enrolments) AS enrolments,'
            . ' (SELECT count(*) FROM import_runs) AS runs'
        );
        $counts->execute();
        /** @var array{people: string, enrolments: string, runs: string} $row */
        $row = $counts->fetch();

        $people = $pdo->prepare(
            'SELECT coalesce(md5(string_agg('
            . "'people:'||id||'|'||email||'|'||first_name||'|'||last_name||'|'"
            . "||name_source_updated_at::text||'|'||created_at::text||'|'||updated_at::text, ',' ORDER BY email)), '')"
            . ' FROM people'
        );
        $people->execute();

        $enrolments = $pdo->prepare(
            'SELECT coalesce(md5(string_agg('
            . "'enrolment:'||id||'|'||person_id||'|'||course_code||'|'||role||'|'||status||'|'"
            . "||starts_at::text||'|'||ends_at::text||'|'||source_updated_at::text||'|'"
            . "||created_at::text||'|'||updated_at::text, ',' ORDER BY person_id, course_code)), '')"
            . ' FROM enrolments'
        );
        $enrolments->execute();

        return [
            'people' => (int) $row['people'],
            'enrolments' => (int) $row['enrolments'],
            'runs' => (int) $row['runs'],
            'digest' => (string) $people->fetchColumn() . ':' . (string) $enrolments->fetchColumn(),
        ];
    }

    /**
     * md5 over the domain content only (no ids, created_at or updated_at), ordered
     * by email and course so two runs can be compared by content.
     */
    public static function contentDigest(): string
    {
        self::guard();
        $pdo = self::connection();

        $statement = $pdo->prepare(
            'SELECT coalesce(md5(string_agg('
            . "'p:'||p.email||'|'||p.first_name||'|'||p.last_name||'|'||p.name_source_updated_at::text"
            . "||'|'||e.course_code||'|'||e.role||'|'||e.status||'|'||e.starts_at::text||'|'"
            . "||e.ends_at::text||'|'||e.source_updated_at::text, ',' ORDER BY p.email, e.course_code)), '')"
            . ' FROM enrolments e JOIN people p ON p.id = e.person_id'
        );
        $statement->execute();

        return (string) $statement->fetchColumn();
    }

    /**
     * A NEW PDO session to sync_test, distinct from connection(), so a test can
     * hold an advisory lock on a separate session.
     */
    public static function connect(): \PDO
    {
        return self::connection();
    }

    public static function db(): Db
    {
        self::guard();

        return new Db(new Config(array_merge(getenv(), ['DB_NAME' => self::TEST_DB])));
    }

    public static function dropBoomConstraint(): void
    {
        self::connection()->prepare('ALTER TABLE enrolments DROP CONSTRAINT IF EXISTS boom')->execute();
    }

    /**
     * @param list<string> $args
     * @param array<string, string> $extraEnv
     * @return array{code: int, stdout: string, stderr: string}
     */
    public static function runCli(array $args, array $extraEnv = []): array
    {
        self::guard();

        $root = dirname(__DIR__, 2);
        $env = array_merge(getenv(), ['DB_NAME' => self::TEST_DB], $extraEnv);

        $process = proc_open(
            array_merge(['php', 'bin/sync'], $args),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $root,
            $env,
        );
        if (!is_resource($process)) {
            throw new \RuntimeException('Could not start the CLI process');
        }

        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['code' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
    }

    private static function guard(): void
    {
        if (self::env('DB_NAME') !== self::TEST_DB) {
            throw new \RuntimeException('TestDatabase refuses any database other than sync_test');
        }
    }

    private static function env(string $name): string
    {
        $value = getenv($name);

        return is_string($value) ? $value : '';
    }
}
