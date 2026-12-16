<?php

declare(strict_types=1);

namespace EnrolmentSync\Persistence;

/**
 * Idempotent, locked, single-transaction migration runner backed by schema_migrations.
 *
 * Sanctioned exception to the "every statement is prepared" rule: PostgreSQL cannot
 * prepare a multi-statement DDL script, so the repository's static migration files are
 * run with PDO::exec (no user input, no parameters). This is the only file in src/
 * allowed to call exec. The lock, bookkeeping SELECT and version INSERT are prepared.
 */
final class Migrator
{
    private const FILE_PATTERN = '/^[0-9]{3}_[a-z]+(_[a-z]+)*\.sql$/';

    public function __construct(
        private readonly Db $db,
        private readonly string $migrationsDir,
    ) {
    }

    /**
     * @return list<string> versions applied by this call (empty when up to date)
     */
    public function migrate(): array
    {
        $files = $this->discover();
        $pdo = $this->db->connection();
        $applied = [];
        $current = 'bootstrap';

        $pdo->beginTransaction();

        try {
            $lock = $pdo->prepare('SELECT pg_advisory_xact_lock(hashtext(?))');
            $lock->execute(['enrolment-sync:migrate']);

            $create = $pdo->prepare(
                'CREATE TABLE IF NOT EXISTS schema_migrations ('
                . 'version text PRIMARY KEY, applied_at timestamptz NOT NULL DEFAULT now())'
            );
            $create->execute();

            $select = $pdo->prepare('SELECT version FROM schema_migrations');
            $select->execute();
            /** @var list<string> $recorded */
            $recorded = $select->fetchAll(\PDO::FETCH_COLUMN);

            $insert = $pdo->prepare('INSERT INTO schema_migrations (version) VALUES (?)');

            foreach ($files as $version => $path) {
                if (in_array($version, $recorded, true)) {
                    continue;
                }

                $current = $version;
                $sql = file_get_contents($path);
                if ($sql === false) {
                    throw new \RuntimeException(sprintf('Migration %s could not be read', $version));
                }

                $pdo->exec($sql);
                $insert->execute([$version]);
                $applied[] = $version;
            }

            $pdo->commit();
        } catch (\PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw new \RuntimeException(
                sprintf('Migration %s failed (SQLSTATE %s)', $current, (string) $e->getCode())
            );
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $e;
        }

        return $applied;
    }

    /**
     * @return array<string, string> version => absolute path, sorted by version
     */
    private function discover(): array
    {
        $paths = glob(rtrim($this->migrationsDir, '/') . '/*.sql');
        if ($paths === false) {
            throw new \RuntimeException('Migrations directory could not be read');
        }

        sort($paths);
        $files = [];

        foreach ($paths as $path) {
            $name = basename($path);
            if (preg_match(self::FILE_PATTERN, $name) !== 1) {
                throw new \RuntimeException(sprintf('Migration file name %s is not allowed', $name));
            }

            $files[substr($name, 0, -4)] = $path;
        }

        return $files;
    }
}
