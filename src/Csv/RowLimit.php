<?php

declare(strict_types=1);

namespace EnrolmentSync\Csv;

/**
 * The 200,000 data-row cap (SEC-02, D-27), counted while streaming through the
 * same CsvReader rows() used everywhere, so CLI (exit 3) and HTTP (422) share one
 * limit. Blank records are not counted (rows() skips them); the header is not a
 * data row. Stops as soon as the count exceeds the cap.
 */
final class RowLimit
{
    public const MAX_DATA_ROWS = 200000;

    public static function assertWithin(string $path, int $max = self::MAX_DATA_ROWS): void
    {
        $count = 0;
        foreach ((new CsvReader($path))->rows() as $ignored) {
            $count++;
            if ($count > $max) {
                throw FileError::because(sprintf(
                    'The file has more than %s data rows and must be split.',
                    number_format($max),
                ));
            }
        }
    }
}
