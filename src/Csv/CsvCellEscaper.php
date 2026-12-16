<?php

declare(strict_types=1);

namespace EnrolmentSync\Csv;

/**
 * Single place that neutralises spreadsheet formula cells on CSV output
 * (SEC-03, D-25). Only the FIRST character matters; stored data is never altered.
 */
final class CsvCellEscaper
{
    /** @var list<string> */
    private const TRIGGERS = ['=', '+', '-', '@', "\t", "\r"];

    public static function escape(string $cell): string
    {
        if ($cell === '') {
            return $cell;
        }
        if (in_array($cell[0], self::TRIGGERS, true)) {
            return "'" . $cell;
        }

        return $cell;
    }
}
