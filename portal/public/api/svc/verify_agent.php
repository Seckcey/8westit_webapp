<?php
/**
 * POST /api/svc/verify_agent.php   (service-signed; spec §3.1)
 *
 * The RT backend cannot verify an agent bearer token itself (no DB), so it asks the portal.
 * We mirror authenticate_agent() exactly: sha256(token) → agents WHERE auth_token_hash AND
 * is_archived=0. HTTP stays 200 even for an unknown token; the `ok` flag carries the result.
 *
 * Request:  { "token": "<raw agent bearer token>" }                       (hello v1, older agents)
 *           { "agent_uid": "<GUID>", "rt_cred": "<64 hex>" }               (hello v2, lib/rt_hello.php)
 *   Hello v2 never carries the token: rt_cred = HMAC(raw sha256(token), 'milepost-rt-hello-v1|' + uid),
 *   recomputed here from the stored auth_token_hash and compared with hash_equals. An agent that
 *   carries the rotation marker (it re-enrolled on a hello-v2 version) is refused on the v1 path.
 * Response: { ok:true, agent_id, client_id, site_id, site, hostname, display_name,
 *             is_archived:false, policy_etag, tenant_id }
 *           { ok:false, error:"unknown token" }
 *
 * Phase 7 / T-5: the response carries the device's tenant (derived here, from the token-matched
 * row — the ONLY authenticated device identity on this channel). The backend caches it per
 * connection and echoes it as the tenant claim on every later svc call for this agent, which the
 * portal-side gate (mp_svc_tenant_gate) cross-checks against its own derivation.
 */
declare(strict_types=1);
require_once __DIR__ . '/../../../lib/svc_auth.php';
require_once __DIR__ . '/../../../lib/policy.php';
require_once __DIR__ . '/../../../lib/tenancy.php';
require_once __DIR__ . '/../../../lib/rt_hello.php';
enforce_https();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') json_err('POST required', 405);
require_service();

$in = read_json_body();
$helloV2 = array_key_exists('rt_cred', $in);
if ($helloV2) {
    $uid  = $in['agent_uid'] ?? null;
    $cred = $in['rt_cred'];
    if (!is_string($uid) || !is_string($cred) || !mp_rt_hello_uid_ok($uid)) json_out(['ok' => false, 'error' => 'unknown token']);
    $stmt = db()->prepare(
        'SELECT id, client_id, site_id, site, hostname, display_name, policy_etag, tenant_id, auth_token_hash
           FROM agents WHERE agent_uid = ? AND is_archived = 0'
    );
    $stmt->execute([$uid]);
    $a = $stmt->fetch();
    // One answer for an unknown uid and a wrong credential: no oracle for which uids exist.
    if (!$a || !mp_rt_hello_cred_ok((string)$a['auth_token_hash'], $uid, $cred)) {
        json_out(['ok' => false, 'error' => 'unknown token']);
    }
} else {
    $token = $in['token'] ?? '';
    if (!is_string($token) || $token === '') json_out(['ok' => false, 'error' => 'missing token']);
    $hash = hash('sha256', $token);
    $stmt = db()->prepare(
        'SELECT id, client_id, site_id, site, hostname, display_name, policy_etag, tenant_id, capabilities_json
           FROM agents WHERE auth_token_hash = ? AND is_archived = 0'
    );
    $stmt->execute([$hash]);
    $a = $stmt->fetch();
    if (!$a) json_out(['ok' => false, 'error' => 'unknown token']);
    // A rotated agent never sends its raw token to the RT backend. A raw-token hello that carries
    // its CURRENT token means that token has now reached the backend (a leak, or a downgraded
    // build). So the marker no longer holds: revoke it (the agent is then told to rotate again on
    // its next heartbeat, which retires this token), record it, and refuse this hello like an
    // unknown token. Only a hello that proves the token does this; a wrong credential changes nothing.
    if (mp_token_rotated($a['capabilities_json'] ?? null)) {
        $revokedTenant = tenant_of_agent($a);
        tenant_bind($revokedTenant);
        $revoke = db()->prepare('UPDATE agents SET capabilities_json = ? WHERE id = ? AND tenant_id = ? AND auth_token_hash = ?');
        $revoke->execute([mp_capabilities_without_rotation((string)$a['capabilities_json']), (int)$a['id'], $revokedTenant, $hash]);
        audit(null, (int)$a['id'], 'token_rotation_revoked', 'reason=raw_token_hello');
        json_out(['ok' => false, 'error' => 'unknown token']);
    }
}

// The tenant derives from the AUTHENTICATED device row (T-1 §4 Kind B — the token is the proof),
// never from anything in the request. Bound before any further work, matching the six
// bearer-token endpoints; refuses loudly in pool mode if the row cannot prove its owner.
$tenantId = tenant_of_agent($a);
tenant_bind($tenantId);

// Make sure the etag is populated (lazily compute+persist if the migration backfill missed it).
$etag = $a['policy_etag'];
if ($etag === null || $etag === '') {
    $etag = refresh_agent_policy_etag((int)$a['id']);
}

json_out([
    'ok'           => true,
    'agent_id'     => (int)$a['id'],
    'client_id'    => $a['client_id'] !== null ? (int)$a['client_id'] : null,
    'site_id'      => $a['site_id'] !== null ? (int)$a['site_id'] : null,
    'site'         => (string)($a['site'] ?? ''),
    'hostname'     => (string)($a['hostname'] ?? ''),
    'display_name' => (string)($a['display_name'] ?? ''),
    'is_archived'  => false,
    'policy_etag'  => (string)$etag,
    'tenant_id'    => $tenantId,
    'hello'        => $helloV2 ? 2 : 1,
]);
