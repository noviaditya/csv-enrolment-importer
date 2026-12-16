<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * Parsed and clamped query parameters for GET /api/previews/{id}/rows (API-02).
 * An unknown `action` or `reason` value is not an error: it simply matches no rows.
 */
final readonly class RowsQuery
{
    public const DEFAULT_PER_PAGE = 50;
    public const MAX_PER_PAGE = 200;

    public function __construct(
        public ?string $action,
        public ?string $reason,
        public ?string $q,
        public int $page,
        public int $perPage,
    ) {
    }

    /**
     * @param array<array-key, mixed> $query
     */
    public static function fromQueryParams(array $query): self
    {
        $action = self::text($query['action'] ?? null);
        $reason = self::text($query['reason'] ?? null);
        $q = self::text($query['q'] ?? null);

        $page = self::int($query['page'] ?? null, 1, 'page');
        $perPage = self::int($query['per_page'] ?? null, self::DEFAULT_PER_PAGE, 'per_page');
        if ($page < 1) {
            $page = 1;
        }
        if ($perPage < 1) {
            $perPage = 1;
        }
        if ($perPage > self::MAX_PER_PAGE) {
            $perPage = self::MAX_PER_PAGE;
        }

        return new self($action, $reason, $q, $page, $perPage);
    }

    private static function text(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    private static function int(mixed $value, int $default, string $name): int
    {
        if ($value === null || $value === '') {
            return $default;
        }
        if (is_string($value) && preg_match('/^-?[0-9]+$/', $value) === 1) {
            return (int) $value;
        }
        if (is_int($value)) {
            return $value;
        }

        throw new InvalidQueryParameter(sprintf('%s must be an integer', $name));
    }
}
