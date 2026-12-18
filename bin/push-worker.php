<?php

declare(strict_types=1);

use App\Core\Database;
use App\Services\PushWorkerService;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This worker must be run from the command line.');
}

define('ROOT_PATH', dirname(__DIR__));

require_once ROOT_PATH . '/app/Core/Config.php';
require_once ROOT_PATH . '/app/Core/Database.php';
require_once ROOT_PATH . '/app/Services/PushWorkerService.php';

/** Keep scheduled deliveries consistent with the central panel. **/
date_default_timezone_set('America/Sao_Paulo');

/** Docker uses continuous processing; cron can run a single batch without --loop. **/
$loop = in_array('--loop', $argv, true);

try {
    /** Reuse the existing central connection and delivery processing rules. **/
    $worker = new PushWorkerService(Database::getManagerConnection());

    do {
        /** Avoid polling an empty queue continuously. **/
        $processed = $worker->runBatch();

        if ($loop && $processed === 0) {
            sleep(5);
        }
    } while ($loop);
} catch (Throwable $exception) {
    // Do not expose subscription endpoints, keys or database credentials in logs.
    fwrite(STDERR, "Push worker failed. Check the database and push service configuration.\n");
    exit(1);
}
