<?php

declare(strict_types=1);

use EnrolmentSync\Cli\Application;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$code = (new Application())->run($argv);
fwrite(STDERR, 'peak_bytes=' . memory_get_peak_usage(true) . PHP_EOL);

exit($code);
