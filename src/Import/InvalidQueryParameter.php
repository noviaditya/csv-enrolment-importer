<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final class InvalidQueryParameter extends \InvalidArgumentException
{
    public static function because(string $message): self
    {
        return new self($message);
    }
}
