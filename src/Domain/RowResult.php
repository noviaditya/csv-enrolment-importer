<?php

declare(strict_types=1);

namespace EnrolmentSync\Domain;

use EnrolmentSync\Validate\ValidationResult;

final readonly class RowResult
{
    /**
     * @param list<Problem> $problems
     * @param array<string, array{from: string, to: string}> $changes
     */
    public function __construct(
        public int $line,
        public Action $action,
        public Reason $reason,
        public array $problems,
        public ?string $email,
        public ?string $courseCode,
        public ?string $role,
        public array $changes,
        public ?NormalisedRow $row,
    ) {
    }

    /**
     * @param array<string, array{from: string, to: string}> $changes
     * @param list<Problem> $problems
     */
    public static function forRow(
        NormalisedRow $row,
        Action $action,
        Reason $reason,
        array $changes = [],
        array $problems = [],
    ): self {
        return new self(
            $row->line,
            $action,
            $reason,
            $problems,
            $row->email,
            $row->courseCode,
            $row->role->value,
            $changes,
            $row,
        );
    }

    public static function rejected(ValidationResult $result): self
    {
        return new self(
            $result->line,
            Action::Skip,
            $result->primaryReason(),
            $result->problems,
            $result->email,
            $result->courseCode,
            $result->role,
            [],
            null,
        );
    }
}
