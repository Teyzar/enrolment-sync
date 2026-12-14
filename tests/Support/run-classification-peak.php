<?php

declare(strict_types=1);

use EnrolmentSync\Database\ConnectionFactory;
use EnrolmentSync\Database\DatabaseConfig;
use EnrolmentSync\Database\EnrolmentSchema;
use EnrolmentSync\Import\EnrolmentPreviewer;
use EnrolmentSync\Import\PreviewAction;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$path = $argv[1] ?? '';
if ($path === '' || !is_file($path)) {
    fwrite(STDERR, "CSV path is required.\n");
    exit(1);
}

$config = DatabaseConfig::fromServer();
if (!str_ends_with($config->database, '_test')) {
    fwrite(STDERR, "Refusing to classify into a non-test database.\n");
    exit(1);
}

$pdo = (new ConnectionFactory())->open($config);
(new EnrolmentSchema())->create($pdo);
$previewer = new EnrolmentPreviewer($pdo);
$session = $previewer->prepare($path);

$creates = 0;
$total = 0;
try {
    foreach ($previewer->each($session->id) as $row) {
        $total++;
        if ($row->action === PreviewAction::Create) {
            $creates++;
        }
    }
} finally {
    $delete = $pdo->prepare('DELETE FROM import_sessions WHERE id = CAST(? AS uuid)');
    $delete->execute([$session->id]);
}

echo 'creates=' . $creates . ' total=' . $total . ' peak_bytes=' . memory_get_peak_usage(true) . PHP_EOL;
