<?php
/**
 * POST /api/svc/metrics_snapshot.php   (service-signed; spec §3.5)
 *
 * The ONLY path live presence/metrics reach MySQL. Batched across agents and throttled by the
 * backend to at most once/agent/60s, so WS-connected agents write LESS than 60s polling.
 *
 * Per online item: bump agents.last_seen_at + presence='online', upsert agent_metrics_latest.
 * Per offline item: set presence='offline' WITHOUT bumping last_seen_at.
 *
 * Request:  { ts, items:[ { agent_id, online, tenant_id?, local_ip?, last_user?, cpu?, mem?,
 *             disk_c?, uptime_secs? }, ... ] }
 * Response: { ok:true, updated:<count> }
 *
 * Phase 7 / T-5 (blocker 3): one batch spans many agents — in pool mode, many tenants — so there
 * is deliberately NO process-wide bind here. Each item's tenant is derived from the portal's own
 * agents row and cross-checked against the item's claim (mp_svc_tenant_gate); a refused item is
 * skipped (counted, denials audited once per batch) while the rest of the batch proceeds. Alert
 * evaluation then runs per agent inside tenant_scope() of THAT device's tenant.
 */
declare(strict_types=1);
require_once __DIR__ . '/../../../lib/svc_auth.php';
require_once __DIR__ . '/../../../lib/alerts.php';
require_once __DIR__ . '/../../../lib/tenancy.php';
enforce_https();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') json_err('POST required', 405);
require_service();

$in    = read_json_body();
$items = isset($in['items']) && is_array($in['items']) ? $in['items'] : [];

$items = array_filter($items, static fn($it): bool => is_array($it) && (int)($it['agent_id'] ?? 0) > 0);
// Match the policy writers' lock order. PHP 8's stable sort keeps duplicate IDs in receipt order.
usort($items, static fn(array $a, array $b): int => (int)$a['agent_id'] <=> (int)$b['agent_id']);

$pdo = db();
$agFetch = $pdo->prepare('SELECT a.id, a.tenant_id, t.status AS tenant_status FROM agents a LEFT JOIN tenants t ON t.id = a.tenant_id WHERE a.id = ?');
$svcMode = tenant_mode();
$updOnline  = $pdo->prepare(
    'UPDATE agents SET last_seen_at=NOW(), local_ip=?, last_user=?, presence=\'online\' WHERE id=?'
);
$updOffline = $pdo->prepare('UPDATE agents SET presence=\'offline\' WHERE id=?');
$upsert = $pdo->prepare(
    'INSERT INTO agent_metrics_latest (agent_id,cpu,mem,disk_c,uptime_secs,logged_user,sampled_at)
     VALUES (?,?,?,?,?,?,?)
     ON DUPLICATE KEY UPDATE cpu=VALUES(cpu),mem=VALUES(mem),disk_c=VALUES(disk_c),
       uptime_secs=VALUES(uptime_secs),logged_user=VALUES(logged_user),sampled_at=VALUES(sampled_at)'
);

// InnoDB deadlocks invalidate the transaction. Default lock-wait timeouts (1205) affect one statement.
$isBatchRollback = static function (Throwable $e): bool {
    return $e instanceof PDOException
        && ((string)$e->getCode() === '40001' || ($e->errorInfo[0] ?? null) === '40001'
            || (int)($e->errorInfo[1] ?? 0) === 1213);
};

