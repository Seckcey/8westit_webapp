<?php
/**
 * Milepost — Phase 5 (Modern Remote Tools & Technician UX), Tier A: Governed Quick Actions.
 *
 * A curated, admin-managed catalog (`tool_actions`) of one-click actions a technician can run on a
 * single device. Every run is governed and audited via `tool_invocations`, dispatched through the
 * existing RT-first / poll-fallback path (lib/realtime.php + jobs), and links back via jobs.tool_action_id.
 *
 * SECURITY (the load-bearing parts):
 *   - The browser NEVER sends a command. It sends action_id + declared params only; the server loads
 *     payload_tmpl from tool_actions and substitutes STRICTLY-VALIDATED params (tool_params_validate)
 *     with job_type-aware escaping (tool_escape). Params are data, never command syntax.
 *   - payload_tmpl / rendered command are NEVER exposed to the browser (see tool_action_display).
 *   - tier -> role gate is enforced server-side (tool_role_allowed); read/standard = admin+tech,
 *     elevated/destructive = admin-only (+ confirm). Blast radius is always 1 (single device).
 *   - Everything is config-gated by tools.enabled (default OFF).
 */
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/realtime.php';

/** Master kill-switch (config tools.enabled). While false the whole Quick Actions surface is off. */
function tools_enabled(): bool
{
    $t = cfg('tools', []);
    return is_array($t) && !empty($t['enabled']);
}

/** Tier ordering (higher = more privileged). */
function tool_tier_rank(string $tier): int
{
    return ['read' => 0, 'standard' => 1, 'elevated' => 2, 'destructive' => 3][$tier] ?? 1;
}

/** May a role run an action of this tier? read/standard = admin+tech; elevated/destructive = admin only. */
function tool_role_allowed(string $tier, string $role): bool
{
    if (!in_array($role, ['admin', 'tech'], true)) return false;   // internal only; future client roles denied
    if (tool_tier_rank($tier) >= tool_tier_rank('elevated')) return $role === 'admin';
    return true;
}

/** An action needs an explicit confirmation before running? (destructive/elevated, or requires_approval). */
function tool_requires_confirm(array $row): bool
{
    return !empty($row['requires_approval']) || tool_tier_rank((string)$row['tier']) >= tool_tier_rank('elevated');
}

/** One raw catalog row (server-side only — INCLUDES payload_tmpl; never hand this to the browser). */
function tool_get(string $id): ?array
{
    try { $st = db()->prepare('SELECT * FROM tool_actions WHERE id=?'); $st->execute([$id]); return $st->fetch() ?: null; }
    catch (Throwable $e) { return null; }
}

/** All catalog rows (admin view — includes disabled). Server-side only. */
function tool_catalog_all(): array
{
    try { return db()->query('SELECT * FROM tool_actions ORDER BY tier, display_name')->fetchAll(); }
    catch (Throwable $e) { return []; }
}

/**
 * BROWSER-SAFE display for one action. Returns ONLY safe fields — id, display_name, description, tier,
 * job_type, requires_confirm, and the param form fields (name/label/type/enum). NEVER payload_tmpl.
 */
function tool_action_display(array $row): array
{
    $schema = json_decode((string)($row['params_schema'] ?? '{}'), true);
    $props  = (is_array($schema) && isset($schema['properties']) && is_array($schema['properties'])) ? $schema['properties'] : [];
    $req    = (is_array($schema) && isset($schema['required']) && is_array($schema['required'])) ? $schema['required'] : [];
    $params = [];
    foreach ($props as $name => $spec) {
        if (!is_array($spec)) continue;
        $params[] = [
            'name'     => (string)$name,
            'label'    => (string)($spec['label'] ?? $name),
            'type'     => (string)($spec['type'] ?? 'string'),
            'enum'     => (isset($spec['enum']) && is_array($spec['enum'])) ? array_values($spec['enum']) : null,
            'required' => in_array($name, $req, true),
        ];
    }
    return [
        'id'               => (string)$row['id'],
        'display_name'     => (string)$row['display_name'],
        'description'      => (string)($row['description'] ?? ''),
        'tier'             => (string)$row['tier'],
        'job_type'         => (string)$row['job_type'],
        'requires_confirm' => tool_requires_confirm($row),
        'params'           => $params,
        // For the admin management view only; the run UI ignores it:
        'is_enabled'       => (int)($row['is_enabled'] ?? 0) === 1,
    ];
}

/** Browser-safe catalog the given role may RUN (enabled + role-visible). No payload_tmpl. */
function tools_catalog_for_role(string $role): array
{
    $out = [];
    foreach (tool_catalog_all() as $row) {
        if ((int)$row['is_enabled'] !== 1) continue;
        if (!tool_role_allowed((string)$row['tier'], $role)) continue;
        $out[] = tool_action_display($row);
    }
    return $out;
}

