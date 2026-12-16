<?php

declare(strict_types=1);

namespace EnrolmentSync\Persistence;

use EnrolmentSync\Domain\Role;
use EnrolmentSync\Domain\Status;

final readonly class StoredEnrolment
{
    public function __construct(
        public string $email,
        public string $courseCode,
        public string $firstName,
        public string $lastName,
        public \DateTimeImmutable $nameSourceUpdatedAt,
        public Role $role,
        public Status $status,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        public \DateTimeImmutable $sourceUpdatedAt,
    ) {
    }

    public static function key(string $email, string $courseCode): string
    {
        return $email . "\0" . $courseCode;
    }
}
