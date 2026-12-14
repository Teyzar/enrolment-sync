<?php

declare(strict_types=1);

use EnrolmentSync\Http\EnrolmentApi;

require dirname(__DIR__) . '/vendor/autoload.php';

ini_set('display_errors', '0');
ini_set('html_errors', '0');

(new EnrolmentApi())->handle();
