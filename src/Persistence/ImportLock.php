<?php

declare(strict_types=1);

namespace EnrolmentSync\Persistence;

use EnrolmentSync\Import\ImportInProgress;

/**
 * Fail-fast, transaction-scoped advisory lock shared by every apply (D-20).
 * Must be called inside an open transaction because the lock is released
 * automatically on commit or rollback. Never waits.
 */
final class ImportLock
{
    private const KEY = 'enrolment-sync:import';

    public function __construct(private readonly Db $db)
    {
    }

    public function acquire(): void
    {
        try {
            $statement = $this->db->connection()->prepare(
                'SELECT pg_try_advisory_xact_lock(hashtext(?))'
            );
            $statement->execute([self::KEY]);
            $acquired = $statement->fetchColumn();
        } catch (\PDOException $e) {
            throw DatabaseUnavailable::because($e);
        }

        if (filter_var($acquired, FILTER_VALIDATE_BOOLEAN) !== true) {
            throw ImportInProgress::because();
        }
    }
}
