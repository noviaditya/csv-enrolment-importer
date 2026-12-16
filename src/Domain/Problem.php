<?php

declare(strict_types=1);

namespace EnrolmentSync\Domain;

final readonly class Problem
{
    public function __construct(
        public Reason $reason,
        public string $field,
        public string $message,
    ) {
    }
}
