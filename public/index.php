<?php

declare(strict_types=1);

use EnrolmentSync\Config\Config;
use EnrolmentSync\Http\HealthController;
use EnrolmentSync\Http\ImportController;
use EnrolmentSync\Http\PreviewController;
use EnrolmentSync\Http\ProblemDetails;
use EnrolmentSync\Http\Router;
use EnrolmentSync\Import\Classifier;
use EnrolmentSync\Import\ImportService;
use EnrolmentSync\Import\PreviewApplier;
use EnrolmentSync\Import\PreviewCleaner;
use EnrolmentSync\Import\PreviewService;
use EnrolmentSync\Persistence\ApplyRepository;
use EnrolmentSync\Persistence\Db;
use EnrolmentSync\Persistence\EnrolmentRepository;
use EnrolmentSync\Persistence\ImportLock;
use EnrolmentSync\Persistence\ImportRunReader;
use EnrolmentSync\Persistence\ImportRunRepository;
use EnrolmentSync\Persistence\PreviewStore;
use EnrolmentSync\Upload\UploadGuard;
use EnrolmentSync\Upload\UploadStorage;
use EnrolmentSync\Validate\RowValidator;

require __DIR__ . '/../vendor/autoload.php';

try {
    $config = Config::fromEnvironment();
    $db = new Db($config);
    // A dedicated connection for the preview store: previews write while
    // ImportService puts its own connection into a read-only transaction.
    $storeDb = new Db($config);

    $store = new PreviewStore($storeDb);
    $storage = new UploadStorage($config->uploadDir());
    $import = new ImportService(
        new EnrolmentRepository($db),
        new RowValidator(),
        new Classifier(),
        new ImportLock($db),
        new ApplyRepository($db),
        new ImportRunRepository($db),
    );
    $cleaner = new PreviewCleaner($store, $storage);
    $previews = new PreviewService($storage, $store, $import, $config, $cleaner);
    $previewController = new PreviewController($previews, $store, new UploadGuard(), $storage);
    $applier = new PreviewApplier($store, $import, $storage);
    $importController = new ImportController($applier, new ImportRunReader($db));

    $router = new Router();
    $idParam = static fn (array $params): string
        => is_string($params['id'] ?? null) ? $params['id'] : '';
    $contentLength = static function (): int {
        $raw = $_SERVER['CONTENT_LENGTH'] ?? null;

        return is_string($raw) || is_int($raw) ? (int) $raw : 0;
    };

    $router->add('GET', '/api/health', new HealthController($db));
    $router->add(
        'POST',
        '/api/previews',
        static fn (array $params): \EnrolmentSync\Http\SendableResponse
            => $previewController->create($_FILES, $contentLength()),
    );
    $router->add(
        'GET',
        '/api/previews/{id}/rows',
        static fn (array $params): \EnrolmentSync\Http\SendableResponse
            => $previewController->rows($idParam($params), $_GET),
    );
    $router->add(
        'GET',
        '/api/previews/{id}/rejects.csv',
        static fn (array $params): \EnrolmentSync\Http\SendableResponse
            => $previewController->rejects($idParam($params)),
    );
    $router->add(
        'POST',
        '/api/previews/{id}/apply',
        static fn (array $params): \EnrolmentSync\Http\SendableResponse
            => $importController->apply($idParam($params)),
    );
    $router->add(
        'GET',
        '/api/imports/{id}',
        static fn (array $params): \EnrolmentSync\Http\SendableResponse
            => $importController->show($idParam($params)),
    );

    $uri = $_SERVER['REQUEST_URI'] ?? '/';
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $path = is_string($uri) ? parse_url($uri, PHP_URL_PATH) : null;
    $router->dispatch(is_string($method) ? $method : 'GET', is_string($path) ? $path : '/')->send();
} catch (\Throwable $e) {
    error_log($e::class);
    ProblemDetails::fromThrowable($e)->send();
}
