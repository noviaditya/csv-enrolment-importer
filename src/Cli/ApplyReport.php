<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use EnrolmentSync\Import\ApplyResult;

/**
 * Renders an ApplyResult as text or a single JSON object (the same shape API-03
 * returns in Phase 4). Written to stdout only; logs go to stderr.
 */
final class ApplyReport
{
    public static function text(ApplyResult $result): string
    {
        $lines = [
            sprintf('Apply complete: run %s in %d ms', $result->runId, $result->durationMs),
            sprintf('  create:    %d', $result->applied['create']),
            sprintf('  update:    %d', $result->applied['update']),
            sprintf('  unchanged: %d', $result->applied['unchanged']),
            sprintf('  skipped:   %d', $result->applied['skipped']),
            sprintf('  conflict:  %d', $result->applied['conflict']),
            sprintf('  drift:     %s', $result->drift ? 'true' : 'false'),
        ];

        return implode("\n", $lines) . "\n";
    }

    public static function json(ApplyResult $result): string
    {
        $payload = [
            'run_id' => $result->runId,
            'applied' => $result->applied,
            'drift' => $result->drift,
            'duration_ms' => $result->durationMs,
        ];

        return json_encode($payload, JSON_THROW_ON_ERROR) . "\n";
    }
}
