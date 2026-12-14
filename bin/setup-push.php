<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (!in_array('--migrate',$argv,true)) { fwrite(STDERR,"Uso: php manager_main/bin/setup-push.php --migrate\n"); exit(1); }
require dirname(__DIR__) . '/app/Core/Config.php';
require dirname(__DIR__) . '/app/Core/Database.php';
$db=\App\Core\Database::getManagerConnection(true);
$db->exec(file_get_contents(dirname(__DIR__) . '/public/database/migrations/manager_main_20261213_web_push.sql'));
echo "Estrutura de Web Push instalada no banco central. Configure o serviço em Notificações push.\n";
