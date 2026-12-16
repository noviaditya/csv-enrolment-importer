<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

final class ArgumentParser
{
    public const USAGE = <<<'TXT'
        Usage: php bin/sync import --file <csv> [--dry-run] [--format=json|text]

        Options:
          --file <csv>          Path to the CSV file to import
          --dry-run             Classify and report without writing anything (optional;
                                without it the file is applied)
          --format=json|text    Output format (default: text)

        Exit codes:
          0   completed (even when rows are rejected)
          1   unexpected error
          2   invalid arguments
          3   file-level error
          4   database unavailable
          75  an import is already running
        TXT;

    public const GENERAL_USAGE = <<<'TXT'
        Usage: php bin/sync <command>

        Commands:
          create-schema   Create or update the database schema
          import          Classify and apply (or dry-run) a CSV file
        TXT;

    /**
     * @param list<string> $args
     */
    public function parse(array $args): ImportOptions
    {
        $file = null;
        $dryRun = false;
        $format = 'text';
        $seen = [];

        $count = count($args);
        for ($i = 0; $i < $count; $i++) {
            $arg = $args[$i];
            if ($arg === '--dry-run') {
                $this->once($seen, 'dry-run');
                $dryRun = true;
            } elseif (str_starts_with($arg, '--file=')) {
                $this->once($seen, 'file');
                $file = substr($arg, 7);
                if ($file === '') {
                    throw new UsageError('--file requires a path');
                }
            } elseif ($arg === '--file') {
                $this->once($seen, 'file');
                $value = $args[$i + 1] ?? null;
                if ($value === null || $value === '' || str_starts_with($value, '--')) {
                    throw new UsageError('--file requires a path');
                }
                $file = $value;
                $i++;
            } elseif (str_starts_with($arg, '--format=')) {
                $this->once($seen, 'format');
                $format = substr($arg, 9);
            } elseif ($arg === '--format') {
                $this->once($seen, 'format');
                $value = $args[$i + 1] ?? null;
                if ($value === null || $value === '') {
                    throw new UsageError('--format requires a value');
                }
                $format = $value;
                $i++;
            } elseif (str_starts_with($arg, '-')) {
                throw new UsageError(sprintf('Unknown option: %s', $arg));
            } else {
                throw new UsageError(sprintf('Unexpected argument: %s', $arg));
            }
        }

        if ($file === null) {
            throw new UsageError('--file is required');
        }
        if ($format !== 'json' && $format !== 'text') {
            throw new UsageError(sprintf('Invalid --format: %s (expected json or text)', $format));
        }

        return new ImportOptions($file, $dryRun, $format);
    }

    /**
     * @param array<string, bool> $seen
     */
    private function once(array &$seen, string $flag): void
    {
        if (isset($seen[$flag])) {
            throw new UsageError(sprintf('Option --%s was given more than once', $flag));
        }
        $seen[$flag] = true;
    }
}
