<?php
/**
 * Milepost — Phase 4 (Automation), increment 3: event-driven automations + self-healing playbooks.
 *
 * An automation fires a saved script on the alerting device when an OPEN alert matches its
 * rule/severity/scope, subject to a per-agent cooldown and a per-automation daily cap. The engine is
 * cron/automation_run.php. Master kill-switch config.php automation.enabled (default off).
 */
declare(strict_types=1);
require_once __DIR__ . '/scripts.php';   // script_run_on_agent + script_get (pulls bootstrap)

function automation_enabled(): bool
{
    $a = cfg('automation', []);
    return is_array($a) && !empty($a['enabled']);
}

/**
 * Phase 4A readiness — is a config gate section switched ON?
 *
 * Deliberately strict and presentation-safe: a section is ON only when it is an array carrying a truthy
 * `enabled`. A MISSING, non-array (malformed), or falsey section is interpreted as OFF. This reads only the
 * boolean gate — it never returns, copies, or inspects any other key (API keys, secrets, endpoints, …).
 */
function phase4_gate_is_on($section): bool
{
    return is_array($section) && !empty($section['enabled']);
}

/**
 * Phase 4A production-readiness snapshot — a fixed, deterministic, presentation-safe view of every Phase 4
 * automation surface, for the read-only readiness panel on automation.php.
 *
 * HONEST BY CONSTRUCTION:
 *   - It performs NO database query or mutation and calls NO external service.
 *   - It inspects only three NON-SECRET boolean gates (automation.enabled, automation.scheduled_enabled,
 *     ai.enabled). A master switch that is ON is reported as `gate_on_unverified` — enabled but NOT
 *     production-approved — never as ready.
 *   - `production_ready` is hard-coded false for this sprint: a switch state is informational only and can
 *     never, on its own, mean a surface passed the Phase 4A audit + controlled activation.
 *   - The returned structure contains only booleans, known keys, and safe English — never a secret, key,
 *     script body, command payload, or raw config array.
 *
 * $config is injectable for tests; when null the live config is read via cfg(). Only the two gate sections
 * (automation, ai) are ever read. Item statuses are one of: audit_pending | gate_off | gate_on_unverified.
 */
function phase4_readiness_snapshot(?array $config = null): array
{
    if ($config === null) {
        $config = ['automation' => cfg('automation'), 'ai' => cfg('ai')];
    }
    $automationOn = phase4_gate_is_on($config['automation'] ?? null);
    $aiOn         = phase4_gate_is_on($config['ai'] ?? null);
    // Phase 4A.2: scheduled dispatch has its own INDEPENDENT master gate in the same section. Missing or
    // malformed => OFF (the helper is fail-closed); injected here so the panel stays database-free.
    $scheduledOn  = scheduled_scripts_enabled($config['automation'] ?? null);

    // A gated surface: ON => enabled-but-unverified; OFF => switch off. Neither is ever "approved".
    $gatedStatus = static fn (bool $on): string => $on ? 'gate_on_unverified' : 'gate_off';

    $items = [
        [
            'key'       => 'script_library',
            'label'     => 'Script library',
            'status'    => 'review_available',
            'gate'      => null,
            'switch_on' => false,
            'detail'    => 'Read-only Script Library Safety Audit is available (Phase 4A.5): each saved script\'s content-risk signals, AI-review status, declared risk, and reachability are classified. A review surface existing does not mean the scripts are reviewed, approved, safe, or production-ready — explicit human review and controlled activation remain required.',
        ],
        [
            'key'       => 'scheduled_scripts',
            'label'     => 'Scheduled scripts',
            'status'    => $gatedStatus($scheduledOn),
            'gate'      => 'automation.scheduled_enabled',
            'switch_on' => $scheduledOn,
            'detail'    => $scheduledOn
                ? 'The scheduled-script master switch is on, so the dispatcher can run — but it is still Phase 4A-unverified, and being on is not a production sign-off.'
                : 'The scheduled-script master switch is off, so no schedule can dispatch — not even one whose own status shows On.',
        ],
        [
            'key'       => 'event_automations',
            'label'     => 'Event-driven automatic fixes',
            'status'    => $gatedStatus($automationOn),
            'gate'      => 'automation.enabled',
            'switch_on' => $automationOn,
            'detail'    => $automationOn
                ? 'The master switch is on, but production readiness is unverified until the Phase 4A audit and controlled activation.'
                : 'The master switch is off, so nothing runs on its own.',
        ],
        [
            'key'       => 'self_healing_playbooks',
            'label'     => 'Self-healing playbooks',
            'status'    => 'review_available',
            'gate'      => null,
            'switch_on' => false,
            'detail'    => 'Read-only playbook review is available (Automation Review Closeout): each built-in playbook\'s actions, operational impact, library presence, and references are classified. Wiring a playbook to run on its own still requires explicit review and separate approval.',
        ],
        [
            'key'       => 'ai_assistant',
            'label'     => 'AI Automation Assistant',
            'status'    => $gatedStatus($aiOn),
            'gate'      => 'ai.enabled',
            'switch_on' => $aiOn,
            'detail'    => $aiOn
                ? 'The separate AI switch is on, but the assistant is activation-pending and unverified for production.'
                : 'The separate AI switch is off; the assistant is activation-pending.',
        ],
        [
            'key'       => 'activity_history',
            'label'     => 'Automation activity history',
            'status'    => 'review_available',
            'gate'      => null,
            'switch_on' => false,
            'detail'    => 'Read-only activity-history verification is available (Automation Review Closeout): recent runs are classified from real job evidence (dispatched / succeeded / failed / pending / missing / no-job). Still Phase 4A-unverified for production.',
        ],
    ];

    return [
        'phase'            => '4A',
        'production_ready' => false,   // ALWAYS false this sprint — a switch state never means Phase 4A-approved.
        'summary'          => 'Phase 4 is installed in code but is not yet approved for production automation. The items below are reviewed and activated one controlled step at a time.',
        'gates'            => [
            'automation.enabled'           => $automationOn,
            'automation.scheduled_enabled' => $scheduledOn,
            'ai.enabled'                   => $aiOn,
        ],
        'items'            => $items,
    ];
}

