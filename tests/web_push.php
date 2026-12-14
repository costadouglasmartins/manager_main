<?php

declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$project=dirname(__DIR__,2);
require $project . '/manager_assets/push/PushSupport.php';
require $project . '/manager_main/app/Services/PushAudienceService.php';
require $project . '/manager_main/app/Services/PushCampaignService.php';
require $project . '/manager_main/app/Services/PushWorkerService.php';
require $project . '/manager_main/app/Services/AuditLogService.php';
use ManagerPush\PushSupport as Push;
use App\Services\PushAudienceService as Audience;
use App\Services\PushCampaignService as Campaigns;
use App\Services\PushWorkerService as Worker;

$count=0;
function check(bool $condition,string $message): void { global $count; if (!$condition) throw new RuntimeException($message);$count++;echo "OK $message\n"; }
function denied(callable $callback,string $message): void { try { $callback(); } catch (InvalidArgumentException $e) { check(true,$message);return; }throw new RuntimeException($message); }

$_SESSION=[];
$csrf=Push::csrf('manager');
check(Push::validCsrf('manager',$csrf) && !Push::validCsrf('manager','') && !Push::validCsrf('manager_main',$csrf),'CSRF scoped and required');
foreach (['http://fcm.googleapis.com/a','https://127.0.0.1/a','https://fcm.googleapis.com.attacker.test/a','https://fcm.googleapis.com@evil.test/a','https://fcm.googleapis.com:8443/a'] as $url) denied(fn()=>Push::endpoint($url),'reject unsafe push endpoint');
check(Push::endpoint('https://web.push.apple.com/test')==='https://web.push.apple.com/test','accept Apple endpoint');
foreach (['//evil.test','https://evil.test','../user','%2f%2fevil.test',"home\r\nLocation:evil"] as $path) denied(fn()=>Push::targetPath($path),'reject unsafe target route');
check(Push::targetPath('task?status=open')==='task?status=open','accept internal target route');
denied(fn()=>Audience::filters(['created_from'=>'2026-02-30']),'reject invalid calendar date');
denied(fn()=>Audience::filters(['created_from'=>'2026-02-20','created_to'=>'2026-01-01']),'reject reversed date range');
denied(fn()=>Audience::filters(['tenant_ids'=>['1 OR 1=1']]),'reject injected tenant id');
denied(fn()=>Audience::filters(['status'=>'bad']),'reject unknown status');
check(Audience::filters(['tenant_ids'=>[1,'1',2]])['tenant_ids']===[1,2],'deduplicate manual selection');

