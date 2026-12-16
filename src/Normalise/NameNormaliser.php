<?php

declare(strict_types=1);

namespace EnrolmentSync\Normalise;

/**
 * Display-name rule (VAL-02, D-15): trim, NFC, strip control/zero-width chars,
 * collapse whitespace, title-case only when entirely lower or upper.
 */
final class NameNormaliser
{
    /** @var list<string> */
    private const PARTICLES = ['van', 'de', 'la'];

    public static function normalise(string $raw): string
    {
        $composed = \Normalizer::normalize(trim($raw), \Normalizer::FORM_C);
        if ($composed === false) {
            return '';
        }

        $cleaned = preg_replace(
            '/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{200B}-\x{200D}\x{2060}\x{FEFF}]/u',
            '',
            $composed,
        );
        $cleaned = is_string($cleaned) ? $cleaned : '';
        $collapsed = preg_replace('/\s+/u', ' ', $cleaned);
        $name = trim(is_string($collapsed) ? $collapsed : '');

        if ($name === '' || !self::isUniformlyCased($name)) {
            return $name;
        }

        return self::titleCase($name);
    }

    private static function isUniformlyCased(string $name): bool
    {
        return $name === mb_strtolower($name, 'UTF-8') || $name === mb_strtoupper($name, 'UTF-8');
    }

    private static function titleCase(string $name): string
    {
        $lower = mb_strtolower($name, 'UTF-8');
        $words = explode(' ', $lower);
        $result = [];

        foreach ($words as $index => $word) {
            $parts = preg_split('/([-\'])/u', $word, -1, PREG_SPLIT_DELIM_CAPTURE);
            if ($parts === false) {
                $result[] = self::capitaliseFirst($word);
                continue;
            }

            foreach ($parts as $partIndex => $part) {
                if ($part === '' || $part === '-' || $part === "'") {
                    continue;
                }
                if ($index > 0 && $partIndex === 0 && in_array($part, self::PARTICLES, true)) {
                    continue;
                }
                $parts[$partIndex] = self::capitaliseFirst($part);
            }

            $result[] = implode('', $parts);
        }

        return implode(' ', $result);
    }

    private static function capitaliseFirst(string $part): string
    {
        if ($part === '') {
            return '';
        }

        $first = mb_substr($part, 1, null, 'UTF-8');

        return mb_strtoupper(mb_substr($part, 0, 1, 'UTF-8'), 'UTF-8') . $first;
    }
}
