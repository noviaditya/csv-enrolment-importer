<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * An apply failed and was rolled back. Carries only fixed text plus a safe detail
 * such as `database error (SQLSTATE 23514)`; the PDOException message is never
 * stored or forwarded (OBS-01, T-3-03).
 */
final class ApplyFailed extends \RuntimeException
{
    public const MESSAGE = 'Import failed and was rolled back. No changes were written.';

    private function __construct(
        private readonly string $detail,
    ) {
        parent::__construct(self::MESSAGE);
    }

    public static function becauseSqlState(string $sqlState): self
    {
        return new self(sprintf('database error (SQLSTATE %s)', $sqlState));
    }

    public static function becauseIntegrityCheck(): self
    {
        return new self('integrity check (staged rows not all written)');
    }

    public function detail(): string
    {
        return $this->detail;
    }
}
