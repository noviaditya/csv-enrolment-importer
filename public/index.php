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

    $uri = $_SERVER['REQUEST_URI'] ?? '/';
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $path = is_string($uri) ? parse_url($uri, PHP_URL_PATH) : null;
    $router->dispatch(is_string($method) ? $method : 'GET', is_string($path) ? $path : '/')->send();
} catch (\Throwable $e) {
    error_log($e::class);
    Response::json(500, ['code' => 'internal_error'])->send();
}
