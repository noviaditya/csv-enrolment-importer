<?php

declare(strict_types=1);

namespace EnrolmentSync\Config;

/**
 * Environment-only configuration. There are no defaults in PHP: every value
 * must be supplied by the environment (defaults live in docker-compose.yml).
 */
final class Config
{
    /**
     * @param array<string, string> $env
     */
    public function __construct(private readonly array $env)
    {
    }

    public static function fromEnvironment(): self
    {
        /** @var array<string, string> $env */
        $env = getenv();

        return new self($env);
    }

    public function dbHost(): string
    {
        return $this->require('DB_HOST');
    }

    public function dbPort(): int
    {
        return $this->requireInt('DB_PORT');
    }

    public function dbName(): string
    {
        return $this->require('DB_NAME');
    }

    public function dbUser(): string
    {
        return $this->require('DB_USER');
    }

    public function dbPassword(): string
    {
        return $this->require('DB_PASSWORD');
    }

    public function uploadDir(): string
    {
        return $this->require('UPLOAD_DIR');
    }

    public function previewTtlSeconds(): int
    {
        return $this->requireInt('PREVIEW_TTL_SECONDS');
    }

    public function mcpTokenSecret(): string
    {
        return $this->require('MCP_TOKEN_SECRET');
    }

    private function require(string $name): string
    {
        if (!array_key_exists($name, $this->env) || $this->env[$name] === '') {
            throw new ConfigError(sprintf('Environment variable %s is not set or is empty', $name));
        }

        return $this->env[$name];
    }

    private function requireInt(string $name): int
    {
        $value = $this->require($name);

        if (preg_match('/^-?[0-9]+$/', $value) !== 1) {
            throw new ConfigError(sprintf('Environment variable %s must be a base-10 integer', $name));
        }

        return (int) $value;
    }
}
