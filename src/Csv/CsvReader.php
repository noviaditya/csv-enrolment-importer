<?php

declare(strict_types=1);

namespace EnrolmentSync\Csv;

/**
 * Streaming CSV reader (CSV-01): yields one CsvRow per non-blank CSV record, never
 * the whole file. The record stream assembles bounded raw records; the encoding
 * guard transcodes Windows-1252 with a warning; the delimiter is sniffed from the
 * header; header names are matched case-insensitively, trimmed, in any order.
 */
final class CsvReader
{
    /** @var list<string> */
    private const REQUIRED = [
        'email', 'first_name', 'last_name', 'course_code', 'role',
        'starts_at', 'ends_at', 'status', 'source_updated_at',
    ];

    private readonly EncodingGuard $guard;

    public function __construct(private readonly string $path)
    {
        $this->guard = new EncodingGuard();
    }

    /**
     * @return \Generator<int, CsvRow>
     */
    public function rows(): \Generator
    {
        $handle = self::open($this->path);
        $guard = $this->guard;
        $stream = new RecordStream($handle);

        try {
            $header = $stream->next();
            if ($header === null) {
                throw FileError::because('The file is empty (no header record)');
            }

            $headerText = $guard->guard($header['record'], $header['index']);
            $delimiter = DelimiterSniffer::sniff($headerText);
            /** @var array<string, int> $map */
            $map = self::headerMap($headerText, $delimiter);

            while (($record = $stream->next()) !== null) {
                $text = $guard->guard($record['record'], $record['index']);

                if (trim($text) === '') {
                    continue;
                }

                $cells = self::parseRecord($text, $delimiter);
                yield new CsvRow($record['index'] - 1, self::mapCells($map, $cells));
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @return list<string>
     */
    public function warnings(): array
    {
        return $this->guard->warnings();
    }

    /**
     * @return resource
     */
    private static function open(string $path)
    {
        if (!is_file($path) || !is_readable($path)) {
            throw FileError::because(sprintf('File is not a regular readable file: %s', $path));
        }

        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw FileError::because(sprintf('File could not be opened: %s', $path));
        }

        return $handle;
    }

    /**
     * @return array<string, int>
     */
    private static function headerMap(string $headerText, string $delimiter): array
    {
        $names = self::parseRecord($headerText, $delimiter);
        /** @var array<string, int> $map */
        $map = [];

        foreach ($names as $index => $name) {
            $canonical = strtolower(trim($name));
            if ($canonical !== '' && !array_key_exists($canonical, $map)) {
                $map[$canonical] = $index;
            }
        }

        $missing = [];
        foreach (self::REQUIRED as $required) {
            if (!array_key_exists($required, $map)) {
                $missing[] = $required;
            }
        }

        if ($missing !== []) {
            throw FileError::because(
                'Missing required header column(s): ' . implode(', ', $missing)
            );
        }

        /** @var array<string, int> $required */
        $required = array_intersect_key($map, array_flip(self::REQUIRED));

        return $required;
    }

    /**
     * @return list<string>
     */
    private static function parseRecord(string $text, string $delimiter): array
    {
        $cells = str_getcsv($text, $delimiter, '"', '');
        /** @var list<string> $cells */
        return $cells;
    }

    /**
     * @param array<string, int> $map
     * @param list<string> $cells
     * @return array<string, string>
     */
    private static function mapCells(array $map, array $cells): array
    {
        /** @var array<string, string> $mapped */
        $mapped = [];
        foreach ($map as $name => $index) {
            if (array_key_exists($index, $cells)) {
                $mapped[$name] = $cells[$index];
            }
        }

        return $mapped;
    }
}
