<?php
/**
 * Milepost — Phase 4 (Automation), increment 1: the Script Library.
 *
 * Reusable, versioned scripts. Running a saved script on a device = enqueue a job with the script's
 * language (powershell|cmd) as job_type and its body as payload (the agent's existing JobRunner runs
 * it). Foundation for scheduled + event-driven automation. Management is admin-only (see automation.php).
 */
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

/* ── Phase 4A.2 — execution containment: master gates, safe-by-default saves, gated toggles ───────────
   These helpers are PURE (no database, no I/O) so they are exhaustively testable without a DB, and they are
   the single source of truth for the containment rules. The DB functions below call them; they never
   re-implement the policy. mp_set_row_enabled() is the one exception — it must touch the DB — but it defers
   the verdict to the PURE mp_classify_toggle(): it CONFIRMS the resulting state instead of swallowing
   failure, and it DISTINGUISHES a real on/off transition from a same-state no-op so the page can audit only
   changes that actually happened. */

/**
 * Scheduled-script master gate (`automation.scheduled_enabled`). DEFAULT OFF, FAIL-CLOSED.
 *
 * A MISSING, non-array (malformed), or falsey `automation` section means OFF, as does a missing or falsey
 * `scheduled_enabled` key. This governs scheduled-script dispatch ONLY; event-driven automations keep their
 * own independent `automation.enabled` gate (see automation_enabled()).
 *
 * Called with NO argument it reads the live config (the runtime call in cron/script_dispatch.php). Called
 * with one argument it uses that injected value verbatim, so tests need no config file and no database.
 */
function scheduled_scripts_enabled($section = null): bool
{
    if (func_num_args() === 0) $section = cfg('automation', []);
    return is_array($section) && !empty($section['scheduled_enabled']);
}

/**
 * PURE save-time enablement policy: a save NEVER activates anything.
 *
 * Returns 0 for a NEW row (always saved OFF, whatever the form/POST said) and null for an EDIT, where null
 * means "do not touch is_enabled at all". $in is deliberately IGNORED: a crafted `is_enabled=1` in the POST
 * body therefore cannot activate a schedule or an automation through a save path. Activation is only ever
 * the separate, master-gated toggle.
 */
function saved_is_enabled_value(int $id, array $in): ?int
{
    return $id > 0 ? null : 0;
}

/**
 * PURE toggle policy, evaluated BEFORE any mutation.
 *
 * Turning OFF is ALWAYS permitted — containment must never be blocked, whatever the master gate says.
 * Turning ON is refused unless the corresponding master gate is on. The refusal message names the switch
 * and its on/off meaning only; it never carries a config value, secret, path, or any other config content.
 *
 * $kind: 'schedule' (gated by automation.scheduled_enabled) | 'automation' (gated by automation.enabled).
 */
function mp_toggle_decision(string $kind, bool $on, bool $gateOn): array
{
    if (!$on)    return ['ok' => true, 'error' => null];   // turning OFF is always allowed
    if ($gateOn) return ['ok' => true, 'error' => null];
    $msg = $kind === 'schedule'
        ? 'A scheduled task cannot be turned on while the Scheduled tasks master switch is off. An administrator must turn that switch on first — doing so is a release decision, not a sign-off for production.'
        : 'An alert-triggered fix cannot be turned on while the Alert-triggered fixes master switch is off. An administrator must turn that switch on first — doing so is a release decision, not a sign-off for production.';
    return ['ok' => false, 'error' => $msg];
}

/**
 * PURE verdict for a toggle outcome, evaluated AFTER the DB work so it is exhaustively testable without a
 * database. This is the single source of truth for the transition / no-op / failure distinction; the DB
 * function below only gathers the raw facts and hands them here.
 *
 *   $affected   — rows changed by the conditional `UPDATE … WHERE id=? AND is_enabled <> ?`. For a single id
 *                 this is only ever 0 (row already in the requested state) or 1 (a real transition); any
 *                 other value is IMPOSSIBLE and is treated as failure, never as success.
 *   $rowFound   — whether the row still exists on read-back. A missing row is a failure.
 *   $finalState — the is_enabled value read back (0/1), or null when the row is missing.
 *   $want       — the requested final state (0/1).
 *
 *   changed=true  ⟺ exactly one row was affected AND the confirmed final state equals $want (real change).
 *   changed=false ⟺ zero rows were affected AND the row is confirmed already at $want (a confirmed no-op).
 *   otherwise     → ['ok'=>false,'changed'=>false,'error'=>'Update failed.'] (impossible count, missing row,
 *                   or an unconfirmed final state). Never a driver message.
 */
