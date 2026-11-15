<?php
/**
 * Milepost — the agent's realtime hello v2 and the token-rotation marker (PURE, standalone-loadable).
 * docs/TERMINAL_USER_SHELL_DESIGN.md §6.1.
 *
 * Until hello v2, an agent sent its raw bearer token to the RT backend in `hello`, so the backend
 * held every agent's token and could act as any agent towards the portal (heartbeat, enrollment
 * repair, the terminal key). Hello v2 sends a credential DERIVED from the token instead:
 *
 *   rt_cred = lowercase-hex HMAC-SHA256(key: raw SHA-256(token)   (= hex2bin(agents.auth_token_hash)),
 *                                        msg: 'milepost-rt-hello-v1|' + agent_uid)
 *
 * The portal recomputes it from the stored auth_token_hash of the agent with that agent_uid and
 * compares with hash_equals. The credential proves the token is held without revealing it: nothing
 * that authenticates to the portal's agent endpoints (they all take the bearer token) can be built
 * from it. agent_uid is bound in because the agent knows its GUID, not its integer portal id.
 *
 * Tokens the backend captured before hello v2 are retired by ONE re-enrollment on the first start
 * of the new agent version (the agent presents its enrollment key, which the backend never sees).
 * enroll.php records that as the server-only marker below; no agent can claim it, and only an agent
 * that carries it may be handed the terminal key or a v2 terminal grant. Once it carries it, the
 * portal refuses the raw-token (v1) hello for it.
 */
declare(strict_types=1);

const MP_RT_HELLO_CONTEXT = 'milepost-rt-hello-v1|';
/** Server-only capability marker: written by enroll.php only, never accepted from an agent's claim. */
const MP_TOKEN_ROTATED_MARKER = 'token_rotated_v2';
/** The first agent version that sends hello v2 and rotates its token on first start. */
const MP_RT_HELLO_V2_MIN_VERSION = '1.27.0';

/** PURE: true for an agent_uid the portal will look up (the agent's GUID; at most 64 safe chars). */
function mp_rt_hello_uid_ok(string $uid): bool
{
    return preg_match('/^[A-Za-z0-9-]{1,64}$/D', $uid) === 1;
}

/** PURE: the hello v2 credential for a stored token hash and agent_uid, or '' for unusable input. */
function mp_rt_hello_cred(string $tokenDigestHex, string $agentUid): string
{
    if (preg_match('/^[a-f0-9]{64}$/D', $tokenDigestHex) !== 1 || !mp_rt_hello_uid_ok($agentUid)) return '';
    return hash_hmac('sha256', MP_RT_HELLO_CONTEXT . $agentUid, (string)hex2bin($tokenDigestHex));
}

/** PURE: constant-time check of a presented hello v2 credential. */
function mp_rt_hello_cred_ok(string $tokenDigestHex, string $agentUid, string $presented): bool
{
    $expected = mp_rt_hello_cred($tokenDigestHex, $agentUid);
    return $expected !== '' && preg_match('/^[a-f0-9]{64}$/D', $presented) === 1 && hash_equals($expected, $presented);
}

/** PURE: does a stored capabilities_json carry the server-only rotation marker? */
function mp_token_rotated(?string $capabilitiesJson): bool
{
    if ($capabilitiesJson === null || $capabilitiesJson === '') return false;
    $caps = json_decode($capabilitiesJson, true);
    return is_array($caps) && in_array(MP_TOKEN_ROTATED_MARKER, $caps, true);
}

/**
 * PURE: the capabilities_json enroll.php writes. A (re-)enrollment clears the previous build's
 * claims (as before) and, for an agent version that sends hello v2, records the rotation marker:
 * the token just minted was never sent to the RT backend. Older versions get NULL, as before.
 */
function mp_enroll_capabilities_json(string $agentVersion): ?string
{
    $v = trim($agentVersion);
    if (preg_match('/^[0-9]+\.[0-9]+\.[0-9]+$/D', $v) !== 1) return null;
    if (version_compare($v, MP_RT_HELLO_V2_MIN_VERSION, '<')) return null;
    return json_encode([MP_TOKEN_ROTATED_MARKER]);
}

/** PURE: true for a parseable agent version below the first hello-v2 version. '' or junk is false. */
function mp_version_below_hello_v2(string $agentVersion): bool
{
    $v = trim($agentVersion);
    return preg_match('/^[0-9]+\.[0-9]+\.[0-9]+$/D', $v) === 1 && version_compare($v, MP_RT_HELLO_V2_MIN_VERSION, '<');
}

