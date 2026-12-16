<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * Pure comparison of expected versus actual action counts (APP-05, D-21).
 * `$expected` is keyed by the preview summary's by_action names (create, update,
 * unchanged, skip, conflict); `$actual` is the apply counts keyed create, update,
 * unchanged, skipped, conflict. Null means there is no preview to compare with.
 */
final class Drift
{
    /**
     * @param array<string, int>|null $expected
     * @param array<string, int> $actual
     */
    public static function between(?array $expected, array $actual): bool
    {
        if ($expected === null) {
            return false;
        }

        $pairs = [
            'create' => 'create',
            'update' => 'update',
            'unchanged' => 'unchanged',
            'skip' => 'skipped',
            'conflict' => 'conflict',
        ];

        foreach ($pairs as $expectedKey => $actualKey) {
            $expectedCount = (int) ($expected[$expectedKey] ?? 0);
            $actualCount = (int) ($actual[$actualKey] ?? 0);
            if ($expectedCount !== $actualCount) {
                return true;
            }
        }

        return false;
    }
}
