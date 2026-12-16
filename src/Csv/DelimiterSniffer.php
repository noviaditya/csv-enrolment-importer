<?php

declare(strict_types=1);

namespace EnrolmentSync\Csv;

/**
 * Choose the delimiter from the header record: the most frequent of comma,
 * semicolon and tab outside double quotes; ties and zero resolve to comma (CSV-04, D-09).
 */
final class DelimiterSniffer
{
    /** @var list<string> */
    private const CANDIDATES = [',', ';', "\t"];

    public static function sniff(string $headerRecord): string
    {
        $best = self::CANDIDATES[0];
        $bestCount = 0;

        foreach (self::CANDIDATES as $delimiter) {
            $count = self::countOutsideQuotes($headerRecord, $delimiter);
            if ($count > $bestCount) {
                $best = $delimiter;
                $bestCount = $count;
            }
        }

        return $best;
    }

    private static function countOutsideQuotes(string $record, string $delimiter): int
    {
        $inQuotes = false;
        $count = 0;
        $length = strlen($record);

        for ($i = 0; $i < $length; $i++) {
            $char = $record[$i];
            if ($char === '"') {
                $inQuotes = !$inQuotes;
            } elseif (!$inQuotes && $char === $delimiter) {
                $count++;
            }
        }

        return $count;
    }
}
