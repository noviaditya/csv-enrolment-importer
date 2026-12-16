<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Import;

use EnrolmentSync\Import\RejectPolicy;
use EnrolmentSync\Import\RejectsCsvWriter;
use PHPUnit\Framework\TestCase;

/**
 * rejects.csv columns, content and escaping (API-04, SEC-03, D-13, D-25).
 */
final class RejectsCsvWriterTest extends TestCase
{
    private const HEADER = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,'
        . 'source_updated_at';

    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        $this->tempFiles = [];
    }

    private function storedCsv(string $body): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'rejects');
        $this->tempFiles[] = $path;
        file_put_contents($path, self::HEADER . "\n" . $body);

        return $path;
    }

    /**
     * @param iterable<array{line: int, reason: string, problems: list<array<string, mixed>>}> $rejects
     */
    private function writeToMemory(string $path, iterable $rejects): string
    {
        $stream = fopen('php://memory', 'wb');
        self::assertIsResource($stream);
        (new RejectsCsvWriter())->write($path, $rejects, $stream);
        rewind($stream);
        $output = (string) stream_get_contents($stream);
        fclose($stream);

        return $output;
    }

    public function testHeaderIsOriginalColumnsFollowedByThreeRejectColumns(): void
    {
        $path = $this->storedCsv("a@example.com,A,B,CS101,student,2026-01-01T09:00:00,"
            . "2026-02-01T09:00:00,active,2026-01-01T08:00:00\n");

        $output = $this->writeToMemory($path, [
            ['line' => 1, 'reason' => 'invalid_email', 'problems' => [['message' => 'bad']]],
        ]);

        $header = strtok($output, "\n");
        self::assertSame(
            self::HEADER . ',reject_line,reject_reason,reject_messages',
            $header,
        );
    }

    public function testOnlyNamedLinesAreEmittedAndFormulaCellsAreEscaped(): void
    {
        $body = "ok@example.com,Ok,Person,CS101,student,2026-01-01T09:00:00,2026-02-01T09:00:00,"
            . "active,2026-01-01T08:00:00\n"
            . "=cmd,+,@x,-y,student,2026-01-01T09:00:00,2026-02-01T09:00:00,active,2026-01-01T08:00:00\n"
            . "skip@example.com,Skip,Me,CS101,student,2026-01-01T09:00:00,2026-02-01T09:00:00,"
            . "active,2026-01-01T08:00:00\n";
        $path = $this->storedCsv($body);

        $output = $this->writeToMemory($path, [
            ['line' => 2, 'reason' => 'invalid_email', 'problems' => [['message' => '=evil']]],
        ]);

        $lines = array_values(array_filter(explode("\n", $output), static fn (string $l): bool => $l !== ''));
        self::assertCount(2, $lines, 'header plus one reject row');
        self::assertStringContainsString("'=cmd", $lines[1]);
        self::assertStringContainsString("'+", $lines[1]);
        self::assertStringContainsString("'@x", $lines[1]);
        self::assertStringContainsString("'-y", $lines[1]);
        self::assertStringContainsString("'=evil", $lines[1]);
        self::assertStringNotContainsString("skip@example.com", $output);
    }

    public function testMessagesJoinsProblemsAndFallsBackToReason(): void
    {
        self::assertSame(
            'first; second',
            RejectPolicy::messages([['message' => 'first'], ['message' => 'second']], 'invalid_value'),
        );
        self::assertSame('invalid_value', RejectPolicy::messages([], 'invalid_value'));
    }

    public function testPolicyTreatsSkipAndConflictAsRejectsAndExcludesDuplicatesAndStale(): void
    {
        self::assertTrue(RejectPolicy::isReject('skip', 'invalid_email'));
        self::assertTrue(RejectPolicy::isReject('conflict', 'role_conflict_in_file'));
        self::assertFalse(RejectPolicy::isReject('skip', 'duplicate_in_file'));
        self::assertFalse(RejectPolicy::isReject('skip', 'stale_source'));
        self::assertFalse(RejectPolicy::isReject('create', 'ok'));
    }
}
