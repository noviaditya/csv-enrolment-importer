<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Cli\JsonFormatter;
use EnrolmentSync\Domain\Action;
use EnrolmentSync\Domain\ImportSummary;
use EnrolmentSync\Domain\NormalisedRow;
use EnrolmentSync\Domain\Problem;
use EnrolmentSync\Domain\Reason;
use EnrolmentSync\Domain\Role;
use EnrolmentSync\Domain\RowResult;
use EnrolmentSync\Domain\Status;
use PHPUnit\Framework\TestCase;

final class JsonFormatterTest extends TestCase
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

    public function testEmptyImportProducesEmptyRowsArray(): void
    {
        $stream = self::memory();
        $formatter = new JsonFormatter($stream);
        $formatter->finish(new ImportSummary());

        rewind($stream);
        self::assertSame('{"rows":[]}' . "\n", stream_get_contents($stream));
    }

    public function testSingleRowMatchesTheDocumentedShapeExactly(): void
    {
        $stream = self::memory();
        $formatter = new JsonFormatter($stream);
        $summary = new ImportSummary();
        $result = RowResult::forRow(self::row(1), Action::Create, Reason::Ok);
        $formatter->accept($result);
        $summary->add($result);
        $formatter->finish($summary);

        rewind($stream);
        self::assertSame('{"rows":[{"line":1,"action":"create","reason":"ok"}]}' . "\n", stream_get_contents($stream));
    }

    public function testRowObjectHasExactlyLineActionReasonInThatOrder(): void
    {
        $stream = self::memory();
        $formatter = new JsonFormatter($stream);
        $summary = new ImportSummary();
        $result = RowResult::forRow(self::row(3), Action::Unchanged, Reason::Ok);
        $formatter->accept($result);
        $summary->add($result);
        $formatter->finish($summary);

        rewind($stream);
        $decoded = json_decode((string) stream_get_contents($stream), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertIsArray($decoded['rows']);
        $element = $decoded['rows'][0];
        self::assertIsArray($element);
        self::assertSame(['line', 'action', 'reason'], array_keys($element));
    }

    public function testReasonIsThePrimaryProblemWhenSeveralFail(): void
    {
        $stream = self::memory();
        $formatter = new JsonFormatter($stream);
        $summary = new ImportSummary();
        $result = new RowResult(
            7,
            Action::Skip,
            Reason::InvalidEmail,
            [
                new Problem(Reason::InvalidEmail, 'email', 'bad'),
                new Problem(Reason::InvalidValue, 'role', 'bad'),
                new Problem(Reason::BadDate, 'starts_at', 'bad'),
            ],
            'bad',
            'CS101',
            'boss',
            [],
            null,
        );
        $formatter->accept($result);
        $summary->add($result);
        $formatter->finish($summary);

        rewind($stream);
        $decoded = json_decode((string) stream_get_contents($stream), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertIsArray($decoded['rows']);
        $element = $decoded['rows'][0];
        self::assertIsArray($element);
        self::assertSame('invalid_email', $element['reason']);
        self::assertArrayNotHasKey('problems', $element);
    }

    public function testRowsAreStreamedBeforeFinish(): void
    {
        $stream = self::memory();
        $formatter = new JsonFormatter($stream);
        $formatter->accept(RowResult::forRow(self::row(1), Action::Create, Reason::Ok));

        rewind($stream);
        self::assertSame('{"rows":[{"line":1,"action":"create","reason":"ok"}', stream_get_contents($stream));
    }
}
