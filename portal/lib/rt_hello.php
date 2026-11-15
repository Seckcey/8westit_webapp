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
 * PURE: does this heartbeat still count as a rotated agent? A stored marker is honoured only while
 * the agent does not report a version below hello v2: an older build sends its raw token to the RT
 * backend again, so the token is no longer one the backend never saw.
 */
function mp_heartbeat_rotated(?string $storedJson, string $reportedVersion): bool
{
    return mp_token_rotated($storedJson) && !mp_version_below_hello_v2($reportedVersion);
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