$maxAttempts = 3;
for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
    $updated = 0;
    $skipped = 0;
    $denied  = [];            // reason => count, audited once per batch (never one row per item)
    $tenantByAgent = [];      // gated-ok items only; feeds the per-agent alert scope below
    // Time-series rows accumulated during the loop (NO DB I/O here) and written best-effort AFTER
    // the presence/latest commit, so a history failure can never roll back the critical path.
    $histRows  = [];
    $sampledAt = gmdate('Y-m-d H:i:s'); // UTC fallback until an online item supplies its sample time
    try {
        $pdo->beginTransaction();
        foreach ($items as $it) {
            $aid = (int)$it['agent_id'];
            $online = !empty($it['online']);

            // T-5 gate: derive this item's tenant from OUR agents row, cross-check the item's claim.
            $agFetch->execute([$aid]);
            $agRow = $agFetch->fetch() ?: null;
            $gate  = mp_svc_tenant_gate($agRow, $it['tenant_id'] ?? null, $svcMode, $agRow['tenant_status'] ?? null);
            if (!$gate['ok']) {
                $denied[$gate['reason']] = ($denied[$gate['reason']] ?? 0) + 1;
                $skipped++;
                continue;
            }
            $tenantByAgent[$aid] = $gate['tenant_id'];

            // A stale agent's FK failure affects one statement. A deadlock discards the whole batch.
            try {
                if ($online) {
                    // Receipt of the actual WSS frame, not the later periodic flush of a cached value.
                    $received = $it['received_at'] ?? null;
                    $sampledAt = is_int($received) && $received > 0 && $received <= time() + 300
                        ? gmdate('Y-m-d H:i:s', $received) : gmdate('Y-m-d H:i:s');
                    $localIp  = mb_substr((string)($it['local_ip'] ?? ''), 0, 45);
                    $lastUser = mb_substr((string)($it['last_user'] ?? ''), 0, 128);
                    $updOnline->execute([$localIp, $lastUser, $aid]);

                    $cpu    = isset($it['cpu'])    ? (float)$it['cpu']    : null;
                    $mem    = isset($it['mem'])    ? (float)$it['mem']    : null;
                    $diskC  = isset($it['disk_c']) ? (float)$it['disk_c'] : null;
                    $uptime = isset($it['uptime_secs']) ? (int)$it['uptime_secs'] : null;
                    $logged = mb_substr((string)($it['logged_user'] ?? ($it['last_user'] ?? '')), 0, 128);
                    $upsert->execute([$aid, $cpu, $mem, $diskC, $uptime, $logged, $sampledAt]);

                    // Queue the core numeric samples for the time-series store (back-compat: works for
                    // pre-1.1.8 agents that only send these flat fields).
                    if ($cpu   !== null) $histRows[] = [$aid, 'cpu',      '',   $cpu, $sampledAt];
                    if ($mem   !== null) $histRows[] = [$aid, 'mem',      '',   $mem, $sampledAt];
                    if ($diskC !== null) $histRows[] = [$aid, 'disk_pct', 'C:', $diskC, $sampledAt];

                    // Phase 2 wider metric set: the generic `series` channel ([{k,i,v},...]) carries
                    // per-volume disk, network, SMART, temperature, etc. Validate every tuple — the keys
                    // and instances become metric_key/instance in the store and (escaped) labels in the UI,
                    // so enforce a strict charset, finite numeric values, and a per-agent cap.
                    if (isset($it['series']) && is_array($it['series'])) {
                        $n = 0;
                        foreach ($it['series'] as $sp) {
                            if ($n >= 200) break;                       // cap rows per agent per snapshot
                            if (!is_array($sp)) continue;
                            $k = (string)($sp['k'] ?? '');
                            if (!alert_device_series_key_allowed($k)) continue;
                            if (!isset($sp['v']) || !is_numeric($sp['v'])) continue;
                            $v = (float)$sp['v'];
                            if (!is_finite($v)) continue;
                            $inst = preg_replace('/[^A-Za-z0-9 :._\-]/', '', (string)($sp['i'] ?? ''));
                            $inst = mb_substr($inst, 0, 64);
                            $histRows[] = [$aid, $k, $inst, $v, $sampledAt];
                            $n++;
                        }
                    }
                } else {
                    $updOffline->execute([$aid]);
                }
                $updated++;
            } catch (Throwable $e) {
                if ($isBatchRollback($e)) throw $e;
                $skipped++;
            }
        }
        $pdo->commit();
        break;
    } catch (Throwable $e) {
        $retry = $attempt < $maxAttempts && $isBatchRollback($e);
        try {
            // InnoDB may already have rolled back. Discard any surviving transaction before replay.
            if ($pdo->inTransaction() && !$pdo->rollBack()) $retry = false;
        } catch (Throwable $rollbackError) {
            $retry = false;
        }
        if (!$retry) json_err('Snapshot failed', 500);
        usleep(random_int(20_000, 80_000));
    }
}

