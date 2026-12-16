<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Cli;

use EnrolmentSync\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

/**
 * Apply, idempotency, stale-protection, rollback and audit CLI process tests
 * against the scratch sync_test database (T3, T4, T17b, T21a, APP-01/02/04/06/07).
 */
final class ApplyTest extends TestCase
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
        $path = (string) tempnam(sys_get_temp_dir(), 'apply');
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

    private function seedBase(): void
    {
        $path = $this->csv([
            'alice@example.com,Alice,Archer,MATH101,student,2026-03-02T09:00:00,2026-11-02T17:00:00,'
            . 'active,2026-02-10T08:00:00,',
            'bob@example.com,Bob,Baker,MATH101,teacher,2026-03-02T09:00:00,2026-11-02T17:00:00,'
            . 'active,2026-02-10T08:00:00,',
            'alice@example.com,Alice,Archer,PHYS201,student,2026-03-02T09:00:00,2026-11-02T17:00:00,'
            . 'active,2026-02-10T08:00:00,',
        ]);

        $result = TestDatabase::runCli(['import', '--file', $path, '--format=json']);
        self::assertSame(0, $result['code']);
    }

    private function enrolmentUpdatedAt(string $email, string $course): string
    {
        $statement = TestDatabase::connection()->prepare(
            'SELECT e.updated_at::text FROM enrolments e JOIN people p ON p.id = e.person_id'
            . ' WHERE p.email = ? AND e.course_code = ?'
        );
        $statement->execute([$email, $course]);

        return (string) $statement->fetchColumn();
    }

    public function testApplyWritesValidRowsAndNeverWritesSkipOrConflictRows(): void
    {
        $result = TestDatabase::runCli(
            ['import', '--file', self::samplePath(), '--format=json'],
        );

        self::assertSame(0, $result['code']);
        /** @var array{applied: array{create: int, skipped: int, conflict: int}} $json */
        $json = json_decode($result['stdout'], true);
        self::assertSame(32, $json['applied']['create']);
        self::assertSame(2, $json['applied']['skipped']);
        self::assertSame(2, $json['applied']['conflict']);

        $pdo = TestDatabase::connection();
        $enrolments = $pdo->prepare('SELECT count(*) FROM enrolments');
        $enrolments->execute();
        self::assertSame(32, (int) $enrolments->fetchColumn());

        $user15 = $pdo->prepare("SELECT count(*) FROM people WHERE email = 'user15@example.com'");
        $user15->execute();
        self::assertSame(0, (int) $user15->fetchColumn());

        $distinct = $pdo->prepare('SELECT count(DISTINCT person_id) FROM enrolments');
        $distinct->execute();
        $people = $pdo->prepare('SELECT count(*) FROM people');
        $people->execute();
        self::assertSame((int) $distinct->fetchColumn(), (int) $people->fetchColumn());
    }

    public function testApplyingTheSameFileTwiceReportsEveryRowUnchangedAndWritesNothing(): void
    {
        TestDatabase::runCli(['import', '--file', self::samplePath(), '--format=json']);
        $before = TestDatabase::state();

        $result = TestDatabase::runCli(['import', '--file', self::samplePath(), '--format=json']);

        self::assertSame(0, $result['code']);
        /** @var array{applied: array{unchanged: int, create: int, update: int}} $json */
        $json = json_decode($result['stdout'], true);
        self::assertSame(32, $json['applied']['unchanged']);
        self::assertSame(0, $json['applied']['create']);
        self::assertSame(0, $json['applied']['update']);

        $after = TestDatabase::state();
        self::assertSame($before['digest'], $after['digest']);
        self::assertSame(2, $after['runs']);
    }

    public function testOlderFileRowNeverOverwritesANewerStoredEnrolment(): void
    {
        $this->seedBase();
        $before = TestDatabase::state();
        $older = $this->csv([
            'alice@example.com,Alice,Archer,MATH101,teacher,2026-03-02T09:00:00,2026-11-02T17:00:00,'
            . 'active,2026-01-01T08:00:00,',
        ]);

        $result = TestDatabase::runCli(['import', '--file', $older, '--format=json']);

        self::assertSame(0, $result['code']);
        /** @var array{applied: array{skipped: int}} $json */
        $json = json_decode($result['stdout'], true);
        self::assertSame(1, $json['applied']['skipped']);
        self::assertSame($before['digest'], TestDatabase::state()['digest']);
    }

    public function testEqualTimestampWithDifferentDataUpdatesTheEnrolment(): void
    {
        $this->seedBase();
        $same = $this->csv([
            'bob@example.com,Bob,Baker,MATH101,assistant,2026-03-02T09:00:00,2026-11-02T17:00:00,'
            . 'active,2026-02-10T08:00:00,',
        ]);

        $result = TestDatabase::runCli(['import', '--file', $same, '--format=json']);
        self::assertSame(0, $result['code']);

        $statement = TestDatabase::connection()->prepare(
            'SELECT e.role FROM enrolments e JOIN people p ON p.id = e.person_id'
            . " WHERE p.email = 'bob@example.com' AND e.course_code = 'MATH101'"
        );
        $statement->execute();
        self::assertSame('assistant', $statement->fetchColumn());
    }

    public function testNewerRowUpdatesOnlyTheChangedEnrolmentAndMovesOnlyItsUpdatedAt(): void
    {
        $this->seedBase();
        $aliceBefore = $this->enrolmentUpdatedAt('alice@example.com', 'MATH101');
        $bobBefore = $this->enrolmentUpdatedAt('bob@example.com', 'MATH101');
        $physicsBefore = $this->enrolmentUpdatedAt('alice@example.com', 'PHYS201');

        $newer = $this->csv([
            'alice@example.com,Alice,Archer,MATH101,student,2026-03-02T09:00:00,2026-11-02T17:00:00,'
            . 'suspended,2026-03-01T08:00:00,',
        ]);
        $result = TestDatabase::runCli(['import', '--file', $newer, '--format=json']);
        self::assertSame(0, $result['code']);

        self::assertNotSame($aliceBefore, $this->enrolmentUpdatedAt('alice@example.com', 'MATH101'));
        self::assertSame($bobBefore, $this->enrolmentUpdatedAt('bob@example.com', 'MATH101'));
        self::assertSame($physicsBefore, $this->enrolmentUpdatedAt('alice@example.com', 'PHYS201'));
    }

    public function testPersonNameIsNotOverwrittenByAnOlderSourceRow(): void
    {
        $this->seedBase();
        $older = $this->csv([
            'alice@example.com,Alicia,Archer,CHEM301,student,2026-03-02T09:00:00,2026-11-02T17:00:00,'
            . 'active,2026-01-15T08:00:00,',
        ]);
        $result = TestDatabase::runCli(['import', '--file', $older, '--format=json']);
        self::assertSame(0, $result['code']);

        $pdo = TestDatabase::connection();
        $course = $pdo->prepare("SELECT count(*) FROM enrolments WHERE course_code = 'CHEM301'");
        $course->execute();
        self::assertSame(1, (int) $course->fetchColumn());

        $name = $pdo->prepare("SELECT first_name FROM people WHERE email = 'alice@example.com'");
        $name->execute();
        self::assertSame('Alice', $name->fetchColumn());
    }

    public function testPersonNameIsOverwrittenByANewerSourceRow(): void
    {
        $this->seedBase();
        $newer = $this->csv([
            'alice@example.com,Alicia,Archer,CHEM301,student,2026-03-02T09:00:00,2026-11-02T17:00:00,'
            . 'active,2026-04-01T08:00:00,',
        ]);
        $result = TestDatabase::runCli(['import', '--file', $newer, '--format=json']);
        self::assertSame(0, $result['code']);

        $name = TestDatabase::connection()->prepare(
            "SELECT first_name FROM people WHERE email = 'alice@example.com'"
        );
        $name->execute();
        self::assertSame('Alicia', $name->fetchColumn());
    }

    public function testEnrolmentsAbsentFromTheFileAreLeftAlone(): void
    {
        $this->seedBase();
        $onlyBob = $this->csv([
            'bob@example.com,Bob,Baker,MATH101,teacher,2026-03-02T09:00:00,2026-11-02T17:00:00,'
            . 'active,2026-02-10T08:00:00,',
        ]);
        $result = TestDatabase::runCli(['import', '--file', $onlyBob, '--format=json']);
        self::assertSame(0, $result['code']);

        $count = TestDatabase::connection()->prepare('SELECT count(*) FROM enrolments');
        $count->execute();
        self::assertSame(3, (int) $count->fetchColumn());
    }

    public function testANotesOnlyDifferenceIsUnchangedAndNotesIsNeverPersisted(): void
    {
        $this->seedBase();
        $notes = $this->csv([
            'alice@example.com,Alice,Archer,MATH101,student,2026-03-02T09:00:00,2026-11-02T17:00:00,'
            . 'active,2026-02-10T08:00:00,Transfer',
        ]);
        $result = TestDatabase::runCli(['import', '--file', $notes, '--format=json']);
        self::assertSame(0, $result['code']);

        /** @var array{applied: array{unchanged: int}} $json */
        $json = json_decode($result['stdout'], true);
        self::assertSame(1, $json['applied']['unchanged']);

        $columns = TestDatabase::connection()->prepare(
            "SELECT count(*) FROM information_schema.columns"
            . " WHERE table_schema = 'public' AND table_name IN ('people', 'enrolments')"
            . " AND column_name = 'notes'"
        );
        $columns->execute();
        self::assertSame(0, (int) $columns->fetchColumn());
    }

    public function testHostileCellTextIsStoredAsDataAndTheTablesStayIntact(): void
    {
        $hostileName = "O'Hara'); DROP TABLE people;--";
        $hostileEmail = "x'); DROP TABLE people;--@example.com";
        $path = $this->csv([
            "mallory@example.com,Mallory,{$hostileName},SEC101,student,2026-03-02T09:00:00,"
            . '2026-11-02T17:00:00,active,2026-02-10T08:00:00,',
            "{$hostileEmail},Eve,Evil,SEC101,student,2026-03-02T09:00:00,2026-11-02T17:00:00,"
            . 'active,2026-02-10T08:00:00,',
        ]);

        $result = TestDatabase::runCli(['import', '--file', $path, '--format=json']);
        self::assertSame(0, $result['code']);

        $pdo = TestDatabase::connection();
        $name = $pdo->prepare("SELECT last_name FROM people WHERE email = 'mallory@example.com'");
        $name->execute();
        self::assertSame($hostileName, $name->fetchColumn());

        $exists = $pdo->prepare('SELECT to_regclass(?)');
        $exists->execute(['public.people']);
        self::assertNotNull($exists->fetchColumn());

        /** @var array{applied: array{skipped: int}} $json */
        $json = json_decode($result['stdout'], true);
        self::assertSame(1, $json['applied']['skipped']);
    }

    public function testADatabaseErrorInALaterBatchRollsBackEveryBatch(): void
    {
        $rows = [];
        for ($i = 1; $i <= 2500; $i++) {
            $rows[] = "user{$i}@example.com,First{$i},Last{$i},BULK101,student,2026-03-02T09:00:00,"
                . '2026-11-02T17:00:00,active,2026-02-10T08:00:00,';
        }
        $rows[] = 'boom@example.com,Boom,Row,BOOM,student,2026-03-02T09:00:00,'
            . '2026-11-02T17:00:00,active,2026-02-10T08:00:00,';
        $path = $this->csv($rows);

        TestDatabase::connection()
            ->prepare("ALTER TABLE enrolments ADD CONSTRAINT boom CHECK (course_code <> 'BOOM')")
            ->execute();

        $result = TestDatabase::runCli(['import', '--file', $path, '--format=json']);

        self::assertSame(1, $result['code']);
        self::assertStringContainsString('rolled back', $result['stderr']);
        self::assertStringNotContainsString('PDOException', $result['stderr']);
        self::assertStringNotContainsString('violates', $result['stderr']);

        $state = TestDatabase::state();
        self::assertSame(0, $state['people']);
        self::assertSame(0, $state['enrolments']);

        $failed = TestDatabase::connection()->prepare(
            "SELECT count(*) FROM import_runs WHERE status = 'failed'"
        );
        $failed->execute();
        self::assertSame(1, (int) $failed->fetchColumn());
    }

    public function testApplyRecordsOneCompletedRunWithTheFileSha256(): void
    {
        TestDatabase::runCli(['import', '--file', self::samplePath(), '--format=json']);

        $pdo = TestDatabase::connection();
        $row = $pdo->prepare(
            'SELECT status, channel, file_sha256, counts FROM import_runs'
        );
        $row->execute();
        /** @var array{status: string, channel: string, file_sha256: string, counts: string} $data */
        $data = $row->fetch();

        self::assertSame('completed', $data['status']);
        self::assertSame('cli', $data['channel']);
        self::assertSame(hash_file('sha256', self::samplePath()), $data['file_sha256']);
        /** @var array{applied: array{create: int}} $counts */
        $counts = json_decode($data['counts'], true);
        self::assertSame(32, $counts['applied']['create']);
    }

    public function testApplyCountsEqualTheDryRunCountsWhenASharedPersonNameChanges(): void
    {
        $this->seedBase();
        $aliceMath = $this->enrolmentUpdatedAt('alice@example.com', 'MATH101');
        $alicePhysics = $this->enrolmentUpdatedAt('alice@example.com', 'PHYS201');

        $rename = $this->csv([
            'alice@example.com,Alicia,Archer,MATH101,student,2026-03-02T09:00:00,2026-11-02T17:00:00,'
            . 'active,2026-02-10T08:00:00,',
            'alice@example.com,Alicia,Archer,PHYS201,student,2026-03-02T09:00:00,2026-11-02T17:00:00,'
            . 'active,2026-02-10T08:00:00,',
        ]);

        $dryRun = TestDatabase::runCli(['import', '--file', $rename, '--dry-run', '--format=json']);
        self::assertSame(0, $dryRun['code']);
        self::assertSame(2, substr_count($dryRun['stdout'], '"action":"update"'));

        $apply = TestDatabase::runCli(['import', '--file', $rename, '--format=json']);
        self::assertSame(0, $apply['code']);
        /** @var array{applied: array{update: int}} $json */
        $json = json_decode($apply['stdout'], true);
        self::assertSame(2, $json['applied']['update']);

        $name = TestDatabase::connection()->prepare(
            "SELECT first_name FROM people WHERE email = 'alice@example.com'"
        );
        $name->execute();
        self::assertSame('Alicia', $name->fetchColumn());

        self::assertSame($aliceMath, $this->enrolmentUpdatedAt('alice@example.com', 'MATH101'));
        self::assertSame($alicePhysics, $this->enrolmentUpdatedAt('alice@example.com', 'PHYS201'));
    }
}
