<?php

declare(strict_types=1);

/**
 * Deterministic streaming generator for large messy CSV files (PERF-01).
 *
 * Usage: php tools/gen_large.php [--rows=N] [--seed=N] [--out=PATH]
 *
 * Every field of row n is derived from pure hash functions of (seed, n, salt),
 * never from random generators or the clock, so a given seed always produces a
 * byte-identical file.
 * Output is written one fputcsv line at a time so memory does not grow with N.
 */

const HEADER = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,'
    . 'source_updated_at,notes';

const FIRST_NAMES = ['Ann', 'Bob', 'Cy', 'Dee', 'Eve', 'Finn', 'Gus', 'Hana'];
const LAST_NAMES = ['Lee', 'Patel', 'Tran', 'O\'Brien', 'Kowalski', 'Smith', 'Garcia', 'Nakamura'];
const COURSES = ['CS101', 'MATH200', 'ENG120', 'BIO150', 'PHY210', 'HIST310'];
const ROLES = ['student', 'teacher', 'assistant'];
const STATUSES = ['active', 'suspended'];

/**
 * Deterministic 0..9999 value from (seed, n, salt).
 */
function bucket(int $seed, int $n, string $salt): int
{
    $hex = substr(md5($seed . ':' . $n . ':' . $salt), 0, 8);

    return (int) hexdec($hex) % 10000;
}

function pick(array $values, int $seed, int $n, string $salt): string
{
    return $values[bucket($seed, $n, $salt) % count($values)];
}

/**
 * A valid Pacific/Auckland local datetime string; given a UTC hour offset it maps
 * back to a local wall time in the familiar YYYY-MM-DDTHH:MM:SS shape.
 */
function localTimestamp(int $dayOffset, int $hour): string
{
    $base = (new DateTimeImmutable('2026-03-01T00:00:00', new DateTimeZone('Pacific/Auckland')))
        ->modify(sprintf('+%d days +%d hours', $dayOffset, $hour));

    return $base->format('Y-m-d\TH:i:s');
}

function usage(): void
{
    fwrite(STDERR, "Usage: php tools/gen_large.php [--rows=N] [--seed=N] [--out=PATH]\n");
    fwrite(STDERR, "  --rows=N    number of data rows (default: 200000)\n");
    fwrite(STDERR, "  --seed=N    seed so a given seed is byte-identical (default: 1)\n");
    fwrite(STDERR, "  --out=PATH  output file (default: stdout)\n");
}

/**
 * @param list<string> $argv
 * @return array{rows: int, seed: int, out: ?string}
 */
function parseArgs(array $argv): array
{
    $rows = 200000;
    $seed = 1;
    $out = null;

    foreach (array_slice($argv, 1) as $arg) {
        if (str_starts_with($arg, '--rows=')) {
            $value = substr($arg, 7);
            if (preg_match('/^[0-9]+$/', $value) !== 1) {
                throw new InvalidArgumentException('--rows must be a non-negative integer');
            }
            $rows = (int) $value;
        } elseif (str_starts_with($arg, '--seed=')) {
            $value = substr($arg, 7);
            if (preg_match('/^-?[0-9]+$/', $value) !== 1) {
                throw new InvalidArgumentException('--seed must be an integer');
            }
            $seed = (int) $value;
        } elseif (str_starts_with($arg, '--out=')) {
            $out = substr($arg, 6);
            if ($out === '') {
                throw new InvalidArgumentException('--out requires a path');
            }
        } else {
            throw new InvalidArgumentException(sprintf('Unknown option: %s', $arg));
        }
    }

    return ['rows' => $rows, 'seed' => $seed, 'out' => $out];
}

/**
 * The valid baseline row for index n (no defects, unique email, valid dates).
 *
 * @return list<string>
 */
function baseRow(int $seed, int $n): array
{
    $suffix = $seed . '_' . $n;
    $email = 'user' . $suffix . '@example.com';
    $first = pick(FIRST_NAMES, $seed, $n, 'first');
    $last = pick(LAST_NAMES, $seed, $n, 'last');
    $course = pick(COURSES, $seed, $n, 'course');
    $role = pick(ROLES, $seed, $n, 'role');
    $status = pick(STATUSES, $seed, $n, 'status');
    $startOffset = bucket($seed, $n, 'sday') % 30 + 1;
    $endOffset = $startOffset + bucket($seed, $n, 'eday') % 60 + 30;
    $sourceDay = 10 + bucket($seed, $n, 'srcd') % 100;

    return [
        $email,
        $first,
        $last,
        $course,
        $role,
        localTimestamp($startOffset, 9 + bucket($seed, $n, 'sh') % 8),
        localTimestamp($endOffset, 9 + bucket($seed, $n, 'eh') % 8),
        $status,
        localTimestamp($sourceDay, 8),
        '',
    ];
}

