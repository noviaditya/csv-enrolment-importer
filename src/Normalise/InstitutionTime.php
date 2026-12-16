<?php

declare(strict_types=1);

namespace EnrolmentSync\Normalise;

/**
 * Strict Pacific/Auckland local time to UTC. Nonexistent (DST gap) is rejected;
 * an ambiguous (fall-back overlap) resolves to the first occurrence (D-04, D-05).
 */
final class InstitutionTime
{
    private const ZONE = 'Pacific/Auckland';
    private const SHAPE = '/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2}))?$/';

    public static function toUtc(string $local): ?\DateTimeImmutable
    {
        $trimmed = trim($local);
        if (preg_match(self::SHAPE, $trimmed, $m) !== 1) {
            return null;
        }

        $year = (int) $m[1];
        $month = (int) $m[2];
        $day = (int) $m[3];
        $hour = (int) $m[4];
        $minute = (int) $m[5];
        $second = ($m[6] ?? '') === '' ? 0 : (int) $m[6];

        if (!checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59) {
            return null;
        }

        $wall = sprintf('%04d-%02d-%02d %02d:%02d:%02d', $year, $month, $day, $hour, $minute, $second);
        $utc = new \DateTimeZone('UTC');
        $zone = new \DateTimeZone(self::ZONE);
        $candidates = [];

        foreach (['13:00', '12:00'] as $offset) {
            $candidate = new \DateTimeImmutable($wall . '+' . $offset, $utc);
            if ($candidate->setTimezone($zone)->format('Y-m-d H:i:s') === $wall) {
                $candidates[] = $candidate;
            }
        }

        if ($candidates === []) {
            return null;
        }

        // Overlap: keep the earlier instant, which is the first occurrence (D-05).
        return $candidates[0]->getTimestamp() <= $candidates[count($candidates) - 1]->getTimestamp()
            ? $candidates[0]->setTimezone($utc)
            : $candidates[count($candidates) - 1]->setTimezone($utc);
    }
}
