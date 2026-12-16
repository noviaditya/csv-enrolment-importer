<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Cli;

use EnrolmentSync\Tests\Support\TestDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * T11 every messy fixture produces its recorded classification or file-level error.
 */
final class MessyFilesDryRunTest extends TestCase
{
    private static function fixturesDir(): string
    {
        return dirname(__DIR__) . '/Fixtures';
    }

    /**
     * @return array<string, array{string}>
     */
    public static function classifiedFixtures(): array
    {
        return [
            'bom crlf semicolon' => ['messy_bom_crlf_semicolon'],
            'tab reordered headers' => ['messy_tab_reordered_headers'],
            'quoted newline blank short long' => ['messy_quoted_newline_blank_short_long'],
            'windows1252' => ['messy_windows1252'],
            'dst edges' => ['messy_dst_edges'],
            'multi fault' => ['messy_multi_fault'],
            'in file precedence' => ['messy_in_file_precedence'],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function fileLevelErrorFixtures(): array
    {
        return [
            'missing header' => ['messy_missing_header'],
            'unterminated quote' => ['messy_unterminated_quote'],
        ];
    }

    #[DataProvider('classifiedFixtures')]
    public function testEveryMessyFixtureProducesItsExpectedClassification(string $name): void
    {
        TestDatabase::reset();
        $csv = self::fixturesDir() . '/' . $name . '.csv';

        $result = TestDatabase::runCli(['import', '--file', $csv, '--dry-run', '--format=json']);

        self::assertSame(0, $result['code']);
        self::assertSame(
            (string) file_get_contents(self::fixturesDir() . '/' . $name . '.expected.json'),
            $result['stdout'],
        );
    }

    #[DataProvider('fileLevelErrorFixtures')]
    public function testFileLevelErrorsExitThreeWithEmptyStdout(string $name): void
    {
        $csv = self::fixturesDir() . '/' . $name . '.csv';

        $result = TestDatabase::runCli(['import', '--file', $csv, '--dry-run', '--format=json']);

        self::assertSame(3, $result['code']);
        self::assertSame('', $result['stdout']);
        self::assertNotSame('', trim($result['stderr']));
    }
}
