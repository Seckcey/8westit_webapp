<?php
/** Durable, tenant-owned alert suppression. Never resolves an incident or changes telemetry. */
declare(strict_types=1);

function alert_ignore_available(PDO $pdo): bool
{
    static $cache;
    $cache ??= new WeakMap();
    if (isset($cache[$pdo])) return $cache[$pdo];
    $statement = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='alert_ignores'")
        : $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='alert_ignores'");
    return $cache[$pdo] = (int)$statement->fetchColumn() === 1;
}

/** Shared matcher for queue, notifications and tests; exact rule includes the metric instance. */
function alert_ignore_matches(array $rule, array $alert): bool
{
    if (!empty($rule['restored_at']) || (string)$rule['rule_key'] !== (string)($alert['rule_key'] ?? '')) return false;
    if ((int)($rule['tenant_id'] ?? 0) !== (int)($alert['tenant_id'] ?? 0)) return false;
    return match ($rule['scope'] ?? '') {
        'once' => (int)$rule['agent_id'] === (int)$alert['agent_id'] && (int)$rule['alert_id'] === (int)$alert['id'],
        'device' => (int)$rule['agent_id'] === (int)$alert['agent_id'],
        'client' => (int)$rule['client_id'] > 0 && (int)$rule['client_id'] === (int)($alert['client_id'] ?? 0),
        default => false,
    };
}

