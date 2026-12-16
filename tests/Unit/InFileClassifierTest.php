<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Domain\Action;
use EnrolmentSync\Domain\NormalisedRow;
use EnrolmentSync\Domain\Reason;
use EnrolmentSync\Domain\Role;
use EnrolmentSync\Domain\Status;
use EnrolmentSync\Import\FileAnalysis;
use EnrolmentSync\Import\InFileClassifier;
use PHPUnit\Framework\TestCase;

final class InFileClassifierTest extends TestCase
{
    private function row(int $line, string $email, string $course, Role $role, string $ts): NormalisedRow
    {
        return new NormalisedRow(
            $line,
            $email,
            'Ann',
            'Lee',
            $course,
            $role,
            Status::Active,
            new \DateTimeImmutable('2026-01-01T00:00:00Z'),
            new \DateTimeImmutable('2026-12-01T00:00:00Z'),
            new \DateTimeImmutable($ts),
        );
    }

    public function testConflictAppliesToEveryRowOfTheGroup(): void
    {
        $analysis = new FileAnalysis();
        $first = $this->row(1, 'b@example.com', 'CS101', Role::Student, '2026-02-01T00:00:00Z');
        $second = $this->row(2, 'b@example.com', 'CS101', Role::Teacher, '2026-02-01T00:00:00Z');
        $analysis->record($first);
        $analysis->record($second);
        $classifier = new InFileClassifier($analysis);

        $r1 = $classifier->decide($first);
        $r2 = $classifier->decide($second);

        self::assertNotNull($r1);
        self::assertNotNull($r2);
        self::assertSame(Action::Conflict, $r1->action);
        self::assertSame(Reason::RoleConflictInFile, $r1->reason);
        self::assertSame(Action::Conflict, $r2->action);
    }

    public function testFirstOrOnlyRowGoesToTheDatabaseStage(): void
    {
        $analysis = new FileAnalysis();
        $only = $this->row(1, 'a@example.com', 'CS101', Role::Student, '2026-02-01T00:00:00Z');
        $analysis->record($only);

        self::assertNull((new InFileClassifier($analysis))->decide($only));
    }

    public function testFirstOccurrenceWinsEvenWhenALaterRowIsNewer(): void
    {
        $analysis = new FileAnalysis();
        $first = $this->row(1, 'a@example.com', 'CS101', Role::Student, '2026-02-01T00:00:00Z');
        $later = $this->row(2, 'a@example.com', 'CS101', Role::Student, '2026-03-01T00:00:00Z');
        $analysis->record($first);
        $analysis->record($later);

        $result = (new InFileClassifier($analysis))->decide($later);

        self::assertNotNull($result);
        self::assertSame(Action::Skip, $result->action);
        self::assertSame(Reason::DuplicateInFile, $result->reason);
    }

    public function testOlderLaterRowIsStaleSource(): void
    {
        $analysis = new FileAnalysis();
        $first = $this->row(1, 'a@example.com', 'CS101', Role::Student, '2026-03-01T00:00:00Z');
        $older = $this->row(2, 'a@example.com', 'CS101', Role::Student, '2026-01-01T00:00:00Z');
        $analysis->record($first);
        $analysis->record($older);

        $result = (new InFileClassifier($analysis))->decide($older);

        self::assertNotNull($result);
        self::assertSame(Reason::StaleSource, $result->reason);
    }

    public function testConflictTakesPrecedenceOverDuplicate(): void
    {
        $analysis = new FileAnalysis();
        $first = $this->row(1, 'a@example.com', 'CS101', Role::Student, '2026-02-01T00:00:00Z');
        $second = $this->row(2, 'a@example.com', 'CS101', Role::Student, '2026-01-01T00:00:00Z');
        $third = $this->row(3, 'a@example.com', 'CS101', Role::Teacher, '2026-01-01T00:00:00Z');
        $analysis->record($first);
        $analysis->record($second);
        $analysis->record($third);

        $result = (new InFileClassifier($analysis))->decide($second);

        self::assertNotNull($result);
        self::assertSame(Reason::RoleConflictInFile, $result->reason);
    }

    public function testDifferentCourseIsAnIndependentKey(): void
    {
        $analysis = new FileAnalysis();
        $a = $this->row(1, 'a@example.com', 'CS101', Role::Student, '2026-02-01T00:00:00Z');
        $b = $this->row(2, 'a@example.com', 'CS102', Role::Teacher, '2026-02-01T00:00:00Z');
        $analysis->record($a);
        $analysis->record($b);

        self::assertNull((new InFileClassifier($analysis))->decide($b));
    }
}
