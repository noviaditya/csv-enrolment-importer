<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Perf;

use EnrolmentSync\Tests\Support\TestDatabase;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\TestCase;

/**
 * Opt-in 200k-row preview, apply and re-apply measurement (PERF-01, PERF-02).
 * Skipped unless RUN_PERF=1. Runs the importer under `php -d memory_limit=128M`
 * through its own proc_open so the 128M flag and stdout redirection are its own.
 */
final class LargeFileTest extends TestCase
{
    private const ROWS = 200000;
    private const PEAK_LIMIT = 80 * 1024 * 1024;
    private const TIME_LIMIT_MS = 60000;

    private static string $csv = '';
    /** @var array<string, int> */
    private static array $previewByAction = [];
    private static string $digestAfterApply = '';

    public static function setUpBeforeClass(): void
    {
        if (getenv('RUN_PERF') !== '1') {
            self::markTestSkipped('Set RUN_PERF=1 to run the 200k-row performance tests');
        }

        TestDatabase::reset();

        self::$csv = (string) tempnam(sys_get_temp_dir(), 'large');
        $root = dirname(__DIR__, 2);
        $process = proc_open(
            ['php', 'tools/gen_large.php', '--rows=' . self::ROWS, '--seed=1', '--out=' . self::$csv],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $root,
        );
        if (!is_resource($process)) {
            self::fail('Could not run the large-file generator');
        }
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        if ($code !== 0) {
            self::fail('Generator exited ' . $code);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$csv !== '' && is_file(self::$csv)) {
            unlink(self::$csv);
        }
        if (getenv('RUN_PERF') === '1') {
            TestDatabase::reset();
        }
    }

    /**
     * @param list<string> $args
     * @return array{code: int, stderr: string, stdoutPath: string, wallMs: int}
     */
    private function runLimited(array $args): array
    {
        $stdoutPath = (string) tempnam(sys_get_temp_dir(), 'stdout');
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $stdoutPath, 'w'],
            2 => ['pipe', 'w'],
        ];
        $env = array_merge(getenv(), ['DB_NAME' => 'sync_test']);
        $started = hrtime(true);

        $process = proc_open(
            array_merge(['php', '-d', 'memory_limit=128M', 'bin/sync'], $args),
            $descriptors,
            $pipes,
            dirname(__DIR__, 2),
            $env,
        );
        if (!is_resource($process)) {
            self::fail('Could not start the limited CLI process');
        }
        fclose($pipes[0]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $code = proc_close($process);
        $wallMs = (int) round((hrtime(true) - $started) / 1_000_000);

        return ['code' => $code, 'stderr' => $stderr, 'stdoutPath' => $stdoutPath, 'wallMs' => $wallMs];
    }

    private static function intOf(mixed $value): int
    {
        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : 0);
    }

    /**
     * Parse the final named event's JSON payload out of stderr.
     *
     * @return array<string, mixed>
     */
    private static function event(string $stderr, string $name): array
    {
        /** @var array<string, mixed> $result */
        $result = [];
        foreach (explode("\n", $stderr) as $line) {
            $decoded = json_decode($line, true);
            if (!is_array($decoded)) {
                continue;
            }
            /** @var array<string, mixed> $decoded */
            if (($decoded['event'] ?? null) === $name) {
                $result = $decoded;
            }
        }

        return $result;
    }

    public function testPreviewOf200kRowsStaysUnder80MbAnd60s(): void
    {
        $run = $this->runLimited(['import', '--file', self::$csv, '--dry-run', '--format=json']);
        $event = self::event($run['stderr'], 'import.preview.done');

        self::assertSame(0, $run['code'], 'PERF-01 preview must exit 0');
        self::assertArrayHasKey('peak_memory_bytes', $event, 'PERF-01 preview must report peak_memory_bytes');
        $peak = self::intOf($event['peak_memory_bytes'] ?? null);
        self::assertLessThan(self::PEAK_LIMIT, $peak, 'PERF-01 peak under 80 MB');
        self::assertLessThan(self::TIME_LIMIT_MS, $run['wallMs'], 'PERF-02 preview under 60 s');
        self::assertSame(0, TestDatabase::state()['enrolments'], 'PERF-01 preview writes nothing');

        /** @var array<string, int> $byAction */
        $byAction = is_array($event['by_action'] ?? null) ? $event['by_action'] : [];
        self::$previewByAction = $byAction;
    }

    #[Depends('testPreviewOf200kRowsStaysUnder80MbAnd60s')]
    public function testApplyOf200kRowsStaysUnder80MbAnd60s(): void
    {
        $run = $this->runLimited(['import', '--file', self::$csv, '--format=json']);
        $event = self::event($run['stderr'], 'import.apply.done');

        self::assertSame(0, $run['code'], 'PERF-01 apply must exit 0');
        $peak = self::intOf($event['peak_memory_bytes'] ?? null);
        self::assertLessThan(self::PEAK_LIMIT, $peak, 'PERF-01 peak under 80 MB');
        self::assertLessThan(self::TIME_LIMIT_MS, $run['wallMs'], 'PERF-02 apply under 60 s');

        $report = json_decode((string) file_get_contents($run['stdoutPath']), true);
        self::assertIsArray($report);
        /** @var array{applied: array{create: int}} $report */
        $created = $report['applied']['create'];

        self::assertGreaterThan(150000, TestDatabase::state()['enrolments'], 'PERF-01 applied enrolments');
        self::assertSame(TestDatabase::state()['enrolments'], $created, 'PERF-01 apply create count');
        self::assertSame($created, self::$previewByAction['create'] ?? null, 'PERF-01 preview and apply agree');

        self::$digestAfterApply = TestDatabase::contentDigest();
    }

    #[Depends('testApplyOf200kRowsStaysUnder80MbAnd60s')]
    public function testSecondApplyOfTheSame200kRowsChangesNothingWithin60s(): void
    {
        $run = $this->runLimited(['import', '--file', self::$csv, '--format=json']);

        self::assertSame(0, $run['code'], 'PERF-01 re-apply must exit 0');
        self::assertLessThan(self::TIME_LIMIT_MS, $run['wallMs'], 'PERF-02 re-apply under 60 s');

        $report = json_decode((string) file_get_contents($run['stdoutPath']), true);
        self::assertIsArray($report);
        /** @var array{applied: array{create: int, update: int}} $report */
        self::assertSame(0, $report['applied']['create'], 'PERF-01 re-apply creates nothing');
        self::assertSame(0, $report['applied']['update'], 'PERF-01 re-apply updates nothing');
        self::assertSame(self::$digestAfterApply, TestDatabase::contentDigest(), 'PERF-01 re-apply is a no-op');
    }
}
