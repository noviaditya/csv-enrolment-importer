<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final class ImportInProgress extends \RuntimeException
{
    public static function because(): self
    {
        return new self('An import is already running (import_in_progress)');
    }
}
