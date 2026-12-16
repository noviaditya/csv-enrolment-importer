<?php

declare(strict_types=1);

namespace EnrolmentSync\Persistence;

use EnrolmentSync\Config\Config;

final class Db
{
    private ?\PDO $pdo = null;

    public function __construct(private readonly Config $config)
    {
    }

    public function connection(): \PDO
    {
        if ($this->pdo !== null) {
            return $this->pdo;
        }

        $dsn = sprintf(
            'pgsql:host=%s;port=%d;dbname=%s;connect_timeout=3',
            $this->config->dbHost(),
            $this->config->dbPort(),
            $this->config->dbName(),
        );

        try {
            $this->pdo = new \PDO($dsn, $this->config->dbUser(), $this->config->dbPassword(), [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_EMULATE_PREPARES => false,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            ]);
        } catch (\PDOException $e) {
            throw DatabaseUnavailable::because($e);
        }

        return $this->pdo;
    }

    public function ping(): void
    {
        try {
            $statement = $this->connection()->prepare('SELECT 1');
            $statement->execute();
            $value = $statement->fetchColumn();
        } catch (\PDOException $e) {
            throw DatabaseUnavailable::because($e);
        }

        if ((int) $value !== 1) {
            throw DatabaseUnavailable::because(new \UnexpectedValueException('Unexpected ping result'));
        }
    }
}
