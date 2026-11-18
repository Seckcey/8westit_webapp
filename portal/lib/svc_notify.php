<?php
/**
 * Milepost — Phase 8.1 (Path B): signed alert lifecycle emission to Safeharbor.
 *
 * Detection paths (threshold engine in alerts_apply, the offline sweep, the
 * baseline sweep) call svc_notify_alert_event() at GENUINE open/resolve
 * transitions only — never for reminders or escalations. Enqueue is all that
 * happens in the hot path: one frozen payload row into svc_outbox. The signed
 * POST happens only in cron/svc_dispatch.php via svc_dispatch_due().
 *
 * One direction: Milepost sends, Safeharbor receives. No write-back, no
 * remote commands, no remediation. DEFAULT OFF (`svc.enabled` absent/false):
 * the hooks enqueue nothing and production behaviour is byte-identical.
 *
 * The signature MUST match Safeharbor's verifier (lib/svc_auth.php there)
 * byte-for-byte: hex HMAC-SHA256 over "{timestamp}\n{raw_body}", sent as
 * X-8W-Service / X-8W-Timestamp / X-8W-Signature.
 */
declare(strict_types=1);
if (is_file(__DIR__ . '/alert_ignore.php')) require_once __DIR__ . '/alert_ignore.php';
require_once __DIR__ . '/bootstrap.php';
/* Phase 7 / T-5: the outbox INSERT routes through the seam with its lineage-derived tenant.
   Tolerant for the same hermetic-fixture reason as alerts.php — a fixture that actually reaches
   the INSERT without tenancy.php fails LOUDLY on the undefined function, the correct direction. */
if (is_file(__DIR__ . '/tenancy.php')) {
    require_once __DIR__ . '/tenancy.php';
}

const SVC_BACKOFF_MINUTES     = [1, 5, 15];   /* then 15 until max_attempts (dead-letter) */
const SVC_MAX_ATTEMPTS_DEFAULT = 10;

function svc_enabled(): bool
{
    $s = cfg('svc', []);   /* Milepost cfg() is a flat top-level lookup — no dot paths */
    return is_array($s) && !empty($s['enabled']);
}

/**
 * Enqueue one frozen payload for an alert lifecycle transition. NEVER throws —
 * a broken emission path must never take the alert engine down with it — with
 * ONE deliberate exception: a tenancy-scope or lifecycle refusal re-throws,
 * because it means the caller is mis-scoped or no longer active and a
 * swallowed refusal would silently stop the outbox instead of naming the bug.
 */
