<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Cli;

use EnrolmentSync\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

/**
 * Lock and simultaneous-import process tests (APP-03, D-20, T5).
 */
final class ConcurrencyTest extends TestCase
{
    private const HEADER = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,'
        . 'source_updated_at,notes';

    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        TestDatabase::reset();
    }

    protected function tearDown(): void
    {
        TestDatabase::dropBoomConstraint();
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        $this->tempFiles = [];
    }

    private static function samplePath(): string
    {
        return dirname(__DIR__) . '/Fixtures/sample.csv';
    }

    /**
     * @param list<string> $rows
     */
    private function csv(array $rows): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'conc');
        $this->tempFiles[] = $path;

        $handle = fopen($path, 'wb');
        if ($handle === false) {
            throw new \RuntimeException('Could not open temp CSV');
        }
        fputcsv($handle, explode(',', self::HEADER), ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($handle, explode(',', $row), ',', '"', '');
        }
        fclose($handle);

        return $path;
    }

    public function testImportFailsFastWithExit75WhileAnotherImportHoldsTheLock(): void
    {
        $session = TestDatabase::connect();
        $lock = $session->prepare('SELECT pg_advisory_lock(hashtext(?))');
        $lock->execute(['enrolment-sync:import']);

        $started = hrtime(true);
        $result = TestDatabase::runCli(
            ['import', '--file', self::samplePath(), '--format=json'],
        );
        $elapsedMs = (int) round((hrtime(true) - $started) / 1_000_000);

        self::assertSame(75, $result['code']);
        self::assertStringContainsString('import_in_progress', $result['stderr']);
        self::assertStringNotContainsString('PDOException', $result['stderr']);
        self::assertLessThan(5000, $elapsedMs, 'The import should fail fast, not wait for the lock');

        $state = TestDatabase::state();
        self::assertSame(0, $state['people']);
        self::assertSame(0, $state['enrolments']);
        self::assertSame(0, $state['runs']);

        $unlock = $session->prepare('SELECT pg_advisory_unlock(hashtext(?))');
        $unlock->execute(['enrolment-sync:import']);

        $after = TestDatabase::runCli(
            ['import', '--file', self::samplePath(), '--format=json'],
        );
        self::assertSame(0, $after['code']);
        self::assertSame(32, TestDatabase::state()['enrolments']);
    }

    public function testTwoSimultaneousImportsLeaveTheStateOfASingleRun(): void
    {
        $rows = [];
        for ($i = 1; $i <= 8000; $i++) {
            $rows[] = "conc{$i}@example.com,First{$i},Last{$i},BULK101,student,2026-03-02T09:00:00,"
                . '2026-11-02T17:00:00,active,2026-02-10T08:00:00,';
        }
        $path = $this->csv($rows);

        $single = TestDatabase::runCli(['import', '--file', $path, '--format=json']);
        self::assertSame(0, $single['code']);
        $digest = TestDatabase::contentDigest();

        TestDatabase::reset();

        $first = $this->startCli(['import', '--file', $path, '--format=json']);
        $second = $this->startCli(['import', '--file', $path, '--format=json']);
        $firstResult = $this->finish($first);
        $secondResult = $this->finish($second);

        $codes = [$firstResult['code'], $secondResult['code']];
        foreach ($codes as $code) {
            self::assertContains($code, [0, 75]);
        }
        self::assertContains(0, $codes, 'At least one import must complete');
        self::assertSame($digest, TestDatabase::contentDigest());

        $completed = TestDatabase::connection()->prepare(
            "SELECT count(*) FROM import_runs WHERE status = 'completed'"
        );
        $completed->execute();
        $completedCount = array_count_values($codes)[0];
        self::assertSame($completedCount, (int) $completed->fetchColumn());
    }

    public function testTheLockIsReleasedAfterARolledBackImport(): void
    {
        TestDatabase::connection()
            ->prepare("ALTER TABLE enrolments ADD CONSTRAINT boom CHECK (course_code <> 'BOOM')")
            ->execute();

        $failing = $this->csv([
            'boom@example.com,Boom,Row,BOOM,student,2026-03-02T09:00:00,2026-11-02T17:00:00,'
            . 'active,2026-02-10T08:00:00,',
        ]);
        $failed = TestDatabase::runCli(['import', '--file', $failing, '--format=json']);
        self::assertSame(1, $failed['code']);

        TestDatabase::dropBoomConstraint();

        $valid = TestDatabase::runCli(['import', '--file', self::samplePath(), '--format=json']);
        self::assertSame(0, $valid['code']);
    }

    /**
     * @param list<string> $args
     * @return array{process: resource, stdout: resource, stderr: resource}
     */
    private function startCli(array $args): array
    {
        $root = dirname(__DIR__, 2);
        $env = array_merge(getenv(), ['DB_NAME' => 'sync_test']);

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

        return ['process' => $process, 'stdout' => $pipes[1], 'stderr' => $pipes[2]];
    }

    /**
     * @param array{process: resource, stdout: resource, stderr: resource} $handle
     * @return array{code: int, stdout: string, stderr: string}
     */
    private function finish(array $handle): array
    {
        $stdout = (string) stream_get_contents($handle['stdout']);
        $stderr = (string) stream_get_contents($handle['stderr']);
        fclose($handle['stdout']);
        fclose($handle['stderr']);

        return ['code' => proc_close($handle['process']), 'stdout' => $stdout, 'stderr' => $stderr];
    }
}
