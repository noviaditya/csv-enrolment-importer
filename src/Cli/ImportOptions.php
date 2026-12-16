<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

final readonly class ImportOptions
{
    public function __construct(
        public string $file,
        public bool $dryRun,
        public string $format,
    ) {
    }
}
