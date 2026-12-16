<?php

declare(strict_types=1);

namespace EnrolmentSync\Mcp;

/**
 * A token was refused (malformed, wrong file, altered or expired). The message is
 * a one-sentence explanation for an agent and never carries the secret or the
 * expected hmac (T-6-01, T-6-11).
 */
final class TokenRefused extends \RuntimeException
{
    public static function because(string $message): self
    {
        return new self($message);
    }
}