if (in_array('--database',$argv,true)) {
    require $project . '/manager_main/app/Core/Config.php';
    require $project . '/manager_main/app/Core/Database.php';
    $db=App\Core\Database::getManagerConnection(true);
    $source=$db->query('SELECT DATABASE()')->fetchColumn();
    $schema='manager_push_test_' . bin2hex(random_bytes(5));
    $db->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    try {
        $db->exec("CREATE TABLE `$schema`.logs LIKE `$source`.logs");
        $db->exec("USE `$schema`");
        $db->exec("SET time_zone='-03:00'");
        $db->exec("CREATE TABLE tenants (id INT PRIMARY KEY,database_number VARCHAR(10),status VARCHAR(20),created DATETIME);
            CREATE TABLE people (id INT PRIMARY KEY,name VARCHAR(100),fantasy VARCHAR(100),document VARCHAR(20));
            CREATE TABLE users (id INT PRIMARY KEY,person_id INT,tenant_id INT,username VARCHAR(100),type VARCHAR(20),active TINYINT);
            CREATE TABLE tenant_users (tenant_id INT,user_id INT,role VARCHAR(20),created DATETIME,PRIMARY KEY(tenant_id,user_id));
            CREATE TABLE emails (person_id INT,email VARCHAR(100));
            INSERT INTO tenants VALUES (1,'0001','active','2026-01-01'),(2,'0002','active','2026-06-01'),(3,'0003','suspended','2026-06-01');
            INSERT INTO people VALUES (1,'Alpha','Alpha','111'),(2,'Beta','Beta','222'),(3,'Legacy','Legacy','333'),(4,'Inactive','Inactive','444');
            INSERT INTO users VALUES (1,1,1,'alpha','admin',1),(2,2,2,'beta','user',1),(3,3,1,'legacy','user',1),(4,4,1,'inactive','user',0);
            INSERT INTO tenant_users VALUES (1,1,'owner','2026-01-01'),(2,1,'user','2026-06-01'),(2,2,'owner','2026-06-01');
            INSERT INTO emails VALUES (2,'beta@example.test')");
        $migration=file_get_contents($project . '/manager_main/public/database/migrations/manager_main_20261213_web_push.sql');
        $db->exec($migration);$db->exec($migration);
        check(Push::ready($db),'additive migration can be reapplied');
        $service=new Campaigns($db);$audience=new Audience($db);
        $service->configure('mailto:push@example.test','http://localhost/manager/public/');
        $key=$db->query('SELECT public_key FROM push_settings')->fetchColumn();
        $service->configure('mailto:other@example.test','http://localhost/manager/public/');
        check($key===$db->query('SELECT public_key FROM push_settings')->fetchColumn(),'configuration updates preserve VAPID key');
        $auth=rtrim(strtr(base64_encode(random_bytes(16)),'+/','-_'),'=');
        $subscription=fn(string $name)=>['endpoint'=>'https://fcm.googleapis.com/test/' . $name,'keys'=>['p256dh'=>$key,'auth'=>$auth]];
        Push::subscribe($db,1,1,$subscription('alpha'),'test');
        Push::subscribe($db,2,2,$subscription('beta'),'test');
        Push::subscribe($db,1,3,$subscription('legacy'),'test');
        denied(fn()=>Push::subscribe($db,1,2,$subscription('invalid'),'test'),'deny cross-tenant registration');
        denied(fn()=>Push::subscribe($db,1,4,$subscription('inactive'),'test'),'deny inactive registration');
        check($audience->preview(Audience::filters([]))['totals']===['tenants'=>2,'users'=>4,'devices'=>3],'audience counts distinct context pairs and devices');
        check($audience->preview(Audience::filters(['search'=>'beta@example.test']))['totals']['devices']===1,'email search filters recipients');
        check($audience->preview(Audience::filters(['role'=>'owner']))['totals']['devices']===2,'owner filter limits recipients');
        check($audience->preview(Audience::filters(['mode'=>'selected','tenant_ids'=>[2]]))['totals']['devices']===1,'manual tenant selection limits devices');
        check($audience->preview(Audience::filters(['subscribed'=>'no']))['totals']['devices']===0,'unsubscribed filter yields no push devices');
        check($audience->preview(Audience::filters(['created_from'=>'2026-03-01']))['totals']['tenants']===1,'tenant creation range applies');
        check($audience->preview(Audience::filters(['search'=>"' OR 1=1 --"]))['totals']['tenants']===0,'SQL injection cannot widen audience');
        check($audience->preview(Audience::filters(['status'=>'all']))['totals']['tenants']===3,'tenant list includes tenants without active users or devices');
        $_SESSION['manager_main']['user']=['id'=>1,'username'=>'test','name'=>'Test'];
        $create=fn(array $filters=[])=>$service->save(['title'=>'Aviso','body'=>'Mensagem','target_path'=>'home','filters'=>$filters],1);
        $empty=$create(['mode'=>'selected','tenant_ids'=>[3],'status'=>'all']);
        denied(fn()=>$service->queue($empty),'empty audience cannot queue and remains a draft');
        $id=$create(['mode'=>'selected','tenant_ids'=>[1]]);
        check($service->queue($id)===2,'queue snapshots selected tenant devices');
        denied(fn()=>$service->queue($id),'repeated queue does not duplicate sends');
        denied(fn()=>$service->save(['title'=>'Changed','body'=>'Changed','filters'=>[]],1,$id),'queued campaign is immutable');
        $calls=[];
        $worker=new Worker($db,function($row,$payload) use (&$calls) { $calls[]=$row;check(str_contains($payload,'push_notification/open/'),'payload uses authenticated click route');return ['success'=>true]; });
        $worker->runBatch();check(count($calls)===2 && array_unique(array_column($calls,'tenant_id'))===[1],'worker sends only selected tenant');
        check($db->query("SELECT status FROM push_campaigns WHERE id=$id")->fetchColumn()==='completed','completed queue reaches terminal status');
        check($worker->runBatch()===0,'second worker run does not resend accepted messages');
        $scheduled=$create();$service->queue($scheduled,(new DateTimeImmutable('+1 day',new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d\TH:i'));
        check($worker->runBatch()===0,'scheduled sends wait until due');$service->cancel($scheduled);
        $id=$create(['mode'=>'selected','tenant_ids'=>[1]]);$service->queue($id);
        $db->exec('UPDATE users SET active=0 WHERE id=3');Push::subscribe($db,2,1,$subscription('alpha'),'test');
        $before=count($calls);$worker->runBatch();check(count($calls)===$before,'revoked user and rebound subscription are skipped');$db->exec('UPDATE users SET active=1 WHERE id=3');
        Push::subscribe($db,1,1,$subscription('alpha'),'test');
        $id=$create(['mode'=>'selected','tenant_ids'=>[2]]);$service->queue($id);$service->cancel($id);$before=count($calls);$worker->runBatch();check(count($calls)===$before,'cancelled campaign does not send');
        $crashed=$create(['mode'=>'selected','tenant_ids'=>[2]]);$service->queue($crashed);
        $db->exec("UPDATE push_deliveries SET status='sending',attempts=1,locked_at=DATE_SUB(NOW(),INTERVAL 6 MINUTE) WHERE campaign_id=$crashed");
        $worker->runBatch();
        check($db->query("SELECT status FROM push_deliveries WHERE campaign_id=$crashed")->fetchColumn()==='accepted','stale processing is recovered after crash');
        $blocked=$create(['mode'=>'selected','tenant_ids'=>[2]]);$service->queue($blocked);
        $db->exec("UPDATE tenants SET status='suspended' WHERE id=2");$before=count($calls);$worker->runBatch();
        check(count($calls)===$before,'tenant suspension prevents an already queued send');$db->exec("UPDATE tenants SET status='active' WHERE id=2");
        $id=$create(['mode'=>'selected','tenant_ids'=>[2]]);$service->queue($id);
        $retry=new Worker($db,fn()=>['success'=>false,'temporary'=>true,'code'=>503]);$retry->runBatch();
        check($db->query("SELECT status FROM push_deliveries WHERE campaign_id=$id")->fetchColumn()==='pending','temporary failure stays pending');
        $db->exec("UPDATE push_deliveries SET available_at=NOW() WHERE campaign_id=$id");$retry->runBatch();$db->exec("UPDATE push_deliveries SET available_at=NOW() WHERE campaign_id=$id");$retry->runBatch();
        check((int)$db->query("SELECT attempts FROM push_deliveries WHERE campaign_id=$id")->fetchColumn()===3 && $db->query("SELECT status FROM push_deliveries WHERE campaign_id=$id")->fetchColumn()==='failed','temporary errors stop after three attempts');
        $id=$create(['mode'=>'selected','tenant_ids'=>[2]]);$service->queue($id);
        (new Worker($db,fn()=>['success'=>false,'expired'=>true,'code'=>410]))->runBatch();
        check((int)$db->query('SELECT active FROM push_subscriptions WHERE user_id=2')->fetchColumn()===0,'expired subscription is disabled');
        Push::unsubscribe($db,2,2,$subscription('alpha')['endpoint']);
        check((int)$db->query('SELECT active FROM push_subscriptions WHERE user_id=1')->fetchColumn()===1,'another context cannot unsubscribe a device');
        $impact=Push::impact($db,1,[]);check(count($impact)>2,'deletion preview includes subscriptions and deliveries');
        Push::deleteContext($db,1,[]);check(count(Push::impact($db,1,[]))===0 && count(Push::impact($db,2,[]))>0,'tenant cleanup preserves other tenants');
        // Exercise real encryption and VAPID signing against an in-memory HTTP transport, no network.
        $settings=$db->query('SELECT * FROM push_settings')->fetch(PDO::FETCH_ASSOC);
        $mock=new GuzzleHttp\Handler\MockHandler([new GuzzleHttp\Psr7\Response(201)]);
        $push=new Minishlink\WebPush\WebPush(['VAPID'=>['subject'=>$settings['subject'],'publicKey'=>$key,'privateKey'=>$settings['private_key']]],[],10,['handler'=>GuzzleHttp\HandlerStack::create($mock),'allow_redirects'=>false],new Psr\Log\NullLogger());
        $report=$push->sendOneNotification(Minishlink\WebPush\Subscription::create($subscription('crypto')+['contentEncoding'=>'aes128gcm']),'{"title":"Teste"}');
        check($report->isSuccess(),'real encryption and VAPID signing with mocked remote service');
    } finally {
        if ($db->inTransaction()) $db->rollBack();
        $db->exec("USE `$source`");$db->exec("DROP DATABASE `$schema`");
    }
}
echo "Passed $count checks.\n";
