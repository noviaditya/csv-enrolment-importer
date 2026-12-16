<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use EnrolmentSync\Config\Config;
use EnrolmentSync\Config\ConfigError;
use EnrolmentSync\Csv\FileError;
use EnrolmentSync\Import\ApplyFailed;
use EnrolmentSync\Import\ImportInProgress;
use EnrolmentSync\Persistence\DatabaseUnavailable;
use EnrolmentSync\Persistence\Db;
use EnrolmentSync\Persistence\Migrator;

/**
 * Hand-rolled CLI dispatcher. One private method maps every throwable to an exit
 * code and a safe stderr message (CLI-03).
 */
final class Application
{
    public function __construct(
        private readonly Config $config,
        private readonly string $projectRoot,
    ) {
    }

    /**
     * @param list<string> $argv
     */
    public function run(array $argv): int
    {
        $command = $argv[1] ?? null;

        if ($command === null) {
            fwrite(STDERR, ArgumentParser::GENERAL_USAGE . "\n");

            return 2;
        }

        try {
            return match ($command) {
                'create-schema' => $this->createSchema(),
                'import' => (new ImportCommand($this->config))->run(array_slice($argv, 2)),
                default => throw new UsageError(sprintf('Unknown command: %s', $command)),
            };
        } catch (\Throwable $e) {
            return $this->mapThrowable($e);
        }
    }

    private function createSchema(): int
    {
        $migrator = new Migrator(new Db($this->config), $this->projectRoot . '/migrations');

        return (new CreateSchemaCommand($migrator))->run();
    }

    private function mapThrowable(\Throwable $e): int
    {
        if ($e instanceof UsageError) {
            fwrite(STDERR, $e->getMessage() . "\n" . ArgumentParser::USAGE . "\n");

            return 2;
        }
        if ($e instanceof FileError) {
            fwrite(STDERR, $e->getMessage() . "\n");

            return 3;
        }
        if ($e instanceof DatabaseUnavailable) {
            fwrite(STDERR, "Database unavailable.\n");

            return 4;
        }
        if ($e instanceof ImportInProgress) {
            fwrite(STDERR, "An import is already running (import_in_progress). Nothing was written.\n");

            return 75;
        }
        if ($e instanceof ApplyFailed) {
            fwrite(STDERR, $e->getMessage() . ' ' . $e->detail() . "\n");

            return 1;
        }
        if ($e instanceof ConfigError) {
            fwrite(STDERR, $e->getMessage() . "\n");

            return 1;
        }

        fwrite(STDERR, "Unexpected error.\n");

        return 1;
    }
}
