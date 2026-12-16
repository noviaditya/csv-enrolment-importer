<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Domain\NormalisedRow;
use EnrolmentSync\Domain\Role;
use EnrolmentSync\Domain\Status;
use EnrolmentSync\Import\FileAnalysis;
use PHPUnit\Framework\TestCase;

final class FileAnalysisTest extends TestCase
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

    public function testFirstOccurrenceWinsWithSameRole(): void
    {
        $analysis = new FileAnalysis();
        $first = $this->row(3, 'a@example.com', 'CS101', Role::Student, '2026-02-01T00:00:00Z');
        $analysis->record($first);
        $analysis->record($this->row(9, 'a@example.com', 'CS101', Role::Student, '2026-01-01T00:00:00Z'));

        self::assertSame(3, $analysis->firstLine($first));
        self::assertFalse($analysis->isConflict($first));
        self::assertSame(Role::Student, $analysis->firstRole($first));
    }

    public function testDifferentRoleSetsTheConflictFlag(): void
    {
        $analysis = new FileAnalysis();
        $first = $this->row(3, 'a@example.com', 'CS101', Role::Student, '2026-02-01T00:00:00Z');
        $analysis->record($first);
        $analysis->record($this->row(11, 'a@example.com', 'CS101', Role::Teacher, '2026-02-01T00:00:00Z'));

        self::assertTrue($analysis->isConflict($first));
        self::assertSame(3, $analysis->firstLine($first));
    }

    public function testDifferentCourseOrPersonIsIndependent(): void
    {
        $analysis = new FileAnalysis();
        $a = $this->row(1, 'a@example.com', 'CS101', Role::Student, '2026-02-01T00:00:00Z');
        $b = $this->row(2, 'a@example.com', 'CS102', Role::Teacher, '2026-02-01T00:00:00Z');
        $c = $this->row(3, 'b@example.com', 'CS101', Role::Teacher, '2026-02-01T00:00:00Z');
        $analysis->record($a);
        $analysis->record($b);
        $analysis->record($c);

        self::assertSame(3, $analysis->count());
        self::assertFalse($analysis->isConflict($a));
    }

    public function testExtremeTimestampsRoundTrip(): void
    {
        foreach (['2100-01-01T00:00:00Z', '1960-01-01T00:00:00Z'] as $ts) {
            $analysis = new FileAnalysis();
            $row = $this->row(1, 'a@example.com', 'CS101', Role::Student, $ts);
            $analysis->record($row);
            self::assertSame((new \DateTimeImmutable($ts))->getTimestamp(), $analysis->firstSourceTimestamp($row));
        }
    }

    public function testTwoHundredThousandKeysStayUnder45Mb(): void
    {
        $analysis = new FileAnalysis();
        $before = memory_get_usage();
        for ($i = 1; $i <= 200000; $i++) {
            $analysis->record($this->row($i, "u$i@example.com", 'CS101', Role::Student, '2026-02-01T00:00:00Z'));
        }
        $used = memory_get_usage() - $before;

        self::assertSame(200000, $analysis->count());
        self::assertLessThan(45 * 1024 * 1024, $used);
    }
}
