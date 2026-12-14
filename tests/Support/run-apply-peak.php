<?php

declare(strict_types=1);

use EnrolmentSync\Database\ConnectionFactory;
use EnrolmentSync\Database\DatabaseConfig;
use EnrolmentSync\Database\EnrolmentSchema;
use EnrolmentSync\Import\EnrolmentApply;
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
    fwrite(STDERR, "Refusing to apply into a non-test database.\n");
    exit(1);
}

$pdo = (new ConnectionFactory())->open($config);
(new EnrolmentSchema())->create($pdo);
$session = (new EnrolmentPreviewer($pdo))->prepare($path);
$peakBeforeApply = memory_get_peak_usage(true);
$apply = new EnrolmentApply($pdo);
$apply->apply($session->id);

$creates = 0;
$total = 0;
try {
    foreach ($apply->each($session->id) as $row) {
        $total++;
        if ($row->action === PreviewAction::Create) {
            $creates++;
        }
    }
} finally {
    $pdo->exec('TRUNCATE TABLE staged_enrolment_rows, import_sessions, enrolments');
}

echo 'creates=' . $creates
    . ' total=' . $total
    . ' peak_before_apply=' . $peakBeforeApply
    . ' peak_bytes=' . memory_get_peak_usage(true)
    . PHP_EOL;
