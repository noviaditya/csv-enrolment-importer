<?php

declare(strict_types=1);

namespace EnrolmentSync\Csv;

/**
 * A file-level problem (missing, unreadable, malformed, bad header). The message
 * is safe to print: it names the problem, never driver or parser internals.
 */
final class FileError extends \RuntimeException
{
    public static function because(string $message): self
    {
        return new self($message);
    }
}
