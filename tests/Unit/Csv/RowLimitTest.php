<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Csv;

use EnrolmentSync\Csv\FileError;
use EnrolmentSync\Csv\RowLimit;
use PHPUnit\Framework\TestCase;

/**
 * The 200,000 data-row cap boundary (SEC-02, D-27): blank records are not counted
 * (they match CsvReader::rows() skipping blanks) and a quoted multi-line cell is
 * one row.
 */
final class RowLimitTest extends TestCase
{
    private const HEADER = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,'
        . 'source_updated_at,notes';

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

    private function csv(string $body): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'limit');
        $this->tempFiles[] = $path;
        file_put_contents($path, self::HEADER . "\n" . $body);

        return $path;
    }

    private static function row(int $n): string
    {
        return "u{$n}@example.com,A,B,C1,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,"
            . "2026-02-11T08:00:00,\n";
    }

    public function testExactlyMaxDataRowsPasses(): void
    {
        $body = '';
        for ($i = 1; $i <= 3; $i++) {
            $body .= self::row($i);
        }
        $path = $this->csv($body);

        RowLimit::assertWithin($path, 3);
        $this->addToAssertionCount(1);
    }

    public function testMaxPlusOneThrowsFileErrorNamingTheLimit(): void
    {
        $body = '';
        for ($i = 1; $i <= 4; $i++) {
            $body .= self::row($i);
        }
        $path = $this->csv($body);

        $this->expectException(FileError::class);
        $this->expectExceptionMessage('3');
        RowLimit::assertWithin($path, 3);
    }

    public function testBlankLinesAreNotCounted(): void
    {
        $body = '';
        for ($i = 1; $i <= 3; $i++) {
            $body .= self::row($i);
        }
        $body .= "\n\n\n";
        $path = $this->csv($body);

        RowLimit::assertWithin($path, 3);
        $this->addToAssertionCount(1);
    }

    public function testQuotedMultiLineCellCountsAsOneRow(): void
    {
        $body = "u1@example.com,A,\"B\nB\",C1,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,"
            . "2026-02-11T08:00:00,\n";
        $path = $this->csv($body);

        RowLimit::assertWithin($path, 1);
        $this->addToAssertionCount(1);
    }
}