function automations_list(): array
{
    try {
        return db()->query('SELECT a.*, s.name AS script_name FROM automations a JOIN scripts s ON s.id = a.script_id ORDER BY a.name, a.id')->fetchAll();
    } catch (Throwable $e) { return []; }
}

/** Create (id<=0) or update an automation. Returns ['ok'=>bool, 'id'|'error'=>…]. */
function automation_save(array $in, ?int $uid): array
{
    $scriptId = (int)($in['script_id'] ?? 0);
    if ($scriptId <= 0 || !script_get($scriptId)) return ['ok' => false, 'error' => 'Pick a script.'];
    $scopeType = in_array($in['scope_type'] ?? 'global', ['global', 'client', 'site', 'group', 'device'], true) ? (string)$in['scope_type'] : 'global';
    $scopeId   = $scopeType === 'global' ? null : ((int)($in['scope_id'] ?? 0) ?: null);
    if ($scopeType !== 'global' && $scopeId === null) return ['ok' => false, 'error' => 'Pick a scope target.'];
    $sev  = in_array($in['match_severity'] ?? 'any', ['any', 'warning', 'critical'], true) ? (string)$in['match_severity'] : 'any';
    $rule = mb_substr(trim((string)($in['match_rule'] ?? '')), 0, 80);
    $name = mb_substr(trim((string)($in['name'] ?? '')), 0, 160);
    $cool = max(0, (int)($in['cooldown_min'] ?? 60));
    $maxd = max(0, (int)($in['max_per_day'] ?? 10));
    $id   = (int)($in['id'] ?? 0);
    // Phase 4A.2 — a save NEVER activates: new rules are forced OFF and an edit leaves is_enabled untouched.
    $newEnabled = saved_is_enabled_value($id, $in);
    try {
        if ($id > 0) {
            // is_enabled is deliberately ABSENT from this UPDATE, so editing a rule cannot enable or disable
            // it. Its on/off state changes only through automation_set_enabled() (a gated toggle).
            db()->prepare('UPDATE automations SET name=?,match_rule=?,match_severity=?,scope_type=?,scope_id=?,script_id=?,cooldown_min=?,max_per_day=? WHERE id=?')
                ->execute([$name, $rule, $sev, $scopeType, $scopeId, $scriptId, $cool, $maxd, $id]);
        } else {
            db()->prepare('INSERT INTO automations (name,match_rule,match_severity,scope_type,scope_id,script_id,cooldown_min,max_per_day,is_enabled,created_by) VALUES (?,?,?,?,?,?,?,?,?,?)')
                ->execute([$name, $rule, $sev, $scopeType, $scopeId, $scriptId, $cool, $maxd, (int)$newEnabled, $uid]);
            $id = (int)db()->lastInsertId();
        }
        return ['ok' => true, 'id' => $id];
    } catch (Throwable $e) { return ['ok' => false, 'error' => 'Save failed.']; }
}

function automation_delete(int $id): void
{
    try { db()->prepare('DELETE FROM automations WHERE id=?')->execute([$id]); } catch (Throwable $e) {}
}

/**
 * The ONLY way an event automation becomes enabled (Phase 4A.2 + Phase 4A.4). Returns ['ok'=>bool,
 * 'changed'=>bool,'error'=>?string] — truthful, never a silent swallow.
 *
 * Turning ON is REFUSED before any mutation unless (1) the event-automation master gate (automation.enabled)
 * is on AND (2) the exact current automation and its referenced script are production-approved (version-
 * bound, Phase 4A.4). A same-state ON still runs both checks, so a stale/rejected/unapproved row can never
 * report "already on". Turning OFF is ALWAYS permitted and never queries approval storage — containment must
 * never be blocked.
 */
