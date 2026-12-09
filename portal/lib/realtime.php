<?php
/**
 * Portal → Milepost RT backend client (spec §3.7).
 *
 * The portal calls the Node backend's /internal/* routes to (a) push an instant command to a
 * connected agent and (b) read live presence/metrics for the dashboard. Same shared-secret +
 * HMAC scheme the backend uses to call us (spec §2.1), with the portal as the caller.
 *
 * EVERYTHING here fails gracefully: if real-time is disabled or the backend is unreachable,
 * functions return a benign result (rt_dispatch_command → ['ok'=>false,'delivered'=>false],
 * rt_presence → []) so the caller can fall back to the existing jobs queue / MySQL snapshot.
 * Nothing in the portal ever hard-depends on the backend being up.
 */
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/rt_wakeup.php';   // which agents take realtime wake-ups (pure)

/** Is the real-time integration switched on in config? */
function rt_enabled(): bool
{
    $rt = cfg('realtime', []);
    return is_array($rt) && !empty($rt['enabled']);
}

/** Base URL of the backend (no trailing slash), or '' if not configured. */
function rt_backend_base(): string
{
    $rt = cfg('realtime', []);
    return rtrim((string)($rt['backend_url'] ?? ''), '/');
}

/** WS URL advertised to agents via enroll/heartbeat, or '' when disabled. */
function rt_agent_ws_url(): string
{
    if (!rt_enabled()) return '';
    $rt = cfg('realtime', []);
    return (string)($rt['agent_ws_url'] ?? '');
}

/** Browser metrics uses the existing agent WSS origin/route, with no credential in its URL. */
function rt_metrics_ws_url(): string
{
    $url = rt_agent_ws_url();
    return preg_match('~^wss://[A-Za-z0-9.-]+(?::[0-9]{1,5})?/[^?#]*$~D', $url) === 1
        ? $url . '?view=metrics' : '';
}

/**
 * Make a signed POST/GET to the backend's /internal/* path.
 * Returns the decoded JSON array, or null on ANY transport/parse error (caller falls back).
 *
 * @param string $method 'POST' | 'GET'
 * @param string $path   path beginning with '/internal/...' (no host)
 * @param array  $body   JSON body for POST (ignored for GET)
 * @param string $query  raw query string for GET (without leading '?'), e.g. 'agent_ids=1,2'
 * @param ?int   $timeoutMsOverride  per-call timeout; defaults to realtime.dispatch_timeout_ms.
 *                                   Terminal opens need > the backend's 10 s ack cap, so the
 *                                   portal never reports failure for an open the backend is
 *                                   still legitimately waiting on.
 */
