<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * Caller-supplied apply settings. `expectedCounts` is keyed by action (create,
 * update, unchanged, skip, conflict) and equals the preview summary's by_action;
 * Phase 4 (API apply) and Phase 6 (MCP apply) pass it through unchanged. Null means
 * there is no preview to compare with.
 */
final readonly class ApplyOptions
{
    /**
     * @param array<string, int>|null $expectedCounts
     */
    public function __construct(
        public string $channel,
        public ?string $fileName = null,
        public ?array $expectedCounts = null,
    ) {
    }
}
