<?php

declare(strict_types=1);

namespace EnrolmentSync\Mcp;

use EnrolmentSync\Domain\Uuid;

/**
 * The human-in-the-loop token for apply_import (MCP-03, D-21): `<preview_id>.<expiry>.<hmac>`
 * where hmac = HMAC-SHA256(MCP_TOKEN_SECRET, preview_id|file_sha256|expiry). Verify
 * recomputes the hmac with the CURRENT file sha256, so a token issued for another
 * file (or a changed file) cannot verify (T-6-02).
 */
final class PreviewToken
{
    public static function issue(string $previewId, string $fileSha256, int $expiresAt, string $secret): string
    {
        $hmac = hash_hmac('sha256', $previewId . '|' . $fileSha256 . '|' . $expiresAt, $secret);

        return $previewId . '.' . $expiresAt . '.' . $hmac;
    }

    public static function verify(string $token, string $currentFileSha256, string $secret, int $now): string
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw TokenRefused::because('The token is malformed; run preview_import again.');
        }

        [$previewId, $expiresRaw, $hmac] = $parts;
        if (!Uuid::isValid($previewId) || preg_match('/^\d+$/', $expiresRaw) !== 1) {
            throw TokenRefused::because('The token is malformed; run preview_import again.');
        }

        $expected = hash_hmac('sha256', $previewId . '|' . $currentFileSha256 . '|' . $expiresRaw, $secret);
        if (!hash_equals($expected, $hmac)) {
            throw TokenRefused::because(
                'The token was issued for a different file or was altered; preview the file again.',
            );
        }

        if ((int) $expiresRaw < $now) {
            throw TokenRefused::because('The token has expired; run preview_import again.');
        }

        return $previewId;
    }
}
