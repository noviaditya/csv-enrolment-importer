<?php

declare(strict_types=1);

namespace EnrolmentSync\Persistence;

use EnrolmentSync\Domain\ImportSummary;
use EnrolmentSync\Domain\RowResult;
use EnrolmentSync\Import\PreviewSink;

/**
 * PreviewSink that buffers classified rows and bulk-inserts them into
 * preview_rows in batches of 500, so memory stays flat for 200k rows (API-01).
 */
final class PreviewRowSink implements PreviewSink
{
    private const BATCH = 500;

    /** @var list<array{line: int, action: string, reason: string, problems: list<array<string, mixed>>,
     *   email: ?string, course_code: ?string, role: ?string, changes: ?array<string, mixed>}> */
    private array $buffer = [];

    public function __construct(
        private readonly PreviewStore $store,
        private readonly string $previewId,
    ) {
    }

    public function accept(RowResult $row): void
    {
        $problems = [];
        foreach ($row->problems as $problem) {
            $problems[] = [
                'reason' => $problem->reason->value,
                'field' => $problem->field,
                'message' => $problem->message,
            ];
        }

        $this->buffer[] = [
            'line' => $row->line,
            'action' => $row->action->value,
            'reason' => $row->reason->value,
            'problems' => $problems,
            'email' => $row->email,
            'course_code' => $row->courseCode,
            'role' => $row->role,
            'changes' => $row->changes === [] ? null : $row->changes,
        ];

        if (count($this->buffer) >= self::BATCH) {
            $this->flush();
        }
    }

    public function finish(ImportSummary $summary): void
    {
        $this->flush();
    }

    public function flush(): void
    {
        if ($this->buffer === []) {
            return;
        }
        $this->store->insertRows($this->previewId, $this->buffer);
        $this->buffer = [];
    }
}
