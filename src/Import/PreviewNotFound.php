<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final class PreviewNotFound extends \RuntimeException
{
    public static function because(): self
    {
        return new self('Preview not found');
    }
}
