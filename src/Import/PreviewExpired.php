<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final class PreviewExpired extends \RuntimeException
{
    public static function because(): self
    {
        return new self('This preview has expired');
    }
}