// Batch-level audit of tenant-gate denials: one row per request, never one per item — a
// persistently mis-claiming backend must be visible without burying audit_log (the 7,933-row
// sso_deny pile is the standing cautionary tale).
if ($denied) {
    $parts = [];
    foreach ($denied as $reason => $n) $parts[] = "$reason=$n";
    audit(null, null, 'svc_tenant_deny', 'endpoint=metrics_snapshot ' . implode(' ', $parts));
    error_log('[milepost] MP_SVC_TENANT_DENY metrics_snapshot ' . implode(' ', $parts));
}

// ── Time-series history (best-effort, post-commit). A failure here is swallowed: presence and
//    agent_metrics_latest are already durable, and Step 1's chart is a non-critical consumer.
//    INSERT IGNORE absorbs the rare PK collision (same agent/key/instance within one second).
$historied = 0;
if ($histRows) {
    try {
        foreach (array_chunk($histRows, 400) as $chunk) {
            $ph  = implode(',', array_fill(0, count($chunk), '(?,?,?,?,?)'));
            $ins = $pdo->prepare(
                'INSERT IGNORE INTO agent_metric_samples (agent_id, metric_key, instance, value, sampled_at)
                 VALUES ' . $ph
            );
            $args = [];
            foreach ($chunk as $r) { $args[] = $r[0]; $args[] = $r[1]; $args[] = $r[2]; $args[] = $r[3]; $args[] = $r[4]; }
            $ins->execute($args);
            $historied += count($chunk);
        }
    } catch (Throwable $e) {
        // Best-effort only — never fail the snapshot over history. Log so silent telemetry-write
        // loss is visible to ops (the presence/agent_metrics_latest critical path already committed).
        error_log('metrics_snapshot: history insert failed after commit: ' . $e->getMessage());
        $historied = 0;
    }
}

// ── Smart alerting (Phase 2 Step 3): evaluate the just-arrived samples against each device's
//    effective thresholds. Best-effort and fully decoupled — it runs AFTER the metrics commit and
//    history write, only opens/resolves alert rows + enqueues notifications (the every-minute cron
//    sends them), and a failure here never affects presence, metrics, or this response.
if (alerts_enabled() && $histRows) {
    $byAgent = [];
    foreach ($histRows as $r) { $byAgent[$r[0]][] = [$r[1], $r[2], $r[3]]; }
    $alertFailures = 0;
    foreach ($byAgent as $aid => $vals) {
        // T-5: evaluate under THIS device's tenant (every $histRows agent passed the gate, so
        // the map always has it). Contain failures at the same per-agent boundary: one broken
        // tenant/device must not prevent later tenants/devices in this committed batch.
        try {
            tenant_scope($tenantByAgent[(int)$aid], function () use ($pdo, $aid, $vals, $sampledAt) {
                alerts_evaluate($pdo, (int)$aid, $vals, $sampledAt);
            });
        } catch (Throwable $e) {
            // Post-commit and best-effort. Keep the operational signal bounded and privacy-safe:
            // no agent/tenant identifiers, exception message, type, path, or stack.
            if ($alertFailures < 9999) $alertFailures++;
        }
    }
    if ($alertFailures > 0) {
        error_log('metrics_snapshot: post-commit alert failures=' . $alertFailures . ($alertFailures === 9999 ? '+' : ''));
    }
}

json_out(['ok' => true, 'updated' => $updated, 'skipped' => $skipped, 'history' => $historied]);
