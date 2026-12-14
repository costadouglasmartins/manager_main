<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Database;
use App\Services\PushAudienceService;
use App\Services\PushCampaignService;
use ManagerPush\PushSupport;
use PDO;

require_once (getenv('SHARED_ASSETS_PATH') ?: dirname(__DIR__,3) . '/manager_assets') . '/push/PushSupport.php';

class PushNotificationController extends Controller
{
    private function admin(): PDO
    {
        $this->requireAuth();
        $db=Database::getManagerConnection();
        $stmt=$db->prepare("SELECT 1 FROM users WHERE id=? AND active=1 AND type='root'");
        $stmt->execute([(int) ($_SESSION['manager_main']['user']['id'] ?? 0)]);
        if (!$stmt->fetchColumn()) { http_response_code(403); if ($this->wantsJson()) $this->json(['message'=>'Acesso exclusivo da administração root.'],403); $this->view('errors/403',['title'=>'Acesso negado']); exit; }
        $db->exec("SET time_zone='-03:00'");
        return $db;
    }

    public function index(): void
    {
        $db=$this->admin();
        $ready=PushSupport::ready($db);
        $settings=$ready ? $db->query('SELECT subject,manager_url,public_key FROM push_settings WHERE id=1')->fetch(PDO::FETCH_ASSOC) : null;
        $this->view('push_notifications/index',['title'=>'Notificações push','ready'=>$ready,'settings'=>$settings,'csrf'=>PushSupport::csrf('manager_main')]);
    }

    private function api(callable $callback): void
    {
        $db=$this->admin();
        if (!PushSupport::ready($db)) $this->json(['message'=>'Aplique a migração de Web Push no banco central.'],503);
        try { $this->json($callback($db)); }
        catch (\InvalidArgumentException|\JsonException $e) { $this->json(['message'=>$e->getMessage()],422); }
        catch (\Throwable $e) { error_log('Push admin failure: ' . get_class($e)); $this->json(['message'=>'Não foi possível concluir. Confira a configuração e os logs do servidor.'],500); }
    }

    public function audience(): void
    {
        $this->api(function (PDO $db): array {
            $input = $_SERVER['REQUEST_METHOD'] === 'POST' ? $this->postInput() : $_GET;
            return (new PushAudienceService($db))->preview(PushAudienceService::filters($input),max(1,(int) ($input['page'] ?? 1)));
        });
    }

    private function postInput(): array
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') $this->json(['message'=>'Use POST.'],405,['Allow'=>'POST']);
        if (!PushSupport::validCsrf('manager_main',(string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) $this->json(['message'=>'Sessão expirada. Recarregue a página.'],403);
        $raw=file_get_contents('php://input',false,null,0,65537);
        if (strlen($raw)>65536) throw new \InvalidArgumentException('Requisição muito grande.');
        $input=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
        if (!is_array($input)) throw new \InvalidArgumentException('Dados inválidos.');
        return $input;
    }

    public function history(): void
    {
        $this->api(function (PDO $db): array {
            $page=max(1,(int) ($_GET['page'] ?? 1));
            $stmt=$db->query("SELECT c.id,c.title,c.status,c.created,c.scheduled_at,COUNT(d.id) AS total,
                SUM(d.status='accepted') AS accepted,SUM(d.status='failed') AS failed,SUM(d.status='skipped') AS skipped,
                SUM(d.status IN ('pending','sending')) AS pending,SUM(d.clicked_at IS NOT NULL) AS clicks
                FROM push_campaigns c LEFT JOIN push_deliveries d ON d.campaign_id=c.id
                GROUP BY c.id ORDER BY c.id DESC LIMIT 30 OFFSET " . (($page-1)*30));
            return ['campaigns'=>$stmt->fetchAll(PDO::FETCH_ASSOC),'page'=>$page];
        });
    }

    public function detail($id = 0): void
    {
        $this->api(function (PDO $db) use ($id): array {
            $stmt=$db->prepare('SELECT id,title,body,target_path,filters_json,status FROM push_campaigns WHERE id=?');$stmt->execute([(int)$id]);$campaign=$stmt->fetch(PDO::FETCH_ASSOC);
            if (!$campaign) throw new \InvalidArgumentException('Campanha não encontrada.');
            $campaign['filters']=json_decode($campaign['filters_json'],true);unset($campaign['filters_json']);
            $stmt=$db->prepare('SELECT d.id,d.tenant_id,d.user_id,d.status,d.attempts,d.sent_at,d.clicked_at,d.error,t.database_number,u.username
                FROM push_deliveries d JOIN tenants t ON t.id=d.tenant_id JOIN users u ON u.id=d.user_id WHERE d.campaign_id=? ORDER BY d.id DESC LIMIT 100');$stmt->execute([(int)$id]);
            return ['campaign'=>$campaign,'deliveries'=>$stmt->fetchAll(PDO::FETCH_ASSOC)];
        });
    }

    public function mutate(): void
    {
        $this->api(function (PDO $db): array {
            $input=$this->postInput();
            foreach (['action','title','body','target_path','email','manager_url','scheduled_at'] as $field) {
                if (isset($input[$field]) && !is_string($input[$field])) throw new \InvalidArgumentException('Campo inválido: ' . $field);
            }
            if (isset($input['filters']) && !is_array($input['filters'])) throw new \InvalidArgumentException('Filtros inválidos.');
            if (isset($input['id']) && (!is_scalar($input['id']) || ($input['id'] !== '' && !ctype_digit((string)$input['id'])))) throw new \InvalidArgumentException('Campanha inválida.');
            $service=new PushCampaignService($db);$id=(int)($input['id'] ?? 0);
            switch ($input['action'] ?? '') {
                case 'configure': $service->configure('mailto:' . trim((string)($input['email'] ?? '')),(string)($input['manager_url'] ?? '')); return ['message'=>'Serviço configurado.'];
                case 'save': $id=$service->save($input,(int)$_SESSION['manager_main']['user']['id'],$id ?: null); return ['message'=>'Rascunho salvo.','id'=>$id];
                case 'queue': $count=$service->queue($id,(string)($input['scheduled_at'] ?? ''));return ['message'=>"Envio colocado na fila para $count dispositivo(s)."];
                case 'cancel': $service->cancel($id);return ['message'=>'Campanha cancelada. Envios já em andamento podem ser concluídos.'];
                default: throw new \InvalidArgumentException('Ação inválida.');
            }
        });
    }
}