/** PURE: true for a parseable agent version that sends hello v2. '' or junk is false. */
function mp_version_sends_hello_v2(string $agentVersion): bool
{
    $v = trim($agentVersion);
    return preg_match('/^[0-9]+\.[0-9]+\.[0-9]+$/D', $v) === 1 && version_compare($v, MP_RT_HELLO_V2_MIN_VERSION, '>=');
}

/**
 * PURE: does this heartbeat still count as a rotated agent? A stored marker is honoured only for a
 * heartbeat that reports a parseable version of 1.27.0 or later. An older build sends its raw
 * token to the RT backend again, and a heartbeat with no version, an unparseable one or a
 * pre-release tag cannot show that it is a hello-v2 build, so each of those drops the marker.
 */
function mp_heartbeat_rotated(?string $storedJson, string $reportedVersion): bool
{
    return mp_token_rotated($storedJson) && mp_version_sends_hello_v2($reportedVersion);
}

/** PURE: the audit reason for a marker dropped by a heartbeat: a closed pair of tokens. */
function mp_heartbeat_revoke_reason(string $reportedVersion): string
{
    return mp_version_below_hello_v2($reportedVersion) ? 'older_version' : 'version_unknown';
}

/**
 * PURE: the capability JSON to write, decided AGAIN from the row as it is under the heartbeat's
 * row lock. The first decision was made from a row read before the lock; a raw-token hello may
 * have revoked the marker in between (verify_agent.php). If the locked row no longer counts as
 * rotated, nothing this heartbeat computed may put the marker back or keep a v2 capability:
 * they are removed from what is written. '' (nothing to write) stays ''.
 */
function mp_heartbeat_caps_under_lock(string $capJson, ?string $lockedStoredJson, string $reportedVersion): string
{
    if ($capJson === '' || mp_heartbeat_rotated($lockedStoredJson, $reportedVersion)) return $capJson;
    return mp_capabilities_revoked($capJson);
}

/**
 * PURE: a capability list once the rotation marker no longer holds (canonical JSON list): without
 * the marker, and without the two capabilities that only a rotated agent may keep (terminal_v2 and
 * terminal_v2_capable). Used by both revocation writes (the heartbeat's locked re-check and the
 * raw-token hello in verify_agent.php) so they always leave the same list. A cell that is not a
 * JSON list becomes '[]'.
 */
function mp_capabilities_revoked(?string $json): string
{
    $caps = json_decode((string)$json, true);
    if (!is_array($caps)) return '[]';
    $drop = [MP_TOKEN_ROTATED_MARKER, 'terminal_v2', 'terminal_v2_capable'];
    $caps = array_values(array_filter($caps, static fn($c) => is_string($c) && !in_array($c, $drop, true)));
    return (string)json_encode($caps, JSON_UNESCAPED_SLASHES);
}

/** PURE: did the agent report that it could not lock its data folder? Only the fixed token counts. */
function mp_heartbeat_data_acl_failed($reported): bool
{
    return $reported === 'failed';
}

/**
 * PURE: the heartbeat's marker step. An agent's own claim of the marker is dropped; a marker the
 * portal stored (set by enroll.php) is kept only while it still holds ($rotated, above).
 */
function mp_heartbeat_keep_rotation(array $claimed, bool $rotated): array
{
    $caps = array_values(array_filter($claimed, static fn($c) => $c !== MP_TOKEN_ROTATED_MARKER));
    if ($rotated) $caps[] = MP_TOKEN_ROTATED_MARKER;
    return $caps;
}

/**
 * PURE: a stored capabilities_json with the rotation marker removed (canonical JSON list), for a
 * revocation write. A cell that is not a JSON list becomes '[]'.
 */
function mp_capabilities_without_rotation(?string $storedJson): string
{
    $caps = json_decode((string)$storedJson, true);
    if (!is_array($caps)) $caps = [];
    $caps = array_values(array_filter($caps, static fn($c) => is_string($c) && $c !== MP_TOKEN_ROTATED_MARKER));
    return (string)json_encode($caps, JSON_UNESCAPED_SLASHES);
}

/**
 * PURE: should the heartbeat tell the agent to rotate its token (re-enroll once)? Yes for a
 * hello-v2 version that does not carry the marker: it never rotated, or the marker was revoked.
 */
function mp_rotation_needed(string $agentVersion, bool $rotated): bool
{
    return !$rotated && mp_version_sends_hello_v2($agentVersion);
}
