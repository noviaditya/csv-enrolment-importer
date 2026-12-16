<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use EnrolmentSync\Import\PreviewExpired;
use EnrolmentSync\Import\PreviewNotFound;
use EnrolmentSync\Import\PreviewService;
use EnrolmentSync\Import\RejectsCsvWriter;
use EnrolmentSync\Import\RowsQuery;
use EnrolmentSync\Persistence\PreviewStore;
use EnrolmentSync\Upload\UploadGuard;
use EnrolmentSync\Upload\UploadStorage;

/**
 * Thin adapter for the preview endpoints (API-01, API-02, SEC-01): parses input,
 * runs the upload guard, and shapes responses; all behaviour lives in
 * PreviewService and PreviewStore.
 */
final class PreviewController
{
    public function __construct(
        private readonly PreviewService $previews,
        private readonly PreviewStore $store,
        private readonly UploadGuard $guard,
        private readonly UploadStorage $storage,
    ) {
    }

    /**
     * @param array<array-key, mixed> $files the $_FILES array
     */
    public function create(array $files, int $contentLength): Response
    {
        $validated = $this->guard->accept($files, $contentLength);
        $preview = $this->previews->create($validated);

        return Response::json(201, $preview);
    }

    /**
     * @param array<array-key, mixed> $query
     */
    public function rows(string $id, array $query): Response
    {
        $this->requireLive($id);
        $rowsQuery = RowsQuery::fromQueryParams($query);
        $page = $this->store->pageRows($id, $rowsQuery);

        return Response::json(200, [
            'rows' => $page['rows'],
            'page' => $rowsQuery->page,
            'per_page' => $rowsQuery->perPage,
            'total' => $page['total'],
        ]);
    }

    /**
     * Stream the rejects.csv download (API-04, SEC-03, SEC-04). All pre-flight
     * checks (existence, expiry, path containment) run before any byte is sent.
     */
    public function rejects(string $id): SendableResponse
    {
        $this->requireLive($id);
        $preview = $this->store->find($id);
        if ($preview === null) {
            throw PreviewNotFound::because();
        }
        try {
            $path = $this->storage->resolve($preview['file_path']);
        } catch (\RuntimeException) {
            throw PreviewExpired::because();
        }

        $headers = [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => sprintf('attachment; filename="rejects-%s.csv"', $id),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store',
        ];

        $writer = new RejectsCsvWriter();
        $store = $this->store;

        return new StreamedResponse(
            200,
            $headers,
            static function ($out) use ($writer, $path, $id, $store): void {
                $writer->write($path, $store->rejectLines($id), $out);
            },
        );
    }

    /**
     * Look up a preview and reject unknown/expired/purged ones before any work.
     */
    private function requireLive(string $id): void
    {
        $preview = $this->store->find($id);
        if ($preview === null) {
            throw PreviewNotFound::because();
        }
        if ($preview['expired'] === true || $preview['purged_at'] !== null) {
            throw PreviewExpired::because();
        }
    }
}
