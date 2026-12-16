<?php

declare(strict_types=1);

// Tracer stub: plan 01-02 moves this behind the Router without changing behaviour.

use EnrolmentSync\Config\Config;
use EnrolmentSync\Persistence\Db;
use EnrolmentSync\Persistence\DatabaseUnavailable;

require __DIR__ . '/../vendor/autoload.php';

/**
 * @param array<string, string> $body
 */
function respond(int $status, array $body): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($body, JSON_THROW_ON_ERROR);
}

try {
    $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

    if ($_SERVER['REQUEST_METHOD'] === 'GET' && $path === '/api/health') {
        try {
            (new Db(Config::fromEnvironment()))->ping();
            respond(200, ['status' => 'ok', 'db' => 'ok']);
        } catch (DatabaseUnavailable) {
            respond(503, ['status' => 'unavailable', 'db' => 'unavailable']);
        }
    } else {
        respond(404, ['status' => 'not_found']);
    }
} catch (\Throwable $e) {
    error_log($e::class);
    respond(500, ['status' => 'error']);
}
