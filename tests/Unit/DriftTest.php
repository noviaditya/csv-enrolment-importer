<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Import\Drift;
use PHPUnit\Framework\TestCase;

final class DriftTest extends TestCase
{
    /**
     * @return array{create: int, update: int, unchanged: int, skipped: int, conflict: int}
     */
    private static function actual(
        int $create = 0,
        int $update = 0,
        int $unchanged = 0,
        int $skipped = 0,
        int $conflict = 0,
    ): array {
        return [
            'create' => $create,
            'update' => $update,
            'unchanged' => $unchanged,
            'skipped' => $skipped,
            'conflict' => $conflict,
        ];
    }

    /**
     * @return array<string, int>
     */
    private static function expected(
        int $create = 0,
        int $update = 0,
        int $unchanged = 0,
        int $skip = 0,
        int $conflict = 0,
    ): array {
        return [
            'create' => $create,
            'update' => $update,
            'unchanged' => $unchanged,
            'skip' => $skip,
            'conflict' => $conflict,
        ];
    }

    public function testNoExpectedCountsGivesFalse(): void
    {
        self::assertFalse(Drift::between(null, self::actual(create: 32, skipped: 2, conflict: 2)));
    }

    public function testIdenticalCountsGiveFalse(): void
    {
        $expected = self::expected(create: 32, skip: 2, conflict: 2);
        $actual = self::actual(create: 32, skipped: 2, conflict: 2);

        self::assertFalse(Drift::between($expected, $actual));
    }

    public function testOneDifferingCountGivesTrue(): void
    {
        $expected = self::expected(create: 31, skip: 2, conflict: 2);
        $actual = self::actual(create: 32, skipped: 2, conflict: 2);

        self::assertTrue(Drift::between($expected, $actual));
    }

    public function testSkipInExpectedMatchesSkippedInActual(): void
    {
        $expected = self::expected(skip: 5);
        $actual = self::actual(skipped: 5);

        self::assertFalse(Drift::between($expected, $actual));
    }

    public function testMissingExpectedKeyCountsAsZero(): void
    {
        self::assertFalse(Drift::between([], self::actual()));
        self::assertTrue(Drift::between([], self::actual(create: 1)));
    }
}
