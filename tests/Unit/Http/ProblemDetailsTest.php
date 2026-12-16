<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Http;

use EnrolmentSync\Csv\FileError;
use EnrolmentSync\Http\ProblemDetails;
use EnrolmentSync\Import\ApplyFailed;
use EnrolmentSync\Import\ImportInProgress;
use EnrolmentSync\Import\ImportRunNotFound;
use EnrolmentSync\Import\PreviewExpired;
use EnrolmentSync\Import\PreviewNotFound;
use EnrolmentSync\Persistence\DatabaseUnavailable;
use EnrolmentSync\Upload\UploadRejected;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The exception-to-problem+json mapping (API-06, T-4-02): fixed status, code and
 * safe detail per throwable, with no raw message leaking for 500/503.
 */
final class ProblemDetailsTest extends TestCase
{
    /**
     * @return array<string, array{\Throwable, int, string}>
     */
    public static function mappings(): array
    {
        return [
            'file error' => [FileError::because('missing header'), 422, 'invalid_file'],
            'import in progress' => [ImportInProgress::because(), 409, 'import_in_progress'],
            'preview expired' => [PreviewExpired::because(), 410, 'preview_expired'],
            'preview not found' => [PreviewNotFound::because(), 404, 'preview_not_found'],
            'import run not found' => [ImportRunNotFound::because(), 404, 'import_not_found'],
            'apply failed' => [ApplyFailed::becauseSqlState('23505'), 500, 'apply_failed'],
            'database unavailable' => [
                DatabaseUnavailable::because(new \RuntimeException('secret')),
                503,
                'database_unavailable',
            ],
            'upload rejected' => [new UploadRejected(413, 'upload_too_large', 'too big'), 413, 'upload_too_large'],
            'unknown' => [new \RuntimeException('boom'), 500, 'internal_error'],
        ];
    }

    #[DataProvider('mappings')]
    public function testThrowableMapsToStatusAndCode(\Throwable $e, int $status, string $code): void
    {
        $response = ProblemDetails::fromThrowable($e);

        self::assertSame($status, $response->status);
        self::assertSame('application/problem+json', $response->headers['Content-Type']);
        self::assertSame('nosniff', $response->headers['X-Content-Type-Options']);

        /** @var array<string, mixed> $body */
        $body = json_decode($response->body, true);
        self::assertSame(
            ['type', 'title', 'status', 'detail', 'code'],
            array_keys($body),
        );
        self::assertSame($code, $body['code']);
        self::assertSame($status, $body['status']);
    }

    public function testFixedTextErrorBodiesNeverLeakTheOriginalMessage(): void
    {
        $apply = ProblemDetails::fromThrowable(ApplyFailed::becauseSqlState('23505'));
        self::assertStringNotContainsString('SQLSTATE', $apply->body);
        self::assertStringNotContainsString('23505', $apply->body);

        $unknown = ProblemDetails::fromThrowable(new \RuntimeException('database error (SQLSTATE 08006)'));
        self::assertStringNotContainsString('SQLSTATE', $unknown->body);
        self::assertStringNotContainsString('08006', $unknown->body);

        $db = ProblemDetails::fromThrowable(DatabaseUnavailable::because(new \RuntimeException('password leaked')));
        self::assertStringNotContainsString('password', $db->body);
    }

    public function testFileErrorDetailPassesThroughItsSafeMessage(): void
    {
        $response = ProblemDetails::fromThrowable(FileError::because('Missing required header column(s): email'));

        /** @var array<string, mixed> $body */
        $body = json_decode($response->body, true);
        $detail = is_string($body['detail'] ?? null) ? $body['detail'] : '';
        self::assertStringContainsString('header', $detail);
    }
}
