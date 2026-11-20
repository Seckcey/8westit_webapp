<?php
/**
 * Phase 1F.2 — Policy authoring write-side helpers (validation + scoped etag refresh).
 *
 * Kept SEPARATE from lib/policy.php on purpose: policy.php stays the pure/read-side inheritance
 * core (Phase 1F.1); this file owns everything a WRITE surface needs. Only policies.php (the
 * admin authoring page) should require it.
 *
 * CONTAINMENT: policy_validate_doc() is a strict ALLOWLIST over the agent-operational keys.
 * `thresholds` and `patch_settings` are deliberately NOT writable through this path — they have
 * their own dedicated, validated writers (alerts_action.php / patches_action.php). Unknown keys
 * are rejected outright, so this surface can never smuggle new behavior into policy docs.
 */
declare(strict_types=1);
require_once __DIR__ . '/policy.php';
require_once __DIR__ . '/tenancy.php';   // Phase 7 / T-1: the scoping seam

/** Scope types an assignment may use (mirrors the policy_assignments ENUM). */
function policy_admin_scope_types(): array
{
    return ['global', 'client', 'site', 'group', 'device'];
}

/**
 * The keys this authoring page owns — the agent-operational dimension of a policy doc. Every
 * server-only or unknown key (e.g. `thresholds`, `patch_settings`) is DELIBERATELY excluded so a
 * read-modify-write here can preserve keys owned by the Alerts / Updates writers on the SAME
 * shared `policies` row. Must stay in lockstep with the cases in policy_validate_doc().
 */
function policy_admin_authorable_keys(): array
{
    return ['metrics_interval_s', 'allow_remote', 'allowed_tools', 'deny', 'auto_approve_tiers', 'max_blast_radius', 'monitor_services', 'monitor_processes', 'monitor_event_logs', 'alert_dependency', 'sensor_av_posture', 'sensor_rw_canary', 'sensor_usb_storage'];
}

/** Max entries in a tool list — a defensive cap (admin-only, but bounds doc size / etag work). */
const MP_POLICY_MAX_LIST = 256;

/**
 * Validate an authored policy document (decoded array) against the strict allowlist.
 * Returns ['ok' => true, 'doc' => normalizedDoc] or ['ok' => false, 'error' => plainMessage].
 * Pure — hermetically testable.
 */
