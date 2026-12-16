<?php

declare(strict_types=1);

namespace EnrolmentSync\Persistence;

/**
 * The database cannot be reached or a statement failed. The message is a fixed
 * string; the driver message is only ever chained as the previous exception.
 */
final class DatabaseUnavailable extends \RuntimeException
{
    public static function because(\Throwable $previous): self
    {
        return new self('Database unavailable', 0, $previous);
    }
}
