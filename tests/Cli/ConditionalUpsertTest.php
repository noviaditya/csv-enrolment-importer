<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Cli;

use EnrolmentSync\Domain\NormalisedRow;
use EnrolmentSync\Domain\Role;
use EnrolmentSync\Domain\Status;
use EnrolmentSync\Persistence\ApplyRepository;
use EnrolmentSync\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

/**
 * Direct tests of the ON CONFLICT ... WHERE guard (APP-04, T-5 second line of
 * defence). No ImportService, no lock, no classifier: the guard is the only
 * protection.
 */
final class ConditionalUpsertTest extends TestCase
{
    protected function setUp(): void
    {
        TestDatabase::reset();
    }

    private static function instant(string $date): \DateTimeImmutable
    {
        return new \DateTimeImmutable($date . 'T00:00:00Z');
    }

    private function row(
        string $email,
        string $course,
        string $role,
        string $status,
        string $source,
        string $first = 'Ann',
        string $last = 'Lee',
        int $line = 1,
    ): NormalisedRow {
        return new NormalisedRow(
            $line,
            $email,
            $first,
            $last,
            $course,
            Role::from($role),
            Status::from($status),
            self::instant('2026-03-01'),
            self::instant('2026-11-01'),
            self::instant($source),
        );
    }

    /**
     * @param list<NormalisedRow> $rows
     * @param list<bool> $expects
     * @return array{people: int, enrolments: int}
     */
    private function applyRows(array $rows, array $expects = []): array
    {
        $db = TestDatabase::db();
        $pdo = $db->connection();
        $repository = new ApplyRepository($db);

        $pdo->beginTransaction();
        $repository->beginStage();
        foreach ($rows as $index => $row) {
            $repository->stage($row->line, $row, $expects[$index] ?? true);
        }
        $repository->finishStaging();
        $written = $repository->applyStaged();
        $pdo->commit();

        return $written;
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

    private function storedRole(string $email, string $course): string
    {
        $statement = TestDatabase::connection()->prepare(
            'SELECT e.role FROM enrolments e JOIN people p ON p.id = e.person_id'
            . ' WHERE p.email = ? AND e.course_code = ?'
        );
        $statement->execute([$email, $course]);

        return (string) $statement->fetchColumn();
    }

    private function storedPersonName(string $email): string
    {
        $statement = TestDatabase::connection()->prepare(
            'SELECT first_name FROM people WHERE email = ?'
        );
        $statement->execute([$email]);

        return (string) $statement->fetchColumn();
    }

    private function seedOne(): void
    {
        $person = TestDatabase::seedPerson(
            'a@example.com',
            'Ann',
            'Lee',
            '2026-02-01 00:00:00+00',
        );
        TestDatabase::seedEnrolment(
            $person,
            'CS101',
            'student',
            'active',
            '2026-03-01 00:00:00+00',
            '2026-11-01 00:00:00+00',
            '2026-02-01 00:00:00+00',
        );
    }

    public function testAnOlderSourceRowCannotReplaceANewerStoredEnrolment(): void
    {
        $this->seedOne();
        $before = $this->enrolmentUpdatedAt('a@example.com', 'CS101');

        $written = $this->applyRows(
            [$this->row('a@example.com', 'CS101', 'teacher', 'suspended', '2026-01-01')],
        );

        self::assertSame(0, $written['enrolments']);
        self::assertSame('student', $this->storedRole('a@example.com', 'CS101'));
        self::assertSame($before, $this->enrolmentUpdatedAt('a@example.com', 'CS101'));
    }

    public function testAnIdenticalRowIsNotRewrittenSoUpdatedAtDoesNotMove(): void
    {
        $this->seedOne();
        $before = $this->enrolmentUpdatedAt('a@example.com', 'CS101');

        $written = $this->applyRows(
            [$this->row('a@example.com', 'CS101', 'student', 'active', '2026-02-01')],
        );

        self::assertSame(0, $written['enrolments']);
        self::assertSame($before, $this->enrolmentUpdatedAt('a@example.com', 'CS101'));
    }

    public function testANewerDifferentRowReplacesTheStoredEnrolmentAndMovesUpdatedAt(): void
    {
        $this->seedOne();
        $before = $this->enrolmentUpdatedAt('a@example.com', 'CS101');

        $written = $this->applyRows(
            [$this->row('a@example.com', 'CS101', 'teacher', 'active', '2026-05-01')],
        );

        self::assertSame(1, $written['enrolments']);
        self::assertSame('teacher', $this->storedRole('a@example.com', 'CS101'));
        self::assertNotSame($before, $this->enrolmentUpdatedAt('a@example.com', 'CS101'));
    }

    public function testAnEqualTimestampWithDifferentDataReplacesTheStoredEnrolment(): void
    {
        $this->seedOne();

        $written = $this->applyRows(
            [$this->row('a@example.com', 'CS101', 'student', 'suspended', '2026-02-01')],
        );

        self::assertSame(1, $written['enrolments']);
        $statement = TestDatabase::connection()->prepare(
            'SELECT e.status FROM enrolments e JOIN people p ON p.id = e.person_id'
            . " WHERE p.email = 'a@example.com' AND e.course_code = 'CS101'"
        );
        $statement->execute();
        self::assertSame('suspended', $statement->fetchColumn());
    }

    public function testANewerStoredPersonNameIsNotLoweredByAnOlderStagedName(): void
    {
        $person = TestDatabase::seedPerson('a@example.com', 'Ann', 'Lee', '2026-06-01 00:00:00+00');
        TestDatabase::seedEnrolment(
            $person,
            'CS101',
            'student',
            'active',
            '2026-03-01 00:00:00+00',
            '2026-11-01 00:00:00+00',
            '2026-02-01 00:00:00+00',
        );

        $this->applyRows([
            $this->row('a@example.com', 'CS101', 'teacher', 'active', '2026-02-01', 'OldName'),
        ]);

        self::assertSame('Ann', $this->storedPersonName('a@example.com'));
        self::assertSame('teacher', $this->storedRole('a@example.com', 'CS101'));
    }

    public function testOnePersonStagedTwiceInAWindowTakesTheNameOfTheGreatestSourceTimestamp(): void
    {
        $written = $this->applyRows([
            $this->row('a@example.com', 'CS101', 'student', 'active', '2026-02-01', 'Older', 'Lee', 1),
            $this->row('a@example.com', 'CS102', 'teacher', 'active', '2026-05-01', 'Newer', 'Lee', 2),
        ]);

        self::assertSame(1, $written['people']);
        self::assertSame(2, $written['enrolments']);
        self::assertSame('Newer', $this->storedPersonName('a@example.com'));
    }

    public function testANameOnlyChangeWritesThePersonButNoEnrolmentAndExpectsNoEnrolmentWrite(): void
    {
        $this->seedOne();
        $before = $this->enrolmentUpdatedAt('a@example.com', 'CS101');
        $db = TestDatabase::db();
        $pdo = $db->connection();
        $repository = new ApplyRepository($db);

        $pdo->beginTransaction();
        $repository->beginStage();
        $repository->stage(
            1,
            $this->row('a@example.com', 'CS101', 'student', 'active', '2026-02-01', 'Alicia'),
            false,
        );
        $repository->finishStaging();
        $expected = $repository->expectedEnrolmentWrites();
        $written = $repository->applyStaged();
        $pdo->commit();

        self::assertSame(1, $written['people']);
        self::assertSame(0, $written['enrolments']);
        self::assertSame(0, $expected);
        self::assertSame($before, $this->enrolmentUpdatedAt('a@example.com', 'CS101'));
        self::assertSame('Alicia', $this->storedPersonName('a@example.com'));
    }
}
