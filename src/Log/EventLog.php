<?php

declare(strict_types=1);

namespace EnrolmentSync\Log;

/**
 * Structured JSON-lines logger (OBS-01). Writes one compact object per line to
 * the given stream (the CLI passes STDERR); never logs row contents or emails.
 */
final class EventLog
{
    /**
     * @param resource $stream
     */
    public function __construct(private readonly mixed $stream)
    {
    }

    /**
     * @param array<string, scalar|array<string, int>|null> $context
     */
    public function event(string $name, array $context = []): void
    {
        $level = str_ends_with($name, '.failed') ? 'error' : 'info';
        $payload = [
            'ts' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z'),
            'level' => $level,
            'event' => $name,
        ] + $context;

        $line = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        fwrite($this->stream, $line . "\n");
    }

    /**
     * Duration in milliseconds since the given hrtime(true) value and the peak
     * bytes allocated (the figure the 128M memory_limit is checked against).
     *
     * @return array{duration_ms: int, peak_memory_bytes: int}
     */
    public static function runMetrics(int $startedHrtimeNs): array
    {
        return [
            'duration_ms' => (int) round((hrtime(true) - $startedHrtimeNs) / 1_000_000),
            'peak_memory_bytes' => memory_get_peak_usage(true),
        ];
    }
}