function svc_notify_alert_event(PDO $pdo, int $alertId, string $event): void
{
    if (!svc_enabled()) return;
    if (!in_array($event, ['opened', 'resolved'], true)) return;
    try {
        $boundTenantId = tenant_require();
        $row = svc_alert_join_row($pdo, $alertId);
        if (!$row) return;
        // Phase 7 / T-5: the outbox row's tenant comes from DATA LINEAGE — svc_alert_join_row()
        // already joined alerts → agents for this exact alert, so ag.tenant_id (the R3 owner) is in
        // hand at zero extra cost. Never the bound/session tenant: this runs from cron and the svc
        // ingest path, where the bound tenant is absent or someone else's.
        $tenantId = (int)($row['tenant_id'] ?? 0);
        if ($tenantId <= 0) {
            throw new TenantScopeMissing('svc_notify: no device lineage for alert ' . $alertId);
        }
        if ($tenantId !== $boundTenantId) {
            throw new TenantLifecycleInvalid('svc enqueue lineage is outside the bound tenant');
        }
        // Serialize the final lineage read and INSERT with suspend/close. The first read only finds
        // the tenant row to lock; after waiting, ownership and active status are proven again.
        mp_active_tenant_write($pdo, $tenantId, static function (PDO $transactionPdo) use (
            $tenantId, $boundTenantId, $alertId, $event
        ): void {
            $lockedRow = svc_alert_join_row($transactionPdo, $alertId);
            if (!is_array($lockedRow) || (int)($lockedRow['tenant_id'] ?? 0) !== $tenantId
                || $tenantId !== $boundTenantId) {
                throw new TenantLifecycleInvalid('svc enqueue lineage changed');
            }
            if ($event === 'opened' && function_exists('alert_ignore_reason') && alert_ignore_reason($transactionPdo,$tenantId,$alertId) !== null) return;
            // S11: an offline computer cannot be asked anything, so its ticket carries what the
            // server already knows. The note is optional; the ticket is not. A failed read sends
            // the alert without it. A tenancy refusal still stops the enqueue, as below.
            $triage = [];
            if ($event === 'opened' && $lockedRow['rule_key'] === 'offline') {
                try {
                    require_once __DIR__.'/svc_triage.php';
                    $triage = svc_triage_read($transactionPdo, $lockedRow);
                } catch (TenantScopeMissing|TenantNotScoped|TenantLifecycleInvalid $e) {
                    throw $e;
                } catch (Throwable $e) {
                    error_log('svc_notify: offline triage unavailable (alert ' . $alertId . '): ' . $e->getMessage());
                }
            }
            $payload = svc_build_payload($lockedRow, $event, $triage);
            if ($payload === null) return;
            tenant_query($transactionPdo,
                'INSERT INTO svc_outbox (tenant_id, alert_id, event, payload_json, max_attempts, next_attempt_at)
                 VALUES (?,?,?,?,?,?)',
                [
                    $tenantId,
                    $alertId,
                    $event,
                    json_encode($payload, JSON_UNESCAPED_SLASHES),
                    SVC_MAX_ATTEMPTS_DEFAULT,
                    gmdate('Y-m-d H:i:s'),
                ],
                $tenantId
            );
        });
    } catch (TenantScopeMissing|TenantNotScoped|TenantLifecycleInvalid $e) {
        // The ONE exception to never-throws: a tenancy refusal means the caller is mis-scoped, and
        // swallowing it here is exactly how the outbox would silently stop delivering (the failure
        // the R2 write guard's ledger singles this file out for). Loud beats wrong-tenant.
        throw $e;
    } catch (Throwable $e) {
        error_log('svc_notify enqueue failed (alert ' . $alertId . ' ' . $event . '): ' . $e->getMessage());
    }
}

/** Alert + endpoint + client, exactly as stored — no re-derivation. ag.tenant_id rides along so
 *  the T-5 outbox stamp derives from lineage already in hand (alert → device owner, ruling R3). */
function svc_alert_join_row(PDO $pdo, int $alertId): ?array
{
    $q = tenant_prepare($pdo,
        'SELECT a.id, a.agent_id, a.rule_key, a.metric_key, a.instance, a.severity, a.message,
                a.opened_at, a.resolved_at,
                ag.hostname, ag.display_name, ag.tenant_id, c.name AS client_name, c.suite_customer_id
           FROM alerts a
           JOIN agents  ag ON ag.id = a.agent_id
           JOIN clients c  ON c.id  = ag.client_id AND c.tenant_id = ?
          WHERE a.id = ?'
    );
    $q->execute([tenant_require(), $alertId]);
    return $q->fetch() ?: null;
}

