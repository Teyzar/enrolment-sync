<?php

declare(strict_types=1);

namespace EnrolmentSync\Database;

use PDO;
use PDOException;

final class ConnectionFactory
{
    public function open(DatabaseConfig $config): PDO
    {
        $dsn = sprintf(
            'pgsql:host=%s;port=%d;dbname=%s',
            $config->host,
            $config->port,
            $config->database,
        );

        try {
            return new PDO($dsn, $config->user, $config->password, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        } catch (PDOException $error) {
            throw new DatabaseException('Unable to connect to PostgreSQL.', 0, $error);
        }
    }
}