function mp_classify_toggle(int $affected, bool $rowFound, ?int $finalState, int $want): array
{
    $fail = ['ok' => false, 'changed' => false, 'error' => 'Update failed.'];
    if ($affected !== 0 && $affected !== 1) return $fail;   // impossible affected-row count
    if (!$rowFound || $finalState === null) return $fail;   // row missing on read-back
    if ($finalState !== $want)              return $fail;   // final state not confirmed
    return ['ok' => true, 'changed' => $affected === 1, 'error' => null];
}

/**
 * Set is_enabled on ONE existing row, CONFIRM the resulting state, and DISTINGUISH a real transition from a
 * same-state no-op. Returns ['ok'=>bool,'changed'=>bool,'error'=>?string]:
 *   • real transition → ['ok'=>true,  'changed'=>true,  'error'=>null]
 *   • confirmed no-op → ['ok'=>true,  'changed'=>false, 'error'=>null]   (row already in the requested state)
 *   • failure         → ['ok'=>false, 'changed'=>false, 'error'=>'Update failed.']
 * A missing row, an impossible affected-row count, an unconfirmed final state, or a database error returns
 * the GENERIC failure — never a driver message. $table is whitelisted (never interpolated from caller input).
 *
 * The mutation is an ATOMIC conditional update (`… WHERE id=? AND is_enabled <> ?`), so the affected-row
 * count itself proves whether a transition occurred: a same-state request matches zero rows and changes
 * nothing. The verdict is delegated to the PURE mp_classify_toggle().
 */
function mp_set_row_enabled(string $table, int $id, bool $on): array
{
    $fail = ['ok' => false, 'changed' => false, 'error' => 'Update failed.'];
    if ($id <= 0 || !in_array($table, ['script_schedules', 'automations'], true)) return $fail;
    $want = $on ? 1 : 0;
    try {
        $tid = tenant_require();
        // Literal statements, not "UPDATE $table": an interpolated table name is invisible to both
        // tenancy scanners. Strict tenant predicate — only the owning tenant may flip a row.
        // Only a row NOT already in the requested state matches, so rowCount() is 1 for a real transition
        // and 0 for a same-state no-op — never an ambiguous "matched-but-unchanged" count.
        $upd = $table === 'script_schedules'
            ? tenant_prepare(db(), 'UPDATE script_schedules SET is_enabled=? WHERE id=? AND is_enabled <> ? AND tenant_id=?')
            : tenant_prepare(db(), 'UPDATE automations SET is_enabled=? WHERE id=? AND is_enabled <> ? AND tenant_id=?');
        $upd->execute([$want, $id, $want, $tid]);
        $affected = $upd->rowCount();
        // Confirm the final state rather than assume it: a missing row must never report success.
        // A caller may already have an older repeatable-read snapshot, even for a no-op UPDATE.
        $current = db()->inTransaction() && db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $chk = $table === 'script_schedules'
            ? tenant_prepare(db(), 'SELECT is_enabled FROM script_schedules WHERE id=? AND tenant_id=?' . $current)
            : tenant_prepare(db(), 'SELECT is_enabled FROM automations WHERE id=? AND tenant_id=?' . $current);
        $chk->execute([$id, $tid]);
        $row = $chk->fetch();
        $found = !empty($row);
        return mp_classify_toggle($affected, $found, $found ? (int)$row['is_enabled'] : null, $want);
    } catch (TenantScopeMissing|TenantNotScoped $e) { throw $e; }   // a refusal must never read as "Update failed."
    catch (Throwable $e) { return $fail; }
}

/**
 * PURE pre-flight validation for an autonomous enqueue from a locked, approved script snapshot. No database,
 * no I/O. Omit the agent id to validate the snapshot before resolving schedule targets. Returns ['ok'=>true]
 * when the supplied inputs are runnable, or
 * ['ok'=>false,'reason'=>'malformed'] for a non-positive locked script id, a non-positive agent id, a
 * non-runnable platform or language (only powershell/cmd run on the Windows agent), or a missing body field.
 * mp_enqueue_locked_script() defers to this so a single source of truth governs runnability.
 */
