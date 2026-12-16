<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use EnrolmentSync\Config\Config;
use EnrolmentSync\Config\ConfigError;
use EnrolmentSync\Persistence\Db;
use EnrolmentSync\Persistence\DatabaseUnavailable;
use EnrolmentSync\Persistence\Migrator;

/**
 * Hand-rolled CLI dispatcher. Exit codes: 0 ok, 1 unexpected, 2 usage, 4 database unavailable.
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

        if ($command !== 'create-schema') {
            fwrite(
                STDERR,
                "Usage: php bin/sync <command>\n\nCommands:\n  create-schema   Create or update the database schema\n",
            );

            return 2;
        }

        try {
            $migrator = new Migrator(new Db($this->config), $this->projectRoot . '/migrations');

            return (new CreateSchemaCommand($migrator))->run();
        } catch (DatabaseUnavailable) {
            fwrite(STDERR, "Database unavailable.\n");

            return 4;
        } catch (ConfigError $e) {
            fwrite(STDERR, $e->getMessage() . "\n");

            return 1;
        } catch (\Throwable) {
            fwrite(STDERR, "Unexpected error.\n");

            return 1;
        }
    }
}
