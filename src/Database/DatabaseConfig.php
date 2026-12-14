<?php

declare(strict_types=1);

namespace EnrolmentSync\Database;

use InvalidArgumentException;

/**
 * Connection settings come from the environment. Defaults match docker-compose
 * when a variable is absent; an explicit value, including an empty password, is kept.
 */
final readonly class DatabaseConfig
{
    public function __construct(
        public string $host,
        public int $port,
        public string $database,
        public string $user,
        public string $password,
    ) {
        if ($this->host === '') {
            throw new InvalidArgumentException('DB_HOST is required.');
        }

        if ($this->port < 1 || $this->port > 65535) {
            throw new InvalidArgumentException('DB_PORT must be between 1 and 65535.');
        }

        if ($this->database === '' || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $this->database) !== 1) {
            throw new InvalidArgumentException('DB_NAME must be a PostgreSQL identifier.');
        }

        if ($this->user === '') {
            throw new InvalidArgumentException('DB_USER is required.');
        }
    }

    /**
     * @param array<string, string|false|null> $environment
     */
    public static function fromEnvironment(array $environment): self
    {
        return new self(
            host: self::value($environment, 'DB_HOST', '127.0.0.1'),
            port: (int) self::value($environment, 'DB_PORT', '5432'),
            database: self::value($environment, 'DB_NAME', 'sync'),
            user: self::value($environment, 'DB_USER', 'sync'),
            password: self::value($environment, 'DB_PASSWORD', 'sync'),
        );
    }

    public static function fromServer(): self
    {
        $environment = [];
        foreach (['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASSWORD'] as $key) {
            $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
            if (is_string($value)) {
                $environment[$key] = $value;
            }
        }

        return self::fromEnvironment($environment);
    }

    /**
     * @param array<string, string|false|null> $environment
     */
    private static function value(array $environment, string $key, string $default): string
    {
        if (!array_key_exists($key, $environment) || !is_string($environment[$key])) {
            return $default;
        }

        return $environment[$key];
    }
}
