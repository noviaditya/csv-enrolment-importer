<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Mcp\PreviewToken;
use EnrolmentSync\Mcp\TokenRefused;
use PHPUnit\Framework\TestCase;

final class PreviewTokenTest extends TestCase
{
    private const SECRET = 'unit-test-secret';
    private const PREVIEW_ID = '11111111-1111-4111-8111-111111111111';
    private const SHA = 'a1e8c2b65d6cac0e1e2a6f2d0e5b1a2c3d4e5f60718293a4b5c6d7e8f901234567';
    private const FUTURE = 4102444800; // 2100-01-01

    public function testIssuedTokenVerifiesForTheSameFileAndReturnsThePreviewId(): void
    {
        $token = PreviewToken::issue(self::PREVIEW_ID, self::SHA, self::FUTURE, self::SECRET);

        $id = PreviewToken::verify($token, self::SHA, self::SECRET, 1000);

        self::assertSame(self::PREVIEW_ID, $id);
    }

    public function testTokenIsRefusedWhenTheFileHashDiffers(): void
    {
        $token = PreviewToken::issue(self::PREVIEW_ID, self::SHA, self::FUTURE, self::SECRET);

        $this->expectException(TokenRefused::class);
        PreviewToken::verify($token, 'b' . substr(self::SHA, 1), self::SECRET, 1000);
    }

    public function testTokenIsRefusedWhenAnyPartIsAltered(): void
    {
        $token = PreviewToken::issue(self::PREVIEW_ID, self::SHA, self::FUTURE, self::SECRET);
        // Flip one hex character of the hmac.
        $altered = substr($token, 0, -1) . (str_ends_with($token, 'a') ? 'b' : 'a');

        $this->expectException(TokenRefused::class);
        PreviewToken::verify($altered, self::SHA, self::SECRET, 1000);
    }

    public function testExpiredTokenIsRefusedOnlyAfterTheHmacMatches(): void
    {
        $expired = 1;
        $authentic = PreviewToken::issue(self::PREVIEW_ID, self::SHA, $expired, self::SECRET);
        try {
            PreviewToken::verify($authentic, self::SHA, self::SECRET, 1000);
            self::fail('Expected TokenRefused');
        } catch (TokenRefused $e) {
            self::assertStringContainsStringIgnoringCase('expired', $e->getMessage());
        }

        $forged = self::PREVIEW_ID . '.' . $expired . '.' . str_repeat('0', 64);
        try {
            PreviewToken::verify($forged, self::SHA, self::SECRET, 1000);
            self::fail('Expected TokenRefused');
        } catch (TokenRefused $e) {
            self::assertStringContainsStringIgnoringCase('altered', $e->getMessage());
        }
    }

    public function testMalformedTokenIsRefused(): void
    {
        foreach (['', 'onlyonepart', 'a.b', 'a.b.c.d', 'not-a-uuid.1.' . str_repeat('a', 64)] as $bad) {
            try {
                PreviewToken::verify($bad, self::SHA, self::SECRET, 1000);
                self::fail('Expected TokenRefused for: ' . $bad);
            } catch (TokenRefused $e) {
                self::assertStringContainsStringIgnoringCase('malformed', $e->getMessage());
            }
        }
    }

    public function testRefusalMessagesNeverContainTheSecret(): void
    {
        $token = PreviewToken::issue(self::PREVIEW_ID, self::SHA, 1, self::SECRET);
        try {
            PreviewToken::verify($token, 'c' . substr(self::SHA, 1), self::SECRET, 1000);
            self::fail('Expected TokenRefused');
        } catch (TokenRefused $e) {
            self::assertStringNotContainsString(self::SECRET, $e->getMessage());
        }
    }
}
