<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Upload;

use EnrolmentSync\Upload\UploadGuard;
use EnrolmentSync\Upload\UploadRejected;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Upload acceptance and rejection rules (SEC-01, D-26): extension, finfo MIME,
 * NUL byte, encoding and size. Any hostile case is refused before storage.
 */
final class UploadGuardTest extends TestCase
{
    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        $this->tempFiles = [];
    }

    private function tempFile(string $bytes, string $extension = 'csv'): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'guard');
        $this->tempFiles[] = $path;
        file_put_contents($path, $bytes);
        $named = $path . '.' . $extension;
        rename($path, $named);
        $this->tempFiles[] = $named;

        return $named;
    }

    private static function guard(): UploadGuard
    {
        // The injected check accepts any temp path: unit tests need no real upload.
        return new UploadGuard(static fn (string $path): bool => is_file($path));
    }

    /**
     * @param array{name: string, tmp_name: string, error: int, size: int, type: string} $entry
     * @return array<string, array{name: string, tmp_name: string, error: int, size: int, type: string}>
     */
    private static function files(array $entry): array
    {
        return ['file' => $entry];
    }

    /**
     * @return array{name: string, tmp_name: string, error: int, size: int, type: string}
     */
    private static function entry(string $tmp, string $name, int $error = UPLOAD_ERR_OK): array
    {
        return ['name' => $name, 'tmp_name' => $tmp, 'error' => $error, 'size' => 0, 'type' => 'text/csv'];
    }

    public function testValidUtf8CsvWithUpperCaseExtensionIsAccepted(): void
    {
        $csv = "email,first_name,last_name\nok@example.com,Ok,Person\n";
        $path = $this->tempFile($csv);

        $result = self::guard()->accept(self::files(self::entry($path, 'SAMPLE.CSV')), 100);

        self::assertSame($path, $result['tmp_name']);
        self::assertSame('SAMPLE.CSV', $result['name']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function badNames(): array
    {
        return [
            'no csv extension' => ['sample.txt'],
            'double extension php' => ['evil.php.csv.txt'],
            'php extension' => ['shell.php'],
        ];
    }

    #[DataProvider('badNames')]
    public function testNonCsvExtensionIsRejected(string $name): void
    {
        $path = $this->tempFile("email,first_name,last_name\n");

        try {
            self::guard()->accept(self::files(self::entry($path, $name)), 100);
            self::fail('Expected UploadRejected');
        } catch (UploadRejected $e) {
            self::assertSame(422, $e->status);
            self::assertSame('invalid_file_type', $e->problemCode);
        }
    }

    public function testPngHeaderRenamedToCsvIsRejectedByFinfoMime(): void
    {
        $png = "\x89PNG\r\n\x1a\n" . str_repeat("\0", 16);
        $path = $this->tempFile($png);

        try {
            self::guard()->accept(self::files(self::entry($path, 'image.csv')), 100);
            self::fail('Expected UploadRejected');
        } catch (UploadRejected $e) {
            self::assertSame(422, $e->status);
            self::assertSame('invalid_file_type', $e->problemCode);
        }
    }

    public function testMzExecutableHeaderRenamedToCsvIsRejectedByFinfoMime(): void
    {
        $exe = "MZ\x90\x00\x03\x00\x00\x00";
        $path = $this->tempFile($exe);

        try {
            self::guard()->accept(self::files(self::entry($path, 'tool.csv')), 100);
            self::fail('Expected UploadRejected');
        } catch (UploadRejected $e) {
            self::assertSame(422, $e->status);
            self::assertContains($e->problemCode, ['invalid_file_type', 'invalid_file_content']);
        }
    }

    public function testNulBytePastFirstChunkIsRejectedAsTextContent(): void
    {
        $path = $this->tempFile("email,name\n" . str_repeat('a', 70000) . "\x00tail\n");

        try {
            self::guard()->accept(self::files(self::entry($path, 'data.csv')), 100);
            self::fail('Expected UploadRejected');
        } catch (UploadRejected $e) {
            self::assertSame(422, $e->status);
            self::assertContains($e->problemCode, ['invalid_file_type', 'invalid_file_content']);
        }
    }

    public function testWindows1252ContentIsAccepted(): void
    {
        $path = $this->tempFile("email,first_name\nok@example.com,Ren\xe9\n");

        $result = self::guard()->accept(self::files(self::entry($path, 'data.csv')), 100);

        self::assertSame($path, $result['tmp_name']);
    }

    public function testUndefinedWindows1252ByteIsRejected(): void
    {
        $path = $this->tempFile("email,name\nok@example.com,Bad\x81Byte\n");

        try {
            self::guard()->accept(self::files(self::entry($path, 'data.csv')), 100);
            self::fail('Expected UploadRejected');
        } catch (UploadRejected $e) {
            self::assertSame(422, $e->status);
            self::assertSame('invalid_file_content', $e->problemCode);
        }
    }

    public function testMultibyteUtf8SpanningChunkBoundaryIsAccepted(): void
    {
        // Place a 3-byte UTF-8 character so it is split across the 64 KiB boundary.
        $prefix = str_repeat('a', 65535);
        $path = $this->tempFile($prefix . "\xE2\x82\xAC" . "tail\n");

        $result = self::guard()->accept(self::files(self::entry($path, 'data.csv')), 100);

        self::assertSame($path, $result['tmp_name']);
    }

    public function testMissingFileIsRejected(): void
    {
        try {
            self::guard()->accept([], 100);
            self::fail('Expected UploadRejected');
        } catch (UploadRejected $e) {
            self::assertSame(422, $e->status);
            self::assertSame('missing_file', $e->problemCode);
        }
    }

    public function testUploadErrorIniSizeIs413(): void
    {
        $path = $this->tempFile("email\n");

        try {
            self::guard()->accept(
                self::files(self::entry($path, 'data.csv', UPLOAD_ERR_INI_SIZE)),
                100,
            );
            self::fail('Expected UploadRejected');
        } catch (UploadRejected $e) {
            self::assertSame(413, $e->status);
            self::assertSame('upload_too_large', $e->problemCode);
        }
    }

    public function testLargeContentLengthWithEmptyFilesIs413(): void
    {
        try {
            self::guard()->accept([], 300 * 1024 * 1024);
            self::fail('Expected UploadRejected');
        } catch (UploadRejected $e) {
            self::assertSame(413, $e->status);
            self::assertSame('upload_too_large', $e->problemCode);
        }
    }
}
