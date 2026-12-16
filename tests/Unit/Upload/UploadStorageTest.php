<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Upload;

use EnrolmentSync\Upload\UploadStorage;
use PHPUnit\Framework\TestCase;

/**
 * Safe upload storage rules (SEC-05, D-29): random uuid name, mode 0600, display
 * name sanitising, copyFrom leaves the source, and realpath containment.
 */
final class UploadStorageTest extends TestCase
{
    private string $dir;
    private string $outside;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/upload-storage-' . bin2hex(random_bytes(4));
        $this->outside = sys_get_temp_dir() . '/upload-outside-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        self::removeTree($this->dir);
        self::removeTree($this->outside);
    }

    private static function removeTree(string $path): void
    {
        if (is_link($path)) {
            unlink($path);
            return;
        }
        if (!is_dir($path)) {
            if (is_file($path)) {
                unlink($path);
            }
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            self::removeTree($path . '/' . $entry);
        }
        rmdir($path);
    }

    private function sourceFile(string $contents = "email\nok@example.com\n"): string
    {
        mkdir($this->outside, 0700, true);
        $source = $this->outside . '/source.csv';
        file_put_contents($source, $contents);

        return $source;
    }

    public function testStoreUsesRandomUuidNameMode0600AndIgnoresClientPath(): void
    {
        $source = $this->sourceFile();
        $storage = new UploadStorage($this->dir);

        $stored = $storage->store($source, '../../evil.php');

        self::assertSame(1, preg_match('/^[0-9a-f-]{36}$/', $stored['id']));
        self::assertStringEndsWith('/' . $stored['id'] . '.csv', $stored['path']);
        self::assertFileExists($stored['path']);
        self::assertSame(0600, fileperms($stored['path']) & 0777);
        self::assertSame('evil.php', $stored['name']);
        self::assertSame(hash_file('sha256', $stored['path']), $stored['sha256']);
    }

    public function testDisplayNameStripsControlsAndCapsLength(): void
    {
        $storage = new UploadStorage($this->dir);

        self::assertSame('x.csv', $storage->displayName("dir/sub/x.csv"));
        self::assertSame('x.csv', $storage->displayName("dir\\sub\\x.csv"));
        self::assertSame('ab.csv', $storage->displayName("a\x00b\x1F.csv"));
        self::assertSame('upload.csv', $storage->displayName(''));
        self::assertSame(200, mb_strlen($storage->displayName(str_repeat('a', 300) . '.csv')));
    }

    public function testCopyFromLeavesTheSourceUnchanged(): void
    {
        $source = $this->sourceFile("email\nkeep@example.com\n");
        $before = hash_file('sha256', $source);
        $storage = new UploadStorage($this->dir);

        $stored = $storage->copyFrom($source, 'copy.csv');

        self::assertFileExists($source);
        self::assertSame($before, hash_file('sha256', $source));
        self::assertSame($before, $stored['sha256']);
        self::assertFileExists($stored['path']);
        self::assertSame(0600, fileperms($stored['path']) & 0777);
    }

    public function testResolveRefusesPathOutsideUploadDir(): void
    {
        $source = $this->sourceFile();
        $storage = new UploadStorage($this->dir);

        $this->expectException(\RuntimeException::class);
        $storage->resolve($source);
    }

    public function testResolveRefusesSymlinkEscapingUploadDir(): void
    {
        $source = $this->sourceFile();
        mkdir($this->dir, 0700, true);
        symlink($source, $this->dir . '/escape.csv');
        $storage = new UploadStorage($this->dir);

        $this->expectException(\RuntimeException::class);
        $storage->resolve($this->dir . '/escape.csv');
    }

    public function testResolveRefusesMissingFile(): void
    {
        mkdir($this->dir, 0700, true);
        $storage = new UploadStorage($this->dir);

        $this->expectException(\RuntimeException::class);
        $storage->resolve($this->dir . '/missing.csv');
    }
}
