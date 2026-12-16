<?php

declare(strict_types=1);

namespace EnrolmentSync\Upload;

/**
 * A refused upload carrying the HTTP status and problem code (SEC-01, SEC-02).
 * Messages are fixed, safe text; a client file name, path or raw byte is never
 * echoed (T-4-11).
 */
final class UploadRejected extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $problemCode,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function missingFile(): self
    {
        return new self(422, 'missing_file', 'No file was provided in the "file" field.');
    }

    public static function uploadFailed(): self
    {
        return new self(422, 'upload_failed', 'The upload could not be completed.');
    }

    public static function tooLarge(): self
    {
        return new self(413, 'upload_too_large', 'The file is larger than the 200 MB limit.');
    }

    public static function invalidType(string $detected): self
    {
        return new self(
            422,
            'invalid_file_type',
            sprintf('The file must be a .csv file; detected type %s.', $detected),
        );
    }

    public static function invalidContent(string $why): self
    {
        return new self(422, 'invalid_file_content', $why);
    }
}
