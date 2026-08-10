<?php
/**
 * POST /api/enroll.php
 * Agent presents a pre-shared enrollment key and its self-generated GUID.
 * We create (or re-attach) the agent row and issue a unique bearer token.
 *
 * Body: { "enrollment_key": "...", "agent_uid": "GUID", "hostname": "...",
 *         "os_name": "...", "os_version": "...", "agent_version": "..." }
 * Returns: { ok, token, heartbeat_secs, rustdesk: { relay_host, relay_key } }
 */
declare(strict_types=1);
require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/realtime.php';
require_once __DIR__ . '/../../lib/update.php';
enforce_https();

// Brute-force backstop: enrollment keys are 256-bit (unguessable), but failure floods still
// cost DB work and log noise — throttle repeated REJECTED attempts per source IP. Counted from
// the audit log (no new table); fail-OPEN on a DB hiccup so a logging problem never blocks
// fleet enrollment.
const ENROLL_FAIL_WINDOW_SECS = 600;
const ENROLL_FAIL_MAX = 10;

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') json_err('POST required', 405);

// Enrollment rotates or creates an agent credential. Refuse before even the throttle/audit lookup
// if the configured mode cannot safely represent the live registry, so no token or fleet row can be
// mutated under an ambiguous tenant model.
try {
    tenant_mode();
} catch (TenantModeInvalid $e) {
    json_err('Enrollment unavailable', 503);
}

$in = read_json_body();
$key      = trim((string)($in['enrollment_key'] ?? ''));
$uid      = trim((string)($in['agent_uid'] ?? ''));
$hostname = mb_substr(trim((string)($in['hostname'] ?? '')), 0, 128);
$osName   = mb_substr(trim((string)($in['os_name'] ?? '')), 0, 128);
$osVer    = mb_substr(trim((string)($in['os_version'] ?? '')), 0, 64);
$ver      = mb_substr(trim((string)($in['agent_version'] ?? '')), 0, 32);

if ($key === '' || !preg_match('/^[a-f0-9]{64}$/i', $key)) json_err('Invalid enrollment key');
if (!preg_match('/^[0-9a-fA-F-]{36}$/', $uid)) json_err('Invalid agent_uid');

// Throttle repeated failures from this source BEFORE doing the lookup (see constants above).
try {
    $f = db()->prepare(
        "SELECT COUNT(*) FROM audit_log
          WHERE action = 'enroll' AND detail LIKE 'rejected%' AND ip = ?
            AND created_at > (NOW() - INTERVAL " . ENROLL_FAIL_WINDOW_SECS . " SECOND)"
    );
    $f->execute([client_ip()]);
    if ((int)$f->fetchColumn() >= ENROLL_FAIL_MAX) {
        audit(null, null, 'enroll', 'rejected throttled host=' . $hostname);
        json_err('Too many attempts', 429);
    }
} catch (PDOException $e) { /* fail-open: an audit-read hiccup must never block enrollment */ }

// Validate the enrollment key through the registered T-4 resolver: ONE pinned statement that
// resolves key -> client -> tenant, so the device's tenant derives from the key's customer and
// never from anything the request asserts.
$ek = tenant_resolve_by('enrollment_key', strtolower($key));
if (!$ek) {
    audit(null, null, 'enroll', 'rejected bad key host=' . $hostname);
    json_err('Enrollment key not recognized', 403);
}
if (!empty($ek['expires_at']) && strtotime($ek['expires_at'] . ' UTC') < time()) {
    audit(null, null, 'enroll', 'rejected expired key host=' . $hostname);
    json_err('Enrollment key has expired', 403);
}

// T-4 tenant gate (founder ruling 2026-08-09): a key with no customer, an unresolvable tenant, or
// a non-active tenant refuses — a device is never tenant-less, and a suspended MSP does not grow
// its fleet. The audit row names the real reason; the installer is told only "not accepted".
$gate = mp_enroll_tenant_gate($ek);
if (!$gate['ok']) {
    audit(null, null, 'enroll', 'rejected ' . $gate['reason'] . ' key#' . (int)$ek['id'] . ' host=' . $hostname);
    json_err('Enrollment key not accepted', 403);
}
$tenantId = (int)$gate['tenant_id'];

// Deployment options carried by the key (columns may be absent on very old DBs).
$kSite   = (string)($ek['site'] ?? '');
$kTags   = (string)($ek['tags'] ?? '');
$kPrefix = (string)($ek['name_prefix'] ?? '');
$displayName = ($kPrefix !== '' ? $kPrefix : '') . $hostname;

