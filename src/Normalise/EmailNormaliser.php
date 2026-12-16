<?php

declare(strict_types=1);

namespace EnrolmentSync\Normalise;

/**
 * Pure email rule (VAL-01, D-16): trim, NFC, lowercase, then the shape and
 * length checks. No plus-tag or dot stripping; a non-ASCII domain is invalid.
 */
final class EmailNormaliser
{
    public static function normalise(string $raw): ?string
    {
        $combining = \Normalizer::normalize(trim($raw), \Normalizer::FORM_C);
        if ($combining === false) {
            return null;
        }

        $email = mb_strtolower($combining, 'UTF-8');

        return self::isValid($email) ? $email : null;
    }

    private static function isValid(string $email): bool
    {
        if (substr_count($email, '@') !== 1) {
            return false;
        }

        [$local, $domain] = explode('@', $email, 2);

        if ($local === '' || $domain === '') {
            return false;
        }
        if (strlen($local) > 64 || strlen($email) > 254) {
            return false;
        }
        if ($domain[0] === '.' || $domain[strlen($domain) - 1] === '.' || !str_contains($domain, '.')) {
            return false;
        }
        if (preg_match('/[\s<>]/', $email) === 1 || str_starts_with($email, 'mailto:')) {
            return false;
        }
        if (preg_match('/[^\x00-\x7F]/', $domain) === 1) {
            return false;
        }

        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }
}
