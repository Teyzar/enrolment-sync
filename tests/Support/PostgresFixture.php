<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

use EnrolmentSync\Database\ConnectionFactory;
use EnrolmentSync\Database\DatabaseConfig;
use EnrolmentSync\Database\EnrolmentSchema;
use PDO;
use RuntimeException;

final class PostgresFixture
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }

        $config = DatabaseConfig::fromServer();
        self::ensureDatabase($config);
        $pdo = (new ConnectionFactory())->open($config);
        (new EnrolmentSchema())->create($pdo);
        self::$pdo = $pdo;

        return $pdo;
    }

    public static function reset(PDO $pdo): void
    {
        $database = $pdo->query('SELECT current_database()')->fetchColumn();
        if (!is_string($database) || !str_ends_with($database, '_test')) {
            throw new RuntimeException('Refusing to reset a non-test database.');
        }

        $pdo->exec('TRUNCATE TABLE staged_enrolment_rows, import_sessions, enrolments');
    }

    private static function ensureDatabase(DatabaseConfig $config): void
    {
        $maintenance = new DatabaseConfig(
            $config->host,
            $config->port,
            'postgres',
            $config->user,
            $config->password,
        );
        $pdo = (new ConnectionFactory())->open($maintenance);
        $statement = $pdo->prepare('SELECT 1 FROM pg_database WHERE datname = ?');
        $statement->execute([$config->database]);
        if ($statement->fetchColumn() !== false) {
            return;
        }

        $pdo->exec('CREATE DATABASE ' . $config->database);
    }
}