function policy_validate_doc(array $doc): array
{
    $out = [];
    foreach ($doc as $key => $value) {
        switch ($key) {
            case 'metrics_interval_s':
                if (!is_int($value) || $value < 15 || $value > 3600) {
                    return ['ok' => false, 'error' => 'metrics_interval_s must be a whole number of seconds between 15 and 3600.'];
                }
                $out[$key] = $value;
                break;
            case 'allow_remote':
                if (!is_bool($value)) return ['ok' => false, 'error' => 'allow_remote must be true or false.'];
                $out[$key] = $value;
                break;
            case 'allowed_tools':
            case 'deny':
                if (!is_array($value) || policy_is_assoc($value)) {
                    return ['ok' => false, 'error' => "$key must be a list of tool names."];
                }
                $clean = [];
                foreach ($value as $item) {
                    if (!is_string($item) || $item === '' || !preg_match('/^[a-z0-9_.-]{1,64}$/i', $item)) {
                        return ['ok' => false, 'error' => "$key entries must be short tool names (letters, numbers, _ . -)."];
                    }
                    $clean[] = $item;
                }
                $clean = array_values(array_unique($clean));
                if (count($clean) > MP_POLICY_MAX_LIST) {
                    return ['ok' => false, 'error' => "$key may list at most " . MP_POLICY_MAX_LIST . ' tools.'];
                }
                $out[$key] = $clean;
                break;
            case 'auto_approve_tiers':
                if (!is_array($value) || policy_is_assoc($value)) {
                    return ['ok' => false, 'error' => 'auto_approve_tiers must be a list.'];
                }
                foreach ($value as $tier) {
                    if (!in_array($tier, ['read', 'mutate'], true)) {
                        return ['ok' => false, 'error' => "auto_approve_tiers may only contain 'read' and 'mutate'."];
                    }
                }
                $out[$key] = array_values(array_unique($value));
                break;
            case 'monitor_services':
                // Phase 2.1: Windows service names the agent samples as svc_running (1/0).
                // STRICT here (authoring): any invalid entry is refused so the admin sees the
                // mistake; the serve side (mp_monitor_services_sanitize) is tolerant instead.
                if (!is_array($value) || policy_is_assoc($value)) {
                    return ['ok' => false, 'error' => 'monitor_services must be a list of Windows service names.'];
                }
                $clean = [];
                foreach ($value as $item) {
                    if (!is_string($item) || trim($item) === '' || !preg_match('/^[A-Za-z0-9 :._\-]{1,64}$/', trim($item))) {
                        return ['ok' => false, 'error' => 'monitor_services entries must be service names (letters, numbers, space : . _ -, max 64 chars).'];
                    }
                    $clean[] = trim($item);
                }
                $clean = array_values(array_unique($clean));
                if (count($clean) > 32) {
                    return ['ok' => false, 'error' => 'monitor_services may list at most 32 services.'];
                }
                $out[$key] = $clean;
                break;
            case 'monitor_processes':
                if (!is_array($value) || policy_is_assoc($value)) {
                    return ['ok' => false, 'error' => 'monitor_processes must be a list of Windows executable names.'];
                }
                $clean = [];
                foreach ($value as $item) {
                    if (!is_string($item) || trim($item) === '' || !preg_match('/^[A-Za-z0-9 ._\-]{1,68}$/', trim($item))) {
                        return ['ok' => false, 'error' => 'monitor_processes entries must be executable names (letters, numbers, space . _ -, max 64 characters before an optional .exe).'];
                    }
                    $name = preg_replace('/\.exe$/i', '', trim($item));
                    if ($name === '' || strlen($name) > 64) {
                        return ['ok' => false, 'error' => 'monitor_processes entries must contain a process basename of at most 64 characters.'];
                    }
                    $clean[] = $name;
                }
                $clean = array_values(array_unique($clean));
                if (count($clean) > 32) {
                    return ['ok' => false, 'error' => 'monitor_processes may list at most 32 processes.'];
                }
                $out[$key] = $clean;
                break;
            case 'monitor_event_logs':
                if (!is_array($value) || !policy_is_assoc($value)) {
                    return ['ok' => false, 'error' => 'monitor_event_logs must be an object like {"enabled": true, "interval_minutes": 5}.'];
                }
                foreach ($value as $sub => $sv) {
                    if (!in_array($sub, ['enabled', 'interval_minutes'], true)) {
                        return ['ok' => false, 'error' => "monitor_event_logs does not accept '" . (string)$sub . "' — only enabled and interval_minutes."];
                    }
                }
                $eventEnabled = $value['enabled'] ?? null;
                if (!is_bool($eventEnabled)) {
                    return ['ok' => false, 'error' => 'monitor_event_logs.enabled must be true or false.'];
                }
                $eventInterval = $value['interval_minutes'] ?? 5;
                if (!is_int($eventInterval) || $eventInterval < 1 || $eventInterval > 60) {
                    return ['ok' => false, 'error' => 'monitor_event_logs.interval_minutes must be a whole number between 1 and 60.'];
                }
                $out[$key] = ['enabled' => $eventEnabled, 'interval_minutes' => $eventInterval];
                break;
            case 'alert_dependency':
                // Phase 2.3 slice 3: name the gateway device this scope's devices sit behind.
                // While that gateway is offline, alert NOTIFICATIONS for devices in scope are
                // recorded as skipped instead of sent (alerts still open — see lib/alert_dependency.php).
                // Cross-client references are refused AT RESOLUTION TIME structurally; authoring
                // validates the shape only (the id is checked against the same-client rule when
                // the engine consults it, failing toward delivery on any mismatch).
                if (!is_array($value) || !policy_is_assoc($value)) {
                    return ['ok' => false, 'error' => 'alert_dependency must be an object like {"gateway_device": <device id>}.'];
                }
                foreach ($value as $sub => $sv) {
                    if ($sub !== 'gateway_device') {
                        return ['ok' => false, 'error' => "alert_dependency does not accept '" . (string)$sub . "' — only gateway_device."];
                    }
                }
                $gwRaw = $value['gateway_device'] ?? null;
                $gw = (is_int($gwRaw) && $gwRaw >= 1) ? $gwRaw
                    : ((is_numeric($gwRaw) && (float)$gwRaw >= 1 && (float)$gwRaw === floor((float)$gwRaw)) ? (int)$gwRaw : null);
                if ($gw === null) {
                    return ['ok' => false, 'error' => 'alert_dependency.gateway_device must be a positive device id (the number in the device page URL).'];
                }
                $out[$key] = ['gateway_device' => $gw];
                break;
            case 'sensor_av_posture':
                // Phase 6.1a: AV/EDR posture sensor (SENSING ONLY) — enable + sample cadence.
                // STRICT here (authoring): unknown sub-keys are refused so the admin sees the
                // mistake; the serve side (mp_sensor_av_posture_sanitize) is tolerant instead and
                // omits the directive entirely unless enabled.
                if (!is_array($value) || !policy_is_assoc($value)) {
                    return ['ok' => false, 'error' => 'sensor_av_posture must be an object like {"enabled": true, "interval_minutes": 15}.'];
                }
                foreach ($value as $sub => $sv) {
                    if (!in_array($sub, ['enabled', 'interval_minutes'], true)) {
                        return ['ok' => false, 'error' => "sensor_av_posture does not accept '" . (string)$sub . "' — only enabled and interval_minutes."];
                    }
                }
                $avEn = $value['enabled'] ?? null;
                if (!is_bool($avEn)) {
                    return ['ok' => false, 'error' => 'sensor_av_posture.enabled must be true or false.'];
                }
                $avIv = $value['interval_minutes'] ?? 15;
                if (!is_int($avIv) || $avIv < 5 || $avIv > 1440) {
                    return ['ok' => false, 'error' => 'sensor_av_posture.interval_minutes must be a whole number between 5 and 1440.'];
                }
                $out[$key] = ['enabled' => $avEn, 'interval_minutes' => $avIv];
                break;
            case 'sensor_rw_canary':
                // Phase 6.1b: ransomware canary + write-velocity sensing (SENSING ONLY — the
                // directive carries enable + cadence and can never carry a response action;
                // design §8, pinned by the 6.1b repo guard). STRICT here (authoring): unknown
                // sub-keys are refused so the admin sees the mistake; the serve side
                // (mp_sensor_rw_canary_sanitize) is tolerant instead and omits the directive
                // entirely unless enabled. The cadence band is 1–60 minutes (default 5) — far
                // below the AV sensor's, because the trip promise is "inside one interval".
                if (!is_array($value) || !policy_is_assoc($value)) {
                    return ['ok' => false, 'error' => 'sensor_rw_canary must be an object like {"enabled": true, "interval_minutes": 5}.'];
                }
                foreach ($value as $sub => $sv) {
                    if (!in_array($sub, ['enabled', 'interval_minutes'], true)) {
                        return ['ok' => false, 'error' => "sensor_rw_canary does not accept '" . (string)$sub . "' — only enabled and interval_minutes."];
                    }
                }
                $rwEn = $value['enabled'] ?? null;
                if (!is_bool($rwEn)) {
                    return ['ok' => false, 'error' => 'sensor_rw_canary.enabled must be true or false.'];
                }
                $rwIv = $value['interval_minutes'] ?? 5;
                if (!is_int($rwIv) || $rwIv < 1 || $rwIv > 60) {
                    return ['ok' => false, 'error' => 'sensor_rw_canary.interval_minutes must be a whole number between 1 and 60.'];
                }
                $out[$key] = ['enabled' => $rwEn, 'interval_minutes' => $rwIv];
                break;
            case 'sensor_usb_storage':
                // Phase 6.2b: USB storage presence sensor (SENSING ONLY) — enable + sample cadence.
                // STRICT here (authoring): unknown sub-keys are refused so the admin sees the
                // mistake; the serve side (mp_sensor_usb_storage_sanitize) is tolerant instead and
                // omits the directive entirely unless enabled. Mirrors sensor_av_posture's shape
                // exactly — no extra fields.
                if (!is_array($value) || !policy_is_assoc($value)) {
                    return ['ok' => false, 'error' => 'sensor_usb_storage must be an object like {"enabled": true, "interval_minutes": 15}.'];
                }
                foreach ($value as $sub => $sv) {
                    if (!in_array($sub, ['enabled', 'interval_minutes'], true)) {
                        return ['ok' => false, 'error' => "sensor_usb_storage does not accept '" . (string)$sub . "' — only enabled and interval_minutes."];
                    }
                }
                $usbEn = $value['enabled'] ?? null;
                if (!is_bool($usbEn)) {
                    return ['ok' => false, 'error' => 'sensor_usb_storage.enabled must be true or false.'];
                }
                $usbIv = $value['interval_minutes'] ?? 15;
                if (!is_int($usbIv) || $usbIv < 5 || $usbIv > 1440) {
                    return ['ok' => false, 'error' => 'sensor_usb_storage.interval_minutes must be a whole number between 5 and 1440.'];
                }
                $out[$key] = ['enabled' => $usbEn, 'interval_minutes' => $usbIv];
                break;
            case 'max_blast_radius':
                if (!is_int($value) || $value < 1 || $value > 100) {
                    return ['ok' => false, 'error' => 'max_blast_radius must be a whole number between 1 and 100.'];
                }
                $out[$key] = $value;
                break;
            default:
                // Unknown keys — including thresholds/patch_settings, which have their own
                // dedicated writers — are refused, never silently dropped.
                return ['ok' => false, 'error' => "'" . (string)$key . "' is not an authorable policy setting on this page."];
        }
    }
    if ($out === []) return ['ok' => false, 'error' => 'The policy document must set at least one setting.'];
    return ['ok' => true, 'doc' => $out];
}

