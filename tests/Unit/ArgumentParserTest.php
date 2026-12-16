<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Cli\ArgumentParser;
use EnrolmentSync\Cli\UsageError;
use PHPUnit\Framework\TestCase;

final class ArgumentParserTest extends TestCase
{
    public function testFileEqualsFormIsAccepted(): void
    {
        $options = (new ArgumentParser())->parse(['--file=a.csv', '--dry-run', '--format=text']);

        self::assertSame('a.csv', $options->file);
        self::assertTrue($options->dryRun);
        self::assertSame('text', $options->format);
    }

    public function testFormatDefaultsToText(): void
    {
        $options = (new ArgumentParser())->parse(['--file', 'a.csv', '--dry-run']);

        self::assertSame('text', $options->format);
    }

    public function testAbsentDryRunIsAcceptedAndCarriedAsFalse(): void
    {
        $options = (new ArgumentParser())->parse(['--file', 'a.csv']);

        self::assertFalse($options->dryRun);
    }

    /**
     * @return array<string, array{list<string>}>
     */
    public static function badInvocations(): array
    {
        return [
            'no file' => [[]],
            'file with no value' => [['--file']],
            'format xml' => [['--file', 'a.csv', '--dry-run', '--format=xml']],
            'format with no value' => [['--file', 'a.csv', '--format']],
            'unknown flag' => [['--file', 'a.csv', '--dry-run', '--force']],
            'repeated flag' => [['--file', 'a', '--file', 'b', '--dry-run']],
            'stray argument' => [['--file', 'a.csv', '--dry-run', 'stray']],
        ];
    }

    /**
     * @param list<string> $args
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('badInvocations')]
    public function testBadInvocationsAreUsageErrors(array $args): void
    {
        $this->expectException(UsageError::class);

        (new ArgumentParser())->parse($args);
    }

    public function testUsageTextNamesCommandFlagsAndExitCodes(): void
    {
        self::assertStringContainsString('import', ArgumentParser::USAGE);
        self::assertStringContainsString('--file', ArgumentParser::USAGE);
        self::assertStringContainsString('--dry-run', ArgumentParser::USAGE);
        self::assertStringContainsString('--format', ArgumentParser::USAGE);
        self::assertStringContainsString('75', ArgumentParser::USAGE);
        self::assertStringNotContainsString('--dry-run (required)', ArgumentParser::USAGE);
    }
}
