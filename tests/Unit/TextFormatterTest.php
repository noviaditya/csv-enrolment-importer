<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Cli\TextFormatter;
use EnrolmentSync\Domain\Action;
use EnrolmentSync\Domain\ImportSummary;
use EnrolmentSync\Domain\NormalisedRow;
use EnrolmentSync\Domain\Problem;
use EnrolmentSync\Domain\Reason;
use EnrolmentSync\Domain\Role;
use EnrolmentSync\Domain\RowResult;
use EnrolmentSync\Domain\Status;
use PHPUnit\Framework\TestCase;

final class TextFormatterTest extends TestCase
{
    /**
     * @return resource
     */
    private static function memory()
    {
        $stream = fopen('php://memory', 'r+');
        self::assertIsResource($stream);

        return $stream;
    }

    private static function row(int $line): NormalisedRow
    {
        $instant = new \DateTimeImmutable('2026-03-10T20:00:00Z');

        return new NormalisedRow(
            $line,
            'a@example.com',
            'Ann',
            'Lee',
            'CS101',
            Role::Student,
            Status::Active,
            $instant,
            $instant,
            $instant,
        );
    }

    public function testCreateRowWritesOneLine(): void
    {
        $stream = self::memory();
        $formatter = new TextFormatter($stream);
        $summary = new ImportSummary();
        $result = RowResult::forRow(self::row(1), Action::Create, Reason::Ok);
        $formatter->accept($result);
        $summary->add($result);
        $formatter->finish($summary);

        rewind($stream);
        $output = (string) stream_get_contents($stream);
        self::assertStringContainsString("line 1: create ok\n", $output);
    }

    public function testEveryProblemIsListedPrimaryFirst(): void
    {
        $stream = self::memory();
        $formatter = new TextFormatter($stream);
        $result = new RowResult(
            7,
            Action::Skip,
            Reason::InvalidEmail,
            [
                new Problem(Reason::InvalidEmail, 'email', 'bad email'),
                new Problem(Reason::InvalidValue, 'role', 'bad role'),
                new Problem(Reason::BadDate, 'starts_at', 'bad date'),
            ],
            'bad',
            'CS101',
            'boss',
            [],
            null,
        );
        $formatter->accept($result);
        $formatter->finish(new ImportSummary());

        rewind($stream);
        $output = (string) stream_get_contents($stream);
        self::assertStringContainsString("line 7: skip invalid_email\n", $output);
        self::assertStringContainsString("    - invalid_email (email): bad email\n", $output);
        self::assertStringContainsString("    - invalid_value (role): bad role\n", $output);
        self::assertStringContainsString("    - bad_date (starts_at): bad date\n", $output);
        self::assertLessThan(
            strpos($output, 'invalid_value (role)'),
            strpos($output, 'invalid_email (email)'),
        );
    }

    public function testSummaryListsEveryActionIncludingZeros(): void
    {
        $stream = self::memory();
        $formatter = new TextFormatter($stream);
        $summary = new ImportSummary();
        $formatter->finish($summary);

        rewind($stream);
        $output = (string) stream_get_contents($stream);
        self::assertStringContainsString("Summary\n", $output);
        self::assertStringContainsString("total: 0\n", $output);
        foreach (Action::cases() as $action) {
            self::assertStringContainsString(sprintf("action %s: 0\n", $action->value), $output);
        }
    }

    public function testControlCharactersInMessagesAreNeutralised(): void
    {
        $stream = self::memory();
        $formatter = new TextFormatter($stream);
        $result = new RowResult(
            2,
            Action::Skip,
            Reason::InvalidEmail,
            [new Problem(Reason::InvalidEmail, 'email', "bad\ninjected")],
            null,
            null,
            null,
            [],
            null,
        );
        $formatter->accept($result);
        $formatter->finish(new ImportSummary());

        rewind($stream);
        $output = (string) stream_get_contents($stream);
        self::assertStringNotContainsString("bad\ninjected", $output);
        self::assertStringContainsString('bad injected', $output);
    }

    public function testRowsAreWrittenBeforeFinish(): void
    {
        $stream = self::memory();
        $formatter = new TextFormatter($stream);
        $formatter->accept(RowResult::forRow(self::row(1), Action::Create, Reason::Ok));

        rewind($stream);
        $output = (string) stream_get_contents($stream);
        self::assertStringContainsString('line 1: create ok', $output);
        self::assertStringNotContainsString('Summary', $output);
    }
}
