<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Csv\CsvRow;
use EnrolmentSync\Domain\Reason;
use EnrolmentSync\Domain\Role;
use EnrolmentSync\Domain\Status;
use EnrolmentSync\Validate\RowValidator;
use PHPUnit\Framework\TestCase;

final class RowValidatorTest extends TestCase
{
    /**
     * @param array<string, string> $overrides
     */
    private function row(array $overrides = []): CsvRow
    {
        $cells = array_merge([
            'email' => 'a@example.com',
            'first_name' => 'Ann',
            'last_name' => 'Lee',
            'course_code' => 'cs101',
            'role' => 'student',
            'starts_at' => '2026-03-11T09:00',
            'ends_at' => '2026-11-11T17:00',
            'status' => 'active',
            'source_updated_at' => '2026-02-11T08:00',
        ], $overrides);

        return new CsvRow(1, $cells);
    }

    public function testValidRowProducesNormalisedRow(): void
    {
        $result = (new RowValidator())->validate($this->row(['email' => 'A@Example.COM', 'role' => ' TEACHER ']));

        self::assertTrue($result->isValid());
        self::assertNotNull($result->row);
        self::assertSame('a@example.com', $result->row->email);
        self::assertSame('CS101', $result->row->courseCode);
        self::assertSame(Role::Teacher, $result->row->role);
        self::assertSame(Status::Active, $result->row->status);
        self::assertSame('2026-03-10 20:00:00', $result->row->startsAt->format('Y-m-d H:i:s'));
    }

    public function testEmptyLastNameIsMissingField(): void
    {
        $result = (new RowValidator())->validate($this->row(['last_name' => '   ']));

        self::assertFalse($result->isValid());
        self::assertSame(Reason::MissingField, $result->primaryReason());
    }

    public function testAllProblemsAreCollected(): void
    {
        $result = (new RowValidator())->validate($this->row([
            'email' => 'bad',
            'role' => 'boss',
            'starts_at' => '2026-02-30T09:00',
        ]));

        self::assertCount(3, $result->problems);
        self::assertSame(Reason::InvalidEmail, $result->primaryReason());
    }

    public function testPrimaryReasonFollowsTheDocumentedOrder(): void
    {
        $badDateAndRole = (new RowValidator())->validate($this->row([
            'role' => 'boss',
            'starts_at' => '2026-02-30T09:00',
        ]));
        self::assertSame(Reason::InvalidValue, $badDateAndRole->primaryReason());

        $missingAndBadEmail = (new RowValidator())->validate($this->row([
            'email' => 'bad',
            'last_name' => '',
        ]));
        self::assertSame(Reason::MissingField, $missingAndBadEmail->primaryReason());
    }

    public function testEndsBeforeStartIsOnlyCheckedWhenBothDatesAreValid(): void
    {
        $result = (new RowValidator())->validate($this->row([
            'starts_at' => '2026-02-30T09:00',
            'ends_at' => '2026-01-01T09:00',
        ]));

        $reasons = array_map(static fn ($p): Reason => $p->reason, $result->problems);
        self::assertNotContains(Reason::EndsBeforeStart, $reasons);
    }

    public function testEndsBeforeStartIsReportedWhenBothDatesAreValid(): void
    {
        $result = (new RowValidator())->validate($this->row([
            'starts_at' => '2026-11-11T17:00',
            'ends_at' => '2026-03-11T09:00',
        ]));

        self::assertSame(Reason::EndsBeforeStart, $result->primaryReason());
    }

    public function testEqualStartAndEndAreAllowed(): void
    {
        $result = (new RowValidator())->validate($this->row([
            'starts_at' => '2026-03-11T09:00',
            'ends_at' => '2026-03-11T09:00',
        ]));

        self::assertTrue($result->isValid());
    }

    public function testGapTimeIsBadDate(): void
    {
        $result = (new RowValidator())->validate($this->row(['starts_at' => '2026-09-27 02:30']));

        self::assertSame(Reason::BadDate, $result->primaryReason());
    }

    public function testNotesColumnIsIgnored(): void
    {
        $result = (new RowValidator())->validate($this->row(['notes' => 'ignore me', 'unknown' => 'x']));

        self::assertTrue($result->isValid());
    }

    public function testAMissingFieldIsNotAlsoReportedAsInvalid(): void
    {
        $result = (new RowValidator())->validate($this->row(['role' => '']));

        $roleProblems = array_filter(
            $result->problems,
            static fn ($p): bool => $p->field === 'role',
        );
        self::assertCount(1, $roleProblems);
        self::assertSame(Reason::MissingField, array_values($roleProblems)[0]->reason);
    }

    public function testEveryProblemHasFieldAndMessage(): void
    {
        $result = (new RowValidator())->validate($this->row(['role' => 'boss']));

        foreach ($result->problems as $problem) {
            self::assertNotSame('', $problem->field);
            self::assertNotSame('', $problem->message);
        }
    }
}
