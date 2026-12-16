<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use EnrolmentSync\Persistence\DatabaseUnavailable;
use EnrolmentSync\Persistence\Db;

final class HealthController
{
    public function __construct(private readonly Db $db)
    {
    }

    /**
     * @param array<string, string> $params
     */
    public function __invoke(array $params): Response
    {
        try {
            $this->db->ping();
        } catch (DatabaseUnavailable) {
            return Response::json(503, ['status' => 'unavailable', 'db' => 'unavailable']);
        }

        return Response::json(200, ['status' => 'ok', 'db' => 'ok']);
    }
}
