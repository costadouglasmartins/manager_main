<?php

declare(strict_types=1);

namespace App\Services;

use ManagerPush\PushSupport;
use PDO;

require_once (getenv('SHARED_ASSETS_PATH') ?: dirname(__DIR__,3) . '/manager_assets') . '/push/PushSupport.php';

final class PushWorkerService
{
    /** A transport callback makes retry/isolation tests independent of external push services. */
    public function __construct(private PDO $db, private mixed $transport = null) {}

    public function runBatch(int $limit = 50): int
    {
        $lock = 'push_worker_' . $this->db->query('SELECT DATABASE()')->fetchColumn();
        $stmt = $this->db->prepare('SELECT GET_LOCK(?,0)'); $stmt->execute([$lock]);
        if (!(int) $stmt->fetchColumn()) return 0;
        try {
            $settings = $this->db->query('SELECT * FROM push_settings WHERE id=1')->fetch(PDO::FETCH_ASSOC);
            if (!$settings) return 0;
            $this->db->exec("UPDATE push_deliveries SET status=IF(attempts>=3,'failed','pending'),error='Processamento interrompido; tentativa recuperada.'
                WHERE status='sending' AND locked_at<DATE_SUB(NOW(),INTERVAL 5 MINUTE)");
            $processed = 0;
            for ($i=0;$i<max(1,min(200,$limit));$i++) {
                $row = $this->db->query("SELECT d.*,s.endpoint,s.p256dh,s.auth,s.active AS subscription_active,
                    s.user_id AS subscription_user,s.tenant_id AS subscription_tenant,c.title,c.body,c.target_path,c.status AS campaign_status
                    FROM push_deliveries d JOIN push_campaigns c ON c.id=d.campaign_id
                    LEFT JOIN push_subscriptions s ON s.id=d.subscription_id
                    WHERE d.status='pending' AND d.available_at<=NOW() ORDER BY d.available_at,d.id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
                if (!$row) break;
                $stmt=$this->db->prepare("UPDATE push_deliveries SET status='sending',attempts=attempts+1,locked_at=NOW() WHERE id=? AND status='pending'"); $stmt->execute([$row['id']]);
                if (!$stmt->rowCount()) continue;
                $processed++;
                if ($row['campaign_status'] !== 'queued' || !$row['subscription_active']
                    || (int) $row['subscription_user'] !== (int) $row['user_id'] || (int) $row['subscription_tenant'] !== (int) $row['tenant_id']
                    || !PushSupport::hasAccess($this->db,(int) $row['tenant_id'],(int) $row['user_id'])) {
                    $this->result((int) $row['id'],'skipped','Inscrição inativa ou acesso removido.'); continue;
                }
                try {
                    PushSupport::endpoint($row['endpoint']);
                    $payload = json_encode(['title'=>$row['title'],'body'=>$row['body'],
                        'tag'=>'manager-push-' . $row['id'],
                        'url'=>$settings['manager_url'] . 'push_notification/open/' . $row['id']], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
                    $result = $this->transport ? ($this->transport)($row,$payload,$settings) : $this->send($row,$payload,$settings);
                    if ($result['success']) $this->result((int) $row['id'],'accepted',null);
                    elseif (!empty($result['expired'])) {
                        $stmt=$this->db->prepare('UPDATE push_subscriptions SET active=0,modified=NOW() WHERE id=? AND tenant_id=? AND user_id=? AND p256dh=?');
                        $stmt->execute([$row['subscription_id'],$row['tenant_id'],$row['user_id'],$row['p256dh']]);
                        $this->result((int) $row['id'],'failed','Inscrição expirada. Ative novamente no aparelho.');
                    } else $this->retry($row, !empty($result['temporary']), 'Serviço de push respondeu HTTP ' . (int) ($result['code'] ?? 0) . '.');
                } catch (\Throwable $e) {
                    // Capability endpoints and keys must never be written to logs or visible errors.
                    $this->retry($row,true,'Não foi possível comunicar com o serviço de push.');
                }
            }
            $this->db->exec("UPDATE push_campaigns c SET c.status='completed',c.modified=NOW() WHERE c.status='queued'
                AND NOT EXISTS (SELECT 1 FROM push_deliveries d WHERE d.campaign_id=c.id AND d.status IN ('pending','sending'))");
            return $processed;
        } finally {
            $stmt=$this->db->prepare('SELECT RELEASE_LOCK(?)'); $stmt->execute([$lock]);
        }
    }

    private function send(array $row, string $payload, array $settings): array
    {
        require_once dirname(__DIR__) . '/Push/vendor/autoload.php';
        $push = new \Minishlink\WebPush\WebPush(['VAPID'=>['subject'=>$settings['subject'],'publicKey'=>$settings['public_key'],'privateKey'=>$settings['private_key']]],
            ['TTL'=>86400,'urgency'=>'normal'],20,['allow_redirects'=>false,'connect_timeout'=>10],new \Psr\Log\NullLogger());
        $subscription = \Minishlink\WebPush\Subscription::create(['endpoint'=>$row['endpoint'],'keys'=>['p256dh'=>$row['p256dh'],'auth'=>$row['auth']],'contentEncoding'=>'aes128gcm']);
        $report = $push->sendOneNotification($subscription,$payload);
        $code = $report->getResponse()?->getStatusCode() ?? 0;
        return ['success'=>$report->isSuccess(),'expired'=>$report->isSubscriptionExpired(),'code'=>$code,'temporary'=>$code===0 || $code===429 || $code>=500];
    }

    private function retry(array $row, bool $temporary, string $message): void
    {
        if ($temporary && (int) $row['attempts'] < 2) {
            $delay = (int) $row['attempts'] === 0 ? 60 : 300;
            $stmt=$this->db->prepare("UPDATE push_deliveries SET status='pending',error=?,available_at=DATE_ADD(NOW(),INTERVAL ? SECOND),locked_at=NULL WHERE id=?");
            $stmt->execute([$message,$delay,$row['id']]);
        } else $this->result((int) $row['id'],'failed',$message);
    }

    private function result(int $id, string $status, ?string $error): void
    {
        $stmt=$this->db->prepare("UPDATE push_deliveries SET status=?,error=?,locked_at=NULL,sent_at=IF(?='accepted',NOW(),sent_at) WHERE id=?");
        $stmt->execute([$status,$error,$status,$id]);
    }
}
