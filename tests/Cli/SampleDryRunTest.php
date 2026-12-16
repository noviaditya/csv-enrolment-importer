<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Cli;

use EnrolmentSync\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

/**
 * T1 sample dry run on an empty database and T2 dry run writes nothing.
 */
final class SampleDryRunTest extends TestCase
{
    private static function samplePath(): string
    {
        return dirname(__DIR__) . '/Fixtures/sample.csv';
    }

    private static function expectedPath(): string
    {
        return dirname(__DIR__) . '/Fixtures/sample.expected.json';
    }

    protected function setUp(): void
    {
        TestDatabase::reset();
    }

    public function testSampleFileMatchesTheDocumentedExpectedOutput(): void
    {
        $result = TestDatabase::runCli(
            ['import', '--file', self::samplePath(), '--dry-run', '--format=json'],
        );

        self::assertSame(0, $result['code']);
        self::assertSame((string) file_get_contents(self::expectedPath()), $result['stdout']);
    }

    public function testDryRunLeavesTheDatabaseUntouched(): void
    {
        $before = TestDatabase::snapshot();

        TestDatabase::runCli(['import', '--file', self::samplePath(), '--dry-run', '--format=json']);

        self::assertSame($before, TestDatabase::snapshot());
    }

    public function testRunningTwiceProducesIdenticalOutput(): void
    {
        $first = TestDatabase::runCli(['import', '--file', self::samplePath(), '--dry-run', '--format=json']);
        $second = TestDatabase::runCli(['import', '--file', self::samplePath(), '--dry-run', '--format=json']);

        self::assertSame(0, $first['code']);
        self::assertSame($first['stdout'], $second['stdout']);
        self::assertSame((string) file_get_contents(self::expectedPath()), $second['stdout']);
    }
}
