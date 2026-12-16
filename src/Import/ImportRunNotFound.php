<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final class ImportRunNotFound extends \RuntimeException
{
    public static function because(): self
    {
        return new self('Import run not found');
    }
}
