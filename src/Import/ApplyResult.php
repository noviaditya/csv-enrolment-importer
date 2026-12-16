<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * Outcome of an apply: the import_runs id, the per-action counts (keys create,
 * update, unchanged, skipped, conflict), drift and duration. The shape equals
 * the API-03 body.
 */
final readonly class ApplyResult
{
    /**
     * @param array{create: int, update: int, unchanged: int, skipped: int, conflict: int} $applied
     */
    public function __construct(
        public string $runId,
        public array $applied,
        public bool $drift,
        public int $durationMs,
    ) {
    }
}
