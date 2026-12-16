<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use EnrolmentSync\Csv\FileError;
use EnrolmentSync\Import\ApplyFailed;
use EnrolmentSync\Import\ImportInProgress;
use EnrolmentSync\Import\ImportRunNotFound;
use EnrolmentSync\Import\InvalidQueryParameter;
use EnrolmentSync\Import\PreviewExpired;
use EnrolmentSync\Import\PreviewNotFound;
use EnrolmentSync\Persistence\DatabaseUnavailable;
use EnrolmentSync\Upload\UploadRejected;

/**
 * RFC 7807 problem+json builder and the single throwable-to-status mapping
 * (API-06, OBS-01, SEC-04). Every detail is fixed text except a FileError, whose
 * message is already safe; raw driver messages, SQLSTATE, paths and stack traces
 * never reach a body.
 */
final class ProblemDetails
{
    /**
     * @param array<string, string> $extraHeaders
     */
    public static function response(
        int $status,
        string $code,
        string $title,
        string $detail,
        array $extraHeaders = [],
    ): Response {
        $body = [
            'type' => 'about:blank',
            'title' => $title,
            'status' => $status,
            'detail' => $detail,
            'code' => $code,
        ];

        return new Response(
            $status,
            [
                'Content-Type' => 'application/problem+json',
                'X-Content-Type-Options' => 'nosniff',
            ] + $extraHeaders,
            json_encode($body, JSON_THROW_ON_ERROR),
        );
    }

    public static function fromThrowable(\Throwable $e): Response
    {
        if ($e instanceof FileError) {
            return self::response(422, 'invalid_file', 'Invalid file', $e->getMessage());
        }
        if ($e instanceof InvalidQueryParameter) {
            return self::response(422, 'invalid_parameter', 'Invalid parameter', $e->getMessage());
        }
        if ($e instanceof UploadRejected) {
            return self::response($e->status, $e->problemCode, 'Upload rejected', $e->getMessage());
        }
        if ($e instanceof ImportInProgress) {
            return self::response(
                409,
                'import_in_progress',
                'Import in progress',
                'Another import is already running. Nothing was written; retry shortly.',
            );
        }
        if ($e instanceof PreviewExpired) {
            return self::response(
                410,
                'preview_expired',
                'Preview expired',
                'This preview has expired. Upload the file again.',
            );
        }
        if ($e instanceof PreviewNotFound) {
            return self::response(404, 'preview_not_found', 'Preview not found', 'No preview exists for this id.');
        }
        if ($e instanceof ImportRunNotFound) {
            return self::response(404, 'import_not_found', 'Import not found', 'No import run exists for this id.');
        }
        if ($e instanceof ApplyFailed) {
            return self::response(
                500,
                'apply_failed',
                'Apply failed',
                'The import could not be applied and was rolled back. Nothing was changed; retry the apply.',
            );
        }
        if ($e instanceof DatabaseUnavailable) {
            return self::response(
                503,
                'database_unavailable',
                'Database unavailable',
                'The database is unavailable. Try again later.',
            );
        }

        return self::response(500, 'internal_error', 'Internal error', 'An unexpected error occurred.');
    }
}
