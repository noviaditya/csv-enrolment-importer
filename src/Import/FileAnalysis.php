<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Csv\FileError;
use EnrolmentSync\Domain\NormalisedRow;
use EnrolmentSync\Domain\Role;

/**
 * Compact pass-1 map: a 20-byte raw key to one packed int.
 *
 * Packed layout (63 bits):
 *   bit 0       conflict flag (more than one distinct role seen for the key)
 *   bits 1-2    first role (student 0, teacher 1, assistant 2)
 *   bits 3-26   first line (24 bits)
 *   bits 27-62  first source timestamp offset by 2^35 (UTC epoch seconds)
 *
 * That keeps 200,000 keys near 25 MB (CLS-01).
 */
final class FileAnalysis
{
    private const TS_OFFSET = 34359738368; // 2^35
    private const MAX_LINE = 16777215;     // 2^24 - 1

    /** @var array<string, int> */
    private array $entries = [];

    public function record(NormalisedRow $row): void
    {
        $key = self::key($row->email, $row->courseCode);
        $roleCode = self::roleCode($row->role);

        if (!array_key_exists($key, $this->entries)) {
            if ($row->line > self::MAX_LINE) {
                throw FileError::because('The file has too many records (more than 16 million)');
            }
            $ts = $row->sourceUpdatedAt->getTimestamp() + self::TS_OFFSET;
            $this->entries[$key] = ($roleCode << 1) | ($row->line << 3) | ($ts << 27);

            return;
        }

        $packed = $this->entries[$key];
        $firstRole = ($packed >> 1) & 0b11;
        if ($firstRole !== $roleCode) {
            $this->entries[$key] = $packed | 1;
        }
    }

    public function firstLine(NormalisedRow $row): int
    {
        return ($this->entries[self::key($row->email, $row->courseCode)] >> 3) & self::MAX_LINE;
    }

    public function firstRole(NormalisedRow $row): Role
    {
        $code = ($this->entries[self::key($row->email, $row->courseCode)] >> 1) & 0b11;

        return match ($code) {
            0 => Role::Student,
            1 => Role::Teacher,
            default => Role::Assistant,
        };
    }

    public function firstSourceTimestamp(NormalisedRow $row): int
    {
        $ts = ($this->entries[self::key($row->email, $row->courseCode)] >> 27) & 0xFFFFFFFFF;

        return $ts - self::TS_OFFSET;
    }

    public function isConflict(NormalisedRow $row): bool
    {
        return ($this->entries[self::key($row->email, $row->courseCode)] & 1) === 1;
    }

    public function count(): int
    {
        return count($this->entries);
    }

    private static function key(string $email, string $courseCode): string
    {
        return sha1($email . '|' . $courseCode, true);
    }

    private static function roleCode(Role $role): int
    {
        return match ($role) {
            Role::Student => 0,
            Role::Teacher => 1,
            Role::Assistant => 2,
        };
    }
}
