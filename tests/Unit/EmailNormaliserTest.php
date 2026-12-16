<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Normalise\EmailNormaliser;
use PHPUnit\Framework\TestCase;

final class EmailNormaliserTest extends TestCase
{
    public function testTrimmedLowerCasedAddressIsReturned(): void
    {
        self::assertSame('alice@example.com', EmailNormaliser::normalise('  Alice@Example.COM '));
    }

    public function testPlusTagsAndDotsAreKept(): void
    {
        self::assertSame('a.b+tag@example.com', EmailNormaliser::normalise('a.b+tag@example.com'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidAddresses(): array
    {
        return [
            'two at signs' => ['john@example.com@example.com'],
            'no at sign' => ['noatsign'],
            'no dot in domain' => ['a@nodot'],
            'leading dot' => ['a@.com'],
            'trailing dot' => ['a@example.'],
            'angle brackets' => ['<a@example.com>'],
            'mailto prefix' => ['mailto:a@example.com'],
            'whitespace' => ['a b@example.com'],
            'empty' => [''],
            'local part 65 bytes' => [str_repeat('a', 65) . '@example.com'],
            'non-ascii domain' => ["a@ex\xC3\xA4mple.com"],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidAddresses')]
    public function testInvalidAddressesAreRejected(string $email): void
    {
        self::assertNull(EmailNormaliser::normalise($email));
    }

    public function testDecomposedLocalPartIsNfcThenRejectedAsNonAscii(): void
    {
        self::assertNull(EmailNormaliser::normalise("e\xCC\x81@example.com"));
    }

    public function testTotalLengthBoundaryOf254IsAccepted(): void
    {
        $address = str_repeat('a', 64) . '@' . str_repeat('b', 63) . '.' . str_repeat('c', 63)
            . '.' . str_repeat('d', 57) . '.com';
        self::assertSame(254, strlen($address));
        self::assertSame($address, EmailNormaliser::normalise($address));
    }
}
