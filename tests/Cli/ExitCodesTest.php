<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Cli;

use EnrolmentSync\Tests\Support\TestDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * T12 documented exit codes 2, 3 and 4, the empty-stdout rule and the text format.
 */
final class ExitCodesTest extends TestCase
{
    private static function fixturesDir(): string
    {
        return dirname(__DIR__) . '/Fixtures';
    }

    protected function setUp(): void
    {
        TestDatabase::reset();
    }

    /**
     * @return array<string, array{list<string>}>
     */
    public static function badArgumentCases(): array
    {
        $sample = dirname(__DIR__) . '/Fixtures/sample.csv';

        return [
            'no arguments' => [[]],
            'unknown flag' => [['import', '--file', $sample, '--bogus', '--dry-run']],
            'bad format' => [['import', '--file', $sample, '--format=xml', '--dry-run']],
            'missing --file' => [['import', '--dry-run']],
        ];
    }

    /**
     * @param list<string> $args
     */
    #[DataProvider('badArgumentCases')]
    public function testBadArgumentsExitTwoWithUsageAndEmptyStdout(array $args): void
    {
        $result = TestDatabase::runCli($args);

        self::assertSame(2, $result['code']);
        self::assertSame('', $result['stdout']);
        self::assertStringContainsString('Usage:', $result['stderr']);
        self::assertStringNotContainsString('Stack trace', $result['stderr']);
    }

    public function testMissingPathAndDirectoryPathExitThree(): void
    {
        $missing = TestDatabase::runCli(
            ['import', '--file', '/tmp/does-not-exist.csv', '--dry-run', '--format=json'],
        );
        $directory = TestDatabase::runCli(
            ['import', '--file', self::fixturesDir(), '--dry-run', '--format=json'],
        );

        self::assertSame(3, $missing['code']);
        self::assertSame('', $missing['stdout']);
        self::assertSame(3, $directory['code']);
        self::assertSame('', $directory['stdout']);
    }

    public function testNonDryRunImportOfAMissingFileExitsThreeNotTwo(): void
    {
        $result = TestDatabase::runCli(
            ['import', '--file', '/tmp/does-not-exist.csv', '--format=json'],
        );

        self::assertSame(3, $result['code']);
        self::assertSame('', $result['stdout']);
    }

    public function testUnreachableDatabaseExitsFourWithoutDriverText(): void
    {
        $result = TestDatabase::runCli(
            ['import', '--file', self::fixturesDir() . '/sample.csv', '--dry-run', '--format=json'],
            ['DB_HOST' => 'no-such-host'],
        );

        self::assertSame(4, $result['code']);
        self::assertSame('', $result['stdout']);
        self::assertStringContainsString('Database unavailable', $result['stderr']);
        self::assertStringNotContainsString('PDOException', $result['stderr']);
        self::assertStringNotContainsString('Stack trace', $result['stderr']);
    }

    public function testTextFormatListsEveryProblemOfARow(): void
    {
        $result = TestDatabase::runCli(
            ['import', '--file', self::fixturesDir() . '/messy_multi_fault.csv', '--dry-run', '--format=text'],
        );

        self::assertSame(0, $result['code']);
        self::assertStringContainsString('line 1: skip invalid_email', $result['stdout']);
        self::assertStringContainsString('- invalid_email (email)', $result['stdout']);
        self::assertStringContainsString('- invalid_value (role)', $result['stdout']);
        self::assertStringContainsString('- bad_date (starts_at)', $result['stdout']);
    }
}