function alert_ignore_rules(PDO $pdo, int $tenantId): array
{
    if (!alert_ignore_available($pdo)) return [];
    $st = tenant_prepare($pdo,'SELECT * FROM alert_ignores WHERE tenant_id=? AND restored_at IS NULL ORDER BY id DESC',$tenantId);
    $st->execute([$tenantId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function alert_ignore_attach(PDO $pdo, int $tenantId, array $alerts): array
{
    $rules = alert_ignore_rules($pdo, $tenantId);
    foreach ($alerts as &$alert) {
        $alert['is_ignored'] = false;
        $alert['ignore_scope'] = null;
        foreach ($rules as $rule) {
            if (alert_ignore_matches($rule, $alert)) {
                $alert['is_ignored'] = true;
                $alert['ignore_scope'] = $rule['scope'];
                break;
            }
        }
    }
    unset($alert);
    return $alerts;
}

/** Apply offline decisions to the queue's duplicate check-in representation as well. */
function alert_ignore_queue_agents(PDO $pdo, int $tenantId, array $agents, array $alerts): array
{
    $rules = alert_ignore_rules($pdo,$tenantId);
    $ignoredOffline = [];
    if ($rules !== []) {
        // The attention reader excludes ignored rows before its limit; recover only active
        // offline occurrences here to suppress their synthetic check-in representation.
        $st = tenant_prepare($pdo,"SELECT a.agent_id FROM alert_ignores i JOIN alerts a ON a.id=i.alert_id AND a.agent_id=i.agent_id
            JOIN agents g ON g.id=a.agent_id AND g.tenant_id=i.tenant_id
            WHERE i.tenant_id=? AND i.scope='once' AND i.restored_at IS NULL
              AND i.rule_key='offline' AND a.rule_key='offline' AND a.status IN ('open','acked')",$tenantId);
        $st->execute([$tenantId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) $ignoredOffline[(int)$row['agent_id']] = true;
    }
    foreach ($alerts as $alert) {
        if (!empty($alert['is_ignored']) && ($alert['rule_key'] ?? '') === 'offline') $ignoredOffline[(int)$alert['agent_id']] = true;
    }
    foreach ($agents as &$agent) {
        $agent['_ignore_offline'] = !empty($ignoredOffline[(int)$agent['id']]);
        $probe = ['id'=>0,'agent_id'=>(int)$agent['id'],'tenant_id'=>$tenantId,'client_id'=>$agent['client_id'] ?? null,'rule_key'=>'offline'];
        foreach ($rules as $rule) if (alert_ignore_matches($rule,$probe)) $agent['_ignore_offline'] = true;
    }
    unset($agent);
    return $agents;
}

function alert_ignore_reason(PDO $pdo, int $tenantId, int $alertId): ?string
{
    if (!alert_ignore_available($pdo)) return null;
    $st = $pdo->prepare('SELECT a.id,a.agent_id,a.rule_key,g.tenant_id,g.client_id FROM alerts a JOIN agents g ON g.id=a.agent_id WHERE a.id=? AND g.tenant_id=?');
    $st->execute([$alertId, $tenantId]);
    $alert = $st->fetch(PDO::FETCH_ASSOC);
    if (!$alert) return null;
    foreach (alert_ignore_rules($pdo, $tenantId) as $rule) {
        if (alert_ignore_matches($rule, $alert)) return 'Ignored by operator (' . $rule['scope'] . ')';
    }
    return null;
}

function alert_ignore_save(PDO $pdo, int $tenantId, int $alertId, string $scope, int $actorId, ?bool &$clientScopeDenied = null): bool
{
    $clientScopeDenied = false;
    if (!in_array($scope, ['once', 'device', 'client'], true) || !alert_ignore_available($pdo)) return false;
    return mp_active_tenant_write($pdo, $tenantId, static function (PDO $tx) use ($tenantId, $alertId, $scope, $actorId, &$clientScopeDenied): bool {
        $lock = (string)$tx->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite' ? ' FOR UPDATE' : '';
        $actor = tenant_prepare($tx, "SELECT id FROM users WHERE id=? AND tenant_id=? AND is_active=1
            AND (role='admin' OR (role='tech' AND ? IN ('once','device')))" . $lock, $tenantId);
        $actor->execute([$actorId, $tenantId, $scope]);
        if (!$actor->fetchColumn()) {
            $clientScopeDenied = $scope === 'client';
            return false;
        }
        $st = $tx->prepare("SELECT a.id,a.agent_id,a.rule_key,g.tenant_id,g.client_id FROM alerts a JOIN agents g ON g.id=a.agent_id WHERE a.id=? AND g.tenant_id=? AND g.is_archived=0 AND a.status IN ('open','acked')");
        $st->execute([$alertId,$tenantId]);
        $alert = $st->fetch(PDO::FETCH_ASSOC);
        if (!$alert || ($scope === 'client' && (int)$alert['client_id'] <= 0)) return false;
        if ($scope === 'client') {
            $client = tenant_prepare($tx,'SELECT id FROM clients WHERE id=? AND tenant_id=?',$tenantId);
            $client->execute([(int)$alert['client_id'],$tenantId]);
            if (!$client->fetchColumn()) return false;
        }
        foreach (alert_ignore_rules($tx,$tenantId) as $rule) {
            if ($rule['scope'] === $scope && alert_ignore_matches($rule,$alert)) return true;
        }
        $insert = tenant_prepare($tx,'INSERT INTO alert_ignores (tenant_id,scope,agent_id,client_id,alert_id,rule_key,created_by) VALUES (?,?,?,?,?,?,?)',$tenantId);
        $insert->execute([$tenantId,$scope,$scope === 'client' ? null : (int)$alert['agent_id'],
            $scope === 'client' ? (int)$alert['client_id'] : null,$scope === 'once' ? $alertId : null,$alert['rule_key'],$actorId]);
        return true;
    });
}

function alert_ignore_restore(PDO $pdo, int $tenantId, int $ignoreId, int $actorId): bool
{
    if (!alert_ignore_available($pdo)) return false;
    return mp_active_tenant_write($pdo,$tenantId,static function (PDO $tx) use ($tenantId,$ignoreId,$actorId): bool {
        $st = tenant_prepare($tx,"UPDATE alert_ignores SET restored_at=?,restored_by=? WHERE id=? AND alert_ignores.tenant_id=? AND restored_at IS NULL AND EXISTS (SELECT 1 FROM users u WHERE u.id=? AND u.tenant_id=? AND u.is_active=1 AND u.role IN ('admin','tech'))",$tenantId);
        $st->execute([gmdate('Y-m-d H:i:s'),$actorId,$ignoreId,$tenantId,$actorId,$tenantId]);
        return $st->rowCount() === 1;
    });
}
