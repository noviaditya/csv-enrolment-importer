<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

final readonly class Response implements SendableResponse
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public int $status,
        public array $headers,
        public string $body,
    ) {
    }

    /**
     * @param array<array-key, mixed> $data
     * @param array<string, string> $extraHeaders
     */
    public static function json(int $status, array $data, array $extraHeaders = []): self
    {
        return new self(
            $status,
            [
                'Content-Type' => 'application/json',
                'X-Content-Type-Options' => 'nosniff',
            ] + $extraHeaders,
            json_encode($data, JSON_THROW_ON_ERROR),
        );
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }
        echo $this->body;
    }
}
