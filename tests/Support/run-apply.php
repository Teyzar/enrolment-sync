<?php

declare(strict_types=1);

use EnrolmentSync\Database\ConnectionFactory;
use EnrolmentSync\Database\DatabaseConfig;
use EnrolmentSync\Database\EnrolmentSchema;
use EnrolmentSync\Import\EnrolmentApply;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$sessionId = $argv[1] ?? '';
if ($sessionId === '') {
    fwrite(STDERR, "Import session id is required.\n");
    exit(1);
}

$config = DatabaseConfig::fromServer();
if (!str_ends_with($config->database, '_test')) {
    fwrite(STDERR, "Refusing to apply into a non-test database.\n");
    exit(1);
}

$pdo = (new ConnectionFactory())->open($config);
(new EnrolmentSchema())->create($pdo);
(new EnrolmentApply($pdo))->apply($sessionId);
echo "ok\n";
