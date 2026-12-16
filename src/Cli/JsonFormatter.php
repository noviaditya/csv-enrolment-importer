<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use EnrolmentSync\Domain\ImportSummary;
use EnrolmentSync\Domain\RowResult;
use EnrolmentSync\Import\PreviewSink;

/**
 * Streaming JSON output (CLI-01): exactly {"rows":[{"line":N,"action":"...","reason":"..."}]}.
 * Nothing is buffered; the closing part is written by finish().
 */
final class JsonFormatter implements PreviewSink
{
    private bool $opened = false;
    private bool $first = true;

    /**
     * @param resource $stream
     */
    public function __construct(private readonly mixed $stream)
    {
    }

    public function accept(RowResult $row): void
    {
        if (!$this->opened) {
            fwrite($this->stream, '{"rows":[');
            $this->opened = true;
        }
        if (!$this->first) {
            fwrite($this->stream, ',');
        }
        $this->first = false;

        $element = json_encode(
            ['line' => $row->line, 'action' => $row->action->value, 'reason' => $row->reason->value],
            JSON_THROW_ON_ERROR,
        );
        fwrite($this->stream, $element);
    }

    public function finish(ImportSummary $summary): void
    {
        if (!$this->opened) {
            fwrite($this->stream, '{"rows":[');
        }
        fwrite($this->stream, "]}\n");
    }
}
