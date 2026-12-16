<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Normalise\NameNormaliser;
use PHPUnit\Framework\TestCase;

final class NameNormaliserTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function names(): array
    {
        return [
            'collapse and title lower' => ['  mary   ann ', 'Mary Ann'],
            'title all upper' => ['JOHN SMITH', 'John Smith'],
            'keep McDonald' => ['McDonald', 'McDonald'],
            'keep DiCaprio' => ['DiCaprio', 'DiCaprio'],
            'keep O Brien typed' => ["O'Brien", "O'Brien"],
            'title apostrophe part' => ["o'brien", "O'Brien"],
            'title hyphen parts' => ['smith-jones', 'Smith-Jones'],
            'particle stays lower inside' => ['ludwig van beethoven', 'Ludwig van Beethoven'],
            'leading particle capitalised' => ['van helsing', 'Van Helsing'],
            'mixed case kept' => ['de la Cruz', 'de la Cruz'],
            'zero-width stripped' => ["Zo\xE2\x80\x8Be", 'Zoe'],
            'decomposed accent composed' => ["Jose\xCC\x81", "Jos\xC3\xA9"],
            'control only becomes empty' => ["\x07", ''],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('names')]
    public function testNamesNormaliseAsTheRuleTableSays(string $input, string $expected): void
    {
        self::assertSame($expected, NameNormaliser::normalise($input));
    }

    public function testMixedCaseIsLeftAloneApartFromTrimming(): void
    {
        self::assertSame('McDonald', NameNormaliser::normalise('  McDonald  '));
    }

    public function testZeroWidthCharactersAreStripped(): void
    {
        self::assertSame('Zoe', NameNormaliser::normalise("Zo\xE2\x80\x8Be"));
    }
}