/**
 * Agent ids affected by a scope (for etag refresh after a mutation). Read-only SELECTs.
 */
function policy_agents_for_scope(string $scopeType, ?int $scopeId): array
{
    try {
        // T-SR remediation round 2 (2026-08-10): EVERY branch is tenant-bounded. `agents` is an
        // inheriting table (R3) outside the closed world, so the seam cannot see these reads and no
        // build guard catches them. The `global` branch was the sharp one: it fanned out over EVERY
        // tenant's devices, and its ids feed refresh_agent_policy_etag(), whose UPDATE was equally
        // unpredicated — so one tenant assigning an ordinary "Everyone (global)" policy REWROTE
        // agents.policy_etag on every other tenant's fleet. That column is the RT "policy changed,
        // refetch" signal, so the damage was a real cross-tenant write, not cosmetic.
        $tid = tenant_require();
        switch ($scopeType) {
            case 'global':
                $stmt = db()->prepare('SELECT id FROM agents WHERE is_archived = 0 AND tenant_id = ?');
                $stmt->execute([$tid]);
                break;
            case 'client':
                $stmt = db()->prepare('SELECT id FROM agents WHERE is_archived = 0 AND client_id = ? AND tenant_id = ?');
                $stmt->execute([(int)$scopeId, $tid]);
                break;
            case 'site':
                $stmt = db()->prepare('SELECT id FROM agents WHERE is_archived = 0 AND site_id = ? AND tenant_id = ?');
                $stmt->execute([(int)$scopeId, $tid]);
                break;
            case 'group':
                $stmt = db()->prepare('SELECT id FROM agents WHERE is_archived = 0 AND group_id = ? AND tenant_id = ?');
                $stmt->execute([(int)$scopeId, $tid]);
                break;
            case 'device':
                $stmt = db()->prepare('SELECT id FROM agents WHERE is_archived = 0 AND id = ? AND tenant_id = ?');
                $stmt->execute([(int)$scopeId, $tid]);
                break;
            default:
                return [];
        }
        return array_map('intval', array_column($stmt->fetchAll(), 'id'));
    } catch (TenantScopeMissing|TenantNotScoped $e) {
        throw $e;   // a seam refusal must never read as "this scope touches no devices"
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Recompute + persist the stored agents.policy_etag for every agent a scope touches. Called after
 * every mutation so the change is recorded on each affected device row. Returns the count.
 *
 * NOTE ON EFFECT: this updates the STORED etag (the change signal). The agent-operational keys
 * (deny/allow_remote/allowed_tools/auto_approve_tiers/max_blast_radius) are RESOLVED and shown on
 * the effective-policy preview but are not yet enforced by any agent/queue path — only `thresholds`
 * and `patch_settings` (owned by the Alerts/Updates pages, not authorable here) change behavior
 * today. Enforcement of the operational keys lands with the tools/automation phases.
 */
function policy_refresh_scope_etags(string $scopeType, ?int $scopeId): int
{
    return policy_refresh_scope_rows([['scope_type' => $scopeType, 'scope_id' => $scopeId]]);
}

/**
 * Refresh etags for the UNION of agents across several scope rows, touching each agent at most
 * once (overlapping scopes — e.g. global + client:X — must not refresh the same device twice).
 * $rows: list of ['scope_type'=>string, 'scope_id'=>int|string|null].
 */
function policy_refresh_scope_rows(array $rows): int
{
    $ids = [];
    foreach ($rows as $r) {
        $type = (string)($r['scope_type'] ?? '');
        $sid  = ($r['scope_id'] ?? null) === null ? null : (int)$r['scope_id'];
        foreach (policy_agents_for_scope($type, $sid) as $aid) $ids[$aid] = true;
    }
    foreach (array_keys($ids) as $aid) refresh_agent_policy_etag((int)$aid);
    return count($ids);
}

/* ── Phase 6.2b — SHARED writers (one behavior, two front doors) ─────────────────────────────────
   policies.php (the admin page) and api/assistant_apply.php (the Westy approval click) MUST persist
   policies and assignments through these two functions — never a parallel write path. Westy drafts;
   a human approves; these write. */

/**
 * Shared policy CREATE. $validatedDoc must ALREADY be validator-normalized output
 * (policy_validate_doc()['doc']) — callers never pass raw input, and this function never re-validates
 * (validation is the caller's gate, exactly as on the Policies page). Returns the new policy id.
 */
function policy_admin_create(string $name, string $desc, array $validatedDoc, int $uid): int
{
    $name = mb_substr(trim($name), 0, 128);
    $desc = mb_substr(trim($desc), 0, 255);
    $pdo = db();
    $tid = tenant_require();
    return mp_active_tenant_write($pdo, $tid, static function (PDO $transactionPdo) use (
        $tid, $name, $desc, $validatedDoc, $uid
    ): int {
        tenant_prepare($transactionPdo, 'INSERT INTO policies (tenant_id, name, description, doc_json, created_by) VALUES (?,?,?,?,?)')
            ->execute([$tid, $name, $desc, json_encode($validatedDoc, JSON_UNESCAPED_SLASHES), $uid]);
        return (int)$transactionPdo->lastInsertId();
    });
}

/** Both the scope classification and etag refresh see the same assignment rows. */
function policy_admin_enabled_scopes(PDO $pdo, int $id, bool $lockRows = true): array
{
    $lock = $lockRows && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite' ? ' FOR UPDATE' : '';
    return tenant_query($pdo, 'SELECT DISTINCT scope_type, scope_id FROM policy_assignments WHERE policy_id = ? AND is_enabled = 1 AND tenant_id = ?'
        . $lock, [$id, tenant_require()])->fetchAll(PDO::FETCH_ASSOC);
}

/** The editor replaces its authorable dimension. A monitor edit replaces only its validated JSON member. */
function policy_admin_update(int $id, string $name, string $desc, array $validatedDoc, ?string $monitorKey = null): bool
{
    $tid = tenant_require();
    return mp_active_tenant_write(db(), $tid, static function (PDO $pdo) use ($id, $tid, $name, $desc, $validatedDoc, $monitorKey): bool {
        $sqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $cur = tenant_query($pdo, 'SELECT doc_json FROM policies WHERE id = ? AND tenant_id = ?'
            . ($sqlite ? '' : ' FOR UPDATE'), [$id, $tid])->fetchColumn();
        if ($cur === false) return false;
        if ($monitorKey === null) {
            $existing = json_decode((string)$cur, true);
            if (!is_array($existing)) $existing = [];
            foreach (policy_admin_authorable_keys() as $key) unset($existing[$key]);
            $merged = array_merge($existing, $validatedDoc);
            tenant_query($pdo, 'UPDATE policies SET name = ?, description = ?, doc_json = ? WHERE id = ? AND tenant_id = ?',
                [$name, $desc, json_encode($merged, JSON_UNESCAPED_SLASHES), $id, $tid]);
        } else {
            if (!in_array($monitorKey, ['monitor_services','monitor_processes','monitor_event_logs'], true)
                || array_keys($validatedDoc) !== [$monitorKey]) throw new LogicException('Invalid monitor edit');
            // Preserve untouched JSON types, including {}, numeric object keys and large integers.
            $json = $sqlite ? 'json(?)' : 'CAST(? AS JSON)';
            tenant_query($pdo, "UPDATE policies SET doc_json = JSON_SET(doc_json, ?, $json) WHERE id = ? AND tenant_id = ?",
                ['$.' . $monitorKey, json_encode($validatedDoc[$monitorKey], JSON_THROW_ON_ERROR), $id, $tid]);
        }
        policy_refresh_scope_rows(policy_admin_enabled_scopes($pdo, $id));
        return true;
    });
}

/** Locked implementation for policy_admin_assign(); caller holds the active-tenant row. */
function policy_admin_assign_locked(
    PDO $pdo,
    int $tid,
    int $policyId,
    string $scopeType,
    ?int $scopeId,
    int $priority
): array {
    $pc = tenant_prepare($pdo, 'SELECT id FROM policies WHERE id = ? AND tenant_id = ? FOR UPDATE');
    $pc->execute([$policyId, $tid]);
    if (!$pc->fetch()) return ['ok' => false, 'error' => 'Unknown policy.'];
    if ($scopeType === 'global') {
        $dup = tenant_prepare($pdo, "SELECT id FROM policy_assignments WHERE policy_id = ? AND scope_type = 'global' AND tenant_id = ? FOR UPDATE");
        $dup->execute([$policyId, $tid]);
        if ($dup->fetch()) return ['ok' => false, 'error' => 'That policy is already assigned globally.'];
    } else {
        if ($scopeType === 'client') {
            $sc = tenant_prepare($pdo, 'SELECT id FROM clients WHERE id = ? AND tenant_id = ?');
            $sc->execute([$scopeId, $tid]);
        } elseif ($scopeType === 'site') {
            $sc = tenant_prepare($pdo, 'SELECT s.id FROM sites s JOIN clients c ON c.id = s.client_id AND c.tenant_id = ? WHERE s.id = ?');
            $sc->execute([$tid, $scopeId]);
        } elseif ($scopeType === 'group') {
            $sc = tenant_prepare($pdo, 'SELECT g.id FROM device_groups g JOIN clients c ON c.id = g.client_id AND c.tenant_id = ? WHERE g.id = ?');
            $sc->execute([$tid, $scopeId]);
        } else {
            $sc = $pdo->prepare('SELECT id FROM agents WHERE id = ? AND tenant_id = ? AND is_archived = 0');
            $sc->execute([$scopeId, $tid]);
        }
        if ($scopeId === null || $scopeId <= 0 || !$sc->fetch()) {
            return ['ok' => false, 'error' => 'That scope does not exist.'];
        }
    }
    tenant_prepare($pdo, 'INSERT INTO policy_assignments (tenant_id, policy_id, scope_type, scope_id, priority, is_enabled) VALUES (?,?,?,?,?,1)')
        ->execute([$tid, $policyId, $scopeType, $scopeId, $priority]);
    return ['ok' => true];
}

/**
 * Shared assignment ADD — the exact checks the Policies page has always enforced (valid scope type,
 * existing policy, existing scope target, single global row guarded in-app, archived devices
 * excluded), then the INSERT (enabled) + scoped etag refresh. Returns ['ok'=>true] or
 * ['ok'=>false,'error'=>plainMessage] — the same plain refusals the page flashes, so every front
 * door speaks one language.
 */
function policy_admin_assign(int $policyId, string $scopeType, ?int $scopeId, int $priority = 100): array
{
    $priority = max(0, min(10000, $priority));
    if (!in_array($scopeType, policy_admin_scope_types(), true)) {
        return ['ok' => false, 'error' => 'Pick a valid scope.'];
    }
    $scopeId = $scopeType === 'global' ? null : (int)$scopeId;
    $tid = tenant_require();
    $result = mp_active_tenant_write(
        db(),
        $tid,
        static fn(PDO $pdo): array => policy_admin_assign_locked(
            $pdo, $tid, $policyId, $scopeType, $scopeId, $priority
        )
    );
    if (!empty($result['ok'])) {
        policy_refresh_scope_etags($scopeType, $scopeId);
    }
    return $result;
}
