<?php

declare(strict_types=1);

namespace EnrolmentSync\Validate;

use EnrolmentSync\Domain\NormalisedRow;
use EnrolmentSync\Domain\Problem;
use EnrolmentSync\Domain\Reason;

final readonly class ValidationResult
{
    /**
     * @param list<Problem> $problems
     */
    public function __construct(
        public int $line,
        public ?NormalisedRow $row,
        public array $problems,
        public ?string $email,
        public ?string $courseCode,
        public ?string $role,
    ) {
    }

    public function isValid(): bool
    {
        return $this->problems === [];
    }

    public function primaryReason(): Reason
    {
        foreach (Reason::validationOrder() as $reason) {
            foreach ($this->problems as $problem) {
                if ($problem->reason === $reason) {
                    return $reason;
                }
            }
        }

        return $this->problems[0]->reason ?? Reason::Ok;
    }
}
