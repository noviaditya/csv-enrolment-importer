<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Cli;

use EnrolmentSync\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

/**
 * Non-empty-database dry run against the scratch sync_test database (T4, T12).
 */
final class NonEmptyDatabaseDryRunTest extends TestCase
{
    private string $csv;

    protected function setUp(): void
    {
        TestDatabase::reset();

        $alice = TestDatabase::seedPerson('alice@example.com', 'Alice', 'Lee', '2026-02-10 19:00:00+00');
        $bob = TestDatabase::seedPerson('bob@example.com', 'Bob', 'Lee', '2026-02-28 19:00:00+00');
        $carol = TestDatabase::seedPerson('carol@example.com', 'Carol', 'Lee', '2026-02-10 19:00:00+00');
        $dave = TestDatabase::seedPerson('dave@example.com', 'Dave', 'Lee', '2026-02-10 19:00:00+00');
        $frank = TestDatabase::seedPerson('frank@example.com', 'Frank', 'Lee', '2026-02-28 19:00:00+00');

        $base = ['2026-03-10 20:00:00+00', '2026-11-11 04:00:00+00'];

        TestDatabase::seedEnrolment($alice, 'CS101', 'student', 'active', $base[0], $base[1], '2026-02-10 19:00:00+00');
        TestDatabase::seedEnrolment($bob, 'CS101', 'student', 'active', $base[0], $base[1], '2026-02-28 19:00:00+00');
        TestDatabase::seedEnrolment($carol, 'CS101', 'student', 'active', $base[0], $base[1], '2026-02-10 19:00:00+00');
        TestDatabase::seedEnrolment($dave, 'CS101', 'student', 'active', $base[0], $base[1], '2026-02-10 19:00:00+00');
        TestDatabase::seedEnrolment($frank, 'CS101', 'student', 'active', $base[0], $base[1], '2026-01-31 19:00:00+00');

        $header = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';
        $rows = [
            'alice@example.com,Alice,Lee,CS101,student,2026-03-11T09:00,2026-11-11T17:00,active,2026-02-11T08:00',
            'bob@example.com,Bob,Lee,CS101,student,2026-03-11T09:00,2026-11-11T17:00,active,2026-02-11T08:00',
            'carol@example.com,Carol,Lee,CS101,teacher,2026-03-11T09:00,2026-11-11T17:00,active,2026-02-20T08:00',
            'dave@example.com,Dave,Lee,CS101,student,2026-03-11T09:00,2026-11-11T17:00,suspended,2026-02-11T08:00',
            'erin@example.com,Erin,Lee,CS101,student,2026-03-11T09:00,2026-11-11T17:00,active,2026-02-11T08:00',
            'frank@example.com,Frankie,Lee,CS101,student,2026-03-11T09:00,2026-11-11T17:00,active,2026-02-11T08:00',
        ];
        $this->csv = (string) tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($this->csv, $header . "\n" . implode("\n", $rows) . "\n");
    }

    protected function tearDown(): void
    {
        if (is_file($this->csv)) {
            unlink($this->csv);
        }
    }

    public function testDryRunClassifiesUpdateUnchangedAndStaleAgainstStoredRows(): void
    {
        $result = TestDatabase::runCli(['import', '--file', $this->csv, '--dry-run', '--format=json']);

        self::assertSame(0, $result['code']);
        self::assertSame(
            '{"rows":['
            . '{"line":1,"action":"unchanged","reason":"ok"},'
            . '{"line":2,"action":"skip","reason":"stale_source"},'
            . '{"line":3,"action":"update","reason":"ok"},'
            . '{"line":4,"action":"update","reason":"ok"},'
            . '{"line":5,"action":"create","reason":"ok"},'
            . '{"line":6,"action":"update","reason":"ok"}'
            . ']}' . "\n",
            $result['stdout'],
        );
    }

    public function testDryRunWritesNothingToTheDatabase(): void
    {
        $before = TestDatabase::snapshot();

        TestDatabase::runCli(['import', '--file', $this->csv, '--dry-run', '--format=json']);

        self::assertSame($before, TestDatabase::snapshot());
    }

    public function testOlderRowDoesNotChangeTheStoredName(): void
    {
        $result = TestDatabase::runCli(['import', '--file', $this->csv, '--dry-run', '--format=json']);

        self::assertStringContainsString('{"line":6,"action":"update","reason":"ok"}', $result['stdout']);
        self::assertStringNotContainsString('first_name', $result['stdout']);
    }
}