/** Browser-safe FULL catalog for the admin management view (includes disabled). No payload_tmpl. */
function tools_catalog_admin(): array
{
    return array_map('tool_action_display', tool_catalog_all());
}

/* ── Parameter validation (strict) ───────────────────────────────────────────────────────────────
   Reject unknown/extra keys, missing required, wrong types, out-of-enum, bad pattern, length/range.
   Returns ['ok'=>bool,'error'=>string,'clean'=>array] — clean holds ONLY declared, validated values. */
function tool_params_validate($schemaJson, array $params): array
{
    $schema = is_array($schemaJson) ? $schemaJson : json_decode((string)$schemaJson, true);
    if (!is_array($schema)) return ['ok' => false, 'error' => 'Bad action schema.'];
    $props = (isset($schema['properties']) && is_array($schema['properties'])) ? $schema['properties'] : [];
    $req   = (isset($schema['required']) && is_array($schema['required'])) ? $schema['required'] : [];

    // Reject unknown/extra keys (additionalProperties is never allowed).
    foreach (array_keys($params) as $k) {
        if (!array_key_exists($k, $props)) return ['ok' => false, 'error' => 'Unknown parameter: ' . $k];
    }
    // Reject missing required.
    foreach ($req as $r) {
        if (!array_key_exists($r, $params) || $params[$r] === '' || $params[$r] === null) {
            return ['ok' => false, 'error' => 'Missing required parameter: ' . $r];
        }
    }

    $clean = [];
    foreach ($props as $name => $spec) {
        if (!array_key_exists($name, $params)) continue;   // optional + absent
        if (!is_array($spec)) return ['ok' => false, 'error' => 'Bad schema for: ' . $name];
        $v    = $params[$name];
        $type = (string)($spec['type'] ?? 'string');

        // Type check + coercion (POST values arrive as strings).
        if ($type === 'integer') {
            if (!is_string($v) && !is_int($v)) return ['ok' => false, 'error' => $name . ': integer required'];
            $s = (string)$v;
            if (!preg_match('/^-?\d+$/', $s)) return ['ok' => false, 'error' => $name . ': integer required'];
            $v = (int)$s;
        } elseif ($type === 'number') {
            if (!is_numeric($v)) return ['ok' => false, 'error' => $name . ': number required'];
            $v = (float)$v;
        } elseif ($type === 'boolean') {
            if (in_array($v, ['1', 'true', true, 1], true)) $v = true;
            elseif (in_array($v, ['0', 'false', false, 0], true)) $v = false;
            else return ['ok' => false, 'error' => $name . ': boolean required'];
        } else { // string
            if (!is_string($v)) return ['ok' => false, 'error' => $name . ': string required'];
            if (strpos($v, "\0") !== false) return ['ok' => false, 'error' => $name . ': invalid character'];
        }

        // enum
        if (isset($spec['enum']) && is_array($spec['enum']) && !in_array($v, $spec['enum'], true)) {
            return ['ok' => false, 'error' => $name . ': not an allowed value'];
        }
        // string length
        if ($type === 'string') {
            $len = mb_strlen($v);
            if (isset($spec['minLength']) && $len < (int)$spec['minLength']) return ['ok' => false, 'error' => $name . ': too short'];
            if (isset($spec['maxLength']) && $len > (int)$spec['maxLength']) return ['ok' => false, 'error' => $name . ': too long'];
            if (isset($spec['pattern']) && !preg_match('/' . str_replace('/', '\/', (string)$spec['pattern']) . '/u', $v)) {
                return ['ok' => false, 'error' => $name . ': invalid format'];
            }
        }
        // numeric range
        if ($type === 'integer' || $type === 'number') {
            if (isset($spec['minimum']) && $v < $spec['minimum']) return ['ok' => false, 'error' => $name . ': below minimum'];
            if (isset($spec['maximum']) && $v > $spec['maximum']) return ['ok' => false, 'error' => $name . ': above maximum'];
        }
        $clean[$name] = $v;
    }
    return ['ok' => true, 'error' => '', 'clean' => $clean];
}

/**
 * Escape ONE validated value as a job_type-appropriate quoted LITERAL — the value can never break out
 * into command syntax. PowerShell: single-quoted literal (doubling `'`), which treats ; | ` $() & and
 * newlines literally. CMD: strip the chars that stay dangerous inside double quotes (`"` `%` `!` and
 * control chars), then double-quote.
 */
