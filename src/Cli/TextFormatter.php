<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use EnrolmentSync\Domain\Action;
use EnrolmentSync\Domain\ImportSummary;
use EnrolmentSync\Domain\RowResult;
use EnrolmentSync\Import\PreviewSink;

/**
 * Streaming text output (CLI-02): one header line per row, one indented line per
 * problem (primary first), then a summary. Control characters are neutralised.
 */
final class TextFormatter implements PreviewSink
{
    /**
     * @param resource $stream
     */
    public function __construct(private readonly mixed $stream)
    {
    }

    public function accept(RowResult $row): void
    {
        fwrite($this->stream, sprintf(
            "line %d: %s %s\n",
            $row->line,
            $row->action->value,
            $row->reason->value,
        ));

        foreach ($row->problems as $problem) {
            fwrite($this->stream, sprintf(
                "    - %s (%s): %s\n",
                $problem->reason->value,
                self::clean($problem->field),
                self::clean($problem->message),
            ));
        }
    }

    public function finish(ImportSummary $summary): void
    {
        $actionCounts = $summary->byAction();
        $lines = ["", 'Summary', 'total: ' . $summary->total()];

        foreach (Action::cases() as $action) {
            $lines[] = sprintf('action %s: %d', $action->value, $actionCounts[$action->value] ?? 0);
        }
        foreach ($summary->byReason() as $reason => $count) {
            if ($count > 0) {
                $lines[] = sprintf('reason %s: %d', $reason, $count);
            }
        }
        foreach ($summary->warnings() as $warning) {
            $lines[] = 'warning: ' . self::clean($warning);
        }

        fwrite($this->stream, implode("\n", $lines) . "\n");
    }

    private static function clean(string $text): string
    {
        $cleaned = preg_replace('/[\x00-\x1F\x7F]/', ' ', $text);

        return is_string($cleaned) ? $cleaned : '';
    }
}