function mp_enqueue_precheck(array $script, ?int $agentId = null): array
{
    $bad = ['ok' => false, 'reason' => 'malformed'];
    if ((int)($script['id'] ?? 0) <= 0) return $bad;                                  // require a positive locked script id
    if ($agentId !== null && $agentId <= 0) return $bad;
    $platform = (string)($script['platform'] ?? ($script['language'] ?? ''));
    if (!in_array($platform, ['powershell', 'cmd'], true))                           return $bad;   // runnable platform
    if (!in_array((string)($script['language'] ?? ''), ['powershell', 'cmd'], true)) return $bad;   // runnable language
    if (!array_key_exists('body', $script)) return $bad;                             // the body field must exist
    return ['ok' => true, 'reason' => null];
}

/**
 * Phase 4A.4 — AUTONOMOUS-ONLY job enqueue from an ALREADY-LOCKED, ALREADY-APPROVED script snapshot, using the
 * PDO supplied by the guarded transaction (never db(), never a refetch), so the exact approved revision is the
 * one dispatched. It validates the snapshot + target via mp_enqueue_precheck(), inserts the job with the
 * snapshot's language + body, REQUIRES a positive job id, then increments run_count and CONFIRMS the update
 * affected the locked script row. Returns a STRUCTURED result — never 0, never a partial commit:
 *   • success → ['ok'=>true,  'job_id'=><positive id>]
 *   • failure → ['ok'=>false, 'reason'=>'malformed'|'internal_error']
 * Every invalid or incomplete case returns failure; the caller rolls the whole transaction back so no job,
 * run_count increment, schedule claim, or reservation survives a failed enqueue. No database detail is ever
 * exposed. The manual runner below uses the same active-tenant/current-agent mint gate.
 */
function mp_enqueue_locked_script(PDO $pdo, array $script, int $agentId, array $execution = []): array
{
    $pre = mp_enqueue_precheck($script, $agentId);
    if (empty($pre['ok'])) return ['ok' => false, 'reason' => (string)($pre['reason'] ?? 'malformed')];
    try {
        require_once __DIR__ . '/jobs.php';
        $jid = mp_job_insert(
            $pdo,
            $agentId,
            null,
            (string)$script['language'],
            (string)($script['body'] ?? ''),
            ['execution'=>$execution]
        );
        if ($jid <= 0) return ['ok' => false, 'reason' => 'internal_error'];
        // Catalogue form ON PURPOSE: a built-in (NULL-tenant) script is runnable by any tenant, and a
        // strict predicate here would roll the whole autonomous enqueue back on its run-count bump.
        $upd = tenant_prepare($pdo, 'UPDATE scripts SET run_count=run_count+1 WHERE id=? AND (tenant_id IS NULL OR tenant_id=?)');
        $upd->execute([(int)$script['id'], tenant_require()]);
        if ($upd->rowCount() !== 1) return ['ok' => false, 'reason' => 'internal_error']; // run-count update must hit the locked row
        return ['ok' => true, 'job_id' => $jid];
    } catch (WestyRecipeNotAllowed $e) {
        return ['ok'=>false, 'reason'=>'recipe_not_allowed'];
    } catch (Throwable $e) {
        return ['ok' => false, 'reason' => 'internal_error'];   // never a driver/PDO message
    }
}

function scripts_list(): array
{
    try {
        return tenant_query(db(), 'SELECT id, tenant_id, name, description, language, platform, risk_level, generated_by_ai, review_required, ai_review_status, catalog_key, catalog_revision, catalog_imported_at, version, run_count, updated_at FROM scripts WHERE tenant_id IS NULL OR tenant_id = ? ORDER BY name', [tenant_require()])->fetchAll();
    } catch (TenantScopeMissing|TenantNotScoped $e) { throw $e; }   // a refusal must never read as "no scripts"
    catch (Throwable $e) {
        // Migration-first release compatibility: retain the complete pre-provenance metadata projection
        // until the additive catalog-provenance ALTER is applied. A still older pre-AI schema gets the
        // historical minimal projection. Neither fallback invents provenance.
        try {
            return tenant_query(db(), 'SELECT id, tenant_id, name, description, language, platform, risk_level, generated_by_ai, review_required, ai_review_status, version, run_count, updated_at FROM scripts WHERE tenant_id IS NULL OR tenant_id = ? ORDER BY name', [tenant_require()])->fetchAll();
        } catch (TenantScopeMissing|TenantNotScoped $e2) { throw $e2; }
        catch (Throwable $e2) {
            try { return tenant_query(db(), 'SELECT id, tenant_id, name, description, language, version, run_count, updated_at FROM scripts WHERE tenant_id IS NULL OR tenant_id = ? ORDER BY name', [tenant_require()])->fetchAll(); }
            catch (TenantScopeMissing|TenantNotScoped $e3) { throw $e3; }
            catch (Throwable $e3) { return []; }
        }
    }
}

