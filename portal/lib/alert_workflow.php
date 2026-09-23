<?php
/** Smarter Alerts v1 — tenant-safe assignment and timed notification muting. */
declare(strict_types=1);
if (is_file(__DIR__ . '/alert_ignore.php')) require_once __DIR__ . '/alert_ignore.php';
require_once __DIR__ . '/bootstrap.php';
if (is_file(__DIR__ . '/tenancy.php')) require_once __DIR__ . '/tenancy.php';

const MP_ALERT_WORKFLOW_SOURCES = ['endpoint', 'network', 'network_rule'];
const MP_ALERT_MUTE_MINUTES = [15, 60, 240, 1440];

function alert_workflow_schema_available(?PDO $pdo = null): bool
{
    static $cache = [];
    $pdo = $pdo ?? db();
    $key = spl_object_id($pdo);
    if (array_key_exists($key, $cache)) return $cache[$key];
    try {
        $driver = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $count = $driver === 'sqlite'
            ? $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='alert_workflows'")->fetchColumn()
            : $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='alert_workflows'")->fetchColumn();
        return $cache[$key] = ((int)$count === 1);
    } catch (Throwable $e) { return $cache[$key] = false; }
}

function alert_workflow_source_for_resource(string $kind): string
{
    return $kind === 'network_device' ? 'network'
        : ($kind === 'network_interface' ? 'network_rule' : 'endpoint');
}

