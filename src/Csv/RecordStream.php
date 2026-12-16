<?php

declare(strict_types=1);

namespace EnrolmentSync\Csv;

/**
 * Bounded raw-record assembly from an open handle. Strips a leading UTF-8 BOM once,
 * joins physical lines until the quote count is even (so quoted embedded newlines
 * stay one record), and caps a record at 1 MiB so a runaway record cannot exhaust
 * memory (CSV-04, D-09).
 */
final class RecordStream
{
    private const MAX_RECORD_BYTES = 1048576;

    private bool $firstLine = true;
    private int $recordIndex = 0;
    private int $fileLine = 0;

    /**
     * @param resource $handle
     */
    public function __construct(private readonly mixed $handle)
    {
    }

    /**
     * @return array{record: string, index: int, line: int}|null null at end of file
     */
    public function next(): ?array
    {
        $buffer = '';
        $startLine = 0;

        while (true) {
            $line = fgets($this->handle);
            if ($line === false) {
                if ($buffer === '') {
                    return null;
                }

                throw FileError::because(sprintf(
                    'Record %d (file line %d) has an unterminated quote',
                    $this->recordIndex + 1,
                    $startLine,
                ));
            }

            if ($this->firstLine) {
                $this->firstLine = false;
                if (str_starts_with($line, "\xEF\xBB\xBF")) {
                    $line = substr($line, 3);
                }
            }

            if ($buffer === '') {
                $startLine = $this->fileLine + 1;
            }
            $buffer .= $line;
            $this->fileLine++;

            if (strlen($buffer) > self::MAX_RECORD_BYTES) {
                throw FileError::because(sprintf(
                    'Record %d (file line %d) exceeds the 1 MiB limit or has an unterminated quote',
                    $this->recordIndex + 1,
                    $startLine,
                ));
            }

            if (self::quoteCount($buffer) % 2 === 0) {
                $this->recordIndex++;

                return $this->emit($buffer, $startLine);
            }
        }
    }

    /**
     * @return array{record: string, index: int, line: int}
     */
    private function emit(string $buffer, int $startLine): array
    {
        if (str_ends_with($buffer, "\r\n")) {
            $buffer = substr($buffer, 0, -2);
        } elseif (str_ends_with($buffer, "\n")) {
            $buffer = substr($buffer, 0, -1);
        }

        return ['record' => $buffer, 'index' => $this->recordIndex, 'line' => $startLine];
    }

    private static function quoteCount(string $text): int
    {
        return substr_count($text, '"');
    }
}
