<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Csv;

use EnrolmentSync\Csv\CsvCellEscaper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Formula-cell neutralisation (SEC-03, D-25): a cell starting with =, +, -, @,
 * tab or carriage return is prefixed with a single quote; everything else is
 * unchanged. Stored data is never altered.
 */
final class CsvCellEscaperTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function triggerCells(): array
    {
        return [
            'equals' => ['=cmd'],
            'plus' => ['+1'],
            'minus' => ['-2'],
            'at' => ['@x'],
            'tab' => ["\tz"],
            'carriage return' => ["\rz"],
        ];
    }

    #[DataProvider('triggerCells')]
    public function testTriggerCellIsPrefixedWithSingleQuote(string $cell): void
    {
        self::assertSame("'" . $cell, CsvCellEscaper::escape($cell));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function safeCells(): array
    {
        return [
            'ordinary' => ['ok'],
            'contains dash' => ['a-b'],
            'email' => ['user@example.com'],
            'empty' => [''],
            'leading space then eq' => [' =cmd'],
        ];
    }

    #[DataProvider('safeCells')]
    public function testSafeCellIsUnchanged(string $cell): void
    {
        self::assertSame($cell, CsvCellEscaper::escape($cell));
    }

    public function testAlreadyQuotedCellIsLeftAlone(): void
    {
        self::assertSame("'=a", CsvCellEscaper::escape("'=a"));
    }
}