function tool_escape($value, string $jobType): string
{
    $s = is_bool($value) ? ($value ? 'true' : 'false') : (string)$value;
    if ($jobType === 'cmd') {
        $s = str_replace(["\0", "\r", "\n"], '', $s);
        $s = str_replace(['"', '%', '!', '^', '&', '|', '<', '>'], '', $s);   // defense-in-depth (enum params carry none)
        return '"' . $s . '"';
    }
    // powershell (and any other shell-ish default): single-quoted literal.
    $s = str_replace("\0", '', $s);
    return "'" . str_replace("'", "''", $s) . "'";
}

/** Render payload_tmpl by substituting {{param}} placeholders with escaped, validated values. */
function tool_render_payload(string $tmpl, array $clean, string $jobType): string
{
    $out = $tmpl;
    foreach ($clean as $k => $v) {
        $rep = tool_escape($v, $jobType);
        // Use preg_replace_CALLBACK (not preg_replace) so `$N` / `\N` / `\` inside the escaped value are
        // inserted LITERALLY and never interpreted as replacement-string backreferences. (No exploit with
        // the enum-only starter catalog, but this is the correct behavior for any future free-text param.)
        $out = preg_replace_callback('/\{\{\s*' . preg_quote($k, '/') . '\s*\}\}/', static fn() => $rep, $out);
    }
    return $out;
}

/** Safe audit for a DENIED/INVALID quick-action attempt (no params/command/secret — category + ids only). */
function tool_audit_denied(int $uid, string $actionId, int $agentId, string $reason): void
{
    try {
        audit($uid > 0 ? $uid : null, $agentId > 0 ? $agentId : null, 'tool_action_denied',
              'action=' . mb_substr($actionId, 0, 64) . ' reason=' . $reason);
    } catch (Throwable $e) { /* never let auditing break the request */ }
}

/**
 * Run a governed quick action on ONE device. Full lifecycle: gate -> validate -> invocation row ->
 * mint+dispatch job (RT-first/poll-fallback) -> link -> audit. Returns a result array.
 *
 * @param array $user  the acting user row (must be an internal role).
 */
