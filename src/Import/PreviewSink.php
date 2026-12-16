<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Domain\ImportSummary;
use EnrolmentSync\Domain\RowResult;

interface PreviewSink
{
    public function accept(RowResult $row): void;

    public function finish(ImportSummary $summary): void;
}