function rt_call(string $method, string $path, array $body = [], string $query = '',
                 ?int $timeoutMsOverride = null): ?array
{
    if (!rt_enabled()) return null;
    $base = rt_backend_base();
    $secret = (string) cfg('service_secret', '');
    if ($base === '' || $secret === '' || $secret === 'CHANGE_ME_64_HEX') return null;

    $method = strtoupper($method) === 'GET' ? 'GET' : 'POST';
    $payload = $method === 'POST' ? json_encode($body, JSON_UNESCAPED_SLASHES) : '';
    if ($payload === false) $payload = '';

    // The HMAC covers METHOD\nSIGNED_PATH\nTS\nNONCE\nsha256(body). SIGNED_PATH is the path plus
    // '?' + the raw query when one is present (the query-aware base — signedPath() in
    // realtime/backend/src/serviceSign.js is the mirror), so a GET's parameters — notably
    // /internal/presence's agent_ids AND tenant_id — ride inside the signature and cannot be
    // substituted in flight. An empty query contributes nothing (never a bare '?'), so query-less
    // requests sign byte-identically under this rule and the retired path-only rule.
    //
    // History: between T-5 and the 2026-08-09 RT container redeploy this signer had to use the
    // legacy path-only base — the production container predated the query-aware verifier, and
    // signing path?query made every query-carrying GET 401 and silently disabled the RT channel.
    // The T-5 container (deployment record §0.6) verifies query-aware first, so query-aware
    // signing is back on; the backend's transitional path-only fallback was removed in the same
    // slice, closing the T-5 doc §8 tail.
    $ts    = (string) time();
    $nonce = rt_uuidv4();
    $bodyHash = hash('sha256', $payload);
    $signedPath = ($method === 'GET' && $query !== '') ? $path . '?' . $query : $path;
    $signBase = $method . "\n" . $signedPath . "\n" . $ts . "\n" . $nonce . "\n" . $bodyHash;
    $sign  = hash_hmac('sha256', $signBase, $secret);

    $url = $base . $path;
    if ($method === 'GET' && $query !== '') $url .= '?' . $query;

    $rt = cfg('realtime', []);
    $timeoutMs = $timeoutMsOverride !== null && $timeoutMsOverride > 0
        ? $timeoutMsOverride
        : (int)($rt['dispatch_timeout_ms'] ?? 4000);

    $headers = [
        'Content-Type: application/json',
        'X-Milepost-Service: '   . $secret,
        'X-Milepost-Timestamp: ' . $ts,
        'X-Milepost-Nonce: '     . $nonce,
        'X-Milepost-Sign: '      . $sign,
    ];

    // Prefer cURL; fall back to a stream context if cURL is unavailable on the host.
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_CONNECTTIMEOUT_MS => $timeoutMs,
            CURLOPT_TIMEOUT_MS     => $timeoutMs,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        if ($method === 'POST') curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($resp === false || $code < 200 || $code >= 300) return null;
        $data = json_decode((string)$resp, true);
        return is_array($data) ? $data : null;
    }

    // Stream fallback.
    $ctx = stream_context_create(['http' => [
        'method'        => $method,
        'header'        => implode("\r\n", $headers),
        'content'       => $payload,
        'timeout'       => max(1, (int)ceil($timeoutMs / 1000)),
        'ignore_errors' => true,
    ]]);
    $resp = @file_get_contents($url, false, $ctx);
    if ($resp === false) return null;
    $data = json_decode((string)$resp, true);
    return is_array($data) ? $data : null;
}

/**
 * Push an already-minted job to a connected agent over WS (spec §3.7 /internal/dispatch).
 * The portal must have created the job via job_create with dispatch='realtime' (status=running)
 * BEFORE calling this. Returns ['ok'=>bool,'delivered'=>bool].
 *
 * delivered=false (agent offline, or backend down) means the caller should leave/return the
 * job to the polling path (status='queued') so the 60s poller picks it up.
 */
function rt_dispatch_command(int $agentId, int $jobId, string $jobType, string $payload,
                             int $timeoutSecs = 300, ?string $toolActionId = null,
                             ?int $tenantId = null): array
{
    if (in_array($jobType, ['file_push','file_pull'], true)) return ['ok'=>false,'delivered'=>false];
    // T-5 routing discipline: when the caller supplies the device's LINEAGE tenant
    // (mp_agent_tenant_lineage — never the session), the backend refuses delivery to a connection
    // whose verified identity carries a different tenant. Optional end-to-end: an old backend
    // ignores the field, an absent value means today's behaviour, and an undelivered push always
    // falls back to the polling floor, which re-authenticates the device by its own token.
    // The one place a command is pushed. An agent that would run the frame's own payload is never
    // pushed to, whoever the caller is; the caller's fallback puts the job on the polling queue.
    if (!rt_agent_accepts_push($agentId, $tenantId)) return ['ok' => false, 'delivered' => false];
    $notAfter = time() + max(1, $timeoutSecs);
    $body = [
        'agent_id'       => $agentId,
        'job_id'         => $jobId,
        'job_type'       => $jobType,
        'payload'        => $payload,
        'timeout_secs'   => $timeoutSecs,
        'not_after'      => $notAfter,
        'tool_action_id' => $toolActionId,
    ];
    if ($tenantId !== null && $tenantId > 0) $body['tenant_id'] = $tenantId;
    $res = rt_call('POST', '/internal/dispatch', $body);
    if ($res === null) return ['ok' => false, 'delivered' => false];
    return [
        'ok'        => !empty($res['ok']),
        'delivered' => !empty($res['delivered']),
    ];
}