function script_get(int $id): ?array
{
    try { $st = tenant_prepare(db(), 'SELECT * FROM scripts WHERE id=? AND (tenant_id IS NULL OR tenant_id=?)'); $st->execute([$id, tenant_require()]); return $st->fetch() ?: null; }
    catch (TenantScopeMissing|TenantNotScoped $e) { throw $e; }   // a refusal must never read as "no such script"
    catch (Throwable $e) { return null; }
}

/**
 * Create (id<=0) or update a script. Returns ['ok'=>bool, 'id'|'error'=>…].
 * $meta optionally sets AI/provenance/review columns or an explicit human-declared risk level. When
 * empty the row is a plain hand-authored script (platform = language, not AI-generated). `language` is
 * the runnable execution type (powershell/cmd); `platform` is the true type (may be a non-runnable one
 * like terraform — those are library artifacts, never dispatched: see script_run_on_agent).
 */
function script_save(int $id, string $name, string $desc, string $language, string $body, int $uid, array $meta = []): array
{
    $name = mb_substr(trim($name), 0, 160);
    if ($name === '')        return ['ok' => false, 'error' => 'Name is required.'];
    if (trim($body) === '')  return ['ok' => false, 'error' => 'Script body is required.'];
    if (!in_array($language, ['powershell', 'cmd'], true)) $language = 'powershell';
    $desc = mb_substr($desc, 0, 500);

    // Metadata (defaults = a hand-authored, non-AI script). The AI assistant passes these in.
    $hasPlatform = isset($meta['platform']) && $meta['platform'] !== '';
    $platform  = $hasPlatform ? mb_substr((string)$meta['platform'], 0, 40) : $language;
    $riskSupplied = array_key_exists('risk_level', $meta);
    if ($riskSupplied && !in_array($meta['risk_level'], ['low', 'medium', 'high'], true)) {
        return ['ok' => false, 'error' => 'Choose a valid script risk level.'];
    }
    $risk      = $riskSupplied ? (string)$meta['risk_level'] : null;
    $byAi      = !empty($meta['generated_by_ai']) ? 1 : 0;
    $review    = in_array($meta['ai_review_status'] ?? 'none', ['none', 'pending', 'approved', 'rejected'], true) ? (string)($meta['ai_review_status'] ?? 'none') : 'none';
    $reviewReq = array_key_exists('review_required', $meta)
        ? (!empty($meta['review_required']) ? 1 : 0)
        : (in_array($risk, ['medium', 'high'], true) ? 1 : 0);

    try {
        if ($id > 0) {
            // Edit path (admin script editor). Only touch `platform` when an explicit override is passed —
            // otherwise PRESERVE the existing platform, so a hand-edit of an AI-saved NON-runnable script
            // (e.g. terraform) doesn't get silently reset to the runnable language. AI review columns are
            // left untouched either way (AI saves always create, never update).
            // STRICT tenant predicate on edits: a tenant edits only its OWN scripts. (Built-in
            // NULL-tenant rows are deliberately not editable through this path — T-0 §4: only
            // 8 West changes built-ins, and that flow is the community-library slice.)
            if ($hasPlatform && $riskSupplied) {
                tenant_query(db(), 'UPDATE scripts SET name=?, description=?, language=?, platform=?, body=?, risk_level=?, review_required=CASE WHEN generated_by_ai=1 THEN 1 ELSE ? END, version=version+1 WHERE id=? AND tenant_id=?',
                    [$name, $desc, $language, $platform, $body, $risk, $reviewReq, $id, tenant_require()]);
            } elseif ($hasPlatform) {
                tenant_query(db(), 'UPDATE scripts SET name=?, description=?, language=?, platform=?, body=?, version=version+1 WHERE id=? AND tenant_id=?',
                    [$name, $desc, $language, $platform, $body, $id, tenant_require()]);
            } elseif ($riskSupplied) {
                tenant_query(db(), 'UPDATE scripts SET name=?, description=?, language=?, body=?, risk_level=?, review_required=CASE WHEN generated_by_ai=1 THEN 1 ELSE ? END, version=version+1 WHERE id=? AND tenant_id=?',
                    [$name, $desc, $language, $body, $risk, $reviewReq, $id, tenant_require()]);
            } else {
                tenant_query(db(), 'UPDATE scripts SET name=?, description=?, language=?, body=?, version=version+1 WHERE id=? AND tenant_id=?',
                    [$name, $desc, $language, $body, $id, tenant_require()]);
            }
        } else {
            tenant_query(db(), 'INSERT INTO scripts (tenant_id, name, description, language, platform, body, risk_level, generated_by_ai, ai_review_status, review_required, created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
                [tenant_require(), $name, $desc, $language, $platform, $body, $risk, $byAi, $review, $reviewReq, $uid]);
            $id = (int)db()->lastInsertId();
        }
        return ['ok' => true, 'id' => $id];
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') return ['ok' => false, 'error' => 'A script with that name already exists.'];
        return ['ok' => false, 'error' => 'Save failed.'];
    }
}