/** Add workflow_source/assignee/mute fields to presentation rows. */
function alert_workflow_attach(array $alerts, ?PDO $pdo = null, ?int $nowTs = null): array
{
    $pdo = $pdo ?? db();
    $nowTs = $nowTs ?? time();
    foreach ($alerts as &$row) {
        $row['workflow_source'] = alert_workflow_source_for_resource((string)($row['resource_kind'] ?? 'agent'));
        $row['assigned_user_id'] = null;
        $row['assigned_user_name'] = null;
        $row['muted_until'] = null;
        $row['is_muted'] = false;
    }
    unset($row);
    if ($alerts === [] || !alert_workflow_schema_available($pdo)) return $alerts;

    $tid = tenant_require();
    $st = tenant_prepare($pdo,
        'SELECT w.source_type,w.source_id,w.assigned_user_id,w.muted_until,
                COALESCE(NULLIF(u.full_name,\'\'),u.username) AS assigned_user_name
           FROM alert_workflows w
           LEFT JOIN users u ON u.id=w.assigned_user_id AND u.tenant_id=w.tenant_id
          WHERE w.tenant_id=?', $tid);
    $st->execute([$tid]);
    $map = [];
    foreach ($st->fetchAll() as $wf) $map[(string)$wf['source_type'] . ':' . (int)$wf['source_id']] = $wf;
    foreach ($alerts as &$row) {
        $key = (string)$row['workflow_source'] . ':' . (int)$row['id'];
        if (!isset($map[$key])) continue;
        $wf = $map[$key];
        $row['assigned_user_id'] = $wf['assigned_user_id'] !== null ? (int)$wf['assigned_user_id'] : null;
        $row['assigned_user_name'] = $wf['assigned_user_name'] !== null ? (string)$wf['assigned_user_name'] : null;
        $row['muted_until'] = $wf['muted_until'] !== null ? (string)$wf['muted_until'] : null;
        $muteTs = $row['muted_until'] ? strtotime($row['muted_until'] . ' UTC') : false;
        $row['is_muted'] = $muteTs !== false && $muteTs > $nowTs;
    }
    unset($row);
    return $alerts;
}

function alert_workflow_users(?PDO $pdo = null): array
{
    $pdo = $pdo ?? db();
    $tid = tenant_require();
    $st = tenant_prepare($pdo,
        "SELECT id,COALESCE(NULLIF(full_name,''),username) AS name,role
           FROM users WHERE tenant_id=? AND is_active=1 AND role IN('admin','tech') ORDER BY name", $tid);
    $st->execute([$tid]);
    return array_map(static fn(array $r): array => [
        'id' => (int)$r['id'], 'name' => (string)$r['name'], 'role' => (string)$r['role'],
    ], $st->fetchAll());
}

function alert_workflow_source_exists(PDO $pdo, int $tenantId, string $source, int $sourceId): bool
{
    if (!in_array($source, MP_ALERT_WORKFLOW_SOURCES, true) || $sourceId <= 0) return false;
    if ($source === 'endpoint') {
        $st = $pdo->prepare('SELECT 1 FROM alerts a JOIN agents g ON g.id=a.agent_id WHERE a.id=? AND g.tenant_id=?');
        $st->execute([$sourceId, $tenantId]);
    } elseif ($source === 'network') {
        $st = tenant_prepare($pdo, 'SELECT 1 FROM network_alerts WHERE id=? AND tenant_id=?', $tenantId);
        $st->execute([$sourceId, $tenantId]);
    } else {
        $st = tenant_prepare($pdo, 'SELECT 1 FROM network_rule_alerts WHERE id=? AND tenant_id=?', $tenantId);
        $st->execute([$sourceId, $tenantId]);
    }
    return (bool)$st->fetchColumn();
}

function alert_workflow_row_exists(PDO $pdo, int $tenantId, string $source, int $sourceId): bool
{
    $st = tenant_prepare($pdo,
        'SELECT 1 FROM alert_workflows WHERE tenant_id=? AND source_type=? AND source_id=?', $tenantId);
    $st->execute([$tenantId,$source,$sourceId]);
    return (bool)$st->fetchColumn();
}

function alert_workflow_assign(string $source, int $sourceId, int $assigneeId, int $actorId, ?PDO $pdo = null): bool
{
    $pdo = $pdo ?? db();
    if (!alert_workflow_schema_available($pdo)) return false;
    $tid = tenant_require();
    return mp_active_tenant_write($pdo, $tid, static function(PDO $tx) use ($tid,$source,$sourceId,$assigneeId,$actorId): bool {
        if (!alert_workflow_source_exists($tx, $tid, $source, $sourceId)) return false;
        if ($assigneeId > 0) {
            $user = tenant_prepare($tx, "SELECT 1 FROM users WHERE id=? AND tenant_id=? AND is_active=1 AND role IN('admin','tech')", $tid);
            $user->execute([$assigneeId, $tid]);
            if (!$user->fetchColumn()) return false;
        }
        if (alert_workflow_row_exists($tx, $tid, $source, $sourceId)) {
            $st = tenant_prepare($tx,
                'UPDATE alert_workflows SET assigned_user_id=?,updated_by=?
                  WHERE tenant_id=? AND source_type=? AND source_id=?', $tid);
            $st->execute([$assigneeId > 0 ? $assigneeId : null,$actorId,$tid,$source,$sourceId]);
        } else {
            $st = tenant_prepare($tx,
                'INSERT INTO alert_workflows (tenant_id,source_type,source_id,assigned_user_id,updated_by)
                 VALUES (?,?,?,?,?)', $tid);
            $st->execute([$tid,$source,$sourceId,$assigneeId > 0 ? $assigneeId : null,$actorId]);
        }
        return true;
    });
}

function alert_workflow_mute(string $source, int $sourceId, int $minutes, int $actorId, ?PDO $pdo = null): bool
{
    $pdo = $pdo ?? db();
    if (!alert_workflow_schema_available($pdo) || ($minutes !== 0 && !in_array($minutes, MP_ALERT_MUTE_MINUTES, true))) return false;
    $tid = tenant_require();
    return mp_active_tenant_write($pdo, $tid, static function(PDO $tx) use ($tid,$source,$sourceId,$minutes,$actorId): bool {
        if (!alert_workflow_source_exists($tx, $tid, $source, $sourceId)) return false;
        $until = $minutes > 0 ? gmdate('Y-m-d H:i:s', time() + $minutes * 60) : null;
        if (alert_workflow_row_exists($tx, $tid, $source, $sourceId)) {
            $st = tenant_prepare($tx,
                'UPDATE alert_workflows SET muted_until=?,muted_by=?,updated_by=?
                  WHERE tenant_id=? AND source_type=? AND source_id=?', $tid);
            $st->execute([$until,$minutes > 0 ? $actorId : null,$actorId,$tid,$source,$sourceId]);
        } else {
            $st = tenant_prepare($tx,
                'INSERT INTO alert_workflows (tenant_id,source_type,source_id,muted_until,muted_by,updated_by)
                 VALUES (?,?,?,?,?,?)', $tid);
            $st->execute([$tid,$source,$sourceId,$until,$minutes > 0 ? $actorId : null,$actorId]);
        }

        if ($minutes > 0) {
            $reason = 'Muted by technician until ' . $until . ' UTC';
            if ($source === 'endpoint') {
                $q = tenant_prepare($tx, "UPDATE alert_deliveries SET status='skipped',last_error=? WHERE tenant_id=? AND alert_id=? AND status='pending'", $tid);
            } elseif ($source === 'network') {
                $q = tenant_prepare($tx, "UPDATE network_alert_deliveries SET status='skipped',last_error=? WHERE tenant_id=? AND network_alert_id=? AND status='pending'", $tid);
            } else {
                $q = tenant_prepare($tx, "UPDATE network_rule_deliveries SET status='skipped',last_error=? WHERE tenant_id=? AND network_rule_alert_id=? AND status='pending'", $tid);
            }
            $q->execute([$reason,$tid,$sourceId]);
        }
        return true;
    });
}

/** Dispatch-time truth check. Missing table/state/expired mute means deliver normally. */
function alert_workflow_mute_reason(PDO $pdo, int $tenantId, string $source, int $sourceId, string $now): ?string
{
    if ($source === 'endpoint' && function_exists('alert_ignore_reason')) {
        $ignore = alert_ignore_reason($pdo,$tenantId,$sourceId);
        if ($ignore !== null) return $ignore;
    }
    if (!alert_workflow_schema_available($pdo) || !in_array($source, MP_ALERT_WORKFLOW_SOURCES, true)) return null;
    $st = tenant_prepare($pdo,
        'SELECT muted_until FROM alert_workflows WHERE tenant_id=? AND source_type=? AND source_id=? AND muted_until>?', $tenantId);
    $st->execute([$tenantId,$source,$sourceId,$now]);
    $until = $st->fetchColumn();
    return $until !== false ? ('Muted by technician until ' . (string)$until . ' UTC') : null;
}
