<?php

declare(strict_types=1);

namespace EnrolmentSync\Upload;

use EnrolmentSync\Domain\Uuid;

/**
 * Safe storage of uploaded files (SEC-05, D-29): every file lands at
 * UPLOAD_DIR/<uuid>.csv with mode 0600, and the client's name is used for display
 * text only, never for a path. realpath containment guards every read/unlink.
 */
final class UploadStorage
{
    private const DISPLAY_MAX = 200;

    public function __construct(private readonly string $uploadDir)
    {
    }

    /**
     * Move a $_FILES temp file into the upload directory.
     *
     * @return array{id: string, path: string, name: string, size: int, sha256: string}
     */
    public function store(string $tmpPath, string $clientName): array
    {
        return $this->write($tmpPath, $clientName, true);
    }

    /**
     * Copy a file already on disk (never rename: the caller's file stays put).
     *
     * @return array{id: string, path: string, name: string, size: int, sha256: string}
     */
    public function copyFrom(string $path, string $displayName): array
    {
        return $this->write($path, $displayName, false);
    }

    /**
     * Sanitised display text: basename only, control characters stripped, invalid
     * UTF-8 scrubbed, length capped, falling back to upload.csv when empty.
     */
    public function displayName(string $clientName): string
    {
        $name = $clientName;
        $slash = max(strrpos($name, '/') ?: 0, strrpos($name, '\\') ?: 0);
        if (str_contains($name, '/') || str_contains($name, '\\')) {
            $name = substr($name, $slash + 1);
        }

        $name = (string) preg_replace('/[\x00-\x1F\x7F]/', '', $name);
        $name = trim($name);
        if (mb_strlen($name, 'UTF-8') > self::DISPLAY_MAX) {
            $name = mb_substr($name, 0, self::DISPLAY_MAX, 'UTF-8');
        }

        return $name === '' ? 'upload.csv' : $name;
    }

    /**
     * Unlink a path only when its realpath stays inside the upload directory.
     */
    public function discard(string $path): void
    {
        $real = realpath($path);
        if ($real === false || !$this->isInside($real)) {
            return;
        }
        if (is_file($real)) {
            @unlink($real);
        }
    }

    /**
     * Return the realpath only when it stays inside the upload directory.
     */
    public function resolve(string $path): string
    {
        $real = realpath($path);
        if ($real === false || !$this->isInside($real)) {
            throw new \RuntimeException('Stored file is unavailable');
        }

        return $real;
    }

    /**
     * @return array{id: string, path: string, name: string, size: int, sha256: string}
     */
    private function write(string $source, string $clientName, bool $move): array
    {
        $dir = $this->ensureDir();
        $id = Uuid::v4();
        $target = $dir . '/' . $id . '.csv';

        $ok = $move ? @rename($source, $target) : @copy($source, $target);
        if (!$ok) {
            throw new \RuntimeException('Could not store the uploaded file');
        }

        @chmod($target, 0600);
        $size = (int) filesize($target);
        $sha256 = hash_file('sha256', $target);
        if ($sha256 === false) {
            @unlink($target);
            throw new \RuntimeException('Could not hash the uploaded file');
        }

        return [
            'id' => $id,
            'path' => $target,
            'name' => $this->displayName($clientName),
            'size' => $size,
            'sha256' => $sha256,
        ];
    }

    private function ensureDir(): string
    {
        if (!is_dir($this->uploadDir) && !@mkdir($this->uploadDir, 0700, true) && !is_dir($this->uploadDir)) {
            throw new \RuntimeException('Upload directory is unavailable');
        }
        $real = realpath($this->uploadDir);
        if ($real === false) {
            throw new \RuntimeException('Upload directory is unavailable');
        }

        return $real;
    }

    private function isInside(string $realPath): bool
    {
        $base = realpath($this->uploadDir);
        if ($base === false) {
            return false;
        }
        $base = rtrim($base, '/') . '/';

        return str_starts_with($realPath, $base);
    }
}
