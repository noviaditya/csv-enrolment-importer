<?php

declare(strict_types=1);

namespace EnrolmentSync\Csv;

/**
 * UTF-8 pass-through, Windows-1252 transcode with one recorded warning, a
 * FileError for anything else (CSV-03, D-09). A NUL byte means binary content.
 */
final class EncodingGuard
{
    /** Bytes that are undefined in Windows-1252. */
    private const UNDEFINED = ["\x81", "\x8D", "\x8F", "\x90", "\x9D"];

    private ?string $warning = null;

    public function guard(string $raw, int $record): string
    {
        if (str_contains($raw, "\x00")) {
            throw FileError::because(
                sprintf('The file looks binary (NUL byte in record %d)', $record)
            );
        }

        if (mb_check_encoding($raw, 'UTF-8')) {
            return $raw;
        }

        foreach (self::UNDEFINED as $byte) {
            if (str_contains($raw, $byte)) {
                throw FileError::because(
                    sprintf('Record %d is neither valid UTF-8 nor Windows-1252', $record)
                );
            }
        }

        if ($this->warning === null) {
            $this->warning = sprintf(
                'Text was not valid UTF-8 and was read as Windows-1252 (first seen in record %d)',
                $record,
            );
        }

        return mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
    }

    /**
     * @return list<string>
     */
    public function warnings(): array
    {
        return $this->warning === null ? [] : [$this->warning];
    }
}