/**
 * Build a CSV row (list of cells) for index n. Deterministic in (seed, n).
 *
 * @return list<string>
 */
function buildRow(int $seed, int $n): array
{
    // Every kind is forced into the first handful of rows so a 5,000-row prefix
    // already exercises all of them.
    $forced = $n <= 20;
    $kind = $forced ? $n % 10 : bucket($seed, $n, 'kind') % 100;

    $row = baseRow($seed, $n);

    if ($forced) {
        return applyForcedDefect($row, $kind, $seed, $n);
    }

    if ($kind < 2) {
        // Defect (~2%): pick one of the defect kinds.
        return applyForcedDefect($row, 1 + (bucket($seed, $n, 'defect') % 8), $seed, $n);
    }
    if ($kind < 4) {
        // Duplicate (~2%): repeat an earlier valid row's values. Use a fixed valid
        // base index so this never recurses through another duplicate.
        $base = 21 + (bucket($seed, $n, 'dupi') % 100);
        $prior = baseRow($seed, $base);
        $variant = bucket($seed, $n, 'dupv') % 3;
        if ($variant === 0) {
            return $prior;
        }
        $dup = $prior;
        $dup[8] = localTimestamp($variant === 1 ? 300 : 1, 8);
        return $dup;
    }
    if ($kind < 5) {
        // Role conflict (~1%): same person and course, two roles across two rows.
        $row[4] = ROLES[$n % 2];
        return $row;
    }

    return $row;
}

/**
 * @param list<string> $row
 * @return list<string>
 */
function applyForcedDefect(array $row, int $kind, int $seed, int $n): array
{
    return match ($kind) {
        1 => [withInvalidEmail($row[0]), $row[1], $row[2], $row[3], $row[4], $row[5], $row[6], $row[7], $row[8], $row[9]],
        2 => [$row[0], '', $row[2], $row[3], $row[4], $row[5], $row[6], $row[7], $row[8], $row[9]],
        3 => [$row[0], $row[1], $row[2], $row[3], 'professor', $row[5], $row[6], $row[7], $row[8], $row[9]],
        4 => dateBad($row),
        5 => dstGap($row),
        6 => endsBeforeStart($row),
        7 => paddedOrCased($row, $seed, $n),
        8 => ambiguousDst($row),
        9 => [
            strtoupper($row[0]),
            strtoupper($row[1]),
            strtoupper($row[2]),
            strtolower($row[3]),
            strtoupper($row[4]),
            $row[5],
            $row[6],
            strtoupper($row[7]),
            $row[8],
            $row[9],
        ],
        default => $row,
    };
}

function withInvalidEmail(string $email): string
{
    return str_replace('@', '@@', $email);
}

/**
 * @param list<string> $row
 * @return list<string>
 */
function dateBad(array $row): array
{
    $row[5] = '2026-02-30T09:00:00';
    return $row;
}

/**
 * @param list<string> $row
 * @return list<string>
 */
function dstGap(array $row): array
{
    // 02:30 on 2026-09-27 does not exist in Pacific/Auckland (spring forward).
    $row[5] = '2026-09-27 02:30:00';
    return $row;
}

/**
 * @param list<string> $row
 * @return list<string>
 */
function endsBeforeStart(array $row): array
{
    $row[6] = localTimestamp(1, 9);
    $row[5] = localTimestamp(40, 9);
    return $row;
}

/**
 * @param list<string> $row
 * @return list<string>
 */
function paddedOrCased(array $row, int $seed, int $n): array
{
    $mode = bucket($seed, $n, 'pad') % 3;
    if ($mode === 0) {
        $row[1] = '  ' . strtolower($row[1]) . '  ';
    } elseif ($mode === 1) {
        $row[2] = strtoupper($row[2]);
    } else {
        $row[4] = '  ' . strtoupper($row[4]) . ' ';
    }
    return $row;
}

/**
 * @param list<string> $row
 * @return list<string>
 */
function ambiguousDst(array $row): array
{
    // 02:30 on 2026-04-05 occurs twice in Pacific/Auckland (fall back); the first
    // occurrence applies, so the row stays valid.
    $row[5] = '2026-04-05 02:30:00';
    return $row;
}

try {
    $options = parseArgs($argv);
} catch (InvalidArgumentException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    usage();
    exit(2);
}

$handle = $options['out'] === null ? STDOUT : @fopen($options['out'], 'wb');
if ($handle === false) {
    fwrite(STDERR, sprintf("Could not open output file: %s\n", (string) $options['out']));
    exit(1);
}

fputcsv($handle, explode(',', HEADER), ',', '"', '');
for ($n = 1; $n <= $options['rows']; $n++) {
    fputcsv($handle, buildRow($options['seed'], $n), ',', '"', '');
}
if ($options['out'] !== null) {
    fclose($handle);
}
