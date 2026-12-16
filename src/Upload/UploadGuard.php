<?php

declare(strict_types=1);

namespace EnrolmentSync\Upload;

/**
 * Request-level and content-level upload checks (SEC-01, D-26, D-09). Runs before
 * PreviewService moves anything into UPLOAD_DIR, so a refused upload stores
 * nothing. The client Content-Type is never consulted; the finfo-detected MIME
 * and the content scan are the source of truth. Scans stream in fixed chunks.
 */
final class UploadGuard
{
    private const MAX_UPLOAD_BYTES = 200 * 1024 * 1024;
    private const POST_OVERHEAD = 1024 * 1024;
    private const CHUNK = 65536;
    /** @var list<string> */
    private const ALLOWED_MIME = ['text/csv', 'text/plain', 'application/csv'];
    /** Windows-1252 undefined bytes. */
    private const CP1252_UNDEFINED = ["\x81", "\x8D", "\x8F", "\x90", "\x9D"];

    /** @var callable(string): bool */
    private $isUploadedFile;

    /**
     * @param (callable(string): bool)|null $isUploadedFile defaults to the real is_uploaded_file
     */
    public function __construct(?callable $isUploadedFile = null)
    {
        $this->isUploadedFile = $isUploadedFile ?? 'is_uploaded_file';
    }

    /**
     * @param array<array-key, mixed> $files the $_FILES array (may hold a 'file' entry)
     * @return array{tmp_name: string, name: string}
     */
    public function accept(array $files, int $contentLength): array
    {
        if ($files === [] && $contentLength > self::MAX_UPLOAD_BYTES + self::POST_OVERHEAD) {
            throw UploadRejected::tooLarge();
        }

        $entry = $files['file'] ?? null;
        // A missing field or a non-scalar (array-valued) field is a missing file.
        if (!is_array($entry) || !is_string($entry['tmp_name'] ?? null) || is_array($entry['name'] ?? null)) {
            throw UploadRejected::missingFile();
        }
        $error = $entry['error'] ?? null;
        if (!is_int($error)) {
            throw UploadRejected::missingFile();
        }
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            throw UploadRejected::tooLarge();
        }
        if ($error === UPLOAD_ERR_NO_FILE) {
            throw UploadRejected::missingFile();
        }
        if ($error !== UPLOAD_ERR_OK) {
            throw UploadRejected::uploadFailed();
        }

        $tmpPath = $entry['tmp_name'];
        $clientName = is_string($entry['name'] ?? null) ? $entry['name'] : '';
        if (!($this->isUploadedFile)($tmpPath)) {
            throw UploadRejected::missingFile();
        }

        $size = @filesize($tmpPath);
        if ($size === false) {
            throw UploadRejected::uploadFailed();
        }
        if ($size > self::MAX_UPLOAD_BYTES) {
            throw UploadRejected::tooLarge();
        }

        if (strtolower((string) pathinfo($clientName, PATHINFO_EXTENSION)) !== 'csv') {
            throw UploadRejected::invalidType('unknown');
        }

        $mime = $this->detectMime($tmpPath);
        if (!in_array($mime, self::ALLOWED_MIME, true)) {
            throw UploadRejected::invalidType($mime);
        }

        $this->scanContent($tmpPath);

        return ['tmp_name' => $tmpPath, 'name' => $clientName];
    }

    private function detectMime(string $path): string
    {
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($path);

        return is_string($mime) ? $mime : 'application/octet-stream';
    }

    /**
     * Stream the file: any NUL byte is binary; the file must be valid UTF-8
     * across the whole stream or plain Windows-1252 (no undefined bytes).
     */
    private function scanContent(string $path): void
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw UploadRejected::uploadFailed();
        }

        $carry = '';
        $utf8Valid = true;
        $hasUndefined = false;

        try {
            while (!feof($handle)) {
                $chunk = fread($handle, self::CHUNK);
                if ($chunk === false) {
                    break;
                }
                if (str_contains($chunk, "\x00")) {
                    throw UploadRejected::invalidContent('The file looks binary (contains a NUL byte).');
                }
                foreach (self::CP1252_UNDEFINED as $byte) {
                    if (str_contains($chunk, $byte)) {
                        $hasUndefined = true;
                    }
                }
                if ($utf8Valid) {
                    $window = $carry . $chunk;
                    $utf8Valid = $this->validUtf8Prefix($window, $carry);
                }
            }
            // A trailing incomplete sequence means the stream was not valid UTF-8.
            if ($utf8Valid && $carry !== '' && !mb_check_encoding($carry, 'UTF-8')) {
                $utf8Valid = false;
            }
        } finally {
            fclose($handle);
        }

        if (!$utf8Valid && $hasUndefined) {
            throw UploadRejected::invalidContent(
                'The file must be UTF-8 or Windows-1252 encoded text.',
            );
        }
    }

    /**
     * Check UTF-8 validity of a window, carrying up to 3 trailing bytes that may
     * begin a multi-byte sequence split across the chunk boundary.
     */
    private function validUtf8Prefix(string $window, string &$carry): bool
    {
        $length = strlen($window);
        $cut = $length;
        // Pull back over a possibly-incomplete trailing sequence.
        $scan = min(3, $length);
        $incomplete = 0;
        for ($i = 1; $i <= $scan; $i++) {
            $byte = ord($window[$length - $i]);
            if ($byte < 0x80) {
                break;
            }
            if ($byte >= 0xC0) {
                $expected = $byte >= 0xF0 ? 4 : ($byte >= 0xE0 ? 3 : 2);
                if ($i < $expected) {
                    $incomplete = $i;
                }
                break;
            }
        }
        $carry = $incomplete > 0 ? substr($window, $length - $incomplete) : '';
        $cut = $length - $incomplete;

        return mb_check_encoding(substr($window, 0, $cut), 'UTF-8');
    }
}
