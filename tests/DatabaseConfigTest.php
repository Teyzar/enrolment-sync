<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests;

use EnrolmentSync\Database\DatabaseConfig;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class DatabaseConfigTest extends TestCase
{
    public function testMissingVariablesUseTheComposeDefaults(): void
    {
        $config = DatabaseConfig::fromEnvironment([]);

        self::assertSame('127.0.0.1', $config->host);
        self::assertSame(5432, $config->port);
        self::assertSame('sync', $config->database);
        self::assertSame('sync', $config->user);
        self::assertSame('sync', $config->password);
    }

    public function testExplicitSettingsOverrideTheDefaults(): void
    {
        $config = DatabaseConfig::fromEnvironment([
            'DB_HOST' => 'db',
            'DB_PORT' => '5433',
            'DB_NAME' => 'sync_test',
            'DB_USER' => 'enrol',
            'DB_PASSWORD' => '',
        ]);

        self::assertSame('db', $config->host);
        self::assertSame(5433, $config->port);
        self::assertSame('sync_test', $config->database);
        self::assertSame('enrol', $config->user);
        self::assertSame('', $config->password);
    }

    public function testAPartialOverrideLeavesTheOtherDefaultsInPlace(): void
    {
        $config = DatabaseConfig::fromEnvironment([
            'DB_HOST' => 'db',
            'DB_NAME' => 'enrolments',
        ]);

        self::assertSame('db', $config->host);
        self::assertSame(5432, $config->port);
        self::assertSame('enrolments', $config->database);
        self::assertSame('sync', $config->user);
        self::assertSame('sync', $config->password);
    }

    public function testADatabaseNameThatIsNotAnIdentifierIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        DatabaseConfig::fromEnvironment(['DB_NAME' => 'sync;drop']);
    }
}