function script_delete(int $id): void
{
    try {
        require_once __DIR__ . '/script_run_controls.php';
        script_run_delete_catalog(db(), $id);
    }
    catch (TenantScopeMissing|TenantNotScoped $e) { throw $e; }   // a refusal must never read as a silent no-op
    catch (Throwable $e) {}
}

/** Truthful delete route: the Slice-1 outcome FK retains any script with self-healing evidence. */
function script_delete_routed(int $id): array
{
    if ($id <= 0) return ['ok' => false, 'changed' => false, 'error' => 'Script not found.'];
    try {
        require_once __DIR__ . '/script_run_controls.php';
        $changed = script_run_delete_catalog(db(), $id);
        return ['ok' => true, 'changed' => $changed,
                'error' => $changed ? null : 'Script not found.'];
    } catch (TenantScopeMissing|TenantNotScoped $e) {
        throw $e;
    } catch (PDOException $e) {
        if ((string)$e->getCode() === '23000') {
            return ['ok' => false, 'changed' => false,
                    'error' => 'This script cannot be deleted because self-healing run history must be retained. Turn its alert-triggered fixes off instead.'];
        }
        return ['ok' => false, 'changed' => false, 'error' => 'Delete failed.'];
    } catch (Throwable $e) {
        return ['ok' => false, 'changed' => false, 'error' => 'Delete failed.'];
    }
}

/**
 * Dispatch a saved script to an agent as a job (job_type = the script's language, payload = its body).
 * Returns the new job id, or 0 if the script/agent is missing. $uid null = a system/scheduled run.
 * Caller enforces admin + CSRF for human runs.
 */
function script_run_on_agent(int $scriptId, int $agentId, ?int $uid): int
{
    $s = script_get($scriptId);
    if (!$s || $agentId <= 0) return 0;
    // Only powershell/cmd are executable by the Windows agent. A saved script whose platform is a
    // non-runnable type (bash, terraform, intune, …) is a library artifact only — never enqueue it, so
    // an AI-generated non-Windows script can't be accidentally dispatched to a device.
    $platform = (string)($s['platform'] ?? $s['language']);
    if (!in_array($platform, ['powershell', 'cmd'], true))       return 0;
    if (!in_array((string)$s['language'], ['powershell', 'cmd'], true)) return 0;
    require_once __DIR__ . '/jobs.php';
    $opts = [];
    if ($uid !== null) $opts['person_act'] = ['user_id'=>$uid, 'entry'=>'script_run_manual', 'script_run_id'=>null];
    $jid = mp_job_insert(db(), $agentId, $uid, (string)$s['language'], (string)$s['body'], $opts);
    tenant_query(db(), 'UPDATE scripts SET run_count=run_count+1 WHERE id=? AND (tenant_id IS NULL OR tenant_id=?)',
        [$scriptId, tenant_require()]);
    return $jid;
}

