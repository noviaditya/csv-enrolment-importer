<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Csv\CsvReader;
use EnrolmentSync\Csv\FileError;
use PHPUnit\Framework\TestCase;

final class CsvReaderTest extends TestCase
{
    private const HEADER = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';
    private const ROW = 'a@example.com,Ann,Lee,CS101,student,2026-03-11T09:00,2026-11-11T17:00,active,2026-02-11T08:00';

    /** @var list<string> */
    private array $tmp = [];

    protected function tearDown(): void
    {
        foreach ($this->tmp as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    private function tempFile(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'csv');
        self::assertIsString($path);
        file_put_contents($path, $contents);
        $this->tmp[] = $path;

        return $path;
    }

    /**
     * @return list<\EnrolmentSync\Csv\CsvRow>
     */
    private function read(string $path): array
    {
        $reader = new CsvReader($path);

        return iterator_to_array($reader->rows(), false);
    }

    public function testUtf8BomIsStripped(): void
    {
        $rows = $this->read($this->tempFile("\xEF\xBB\xBF" . self::HEADER . "\n" . self::ROW . "\n"));

        self::assertSame('a@example.com', $rows[0]->cells['email']);
    }

    public function testCrlfAndLfGiveTheSameRows(): void
    {
        $lf = $this->read($this->tempFile(self::HEADER . "\n" . self::ROW . "\n"));
        $crlf = $this->read($this->tempFile(self::HEADER . "\r\n" . self::ROW . "\r\n"));

        self::assertSame($lf[0]->cells, $crlf[0]->cells);
    }

    public function testSemicolonDelimiterIsSniffedFromTheHeader(): void
    {
        $header = str_replace(',', ';', self::HEADER);
        $row = str_replace(',', ';', self::ROW);
        $rows = $this->read($this->tempFile($header . "\n" . $row . "\n"));

        self::assertSame('a@example.com', $rows[0]->cells['email']);
    }

    public function testTabDelimiterIsSniffedFromTheHeader(): void
    {
        $header = str_replace(',', "\t", self::HEADER);
        $row = str_replace(',', "\t", self::ROW);
        $rows = $this->read($this->tempFile($header . "\n" . $row . "\n"));

        self::assertSame('CS101', $rows[0]->cells['course_code']);
    }

    public function testQuotedCommaStaysInsideOneCell(): void
    {
        $row = 'a@example.com,"Ann,Lee",Lee,CS101,student,2026-03-11T09:00,2026-11-11T17:00,active,2026-02-11T08:00';
        $rows = $this->read($this->tempFile(self::HEADER . "\n" . $row . "\n"));

        self::assertSame('Ann,Lee', $rows[0]->cells['first_name']);
    }

    public function testQuotedNewlineIsOneRecordAndOneLineNumber(): void
    {
        $row = 'a@example.com,"Ann' . "\n"
            . 'Lee",Lee,CS101,student,2026-03-11T09:00,2026-11-11T17:00,active,2026-02-11T08:00';
        $rows = $this->read($this->tempFile(self::HEADER . "\n" . $row . "\n"));

        self::assertCount(1, $rows);
        self::assertSame(1, $rows[0]->line);
    }

    public function testBlankLineConsumesALineNumberAndEmitsNoRow(): void
    {
        $contents = self::HEADER . "\n" . self::ROW . "\n\n" . self::ROW . "\n";
        $rows = $this->read($this->tempFile($contents));

        self::assertCount(2, $rows);
        self::assertSame(1, $rows[0]->line);
        self::assertSame(3, $rows[1]->line);
    }

    public function testShortRowLeavesAbsentCellsOut(): void
    {
        $rows = $this->read($this->tempFile(self::HEADER . "\n" . 'a@example.com,Ann' . "\n"));

        self::assertArrayHasKey('email', $rows[0]->cells);
        self::assertArrayNotHasKey('source_updated_at', $rows[0]->cells);
    }

    public function testLongRowExtraCellsAreIgnored(): void
    {
        $rows = $this->read($this->tempFile(self::HEADER . "\n" . self::ROW . ',extra,more' . "\n"));

        self::assertSame('a@example.com', $rows[0]->cells['email']);
    }

    public function testHeaderMatchIsCaseInsensitiveTrimmedAndOrderIndependent(): void
    {
        $header = "Status,EMAIL, First_Name ,last_name,Course_Code,role,STARTS_AT,ends_at,source_updated_at,colour";
        $row = "active,a@example.com,Ann,Lee,CS101,student,2026-03-11T09:00,2026-11-11T17:00,2026-02-11T08:00,red";
        $rows = $this->read($this->tempFile($header . "\n" . $row . "\n"));

        self::assertSame('a@example.com', $rows[0]->cells['email']);
        self::assertSame('active', $rows[0]->cells['status']);
    }

    public function testExtraColumnsAreIgnored(): void
    {
        $rows = $this->read($this->tempFile(self::HEADER . ",extra\n" . self::ROW . ",ignored\n"));

        self::assertArrayNotHasKey('extra', $rows[0]->cells);
    }

    public function testMissingRequiredHeaderIsAFileErrorNamingTheColumn(): void
    {
        $header = 'email,first_name,last_name,course_code,starts_at,ends_at,status,source_updated_at';

        $this->expectException(FileError::class);
        $this->expectExceptionMessage('role');

        $this->read($this->tempFile($header . "\n"));
    }

    public function testUnterminatedQuoteIsAFileErrorCitingTheRecord(): void
    {
        $this->expectException(FileError::class);
        $this->expectExceptionMessage('unterminated');

        $this->read($this->tempFile(self::HEADER . "\n" . 'a@example.com,"Ann,Lee' . "\n"));
    }

    public function testRunawayRecordOverTheCapIsAFileError(): void
    {
        $big = 'a@example.com,"' . str_repeat('x', 2 * 1024 * 1024);

        $this->expectException(FileError::class);

        $this->read($this->tempFile(self::HEADER . "\n" . $big . "\n"));
    }

    public function testWindows1252IsTranscodedWithOneWarning(): void
    {
        $path = $this->tempFile(self::HEADER . "\n"
            . "a@example.com,Jos\xE9,Lee,CS101,student,2026-03-11T09:00,2026-11-11T17:00,active,2026-02-11T08:00\n");
        $reader = new CsvReader($path);
        $rows = iterator_to_array($reader->rows(), false);

        self::assertSame("Jos\xC3\xA9", $rows[0]->cells['first_name']);
        self::assertCount(1, $reader->warnings());
    }

    public function testByteUndefinedInWindows1252IsAFileError(): void
    {
        $path = $this->tempFile(self::HEADER . "\n"
            . "a@example.com,Ann\x81,Lee,CS101,student,2026-03-11T09:00,2026-11-11T17:00,active,2026-02-11T08:00\n");

        $this->expectException(FileError::class);

        $this->read($path);
    }

    public function testNulByteIsAFileError(): void
    {
        $path = $this->tempFile(self::HEADER . "\n"
            . "a@example.com,Ann\x00x,Lee,CS101,student,2026-03-11T09:00,2026-11-11T17:00,active,2026-02-11T08:00\n");

        $this->expectException(FileError::class);

        $this->read($path);
    }

    public function testMissingFileAndDirectoryAreFileErrors(): void
    {
        foreach (['/tmp/does-not-exist-' . uniqid('', true) . '.csv', sys_get_temp_dir()] as $path) {
            try {
                $this->read($path);
                self::fail('Expected a FileError for ' . $path);
            } catch (FileError) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testLargeFileIsStreamedWithFlatMemory(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'csv');
        self::assertIsString($path);
        $handle = fopen($path, 'wb');
        self::assertIsResource($handle);
        fwrite($handle, self::HEADER . "\n");
        for ($i = 0; $i < 20000; $i++) {
            fwrite($handle, sprintf(
                "user%d@example.com,Ann,Lee,CS101,student,2026-03-11T09:00,2026-11-11T17:00,active,2026-02-11T08:00\n",
                $i,
            ));
        }
        fclose($handle);
        $this->tmp[] = $path;

        $before = memory_get_usage();
        $count = 0;
        foreach ((new CsvReader($path))->rows() as $row) {
            $count += $row->line > 0 ? 1 : 0;
        }
        $growth = memory_get_usage() - $before;

        self::assertSame(20000, $count);
        self::assertLessThan(10 * 1024 * 1024, $growth);
    }
}
