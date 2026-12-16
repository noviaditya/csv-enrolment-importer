<?php

declare(strict_types=1);

namespace EnrolmentSync\Domain;

final readonly class NormalisedRow
{
    public function __construct(
        public int $line,
        public string $email,
        public string $firstName,
        public string $lastName,
        public string $courseCode,
        public Role $role,
        public Status $status,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        public \DateTimeImmutable $sourceUpdatedAt,
    ) {
    }
}
