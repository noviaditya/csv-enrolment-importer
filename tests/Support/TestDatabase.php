<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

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
            'TRUNCATE enrolments, people, import_runs RESTART IDENTITY CASCADE'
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