/**
 * Fetch live presence/metrics for a set of agents (spec §3.7 /internal/presence).
 * Returns a map agentId(int) => info array, or [] on any failure (caller falls back to
 * agent_metrics_latest in MySQL and shows "live metrics unavailable").
 */
function rt_presence(array $agentIds, ?int $tenantId = null, ?string $viewer = null, bool $watch = false): array
{
    $ids = array_values(array_filter(array_map('intval', $agentIds), static fn($i) => $i > 0));
    if (!$ids) return [];
    // T-5: an optional tenant filter (defense in depth — the ids are already tenant-scoped by the
    // caller's seam query). When present, the backend reports only agents whose verified identity
    // matches; unknown/mismatched read as offline, and the MySQL snapshot fallback still renders.
    $query = 'agent_ids=' . implode(',', $ids);
    if ($tenantId !== null && $tenantId > 0) $query .= '&tenant_id=' . $tenantId;
    if ($viewer !== null && preg_match('/^[a-f0-9]{64}$/D', $viewer) === 1)
        $query .= '&viewer=' . $viewer . '&watch=' . ($watch ? '1' : '0');
    $res = rt_call('GET', '/internal/presence', [], $query);
    if ($res === null || empty($res['ok']) || !isset($res['agents']) || !is_array($res['agents'])) {
        return [];
    }
    $out = [];
    foreach ($res['agents'] as $k => $v) {
        if (is_array($v)) $out[(int)$k] = $v;
    }
    return $out;
}

/** Convenience: live presence for a single agent, or null when unavailable. */
function rt_presence_one(int $agentId, ?int $tenantId = null, ?string $viewer = null, bool $watch = false): ?array
{
    $map = rt_presence([$agentId], $tenantId, $viewer, $watch);
    return $map[$agentId] ?? null;
}

/**
 * May the portal PUSH a command to this agent over realtime? Only to a Windows agent on
 * MP_RT_WAKEUP_MIN_VERSION or later (lib/rt_wakeup.php): it treats the frame as a wake-up and
 * claims the job over HTTPS. An older agent would run what the frame carries, so it is never
 * pushed to and its work goes through the polling queue. False when unknown or on any error.
 *
 * This is deliberately NOT part of rt_agent_online(): presence ("is this computer connected right
 * now?") is used all over the product and must stay true for an older agent that is connected.
 */
function rt_agent_accepts_push(int $agentId, ?int $tenantId = null): bool
{
    try {
        $scoped = $tenantId !== null && $tenantId > 0;
        $st = db()->prepare('SELECT os_name, agent_version FROM agents WHERE id = ? AND is_archived = 0'
            . ($scoped ? ' AND tenant_id = ?' : ''));
        $st->execute($scoped ? [$agentId, $tenantId] : [$agentId]);
        $row = $st->fetch();
    } catch (Throwable $e) {
        return false;
    }
    return is_array($row) && rt_version_takes_wakeups((string)($row['os_name'] ?? ''), (string)($row['agent_version'] ?? ''));
}

/** Is the agent currently connected to the backend? Conservative: false when unknown. */
function rt_agent_online(int $agentId, ?int $tenantId = null): bool
{
    $p = rt_presence_one($agentId, $tenantId);
    return $p !== null && !empty($p['online']);
}

/** Backend health probe (spec §3.7 /healthz). Returns the decoded body or null. */
function rt_healthz(): ?array
{
    return rt_call('GET', '/healthz');
}

/** RFC-4122 v4 UUID (no extension dependency). */
function rt_uuidv4(): string
{
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}