// Issue a fresh token (returned once, stored only as a hash).
$token = bin2hex(random_bytes(32));
$tokenHash = hash('sha256', $token);
$pdo = db();

// Re-enroll if this GUID already exists, else create.
$stmt = $pdo->prepare('SELECT id, tenant_id FROM agents WHERE agent_uid = ?');
$stmt->execute([$uid]);
$existing = $stmt->fetch();

// T-4: a re-enroll must not MOVE a device between tenants. The key proves membership of ITS
// tenant only; re-attaching another tenant's agent_uid with it would be a cross-tenant device
// capture (and a token takeover of that device). Single-tenant today both sides are 1, so this
// refuses nothing yet — it exists for the first day that stops being true. (Reassignment stays a
// deliberate future operator action — the R3 reclaim design — never a side effect of enrolling.)
if ($existing && (int)$existing['tenant_id'] !== $tenantId) {
    audit(null, (int)$existing['id'], 'enroll', 'rejected tenant_mismatch key#' . (int)$ek['id'] . ' host=' . $hostname);
    json_err('Enrollment key not accepted', 403);
}

// Every write below runs under the key's resolved tenant, so audit() stamps the rows correctly.
$agentId = tenant_scope($tenantId, function () use ($pdo, $existing, $tenantId, $tokenHash, $hostname, $osName, $osVer, $ver, $ek, $kSite, $kTags, $displayName, $uid) {
    if ($existing) {
        // Re-enroll: keep existing client/site/tags if already set, else apply the key's.
        $stmt = $pdo->prepare(
            'UPDATE agents SET auth_token_hash=?, hostname=?, os_name=?, os_version=?,
                agent_version=?, client_id=COALESCE(client_id, ?),
                site = CASE WHEN site = \'\' THEN ? ELSE site END,
                tags = CASE WHEN tags = \'\' THEN ? ELSE tags END,
                is_archived=0
             WHERE id=?'
        );
        $stmt->execute([$tokenHash, $hostname, $osName, $osVer, $ver, $ek['client_id'],
                        $kSite, $kTags, $existing['id']]);
        $agentId = (int)$existing['id'];
        // Re-attaches count against the key too — they were previously uncounted, which made a
        // quiet token takeover invisible. (A re-enroll overwrites auth_token_hash for a known
        // agent_uid without any proof of the old token; counting + a distinct audit action below
        // is the detection surface for that.)
        $pdo->prepare('UPDATE enrollment_keys SET use_count = use_count + 1 WHERE id = ?')
            ->execute([$ek['id']]);
    } else {
        // Stamped (R2/T-4): the new device belongs to the key's customer's tenant — explicitly,
        // never via the column DEFAULT.
        $stmt = $pdo->prepare(
            'INSERT INTO agents (tenant_id, client_id, site, tags, agent_uid, auth_token_hash, hostname, display_name,
                os_name, os_version, agent_version, last_seen_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,NOW())'
        );
        $stmt->execute([$tenantId, $ek['client_id'], $kSite, $kTags, $uid, $tokenHash, $hostname, $displayName,
                        $osName, $osVer, $ver]);
        $agentId = (int)$pdo->lastInsertId();
        // Count installs against the deployment key.
        $pdo->prepare('UPDATE enrollment_keys SET use_count = use_count + 1 WHERE id = ?')
            ->execute([$ek['id']]);
    }

    audit(null, $agentId, $existing ? 'enroll_reattach' : 'enroll', 'host=' . $hostname);
    return $agentId;
});

$rd = cfg('rustdesk', []);
$resp = [
    'ok' => true,
    'token' => $token,
    'heartbeat_secs' => 60,
    'rustdesk' => [
        'relay_host' => $rd['relay_host'] ?? '',
        'relay_key'  => $rd['relay_key'] ?? '',
    ],
];
// Advertise the real-time WS endpoint so agents learn it without an MSI change.
// Old agents ignore this unknown key (spec §7.1).
$ws = rt_agent_ws_url();
if ($ws !== '') $resp['realtime_url'] = $ws;

// Auto-update directive (off by default). enroll has no agent row loaded — re-SELECT so a
// re-enrolling device keeps its previously-set per-device target_version. Old agents ignore
// this unknown key.
$arStmt = $pdo->prepare('SELECT id, agent_version, target_version FROM agents WHERE id = ?');
$arStmt->execute([$agentId]);
$agentRow = $arStmt->fetch();
if ($agentRow) {
    $upd = resolve_agent_update($agentRow);
    if ($upd !== null) $resp['update'] = $upd;
}

json_out($resp);
