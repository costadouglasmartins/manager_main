<?php

declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// Local Docker HTTP smoke checks. Uses short-lived test sessions, no stored credentials.
$root=dirname(__DIR__);
require $root . '/app/Core/Config.php';
require $root . '/app/Core/Database.php';
$db=App\Core\Database::getManagerConnection();
$rootUser=$db->query("SELECT id,username,type,active,person_id FROM users WHERE active=1 AND type='root' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$tenantUser=$db->query("SELECT u.id,u.username,u.type,u.active,u.person_id,t.id AS tenant_context_id,t.database_number,t.status
    FROM users u JOIN tenants t ON t.id=u.tenant_id WHERE u.active=1 AND u.type<>'root' AND t.status='active' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
if (!$rootUser || !$tenantUser) throw new RuntimeException('Need root and a tenant account for HTTP checks.');
$sessionFiles=[];$checks=0;
function expect(bool $ok,string $message): void { global $checks;if (!$ok) throw new RuntimeException($message);$checks++;echo "OK $message\n"; }
function testSession(array $data): string { global $sessionFiles;session_id('push-test-' . bin2hex(random_bytes(12)));session_start();$_SESSION=$data;$id=session_id();session_write_close();$sessionFiles[]=$id;$file=(session_save_path() ?: sys_get_temp_dir()) . '/sess_' . $id;if (function_exists('posix_geteuid') && posix_geteuid()===0) chown($file,'www-data');return $id; }
function http(string $path,?string $session=null,?array $body=null,?string $csrf=null,bool $html=false): array {
    $ch=curl_init('http://nginx/' . $path);$headers=['Host: localhost','Accept: ' . ($html?'text/html':'application/json')];
    if ($csrf) $headers[]='X-CSRF-Token: ' . $csrf;
    if ($body!==null) { $headers[]='Content-Type: application/json';curl_setopt($ch,CURLOPT_POSTFIELDS,json_encode($body)); }
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>$headers,CURLOPT_TIMEOUT=>15]);
    if ($session) curl_setopt($ch,CURLOPT_COOKIE,'PHPSESSID=' . $session);
    $result=curl_exec($ch);$code=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);if ($result===false) throw new RuntimeException(curl_error($ch));return [$code,$result];
}
try {
    $token=bin2hex(random_bytes(32));
    $admin=testSession(['manager_main'=>['user'=>$rootUser,'push_csrf'=>$token]]);
    $regular=testSession(['manager_main'=>['user'=>$tenantUser,'push_csrf'=>$token]]);
    $tenant=testSession(['manager'=>['user'=>$tenantUser,'push_csrf'=>$token,'tenant'=>['id'=>$tenantUser['tenant_context_id'],'database_number'=>$tenantUser['database_number'],'status'=>'active']]]);
    [$code]=http('manager_main/public/push_notification/audience');expect($code===401,'anonymous audience denied');
    [$code]=http('manager_main/public/push_notification/audience',$regular);expect($code===403,'non-root administration denied');
    [$code,$body]=http('manager_main/public/push_notification/audience',$admin);expect($code===200 && isset(json_decode($body,true)['totals']),'root can preview audience');
    [$code,$body]=http('manager_main/public/push_notification/audience',$admin,['mode'=>'selected','tenant_ids'=>range(1,5000)],$token);expect($code===200 && isset(json_decode($body,true)['totals']),'large manual selections use JSON without URL length limits');
    [$code,$body]=http('manager_main/public/push_notification',$admin,null,null,true);expect($code===200 && str_contains($body,'pushCompose') && str_contains($body,'pushReviewModal') && !str_contains($body,'Fatal error'),'admin form renders');
    [$code]=http('manager_main/public/push_notification/mutate',$admin,['action'=>'save']);expect($code===403,'admin mutation requires CSRF');
    [$code]=http('manager_main/public/push_notification/mutate',$admin,['action'=>'invalid'],$token);expect($code===422,'admin mutation validates action');
    [$code,$body]=http('manager_main/public/push_notification/history',$admin);expect($code===200 && !str_contains($body,'endpoint') && !str_contains($body,'private_key'),'history excludes subscription secrets');
    [$code]=http('manager/public/push_notification/config');expect($code===401,'anonymous subscription access denied');
    [$code,$body]=http('manager/public/push_notification',$tenant,null,null,true);expect($code===200 && str_contains($body,'pushPreferences') && !str_contains($body,'Fatal error'),'tenant preferences render');
    [$code]=http('manager/public/push_notification/device',$tenant,['action'=>'subscribe']);expect($code===403,'device mutation requires CSRF');
    [$code]=http('manager_main/app/Push/vendor/autoload.php');expect($code===404,'sender dependencies are not public');
    [$code]=http('manager_main/bin/setup-push.php');expect($code===404,'migration CLI is not public');
    [$code]=http('manager_main/tests/web_push.php');expect($code===404,'test scripts are not public');
    [$code,$body]=http('manager/public/push-sw.js');expect($code===200 && str_contains($body,'showNotification'),'service worker served');
    [$code,$body]=http('manager/public/site.webmanifest');$manifest=json_decode($body,true);expect($code===200 && $manifest['name']==='Manager' && $manifest['start_url']==='./','installable manifest served');
} finally {
    foreach ($sessionFiles as $id) { $file=(session_save_path() ?: sys_get_temp_dir()) . '/sess_' . $id;if (is_file($file)) unlink($file); }
}
echo "Passed $checks HTTP checks.\n";