/** Pure payload builder (hermetically tested). Null when the event is out of contract. */
function svc_build_payload(array $row, string $event, array $triage = []): ?array
{
    if (!in_array($event, ['opened', 'resolved'], true)) return null;
    $when = ($event === 'resolved') ? ($row['resolved_at'] ?? null) : ($row['opened_at'] ?? null);
    $ts   = $when ? strtotime($when . ' UTC') : time();
    // S11: Safeharbor routes the ticket by this id, not by the client's name. Anything that is not
    // a lowercase UUIDv4 is sent as null, which Safeharbor reads as "no id": it then matches the
    // name as before. A malformed id would instead send the ticket to its intake client.
    $id = $row['suite_customer_id'] ?? null;
    $customer = is_string($id) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $id) === 1 ? $id : null;
    $payload = [
        'event'        => $event,
        'external_key' => 'alert:' . (int)$row['id'],
        'occurred_at'  => gmdate('c', $ts),
        'client'       => ['name' => (string)($row['client_name'] ?? ''), 'customer_id'=>$customer],
        'endpoint'     => [
            'hostname'     => (string)($row['hostname'] ?? ''),
            'display_name' => (string)($row['display_name'] ?? ''),
        ],
        'alert' => [
            'rule_key'   => (string)($row['rule_key'] ?? ''),
            'metric_key' => (string)($row['metric_key'] ?? ''),
            'instance'   => (string)($row['instance'] ?? ''),
            'severity'   => (string)($row['severity'] ?? ''),
            'message'    => (string)($row['message'] ?? ''),
        ],
    ];
    if ($event === 'opened' && $payload['alert']['rule_key'] === 'offline' && $triage !== []) {
        $payload['alert']['triage'] = $triage;
    }
    return $payload;
}

/** Pure signing (hermetically tested against the Safeharbor verifier's algorithm). */
function svc_sign_request(string $rawBody, string $secret, ?int $ts = null): array
{
    $ts = $ts ?? time();
    return [
        'timestamp' => (string)$ts,
        'signature' => hash_hmac('sha256', $ts . "\n" . $rawBody, $secret),
    ];
}

/** Pure retry schedule: 1, 5, then 15 minutes between attempts. */
function svc_backoff_minutes(int $attemptsAfterFailure): int
{
    if ($attemptsAfterFailure < 1) return SVC_BACKOFF_MINUTES[0];
    return SVC_BACKOFF_MINUTES[min($attemptsAfterFailure, 3) - 1];
}

/** POST one signed payload to Safeharbor. 2xx = delivered. Mirrors webhook_curl conventions. */
function svc_post(string $rawBody, ?string &$err = null): bool
{
    $sc       = cfg('svc', []);   /* flat lookup: cfg() returns the whole block */
    $s        = is_array($sc) ? $sc : [];
    $endpoint = (string)($s['endpoint'] ?? '');
    $service  = (string)($s['service'] ?? 'milepost');
    $secret   = (string)($s['hmac_secret'] ?? '');
    if ($endpoint === '' || !preg_match('#^https://#i', $endpoint)) { $err = 'invalid svc endpoint'; return false; }
    if ($secret === '')   { $err = 'svc secret not configured'; return false; }
    if (!function_exists('curl_init')) { $err = 'cURL not available'; return false; }
    $sig = svc_sign_request($rawBody, $secret);
    $ch = curl_init($endpoint);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $rawBody,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'X-8W-Service: ' . $service,
            'X-8W-Timestamp: ' . $sig['timestamp'],
            'X-8W-Signature: ' . $sig['signature'],
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 12,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_FOLLOWLOCATION => false,
    ]);
    $resp = curl_exec($ch);
    if ($resp === false) { $err = 'curl: ' . curl_error($ch); curl_close($ch); return false; }
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code >= 200 && $code < 300) return true;
    $err = 'http ' . $code . ': ' . mb_substr((string)$resp, 0, 180);
    return false;
}

/**
 * Drain due outbox rows FOR THE TENANT IN SCOPE. Returns ['due','sent','failed','dead']; rows that
 * exhaust max_attempts stay undelivered (dead-letter) and are counted in
 * 'dead' so the cron can surface them to operators.
 *
 * Slice B: the driving read is bounded to the bound tenant (the per-tenant cron loop's visit).
 * Lifecycle suspension/close dead-letters retryable undelivered rows; each actual send holds the
 * same active-tenant row lock so a stale fan-out snapshot cannot send or overwrite that decision.
 * The per-call LIMIT remains per tenant per tick.
 * $sender is injectable for hermetic tests: fn(string $rawBody, ?string &$err): bool
 */
