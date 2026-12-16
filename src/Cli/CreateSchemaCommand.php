<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use EnrolmentSync\Persistence\Migrator;

final class CreateSchemaCommand
{
    public function __construct(private readonly Migrator $migrator)
    {
    }

    public function run(): int
    {
        $applied = $this->migrator->migrate();

        if ($applied === []) {
            fwrite(STDOUT, "Schema is up to date.\n");

            return 0;
        }

        foreach ($applied as $version) {
            fwrite(STDOUT, sprintf("Applied %s\n", $version));
        }

        return 0;
    }
}
