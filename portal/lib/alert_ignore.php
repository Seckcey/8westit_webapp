<?php
/** Tenant-owned ignores. Standing decisions quietly close matching alerts while telemetry continues. */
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

/** These alerts stay open for a person even when the work queue hides them. */
function alert_ignore_requires_person(string $metricKey): bool
{
    if (!function_exists('alert_human_resolve_only')) require_once __DIR__ . '/alerts.php';
    return $metricKey === 'host_isolation' || alert_human_resolve_only($metricKey);
}

/** Checked under the producer's tenant lock. Synthetic rules supply their actual metric key. */
function alert_ignore_blocks_open(PDO $pdo, int $agentId, string $ruleKey, ?string $metricKey = null): bool
{
    if (!alert_ignore_available($pdo) || alert_ignore_requires_person($metricKey ?? explode(':', $ruleKey, 2)[0])) return false;
    $tenantId = tenant_require();
    $st = tenant_prepare($pdo, "SELECT 1 FROM alert_ignores i JOIN agents g ON g.tenant_id=i.tenant_id
        WHERE g.id=? AND i.tenant_id=? AND i.restored_at IS NULL AND HEX(i.rule_key)=HEX(?)
          AND ((i.scope='device' AND i.agent_id=g.id) OR (i.scope='client' AND i.client_id=g.client_id))
        LIMIT 1" . ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE'), $tenantId);
    $st->execute([$agentId, $tenantId, $ruleKey]);
    return (bool)$st->fetchColumn();
}

/** Close matches for one saved decision, or for every standing decision in a tenant's sweep. */
function alert_ignore_resolve_matching(PDO $pdo, int $tenantId, string $now, ?int $ignoreId = null): int
{
    if (!alert_ignore_available($pdo)) return 0;
    $st = tenant_prepare($pdo, "SELECT a.id,a.metric_key FROM alert_ignores i
        JOIN agents g ON g.tenant_id=i.tenant_id
          AND ((i.scope='device' AND i.agent_id=g.id) OR (i.scope='client' AND i.client_id=g.client_id))
        JOIN alerts a ON a.agent_id=g.id AND HEX(a.rule_key)=HEX(i.rule_key)
        WHERE i.tenant_id=? AND i.restored_at IS NULL AND a.status IN ('open','acked')"
        . ($ignoreId === null ? '' : ' AND i.id=?')
        . ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE'), $tenantId);
    $st->execute($ignoreId === null ? [$tenantId] : [$tenantId, $ignoreId]);
    $closed = 0;
    // Key by alert id: an overlapping client and device decision close the same incident once.
    foreach ($st->fetchAll(PDO::FETCH_KEY_PAIR) as $id => $metricKey) {
        if (alert_ignore_requires_person((string)$metricKey)) continue;
        alert_resolve($pdo, (int)$id, null, $now);
        ++$closed;
    }
    return $closed;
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

function alert_ignore_rules(PDO $pdo, int $tenantId, bool $forUpdate = false): array
{
    if (!alert_ignore_available($pdo)) return [];
    $st = tenant_prepare($pdo,'SELECT * FROM alert_ignores WHERE tenant_id=? AND restored_at IS NULL ORDER BY id DESC'
        . ($forUpdate && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite' ? ' FOR UPDATE' : ''),$tenantId);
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

function alert_ignore_save(PDO $pdo, int $tenantId, int $alertId, string $scope, int $actorId, ?bool &$clientScopeDenied = null, ?int &$closed = null): bool
{
    $clientScopeDenied = false;
    $closed = 0;
    if (!in_array($scope, ['once', 'device', 'client'], true) || !alert_ignore_available($pdo)) return false;
    return mp_active_tenant_write($pdo, $tenantId, static function (PDO $tx) use ($tenantId, $alertId, $scope, $actorId, &$clientScopeDenied, &$closed): bool {
        $lock = (string)$tx->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite' ? ' FOR UPDATE' : '';
        $actor = tenant_prepare($tx, "SELECT id FROM users WHERE id=? AND tenant_id=? AND is_active=1
            AND (role='admin' OR (role='tech' AND ? IN ('once','device')))" . $lock, $tenantId);
        $actor->execute([$actorId, $tenantId, $scope]);
        if (!$actor->fetchColumn()) {
            $clientScopeDenied = $scope === 'client';
            return false;
        }
        $st = $tx->prepare('SELECT a.id,a.agent_id,a.rule_key,a.status,g.tenant_id,g.client_id FROM alerts a JOIN agents g ON g.id=a.agent_id WHERE a.id=? AND g.tenant_id=? AND g.is_archived=0' . $lock);
        $st->execute([$alertId,$tenantId]);
        $alert = $st->fetch(PDO::FETCH_ASSOC);
        if (!$alert || ($scope === 'client' && (int)$alert['client_id'] <= 0)) return false;
        $active = in_array($alert['status'], ['open','acked'], true);
        if (!$active && $scope === 'once') return false;
        if ($scope === 'client') {
            $client = tenant_prepare($tx,'SELECT id FROM clients WHERE id=? AND tenant_id=?',$tenantId);
            $client->execute([(int)$alert['client_id'],$tenantId]);
            if (!$client->fetchColumn()) return false;
        }
        $ignoreId = null;
        foreach (alert_ignore_rules($tx,$tenantId,true) as $rule) {
            if ($rule['scope'] === $scope && alert_ignore_matches($rule,$alert)) {
                $ignoreId = (int)$rule['id'];
                break;
            }
        }
        if ($ignoreId === null) {
            if (!$active) return false; // Only a retry of an existing standing decision can use a closed source.
            $insert = tenant_prepare($tx,'INSERT INTO alert_ignores (tenant_id,scope,agent_id,client_id,alert_id,rule_key,created_by) VALUES (?,?,?,?,?,?,?)',$tenantId);
            $insert->execute([$tenantId,$scope,$scope === 'client' ? null : (int)$alert['agent_id'],
                $scope === 'client' ? (int)$alert['client_id'] : null,$scope === 'once' ? $alertId : null,$alert['rule_key'],$actorId]);
            $ignoreId = (int)$tx->lastInsertId();
        }
        if ($scope !== 'once') $closed = alert_ignore_resolve_matching($tx, $tenantId, gmdate('Y-m-d H:i:s'), $ignoreId);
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
