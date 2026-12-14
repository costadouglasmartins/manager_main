<?php

declare(strict_types=1);

namespace App\Services;

use InvalidArgumentException;
use ManagerPush\PushSupport;
use PDO;

require_once (getenv('SHARED_ASSETS_PATH') ?: dirname(__DIR__,3) . '/manager_assets') . '/push/PushSupport.php';

final class PushCampaignService
{
    public function __construct(private PDO $db) {}

    public function configure(string $subject, string $managerUrl): void
    {
        if (!str_starts_with($subject,'mailto:') || !filter_var(substr($subject,7), FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Informe um e-mail de contato válido.');
        }
        $managerUrl = PushSupport::managerUrl($managerUrl);
        $autoload = dirname(__DIR__) . '/Push/vendor/autoload.php';
        if (!is_file($autoload)) throw new InvalidArgumentException('Instale as dependências do Manager Main com Composer.');
        require_once $autoload;
        $keys = \Minishlink\WebPush\VAPID::createVapidKeys();
        $before = $this->db->query('SELECT subject,manager_url FROM push_settings WHERE id=1')->fetch(PDO::FETCH_ASSOC) ?: null;
        $this->db->beginTransaction();
        try {
            // Existing subscriptions must keep the same application key.
            $stmt = $this->db->prepare('INSERT INTO push_settings (id,subject,manager_url,public_key,private_key) VALUES (1,?,?,?,?)
                ON DUPLICATE KEY UPDATE subject=VALUES(subject),manager_url=VALUES(manager_url)');
            $stmt->execute([$subject,$managerUrl,$keys['publicKey'],$keys['privateKey']]);
            (new AuditLogService($this->db))->logUpdate('push_notification','push_settings',1,$before,['subject'=>$subject,'manager_url'=>$managerUrl]);
            $this->db->commit();
        } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
    }

    public function save(array $input, int $userId, ?int $id = null): int
    {
        $title = trim((string) ($input['title'] ?? ''));
        $body = trim((string) ($input['body'] ?? ''));
        if ($title === '' || mb_strlen($title)>100 || $body === '' || mb_strlen($body)>600) {
            throw new InvalidArgumentException('Informe título (até 100 caracteres) e mensagem (até 600 caracteres).');
        }
        $path = PushSupport::targetPath((string) ($input['target_path'] ?? ''));
        $filters = PushAudienceService::filters($input['filters'] ?? []);
        $json = json_encode($filters,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        if ($filters['mode'] === 'selected' && !$filters['tenant_ids']) throw new InvalidArgumentException('Selecione pelo menos um tenant.');
        $this->db->beginTransaction();
        try {
            $before = null;
            if ($id) {
                $read = $this->db->prepare('SELECT id,title,body,target_path,filters_json,status FROM push_campaigns WHERE id=? FOR UPDATE');
                $read->execute([$id]); $before = $read->fetch(PDO::FETCH_ASSOC);
                if (!$before || $before['status'] !== 'draft') throw new InvalidArgumentException('Apenas rascunhos podem ser alterados.');
                $stmt = $this->db->prepare("UPDATE push_campaigns SET title=?,body=?,target_path=?,filters_json=?,modified=NOW() WHERE id=? AND status='draft'");
                $stmt->execute([$title,$body,$path,$json,$id]);
            } else {
                $stmt = $this->db->prepare('INSERT INTO push_campaigns (title,body,target_path,filters_json,created_by) VALUES (?,?,?,?,?)');
                $stmt->execute([$title,$body,$path,$json,$userId]);
                $id = (int) $this->db->lastInsertId();
            }
            $after = ['title'=>$title,'body'=>$body,'target_path'=>$path,'filters'=>$filters,'status'=>'draft'];
            $audit = new AuditLogService($this->db);
            if ($before) $audit->logUpdate('push_notification','push_campaigns',$id,$before,$after);
            else $audit->logCreate('push_notification','push_campaigns',$id,$after);
            $this->db->commit();
            return $id;
        } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
    }

    public function queue(int $id, string $scheduled = ''): int
    {
        if (!$this->db->query('SELECT 1 FROM push_settings WHERE id=1')->fetchColumn()) throw new InvalidArgumentException('Configure o serviço de push primeiro.');
        $date = new \DateTimeImmutable('now',new \DateTimeZone('America/Sao_Paulo'));
        if ($scheduled !== '') {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$scheduled,new \DateTimeZone('America/Sao_Paulo'));
            if (!$parsed || $parsed->format('Y-m-d\TH:i') !== $scheduled || $parsed < $date) throw new InvalidArgumentException('Agendamento inválido ou no passado.');
            $date = $parsed;
        }
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare('SELECT * FROM push_campaigns WHERE id=? FOR UPDATE'); $stmt->execute([$id]); $campaign = $stmt->fetch();
            if (!$campaign || $campaign['status'] !== 'draft') throw new InvalidArgumentException('Esta campanha já foi enviada ou cancelada.');
            $filters = PushAudienceService::filters(json_decode($campaign['filters_json'],true,512,JSON_THROW_ON_ERROR));
            [$sql,$params] = (new PushAudienceService($this->db))->query($filters);
            $stmt = $this->db->prepare('INSERT INTO push_deliveries (campaign_id,subscription_id,tenant_id,user_id,available_at)
                SELECT DISTINCT ?,s.id,t.id,u.id,?' . $sql . " AND s.id IS NOT NULL AND t.status='active'");
            $stmt->execute(array_merge([$id,$date->format('Y-m-d H:i:s')],$params));
            $count = $stmt->rowCount();
            if ($count === 0) throw new InvalidArgumentException('Nenhum dispositivo elegível. É necessário ativar as notificações no Manager de um tenant ativo.');
            $stmt = $this->db->prepare("UPDATE push_campaigns SET status='queued',scheduled_at=?,queued_at=NOW(),modified=NOW() WHERE id=?");
            $stmt->execute([$date->format('Y-m-d H:i:s'),$id]);
            (new AuditLogService($this->db))->logUpdate('push_notification','push_campaigns',$id,['status'=>'draft'],['status'=>'queued','devices'=>$count],['source'=>'push_campaign_queue']);
            $this->db->commit();
            return $count;
        } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
    }

    public function cancel(int $id): void
    {
        $this->db->beginTransaction();
        try {
            $stmt=$this->db->prepare("UPDATE push_campaigns SET status='cancelled',modified=NOW() WHERE id=? AND status IN ('draft','queued')"); $stmt->execute([$id]);
            if (!$stmt->rowCount()) throw new InvalidArgumentException('Campanha não pode ser cancelada.');
            $stmt=$this->db->prepare("UPDATE push_deliveries SET status='skipped',error='Campanha cancelada.' WHERE campaign_id=? AND status='pending'"); $stmt->execute([$id]);
            (new AuditLogService($this->db))->logUpdate('push_notification','push_campaigns',$id,null,['status'=>'cancelled']);
            $this->db->commit();
        } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
    }
}