function automation_set_enabled(int $id, bool $on): array
{
    $d = mp_toggle_decision('automation', $on, automation_enabled());
    if (!$d['ok']) return $d;                       // refused (master gate off) — the row is NOT touched
    if (!$on) return mp_set_row_enabled('automations', $id, false);   // OFF: unconditional containment
    // ON: Phase 4A.4 ATOMICITY — lock the exact current automation + referenced script + decisions, confirm
    // BOTH approved UNDER LOCK, and apply the conditional enable + read-back INSIDE the SAME transaction, so
    // no edit or rejection can slip between the approval check and the enablement. Same-state ON revalidates
    // under lock. Fail closed if the approval library is unavailable.
    if (!function_exists('automation_approval_guarded')) {
        return ['ok' => false, 'changed' => false, 'error' => 'Approval status is unavailable, so turning this on is refused.'];
    }
    return automation_approval_guarded('automation', $id, static function (array $ctx): array {
        return mp_set_row_enabled('automations', (int)$ctx['subject']['id'], true);
    });
}

/** Recent automation firings (self-heal activity log), joined for display. Tolerant of a pre-migration DB. */
function automation_recent_runs(int $limit = 30): array
{
    $limit = max(1, min(200, $limit));
    try {
        $st = db()->prepare(
            "SELECT ar.created_at, ar.alert_id, ar.job_id,
                    a.name AS automation_name,
                    COALESCE(NULLIF(ag.display_name,''), ag.hostname) AS device,
                    al.rule_key, al.severity,
                    j.status AS job_status
               FROM automation_runs ar
               JOIN automations a  ON a.id  = ar.automation_id
               LEFT JOIN agents  ag ON ag.id = ar.agent_id
               LEFT JOIN alerts  al ON al.id = ar.alert_id
               LEFT JOIN jobs    j  ON j.id  = ar.job_id
              ORDER BY ar.id DESC LIMIT $limit"
        );
        $st->execute();
        return $st->fetchAll();
    } catch (Throwable $e) { return []; }
}

/** Does automation $a apply to open alert $al (rule substring + severity + the alert agent's scope)? */
function automation_matches(array $a, array $al): bool
{
    $rule = (string)$a['match_rule'];
    if ($rule !== '' && stripos((string)$al['rule_key'], $rule) === false) return false;
    if ($a['match_severity'] !== 'any' && (string)$al['severity'] !== (string)$a['match_severity']) return false;

    $type = (string)$a['scope_type'];
    if ($type === 'global') return true;
    $aid = (int)$al['agent_id'];
    $sid = $a['scope_id'] !== null ? (int)$a['scope_id'] : 0;
    if ($type === 'device') return $aid === $sid;

    static $cache = [];
    if (!isset($cache[$aid])) {
        $st = db()->prepare('SELECT client_id, site_id, group_id FROM agents WHERE id=?');
        $st->execute([$aid]);
        $cache[$aid] = $st->fetch() ?: [];
    }
    $ag = $cache[$aid];
    $col = ['client' => 'client_id', 'site' => 'site_id', 'group' => 'group_id'][$type] ?? null;
    return $col !== null && (int)($ag[$col] ?? 0) === $sid;
}

/**
 * Ready-to-add self-healing playbook scripts (admin one-click "Add to library"). Concrete + safe
 * remediations; the admin then wires an automation (e.g. clear_temp on a disk_free/disk_pct alert).
 */
function automation_playbook_templates(): array
{
    return [
        ['key' => 'clear_temp', 'name' => 'Clear temporary files', 'language' => 'powershell',
         'desc' => 'Deletes %TEMP% and C:\\Windows\\Temp contents to reclaim disk. Self-heal for low-disk alerts.',
         'body' => "Get-ChildItem -Path \$env:TEMP,'C:\\Windows\\Temp' -Recurse -Force -ErrorAction SilentlyContinue | " .
                   "Remove-Item -Recurse -Force -ErrorAction SilentlyContinue\nWrite-Output 'Temp files cleared.'"],
        ['key' => 'flush_dns', 'name' => 'Flush DNS cache', 'language' => 'powershell',
         'desc' => 'Clears the DNS resolver cache. Self-heal for name-resolution problems.',
         'body' => "Clear-DnsClientCache\nWrite-Output 'DNS cache flushed.'"],
        ['key' => 'restart_spooler', 'name' => 'Restart Print Spooler', 'language' => 'powershell',
         'desc' => 'Restarts the Print Spooler service (example service self-heal).',
         'body' => "Restart-Service -Name Spooler -Force -ErrorAction SilentlyContinue\nWrite-Output 'Print Spooler restarted.'"],
    ];
}
