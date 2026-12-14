<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__);
define('ROOT_PATH',$root);
require $root . '/app/Core/Config.php';
require $root . '/app/Core/Database.php';
spl_autoload_register(static function (string $class) use ($root): void {
    if (str_starts_with($class,'App\\')) {
        $file = $root . '/app/' . str_replace('\\','/',substr($class,4)) . '.php';
        if (is_file($file)) require_once $file;
    }
});
date_default_timezone_set('America/Sao_Paulo');
$db = \App\Core\Database::getManagerConnection();
$db->exec("SET time_zone='-03:00'");
$worker = new \App\Services\PushWorkerService($db);
$loop = in_array('--loop',$argv,true);
do {
    try { $count=$worker->runBatch(); if ($count) echo date('c') . " Processados: $count\n"; }
    catch (Throwable $e) { fwrite(STDERR,"Worker push indisponível. Confira migração, dependências e conexão com o banco.\n"); if (!$loop) exit(1); }
    if ($loop) sleep(5);
} while ($loop);
