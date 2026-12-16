<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Config\Config;
use EnrolmentSync\Config\ConfigError;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    /**
     * @return array<string, string>
     */
    private static function validEnvironment(): array
    {
        return [
            'DB_HOST' => 'db',
            'DB_PORT' => '5432',
            'DB_USER' => 'sync',
            'DB_PASSWORD' => 'sync',
            'DB_NAME' => 'sync',
            'UPLOAD_DIR' => '/app/var/uploads',
            'PREVIEW_TTL_SECONDS' => '3600',
            'MCP_TOKEN_SECRET' => 'dev-only-change-me',
        ];
    }

    public function testMissingVariableThrowsConfigErrorNamingIt(): void
    {
        $env = self::validEnvironment();
        unset($env['DB_HOST']);

        $this->expectException(ConfigError::class);
        $this->expectExceptionMessage('DB_HOST');

        (new Config($env))->dbHost();
    }

    public function testEmptyVariableIsTreatedAsMissing(): void
    {
        $env = self::validEnvironment();
        $env['UPLOAD_DIR'] = '';

        $this->expectException(ConfigError::class);
        $this->expectExceptionMessage('UPLOAD_DIR');

        (new Config($env))->uploadDir();
    }

    public function testPortAndTtlAreReturnedAsIntegers(): void
    {
        $config = new Config(self::validEnvironment());

        self::assertSame(5432, $config->dbPort());
        self::assertSame(3600, $config->previewTtlSeconds());
    }

    public function testNonNumericPortThrowsConfigError(): void
    {
        $env = self::validEnvironment();
        $env['DB_PORT'] = 'not-a-port';

        $this->expectException(ConfigError::class);
        $this->expectExceptionMessage('DB_PORT');

        (new Config($env))->dbPort();
    }

    public function testNoAccessorInventsADefaultWhenTheEnvironmentIsEmpty(): void
    {
        $config = new Config([]);

        $accessors = [
            'dbHost' => static fn (): mixed => $config->dbHost(),
            'dbPort' => static fn (): mixed => $config->dbPort(),
            'dbName' => static fn (): mixed => $config->dbName(),
            'dbUser' => static fn (): mixed => $config->dbUser(),
            'dbPassword' => static fn (): mixed => $config->dbPassword(),
            'uploadDir' => static fn (): mixed => $config->uploadDir(),
            'previewTtlSeconds' => static fn (): mixed => $config->previewTtlSeconds(),
            'mcpTokenSecret' => static fn (): mixed => $config->mcpTokenSecret(),
        ];

        foreach ($accessors as $name => $accessor) {
            try {
                $accessor();
                self::fail(sprintf('Accessor %s returned a value from an empty environment', $name));
            } catch (ConfigError) {
                self::addToAssertionCount(1);
            }
        }
    }
}