function tool_invoke(string $actionId, int $agentId, array $rawParams, array $user, bool $confirmed): array
{
    // Every DENIED/INVALID attempt is audited (safe metadata only) and stops BEFORE template rendering or
    // job creation — this surfaces probing/injection attempts without a partial tool_invocations row.
    $uid  = (int)($user['id'] ?? 0);
    $role = (string)($user['role'] ?? '');
    if (!tools_enabled())        { tool_audit_denied($uid, $actionId, $agentId, 'kill_switch');       return ['ok' => false, 'error' => 'Quick Actions are turned off.', 'code' => 503]; }
    if (!in_array($role, ['admin', 'tech'], true)) { tool_audit_denied($uid, $actionId, $agentId, 'unauthorized_role'); return ['ok' => false, 'error' => 'Your account cannot run actions.', 'code' => 403]; }

    $row = tool_get($actionId);
    if (!$row || (int)$row['is_enabled'] !== 1) { tool_audit_denied($uid, $actionId, $agentId, 'unknown_action'); return ['ok' => false, 'error' => 'Unknown or disabled action.', 'code' => 404]; }
    $tier    = (string)$row['tier'];
    $jobType = (string)$row['job_type'];

    if (!tool_role_allowed($tier, $role))          { tool_audit_denied($uid, $actionId, $agentId, 'unauthorized_tier'); return ['ok' => false, 'error' => 'You are not allowed to run this action.', 'code' => 403]; }
    if (tool_requires_confirm($row) && !$confirmed){ tool_audit_denied($uid, $actionId, $agentId, 'needs_confirm');     return ['ok' => false, 'error' => 'This action requires confirmation.', 'code' => 400]; }

    // Blast radius is always 1 in Tier A (single device); the endpoint passes a single agent id.
    $agSt = db()->prepare('SELECT id FROM agents WHERE id=? AND is_archived=0');
    $agSt->execute([$agentId]);
    if (!$agSt->fetch())                           { tool_audit_denied($uid, $actionId, $agentId, 'unknown_device'); return ['ok' => false, 'error' => 'Device not found.', 'code' => 404]; }

    // Validate params BEFORE rendering/creating anything (reject unknown/extra/missing/bad values).
    $vr = tool_params_validate($row['params_schema'], $rawParams);
    if (empty($vr['ok']))                          { tool_audit_denied($uid, $actionId, $agentId, 'invalid_param'); return ['ok' => false, 'error' => $vr['error'], 'code' => 400]; }
    $clean = $vr['clean'];

    // Offline guard: destructive actions must NOT be silently queued for later (deferred class anyway).
    $online = rt_enabled() && rt_agent_online($agentId);
    if (!$online && tool_tier_rank($tier) >= tool_tier_rank('destructive')) {
        tool_audit_denied($uid, $actionId, $agentId, 'offline_destructive');
        return ['ok' => false, 'error' => 'Device is offline — this action cannot be queued.', 'code' => 409];
    }

    $payload = tool_render_payload((string)$row['payload_tmpl'], $clean, $jobType);

    // 1) Governance/audit ledger row (self-approved within tier; no separate approver in Tier A).
    db()->prepare(
        'INSERT INTO tool_invocations (action_id, agent_id, params_json, tier, blast_radius, requested_by, status, approved_by, decided_at)
         VALUES (?,?,?,?,1,?,\'approved\',?,NOW())'
    )->execute([$actionId, $agentId, json_encode($clean, JSON_UNESCAPED_SLASHES), $tier, mb_substr((string)($user['username'] ?? (string)$uid), 0, 64), $uid]);
    $invId = (int)db()->lastInsertId();

    // 2) Mint + dispatch the job (RT-first, poll fallback) — mirrors agent.php queue_job, with tool link.
    $via = 'poll';
    if ($online) {
        db()->prepare(
            'INSERT INTO jobs (agent_id, created_by, job_type, payload, status, queued_at, picked_at, delivered_via, tool_action_id)
             VALUES (?,?,?,?,\'running\',NOW(),NOW(),\'realtime\',?)'
        )->execute([$agentId, $uid, $jobType, $payload, $actionId]);
        $jobId = (int)db()->lastInsertId();
        $res = rt_dispatch_command($agentId, $jobId, $jobType, $payload, 300, $actionId);
        if (!empty($res['delivered'])) {
            $via = 'realtime';
        } else {
            db()->prepare('UPDATE jobs SET status=\'queued\', picked_at=NULL, delivered_via=\'poll\' WHERE id=? AND status=\'running\'')->execute([$jobId]);
            $via = 'poll';
        }
    } else {
        db()->prepare(
            'INSERT INTO jobs (agent_id, created_by, job_type, payload, delivered_via, tool_action_id) VALUES (?,?,?,?,\'poll\',?)'
        )->execute([$agentId, $uid, $jobType, $payload, $actionId]);
        $jobId = (int)db()->lastInsertId();
    }

    // 3) Link the invocation to the job and mark it dispatched.
    db()->prepare('UPDATE tool_invocations SET job_id=?, status=\'dispatched\' WHERE id=?')->execute([$jobId, $invId]);

    // 4) Audit (who/what/when/device) — NEVER the rendered command body.
    audit($uid, $agentId, 'tool_action', "action=$actionId tier=$tier via=$via job=$jobId inv=$invId");

    return ['ok' => true, 'job_id' => $jobId, 'invocation_id' => $invId, 'via' => $via, 'tier' => $tier];
}

/**
 * Close any tool_invocation linked to a finished job (poll result path — the RT path already does this
 * in svc/job_result.php). Defensive + idempotent: only advances still-open invocations, never throws.
 */
function tool_invocation_close_for_job(int $jobId, string $jobStatus): void
{
    if ($jobId <= 0) return;
    $st = in_array($jobStatus, ['done', 'error', 'expired'], true) ? ($jobStatus === 'done' ? 'done' : 'error') : null;
    if ($st === null) return;
    try {
        db()->prepare(
            'UPDATE tool_invocations SET status=?, decided_at=COALESCE(decided_at, NOW())
              WHERE job_id=? AND status IN (\'dispatched\',\'approved\')'
        )->execute([$st, $jobId]);
    } catch (Throwable $e) { /* tool tables optional / not migrated — never break the job result write */ }
}

/**
 * Close tool invocations whose linked job has EXPIRED (the job-expiry sweep in api/jobs.php does not
 * post a result, so those invocations would otherwise stay 'dispatched' forever). Set-based, idempotent,
 * defensive — sets status='expired' with a clear reason and preserves the job_id link. Also self-heals
 * any previously-expired-but-unclosed invocation for the agent.
 */
function tool_close_expired_invocations(int $agentId): void
{
    if ($agentId <= 0) return;
    try {
        db()->prepare(
            "UPDATE tool_invocations ti JOIN jobs j ON j.id = ti.job_id
                SET ti.status='expired', ti.reason='job expired', ti.decided_at=COALESCE(ti.decided_at, NOW())
              WHERE j.agent_id=? AND j.status='expired' AND ti.status IN ('dispatched','approved')"
        )->execute([$agentId]);
    } catch (Throwable $e) { /* tool tables optional / not migrated — never break the poll */ }
}

/** Admin: enable/disable a seeded action. Returns bool ok. */
function tool_set_enabled(string $id, bool $on): bool
{
    try { db()->prepare('UPDATE tool_actions SET is_enabled=? WHERE id=?')->execute([$on ? 1 : 0, $id]); return true; }
    catch (Throwable $e) { return false; }
}