function svc_dispatch_due(PDO $pdo, int $limit = 10, ?callable $sender = null): array
{
    $sender = $sender ?? static function (string $rawBody, ?string &$err): bool {
        return svc_post($rawBody, $err);
    };
    $now = gmdate('Y-m-d H:i:s');
    $st = tenant_prepare($pdo,
        'SELECT * FROM svc_outbox
          WHERE tenant_id = ? AND delivered_at IS NULL AND next_attempt_at <= ? AND attempts < max_attempts AND (last_error IS NULL OR last_error <> "operator_ticket_reset")
          ORDER BY id ASC LIMIT ' . max(1, $limit)
    );
    $st->execute([tenant_require(), $now]);
    $due = $st->fetchAll();

    $attempted = 0; $sent = 0; $failed = 0; $dead = 0;
    $tenantId = tenant_require();
    foreach ($due as $candidate) {
        $outcome = mp_active_tenant_write(
            $pdo,
            $tenantId,
            static function (PDO $transactionPdo) use ($candidate, $tenantId, $now, $sender): ?array {
                $lock = (string)$transactionPdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
                    ? tenant_prepare(
                        $transactionPdo,
                        'SELECT * FROM svc_outbox
                          WHERE id = ? AND tenant_id = ? AND delivered_at IS NULL
                            AND next_attempt_at <= ? AND attempts < max_attempts AND (last_error IS NULL OR last_error <> "operator_ticket_reset")',
                        $tenantId
                    )
                    : tenant_prepare(
                        $transactionPdo,
                        'SELECT * FROM svc_outbox
                          WHERE id = ? AND tenant_id = ? AND delivered_at IS NULL
                            AND next_attempt_at <= ? AND attempts < max_attempts AND (last_error IS NULL OR last_error <> "operator_ticket_reset") FOR UPDATE',
                        $tenantId
                    );
                $lock->execute([(int)$candidate['id'], $tenantId, $now]);
                $row = $lock->fetch();
                if (!is_array($row)) return null;

                if (($row['event'] ?? '') === 'opened' && function_exists('alert_ignore_reason') && alert_ignore_reason($transactionPdo,$tenantId,(int)$row['alert_id']) !== null) {
                    tenant_query($transactionPdo,'UPDATE svc_outbox SET attempts=max_attempts,last_error=? WHERE id=? AND tenant_id=? AND delivered_at IS NULL',
                        ['Ignored by operator',(int)$row['id'],$tenantId],$tenantId);
                    return null;
                }

                $err = null;
                if ($sender((string)$row['payload_json'], $err)) {
                    tenant_query(
                        $transactionPdo,
                        'UPDATE svc_outbox SET delivered_at = ?, last_error = ""
                          WHERE id = ? AND tenant_id = ? AND delivered_at IS NULL AND attempts < max_attempts',
                        [gmdate('Y-m-d H:i:s'), (int)$row['id'], $tenantId],
                        $tenantId
                    );
                    return ['sent' => true, 'dead' => false];
                }

                $attempts = (int)$row['attempts'] + 1;
                $next = gmdate('Y-m-d H:i:s', time() + svc_backoff_minutes($attempts) * 60);
                tenant_query(
                    $transactionPdo,
                    'UPDATE svc_outbox SET attempts = ?, last_error = ?, next_attempt_at = ?
                      WHERE id = ? AND tenant_id = ? AND delivered_at IS NULL AND attempts < max_attempts',
                    [$attempts, mb_substr((string)$err, 0, 255), $next, (int)$row['id'], $tenantId],
                    $tenantId
                );
                return ['sent' => false, 'dead' => $attempts >= (int)$row['max_attempts']];
            }
        );
        if ($outcome === null) continue;
        $attempted++;
        if ($outcome['sent']) {
            $sent++;
        } else {
            $failed++;
            if ($outcome['dead']) $dead++;
        }
    }
    return ['due' => $attempted, 'sent' => $sent, 'failed' => $failed, 'dead' => $dead];
}
