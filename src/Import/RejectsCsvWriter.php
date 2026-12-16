<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Csv\CsvCellEscaper;
use EnrolmentSync\Csv\CsvReader;

/**
 * Streams a rejects.csv (API-04): the original header columns followed by
 * reject_line, reject_reason and reject_messages, one row per reject, by
 * re-reading the stored file and merging in lockstep with the reject iterable
 * (a two-pointer merge on line number). Every output cell is escaped against
 * formula injection; memory stays flat.
 */
final class RejectsCsvWriter
{
    /**
     * @param iterable<array{line: int, reason: string, problems: list<array<string, mixed>>}> $rejects
     * @param resource $out
     */
    public function write(string $storedPath, iterable $rejects, $out): void
    {
        $archive = (new CsvReader($storedPath))->rawArchive();
        $headers = $archive['headers'];
        $width = count($headers);

        $this->writeRow($out, array_merge($headers, ['reject_line', 'reject_reason', 'reject_messages']));

        $iterator = $this->toIterator($rejects);
        $iterator->rewind();
        if (!$iterator->valid()) {
            return;
        }
        /** @var array{line: int, reason: string, problems: list<array<string, mixed>>} $current */
        $current = $iterator->current();

        foreach ($archive['records'] as $record) {
            if ($record['line'] < $current['line']) {
                continue;
            }
            while ($iterator->valid() && $current['line'] < $record['line']) {
                $iterator->next();
                if ($iterator->valid()) {
                    /** @var array{line: int, reason: string, problems: list<array<string, mixed>>} $current */
                    $current = $iterator->current();
                }
            }
            if (!$iterator->valid()) {
                break;
            }
            if ($record['line'] === $current['line']) {
                $cells = array_slice($record['cells'], 0, $width);
                while (count($cells) < $width) {
                    $cells[] = '';
                }
                $rejectRow = array_merge($cells, [
                    (string) $record['line'],
                    $current['reason'],
                    RejectPolicy::messages($current['problems'], $current['reason']),
                ]);
                $this->writeRow($out, $rejectRow);
                $iterator->next();
                if ($iterator->valid()) {
                    /** @var array{line: int, reason: string, problems: list<array<string, mixed>>} $current */
                    $current = $iterator->current();
                }
            }
        }
    }

    /**
     * @param resource $out
     * @param list<string> $cells
     */
    private function writeRow($out, array $cells): void
    {
        $escaped = array_map(static fn (string $cell): string => CsvCellEscaper::escape($cell), $cells);
        fputcsv($out, $escaped, ',', '"', '');
    }

    /**
     * @param iterable<array{line: int, reason: string, problems: list<array<string, mixed>>}> $rejects
     * @return \Iterator<int, array{line: int, reason: string, problems: list<array<string, mixed>>}>
     */
    private function toIterator(iterable $rejects): \Iterator
    {
        if ($rejects instanceof \Iterator) {
            return $rejects;
        }

        return (static function () use ($rejects): \Generator {
            foreach ($rejects as $value) {
                yield $value;
            }
        })();
    }
}
