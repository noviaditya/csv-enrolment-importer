<?php

declare(strict_types=1);

namespace EnrolmentSync\Persistence;

/**
 * Encode a list of strings as a PostgreSQL array literal. Every element is wrapped
 * in double quotes with backslash and double quote escaped, so hostile values are
 * always data (T-3-01).
 */
final class PgArray
{
    /**
     * @param list<string> $values
     */
    public static function literal(array $values): string
    {
        $encoded = array_map(
            static fn (string $value): string => '"'
                . str_replace(['\\', '"'], ['\\\\', '\\"'], $value)
                . '"',
            $values,
        );

        return '{' . implode(',', $encoded) . '}';
    }
}
