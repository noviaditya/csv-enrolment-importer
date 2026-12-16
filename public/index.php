<?php

declare(strict_types=1);

use EnrolmentSync\Config\Config;
use EnrolmentSync\Http\HealthController;
use EnrolmentSync\Http\Response;
use EnrolmentSync\Http\Router;
use EnrolmentSync\Persistence\Db;

require __DIR__ . '/../vendor/autoload.php';

try {
    $db = new Db(Config::fromEnvironment());

    $router = new Router();
    $router->add('GET', '/api/health', new HealthController($db));

    $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    $router->dispatch($_SERVER['REQUEST_METHOD'], is_string($path) ? $path : '/')->send();
} catch (\Throwable $e) {
    error_log($e::class);
    Response::json(500, ['code' => 'internal_error'])->send();
}