/* ── Scheduled scripts (increment 2) ─────────────────────────────────────────────────────────────
   A 1-min cron (cron/script_dispatch.php) fires due schedules → one job per in-scope agent. UTC. */

/** Schedules joined with their script name, for the UI. Tolerant of a pre-migration DB. */
function schedules_list(): array
{
    try {
        $tid = tenant_require();
        return tenant_query(db(),
            'SELECT ss.*, s.name AS script_name, s.language
               FROM script_schedules ss JOIN scripts s ON s.id = ss.script_id
              WHERE ss.tenant_id = ? AND (s.tenant_id IS NULL OR s.tenant_id = ?)
              ORDER BY ss.name, ss.id',
            [$tid, $tid]
        )->fetchAll();
    } catch (TenantScopeMissing|TenantNotScoped $e) { throw $e; }   // a refusal must never read as "no schedules"
    catch (Throwable $e) { return []; }
}

/** Select targets using the same platform and capability rules as job creation and delivery. */
function schedule_eligible_agents(array $agentRows, string $language): array
{
    require_once __DIR__ . '/capabilities.php';
    $out = [];
    foreach ($agentRows as $r) {
        if (!is_array($r)) continue;
        $id = (int)($r['id'] ?? 0);
        if ($id > 0 && mp_agent_job_decision($r, $language)['ok']) $out[] = $id;
    }
    return $out;
}

/**
 * Resolve this tenant's runnable targets for an approved script snapshot before the schedule is claimed.
 * The scope resolver is shared with the UI. Apply delivery and device Stop checks only for dispatch.
 */
