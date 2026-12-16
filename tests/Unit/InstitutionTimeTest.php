<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Normalise\InstitutionTime;
use PHPUnit\Framework\TestCase;

final class InstitutionTimeTest extends TestCase
{
    /**
     * @return array<string, array{string, string|null}>
     */
    public static function cases(): array
    {
        return [
            'spring local time' => ['2026-03-11T09:00', '2026-03-10 20:00:00'],
            'space separator with seconds' => ['2026-03-11 09:00:30', '2026-03-10 20:00:30'],
            'gap is rejected' => ['2026-09-27 02:30', null],
            'overlap first occurrence' => ['2026-04-05 02:30', '2026-04-04 13:30:00'],
            'overlap last second' => ['2026-04-05 02:59:59', '2026-04-04 13:59:59'],
            'after overlap is unambiguous' => ['2026-04-05 03:00', '2026-04-04 15:00:00'],
            'date only is rejected' => ['2026-03-11', null],
            'trailing Z is rejected' => ['2026-03-11T09:00Z', null],
            'offset is rejected' => ['2026-03-11T09:00+12:00', null],
            'impossible date is rejected' => ['2026-02-30T09:00', null],
            'hour 24 is rejected' => ['2026-03-11T24:00', null],
            'minute 60 is rejected' => ['2026-03-11T09:60', null],
            'two-digit year is rejected' => ['26-03-11T09:00', null],
            'slash date is rejected' => ['11/03/2026 09:00', null],
            'empty string is rejected' => ['', null],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('cases')]
    public function testConversionMatchesTheRuleTable(string $input, ?string $expected): void
    {
        $result = InstitutionTime::toUtc($input);

        self::assertSame($expected, $result?->format('Y-m-d H:i:s'));
    }

    public function testGapTimeIsRejected(): void
    {
        self::assertNull(InstitutionTime::toUtc('2026-09-27 02:30'));
    }

    public function testAmbiguousTimeResolvesToTheFirstOccurrence(): void
    {
        $result = InstitutionTime::toUtc('2026-04-05 02:30');

        self::assertNotNull($result);
        self::assertSame('2026-04-04 13:30:00', $result->format('Y-m-d H:i:s'));
    }

    public function testWhitespaceAroundAValidValueIsTolerated(): void
    {
        self::assertNotNull(InstitutionTime::toUtc('  2026-03-11T09:00  '));
    }

    public function testOffsetsAndZAreRejected(): void
    {
        self::assertNull(InstitutionTime::toUtc('2026-03-11T09:00Z'));
        self::assertNull(InstitutionTime::toUtc('2026-03-11T09:00+12:00'));
    }

    public function testWinterTimeIsStandardOffset(): void
    {
        $result = InstitutionTime::toUtc('2026-06-01T09:00');

        self::assertNotNull($result);
        self::assertSame('2026-05-31 21:00:00', $result->format('Y-m-d H:i:s'));
    }
}
