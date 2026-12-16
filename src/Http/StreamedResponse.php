<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

/**
 * A response that streams its body from a writer callable (API-04). Status and
 * headers are fixed at construction so every check that can change them must
 * happen before this object is created. If the writer throws mid-stream the status
 * cannot change any more; only the exception class is logged and the body stops.
 */
final class StreamedResponse implements SendableResponse
{
    /**
     * @param array<string, string> $headers
     * @param callable(resource): void $writer
     */
    public function __construct(
        private readonly int $status,
        private readonly array $headers,
        private readonly mixed $writer,
    ) {
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }

        $output = fopen('php://output', 'wb');
        if ($output === false) {
            return;
        }

        try {
            ($this->writer)($output);
        } catch (\Throwable $e) {
            error_log($e::class);
        } finally {
            fclose($output);
            flush();
        }
    }
}
