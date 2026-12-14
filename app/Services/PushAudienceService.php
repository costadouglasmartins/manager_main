<?php

declare(strict_types=1);

namespace App\Services;

use InvalidArgumentException;
use PDO;

final class PushAudienceService
{
    public function __construct(private PDO $db) {}

    public static function filters(array $input): array
    {
        $filters = [];
        foreach (['search', 'database_number', 'status', 'role', 'user_type', 'subscribed', 'created_from', 'created_to'] as $key) {
            if (isset($input[$key]) && !is_scalar($input[$key])) {
                throw new InvalidArgumentException('Filtro inválido.');
            }
            $filters[$key] = trim((string) ($input[$key] ?? ''));
        }
        $filters['status'] = $filters['status'] ?: 'active';
        foreach (['status' => ['all','active','suspended','pending'], 'role' => ['','owner','admin','user'],
            'user_type' => ['','admin','user','root'], 'subscribed' => ['','yes','no']] as $key => $values) {
            if (!in_array($filters[$key], $values, true)) throw new InvalidArgumentException('Filtro inválido: ' . $key);
        }
        foreach (['created_from', 'created_to'] as $key) {
            $value = $filters[$key];
            if ($value !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)
                || !checkdate((int) substr($value,5,2), (int) substr($value,8,2), (int) substr($value,0,4)))) {
                throw new InvalidArgumentException('Data de cadastro inválida.');
            }
        }
        if ($filters['created_from'] && $filters['created_to'] && $filters['created_from'] > $filters['created_to']) {
            throw new InvalidArgumentException('O início do período deve ser anterior ao fim.');
        }
        if (mb_strlen($filters['search']) > 150 || strlen($filters['database_number']) > 10) throw new InvalidArgumentException('Busca muito longa.');
        $mode = $input['mode'] ?? 'all';
        if (!in_array($mode, ['all','selected'], true)) throw new InvalidArgumentException('Modo de seleção inválido.');
        $ids = $input['tenant_ids'] ?? [];
        if (!is_array($ids) || count($ids) > 5000) throw new InvalidArgumentException('Lista de tenants inválida.');
        foreach ($ids as $id) {
            if (!is_scalar($id) || !ctype_digit((string) $id) || (int) $id < 1) throw new InvalidArgumentException('Tenant inválido.');
        }
        $filters['mode'] = $mode;
        $filters['tenant_ids'] = array_values(array_unique(array_map('intval', $ids)));
        return $filters;
    }

    /** Central identity pairs, including legacy primary membership without tenant_users. */
    public function query(array $filters): array
    {
        $params = [];
        $sql = " FROM tenants t LEFT JOIN users u ON u.active=1 AND (u.tenant_id=t.id OR EXISTS
            (SELECT 1 FROM tenant_users membership WHERE membership.tenant_id=t.id AND membership.user_id=u.id))
            LEFT JOIN people p ON p.id=u.person_id
            LEFT JOIN tenant_users tu ON tu.tenant_id=t.id AND tu.user_id=u.id
            LEFT JOIN push_subscriptions s ON s.tenant_id=t.id AND s.user_id=u.id AND s.active=1
            WHERE 1=1";
        if ($filters['status'] !== 'all') { $sql .= ' AND t.status=?'; $params[] = $filters['status']; }
        if ($filters['search'] !== '') {
            $sql .= ' AND (p.name LIKE ? OR p.fantasy LIKE ? OR p.document LIKE ? OR u.username LIKE ? OR EXISTS
                (SELECT 1 FROM emails e WHERE e.person_id=p.id AND e.email LIKE ?))';
            for ($i=0;$i<5;$i++) $params[] = '%' . $filters['search'] . '%';
        }
        if ($filters['database_number'] !== '') { $sql .= ' AND t.database_number LIKE ?'; $params[] = '%' . $filters['database_number'] . '%'; }
        if ($filters['user_type'] !== '') { $sql .= ' AND u.type=?'; $params[] = $filters['user_type']; }
        if ($filters['role'] !== '') {
            $sql .= " AND u.id IS NOT NULL AND COALESCE(tu.role, CASE WHEN u.type='admin' THEN 'admin' ELSE 'user' END)=?";
            $params[] = $filters['role'];
        }
        if ($filters['subscribed'] !== '') $sql .= $filters['subscribed'] === 'yes' ? ' AND s.id IS NOT NULL' : ' AND s.id IS NULL';
        if ($filters['created_from'] !== '') { $sql .= ' AND t.created >= ?'; $params[] = $filters['created_from'] . ' 00:00:00'; }
        if ($filters['created_to'] !== '') { $sql .= ' AND t.created <= ?'; $params[] = $filters['created_to'] . ' 23:59:59'; }
        if ($filters['mode'] === 'selected') {
            if (!$filters['tenant_ids']) $sql .= ' AND 1=0';
            else { $sql .= ' AND t.id IN (' . implode(',', array_fill(0, count($filters['tenant_ids']), '?')) . ')'; $params = array_merge($params,$filters['tenant_ids']); }
        }
        return [$sql,$params];
    }

    public function preview(array $filters, int $page = 1): array
    {
        [$sql,$params] = $this->query($filters);
        $group = "SELECT t.id,t.database_number,t.status,t.created,
            (SELECT COALESCE(NULLIF(pp.fantasy,''),pp.name) FROM tenant_users tt JOIN users uu ON uu.id=tt.user_id
                JOIN people pp ON pp.id=uu.person_id WHERE tt.tenant_id=t.id ORDER BY tt.role='owner' DESC,tt.created,tt.user_id LIMIT 1) AS name,
            COUNT(DISTINCT u.id) AS users, COUNT(DISTINCT CASE WHEN t.status='active' THEN s.id END) AS devices" . $sql . ' GROUP BY t.id,t.database_number,t.status,t.created';
        $stmt = $this->db->prepare('SELECT COUNT(*) AS tenants, COALESCE(SUM(users),0) AS users, COALESCE(SUM(devices),0) AS devices FROM (' . $group . ') audience');
        $stmt->execute($params);
        $totals = array_map('intval', $stmt->fetch(PDO::FETCH_ASSOC));
        $page = max(1, min($page, max(1,(int) ceil($totals['tenants']/50))));
        $stmt = $this->db->prepare($group . ' ORDER BY t.id LIMIT 50 OFFSET ' . (($page-1)*50));
        $stmt->execute($params);
        return ['totals'=>$totals,'tenants'=>$stmt->fetchAll(PDO::FETCH_ASSOC),'page'=>$page,'pages'=>max(1,(int) ceil($totals['tenants']/50))];
    }
}
