<?php

declare(strict_types=1);

namespace EnrolmentSync\Csv;

final readonly class CsvRow
{
    /**
     * @param array<string, string> $cells keyed by canonical lower-case header name;
     *                                      absent keys mean the record was shorter than the header
     */
    public function __construct(
        public int $line,
        public array $cells,
    ) {
    }
}