function schedule_runnable_agents(PDO $pdo, array $agentIds, array $script, ?array &$lastSeen = null): array
{
    $ids = array_values(array_filter(array_map('intval', $agentIds), static fn($i) => $i > 0));
    $lastSeen = [];
    if ($ids === []) return [];
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $pdo->prepare("SELECT id, os_name, capabilities_json, agent_version, last_seen_at FROM agents
                         WHERE id IN ($in) AND tenant_id = ? AND is_archived = 0 ORDER BY id");
    $st->execute([...$ids, tenant_require()]);
    $rows = $st->fetchAll();
    $lastSeen = array_column($rows, 'last_seen_at', 'id');
    $eligible = schedule_eligible_agents($rows, (string)$script['language']);

    require_once __DIR__ . '/westy_cleanup_stop.php';
    $payload = (string)$script['body'];
    $runnable = [];
    foreach ($eligible as $id) {
        if (!mp_cleanup_payload_stopped($pdo, $id, $payload)) $runnable[] = $id;
    }
    return $runnable;
}

/** The caller holds this tenant's schedule lock. Older schemas have no dispatch links. */
function schedule_waiting_agents(PDO $pdo, int $scheduleId): array
{
    try {
        $q = tenant_query($pdo, "SELECT DISTINCT j.agent_id FROM script_dispatch_links l
            JOIN jobs j ON j.id=l.job_id AND j.agent_id=l.agent_id
            JOIN agents a ON a.id=j.agent_id
            JOIN script_schedules s ON s.id=l.schedule_id AND s.tenant_id=a.tenant_id
            WHERE a.tenant_id=? AND l.schedule_id=? AND j.status='queued' AND j.picked_at IS NULL", [tenant_require(), $scheduleId]);
        return $q->fetchAll(PDO::FETCH_COLUMN);
    } catch (PDOException $e) {
        if (($e->errorInfo[1] ?? null) !== 1146) throw $e;
        return [];
    }
}

/**
 * Non-archived agent ids in a schedule's scope (global/client/site/group/device), in ONE workspace.
 *
 * Every branch carries the tenant predicate. "global" means every computer of this workspace, never of
 * the server; and a client, site, group or computer id that belongs to another workspace matches nothing.
 * agents carries its own tenant_id (an inheriting table: explicit predicate, the same idiom as the scope
 * picker in public/automation.php). $tenantId defaults to the request's workspace; the dispatcher passes
 * the locked schedule row's own.
 */
function schedule_scope_agents(string $type, ?int $id, ?int $tenantId = null): array
{
    $tenantId ??= tenant_require();
    if ($type === 'global') {
        $st = db()->prepare('SELECT id FROM agents WHERE is_archived=0 AND tenant_id = ?');
        $st->execute([$tenantId]);
    } else {
        $col = ['client' => 'client_id', 'site' => 'site_id', 'group' => 'group_id', 'device' => 'id'][$type] ?? null;
        if ($col === null || $id === null) return [];
        $st = db()->prepare("SELECT id FROM agents WHERE is_archived=0 AND $col = ? AND tenant_id = ?");
        $st->execute([$id, $tenantId]);
    }
    return array_map(static fn($r) => (int)$r['id'], $st->fetchAll());
}

/**
 * Is this schedule due to run now? interval: every interval_min since last_run. daily/weekly: once
 * per day when now passes at_time (weekly only on matching dow). Catches up a single missed run if the
 * cron was down past the scheduled time (last_run < today's scheduled time).
 */
function schedule_is_due(array $s, int $nowTs): bool
{
    $rec  = (string)$s['recurrence'];
    $last = !empty($s['last_run_at']) ? strtotime($s['last_run_at'] . ' UTC') : 0;

    if ($rec === 'interval') {
        $iv = max(1, (int)$s['interval_min']) * 60;
        return $last === 0 || ($nowTs - $last) >= $iv;
    }
    // daily / weekly
    if ($rec === 'weekly' && (int)gmdate('w', $nowTs) !== (int)$s['dow']) return false;
    $at    = $s['at_time'] ?: '00:00:00';
    $sched = strtotime(gmdate('Y-m-d', $nowTs) . ' ' . $at . ' UTC');
    return $sched !== false && $nowTs >= $sched && $last < $sched;
}

/** Show the exact check's requirement on its form, or return it when saved settings violate it. */
function schedule_print_check_cadence_note(string $body, ?array $schedule = null): ?string
{
    require_once __DIR__ . '/script_catalog.php';
    $minutes = $schedule['interval_min'] ?? null;
    if (($schedule['recurrence'] ?? null) === 'interval'
        && (is_int($minutes) || (is_string($minutes) && ctype_digit(trim($minutes))))
        && (int)$minutes >= 1 && (int)$minutes <= MP_PRINT_CHECK_MAX_INTERVAL_MIN) return null;
    $catalog = array_column(mp_builtin_script_catalog(), null, 'key');
    if (!hash_equals($catalog['diag_print_jobs_stuck']['body'], $body)) return null;
    return 'For the stuck print jobs check, choose Interval and run it every ' . MP_PRINT_CHECK_MAX_INTERVAL_MIN . ' minutes or less.';
}

/** Create (id<=0) or update a schedule. Returns ['ok'=>bool, 'id'|'error'=>…]. */
function schedule_save(array $in, ?int $uid): array
{
    $scriptId = (int)($in['script_id'] ?? 0);
    $script = $scriptId > 0 ? script_get($scriptId) : null;
    if (!$script) return ['ok' => false, 'error' => 'Pick a script.'];
    $error = schedule_print_check_cadence_note((string)$script['body'], $in);
    if ($error !== null) return ['ok' => false, 'error' => $error];
    $scopeType = in_array($in['scope_type'] ?? 'global', ['global', 'client', 'site', 'group', 'device'], true) ? (string)$in['scope_type'] : 'global';
    $scopeId   = $scopeType === 'global' ? null : ((int)($in['scope_id'] ?? 0) ?: null);
    if ($scopeType !== 'global' && $scopeId === null) return ['ok' => false, 'error' => 'Pick a scope target.'];
    $rec = in_array($in['recurrence'] ?? 'daily', ['interval', 'daily', 'weekly'], true) ? (string)$in['recurrence'] : 'daily';
    $name = mb_substr(trim((string)($in['name'] ?? '')), 0, 160);

    $atTime = null; $dow = null; $intervalMin = null;
    if ($rec === 'interval') {
        $intervalMin = max(1, (int)($in['interval_min'] ?? 60));
    } else {
        $t = trim((string)($in['at_time'] ?? ''));
        $atTime = preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $t) ? (strlen($t) === 5 ? $t . ':00' : $t) : '00:00:00';
        if ($rec === 'weekly') $dow = max(0, min(6, (int)($in['dow'] ?? 0)));
    }
    $id = (int)($in['id'] ?? 0);
    // Phase 4A.2 — a save NEVER activates: new rows are forced OFF and an edit leaves is_enabled untouched.
    $newEnabled = saved_is_enabled_value($id, $in);
    try {
        if ($id > 0) {
            // is_enabled is deliberately ABSENT from this UPDATE, so editing a schedule cannot enable or
            // disable it. Its on/off state changes only through schedule_set_enabled() (a gated toggle).
            tenant_query(db(), 'UPDATE script_schedules SET script_id=?,name=?,scope_type=?,scope_id=?,recurrence=?,at_time=?,dow=?,interval_min=? WHERE id=? AND tenant_id=?',
                [$scriptId, $name, $scopeType, $scopeId, $rec, $atTime, $dow, $intervalMin, $id, tenant_require()]);
        } else {
            tenant_query(db(), 'INSERT INTO script_schedules (tenant_id,script_id,name,scope_type,scope_id,recurrence,at_time,dow,interval_min,is_enabled,created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
                [tenant_require(), $scriptId, $name, $scopeType, $scopeId, $rec, $atTime, $dow, $intervalMin, (int)$newEnabled, $uid]);
            $id = (int)db()->lastInsertId();
        }
        return ['ok' => true, 'id' => $id];
    } catch (TenantScopeMissing|TenantNotScoped $e) { throw $e; }   // a refusal must never read as a generic save failure
    catch (Throwable $e) { return ['ok' => false, 'error' => 'Save failed.']; }
}

function schedule_delete(int $id): void
{
    try { tenant_query(db(), 'DELETE FROM script_schedules WHERE id=? AND tenant_id=?', [$id, tenant_require()]); }
    catch (TenantScopeMissing|TenantNotScoped $e) { throw $e; }   // a refusal must never read as a silent no-op
    catch (Throwable $e) {}
}

/**
 * The ONLY way a schedule becomes enabled (Phase 4A.2 + Phase 4A.4). Returns ['ok'=>bool,'changed'=>bool,
 * 'error'=>?string] — truthful, never a silent swallow, so the caller can only report success when the row
 * really reached that state.
 *
 * Turning ON is REFUSED before any mutation unless (1) the scheduled-script master gate is on AND (2) the
 * exact current schedule and its referenced script are production-approved (version-bound, Phase 4A.4).
 * A same-state ON still runs both checks, so a stale/rejected/unapproved row can never report "already on".
 * Turning OFF is ALWAYS permitted and consults neither the master gate meaningfully nor approval storage —
 * containment must never be blocked.
 */
function schedule_set_enabled(int $id, bool $on): array
{
    return schedule_apply_toggle($id, $on, null);
}

/** Caller holds the active tenant lock and owns the ledger, audit and transaction. */
function schedule_enable_locked(PDO $pdo, int $id): array
{
    return schedule_apply_toggle($id, true, $pdo);
}

/** Both entry points use one master decision and one protected cadence callback. */
function schedule_apply_toggle(int $id, bool $on, ?PDO $transaction): array
{
    $d = mp_toggle_decision('schedule', $on, scheduled_scripts_enabled());
    if (!$d['ok']) return $d;                       // refused (master gate off) — the row is NOT touched
    if (!$on) return mp_set_row_enabled('script_schedules', $id, false);   // OFF: unconditional containment
    // ON: Phase 4A.4 ATOMICITY — lock the exact current schedule + referenced script + decisions, confirm
    // BOTH approved UNDER LOCK, and apply the conditional enable + read-back INSIDE the SAME transaction (via
    // the transactionally-stable approval context), so no edit or rejection can slip between the approval
    // check and the enablement. A same-state ON still revalidates under lock. Fail closed if the approval
    // library is unavailable.
    if (!function_exists('automation_approval_guarded')) {
        return ['ok' => false, 'changed' => false, 'error' => 'Approval status is unavailable, so turning this on is refused.'];
    }
    $enable = static function (array $ctx): array {
        $error = schedule_print_check_cadence_note((string)$ctx['script']['body'], $ctx['subject']);
        if ($error !== null) return ['ok' => false, 'changed' => false, 'error' => $error];
        return mp_set_row_enabled('script_schedules', (int)$ctx['subject']['id'], true);
    };
    if ($transaction !== null) return automation_approval_guarded_locked($transaction, 'schedule', $id, $enable);
    return automation_approval_guarded('schedule', $id, $enable, true);
}
