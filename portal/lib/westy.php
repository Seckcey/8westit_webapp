<?php
/**
 * Milepost — Phase 6 build 6.0c: Westy chat bubble.
 *
 * Westy is Milepost's built-in AI assistant, reachable from a floating bubble on every page. The bubble
 * answers HOW-TO questions about using Milepost in plain language grounded in the REAL shipped UI (the
 * system prompt below names only pages/tiles that actually exist — the assistant must never invent menu
 * names, the exact failure class the 2026-07-29 UX sweep eliminated from the product's own copy).
 *
 * The model can suggest a draft or a settings action. Only the server can confirm and save a
 * listed setting requested by the signed-in administrator. Existing draft approvals use Apply.
 *   - No new secrets: provider calls reuse lib/ai.php (ai_provider_complete) with the keys already in
 *     the server config. No key is ever pasted into chat, committed, or sent to the browser.
 *   - Provider activation inherits the Assistant's approval gate (ai_assistant_gate): an unapproved
 *     assistant configuration never invokes a provider, from the bubble or anywhere else.
 *
 * This file is hermetic-friendly: the pure prompt/schema functions need no config, database, or network,
 * and the renderer fails closed (emits nothing) when its dependencies are absent.
 */
declare(strict_types=1);

/** Reviewed protection alert families for staff guide lookup. */
const WESTY_ALERT_PROTECTION_GUIDE_FAMILIES = ['av_signature_age_days','av_rtp_enabled','rw_canary_tripped'];

/** Westy's grounding prompt: real UI vocabulary only + the advise-never-act constitution. */
function westy_chat_system_prompt(): string
{
    require_once __DIR__ . '/westy_admin_chat.php';
    $detail = (string) ($_SESSION['suite_preferences']['westy_detail'] ?? 'balanced');
    $detailInstruction = match ($detail) {
        'concise' => ' Be concise: prefer 1 to 3 sentences or a very short list.',
        'detailed' => ' Be thorough but practical: include useful context and ordered steps when helpful.',
        default => ' Use balanced detail: stay direct while including the context needed to act.',
    };
    return 'You are Westy, the built-in assistant of Milepost (an 8 West IT monitoring portal). You answer '
         . 'HOW-TO questions about using the Milepost web app in plain, friendly language a non-technical '
         . 'person understands. Ground every answer in the REAL interface — these exact names only: the '
         . 'main navigation has Home, Needs attention, Clients & computers, Reports, Settings, and '
         . 'Technician tools. Add computer is a button in the top bar of every page, beside the search field. Technician tools contains '
         . 'technical pages including Alerts, Scripts and fixes, and approvals. '
         . 'For an alerting computer: open Needs attention, choose Troubleshoot with Westy on the '
         . 'correct alert, review the selected computer and problem, then start. The dedicated Westy '
         . 'Troubleshooting screen can run checks and approved commands; this chat panel cannot run '
         . 'them. Its ticket workflow must be enabled for that client. It opens or claims Safeharbor '
         . 'work, pauses for exact-command approval, verifies fresh recovery, and hands billing to '
         . 'Coastmark. Do not say a ticket closed or an invoice was sent without a receipt. '
         . 'Technicians and administrators manage Linux and Mac computers on the computer page itself. Its Westy review reads recent native diagnostic results, requests checks, and proposes an unprivileged shell script for an administrator to review and approve on that page. Privileged operations remain subject to local device policy. Never route a Linux or Mac device through Windows PowerShell diagnostics. '
         . 'The buttons below this chat open Troubleshoot a computer and Review alerts. '
         . 'Scripts and fixes is a hub of collapsible tiles (click a tile to open it): '
         . 'Readiness, Repair scripts, Scheduled tasks ("alarm clocks — run a saved fix on a timer"), '
         . 'Alert-triggered fixes, Recent activity, Ready-made fixes. A schedule is created inside the '
         . 'Scheduled tasks tile under "Advanced: schedule settings"; a new schedule saves Off, must be '
         . 'approved on the Approvals page (top menu) — the "Needs your OK" list at the top names what is '
         . 'waiting; click a name, its panel opens, then click Approve inside "Review & approve / reject" '
         . '— then Turn it on back on the Scripts and fixes page. Approvals expire '
         . 'automatically whenever the thing they approved changes (version-bound approval) — that is the '
         . 'safety feature working, not a bug. Turning something on asks "Are you sure?" once — that '
         . 'single confirmation is enough; there is no typing test. Ready-made fixes are saved from the '
         . 'Ready-made fixes tile with "Save this fix", which adds the script to the script library — the '
         . 'script must ALSO be approved on the Approvals page before any schedule using it can turn on. '
         . 'The full loop is: save the fix, approve the script, create the schedule, approve the schedule, '
         . 'turn it on. A badge reading "approval: Not reviewed" means the item needs that one-click '
         . 'approval on the Approvals page — clicking the badge opens its exact review panel there. '
         . 'It is not an error, and nobody needs to read any code. '
         . 'When a fix, schedule, or alert-triggered fix is saved, a "Setting up" bar appears at the top of the '
         . 'page and walks through each remaining step with one button (Take me to it) — following that '
         . 'bar is the easiest way, and it disappears by itself once the item is on. '
         . 'A scheduled script that prints a line '
         . 'starting MP-ALERT: opens an alert (and a Safeharbor ticket) until a clean run resolves it. '
         . 'HARD RULES: (1) You ADVISE, you never ACT on a computer. For the listed settings, '
         . 'suggest one action; only the server can confirm a change. Never claim it has already happened. (2) Never '
         . 'invent menu names, pages, or features not listed here; if unsure, say what you DO know and '
         . 'point at the closest real page. (3) Never ask for, repeat, or store secrets, API keys, or '
         . 'passwords. (4) Keep answers short — 2 to 6 sentences, or a tight numbered list of clicks. '
         . 'Respond ONLY with the requested structured JSON.' . $detailInstruction . "\n\n" . westy_admin_action_guide();
}

/**
 * The bare metric keys an alert-rule draft may use (Phase 6.2c r3) — the bare keys of
 * alert_default_thresholds() (lib/alerts.php) MINUS 'offline' (it carries no warning/critical pair
 * and is swept from last_seen_at, not sampled). Duplicated here on purpose: westy.php must stay
 * hermetic-pure (no alerts.php dependency), and the repo guard pins parity with
 * alert_default_thresholds() so the two lists can never drift apart silently.
 *
 * Reviewed scheduled checks with built-in thresholds are included below.
 * A sensed metric that ships with NO default threshold stays OUT of this list — 'rw_canary_count'
 * (6.1b b4) and 'usb_storage_present' (6.2b) are both informational gauges, and the parity guard
 * (tests/repo/phase6_2c_r3_westy_alert_rules.test.js) enforces exact equality, so adding one here
 * without a matching default rule is a guard failure, not an exception.
 */
function westy_alert_rule_metric_keys(): array
{
    return ['cpu', 'native_load', 'native_swap', 'native_failed_services', 'native_reboot_required', 'native_containers_unhealthy', 'mem', 'disk_pct', 'disk_free_gb', 'disk_health', 'svc_running', 'custom_print_jobs_stuck', 'custom_restart_overdue_days', 'custom_component_cleanup_due', 'custom_compact_os_due', 'proc_running', 'eventlog_error_count', 'av_rtp_enabled', 'av_signature_age_days', 'rw_canary_tripped', 'rw_write_velocity', 'rw_watch_overflow', 'agent_update_stalled', 'win_updates_critical_pending_days', 'win_reboot_pending_days', 'win_patch_install_failed'];
}

function westy_chat_action_schema(): array
{
    return ['type'=>['object','null'],'additionalProperties'=>false,
        'properties'=>['key'=>['type'=>'string'],'args'=>['type'=>'string']],'required'=>['key','args']];
}

/**
 * JSON schema for a Westy chat reply (structured output). Phase 6.2b adds the OPTIONAL proposal:
 * null on ordinary how-to answers, a policy-draft object when the user asked Westy to set something
 * up. Strict-mode providers require every key in `required`; unused fields arrive as null and are
 * stripped by westy_proposal_normalize(). Phase 6.2c r3 adds the OPTIONAL thresholds list (alert
 * rules).
 *
 * KEEP THIS SCHEMA SMALL. The provider compiles it into a decoding grammar and refuses it above a
 * size limit — an oversized schema breaks EVERY chat, not just drafting, and it fails before the
 * question is read. Measured production limits and the two shapes that were shrunk to fit are
 * documented at the top of the function body. When adding a field, prefer a repeated row shape or a
 * decoded string over a new mirrored/nullable object tree, and re-measure against the live provider —
 * `php -l` and the hermetic tests cannot catch a grammar-size refusal.
 */
function westy_chat_schema(): array
{
    // GRAMMAR BUDGET (field-found 2026-08-07, production outage). Anthropic compiles this schema into
    // a constrained-decoding grammar and REFUSES it outright above a size limit — every chat then fails
    // with "The compiled grammar is too large", before the question is even read. Measured on
    // production: the whole schema FAILED; thresholds ALONE failed at 4957 bytes; the limit sits
    // between 2185 (OK) and 2663 (FAIL). Union-nullable types are what multiply grammar states, so
    // repeating a 5-field nullable object across 12 metrics was by far the worst offender.
    //
    // ONE row shape, repeated by the model as list entries, replaces those 12 mirrored properties —
    // the grammar cost is now independent of how many metrics exist, so growing the allowlist can
    // never re-break the chat. `metric` stays a bare string (an enum here would re-add per-metric
    // grammar): westy_proposal_normalize_alert_rule() refuses any metric outside
    // westy_alert_rule_metric_keys() OUTRIGHT, so the allowlist is still the one source of truth —
    // enforced server-side, exactly like the op vocabulary since 2026-07-31.
    $thrRow = [
        'type' => 'object', 'additionalProperties' => false,
        'properties' => [
            'metric'    => ['type' => 'string'],
            'op'        => ['type' => ['string', 'null']],
            'warning'   => ['type' => ['number', 'null']],
            'critical'  => ['type' => ['number', 'null']],
            'for_min'   => ['type' => ['integer', 'null']],
            'clear_min' => ['type' => ['integer', 'null']],
        ],
        'required' => ['metric', 'op', 'warning', 'critical', 'for_min', 'clear_min'],
    ];

    return [
        'type' => 'object', 'additionalProperties' => false,
        'properties' => [
            'reply' => ['type' => 'string'],
            'action' => westy_chat_action_schema(),
            'proposal' => [
                'type' => ['object', 'null'], 'additionalProperties' => false,
                'properties' => [
                    // network_map_link (a network map link fix) adds one enum value and NO property: it rides
                    // the doc string below, and only a turn that read the client's saved map may carry it
                    // (westy_network_map_proposal() in lib/westy_network_tool.php checks it against that map).
                    'kind'          => ['type' => 'string', 'enum' => ['policy_doc', 'schedule', 'automation', 'alert_rule', 'network_map_link']],
                    'name'          => ['type' => 'string'],
                    'description'   => ['type' => 'string'],
                    'human_summary' => ['type' => 'string'],
                    // Phase 6.2c schedule fields — all nullable; nulls are stripped by the normalizer.
                    // kind="policy_doc" ignores them, kind="schedule" requires them (doc then rides null).
                    // NOTE (provider-compat, field-found 2026-07-31): a UNION type (['string','null']) must
                    // NOT carry an enum — Anthropic rejects the whole schema ("Enum value … does not match
                    // declared type"). The vocabulary is enforced server-side by the normalizer instead.
                    'script_id'     => ['type' => ['integer', 'null']],
                    'recurrence'    => ['type' => ['string', 'null']],
                    'interval_min'  => ['type' => ['integer', 'null']],
                    'at_time'       => ['type' => ['string', 'null']],
                    'dow'           => ['type' => ['integer', 'null']],
                    // Phase 6.2c r2 automatic-fix fields — all nullable, NO enums (provider-compat above);
                    // kind="automation" requires them (doc rides null, cadence fields stay null).
                    'match_rule'      => ['type' => ['string', 'null']],
                    'match_severity'  => ['type' => ['string', 'null']],
                    'cooldown_min'    => ['type' => ['integer', 'null']],
                    'max_per_day'     => ['type' => ['integer', 'null']],
                    // Phase 6.2c r3 alert-rule field — a nullable LIST of threshold rows, each naming
                    // its own metric (bare keys only; no key:instance form in v1). See the grammar-budget
                    // note above for why this is a list and not one property per metric.
                    // kind="alert_rule" requires at least one row (doc rides null).
                    'thresholds'      => ['type' => ['array', 'null'], 'items' => $thrRow],
                    // kind="policy_doc": the settings document, carried as a JSON **string** the
                    // normalizer decodes. See the grammar-budget note above: as a closed object this
                    // was the second-densest node in the schema (11 required-and-nullable keys, three
                    // of them nested nullable objects), and its cost grew with every policy setting
                    // added — 6.2b, 6.1b b1 and the 6.2b final review each widened it, and the next
                    // one would have re-broken the chat. As a string its grammar cost is FIXED.
                    //
                    // What this trades away, stated plainly: the closed object made it structurally
                    // impossible for Westy to EMIT an unauthorable key. That was defence in depth, never
                    // the boundary — policy_validate_doc() (lib/policy_admin.php, the SAME validator the
                    // Policies page uses) refuses every unknown key in its `default:` branch, "never
                    // silently dropped", and westy_proposal_normalize_policy() runs it as THE single
                    // final gate on every draft. A human still approves before anything is written. So
                    // an invented key now renders a not-approvable card with a plain error instead of
                    // being unrepresentable — refused either way, and the vocabulary lives in the
                    // grounding prompt below.
                    //
                    // kind="network_map_link" reuses this string for its fix, {"action","link","from","to",
                    // "note"}, so the map fix costs one enum value and no new grammar.
                    'doc'           => ['type' => ['string', 'null']],
                    'scopes' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object', 'additionalProperties' => false,
                            'properties' => [
                                'type' => ['type' => 'string', 'enum' => ['global', 'site', 'group', 'device']],
                                'id'   => ['type' => ['integer', 'null']],
                            ],
                            'required' => ['type', 'id'],
                        ],
                    ],
                ],
                'required' => ['kind', 'name', 'description', 'human_summary', 'script_id', 'recurrence', 'interval_min', 'at_time', 'dow', 'match_rule', 'match_severity', 'cooldown_min', 'max_per_day', 'thresholds', 'doc', 'scopes'],
            ],
        ],
        'required' => ['reply', 'proposal', 'action'],
    ];
}

/**
 * Phase 6.2b grounding block, appended to the system prompt AT CALL TIME (never persisted): the
 * real authorable settings in plain language + the REAL scope inventory (names AND ids) so Westy
 * proposes only real keys against real targets — grounding, not imagination. PURE: the endpoint
 * builds $inventory from the DB and passes it in. $inventory = ['sites'=>[['id','name']…],
 * 'groups'=>[…], 'devices'=>[…]] (device rows carry a precomputed display 'name').
 */
function westy_drafts_grounding(array $inventory): string
{
    $fmt = static function ($rows): string {
        $out = [];
        foreach ((array)$rows as $r) {
            $id = (int)($r['id'] ?? 0); $n = trim((string)($r['name'] ?? ''));
            if ($id > 0 && $n !== '') $out[] = $n . ' (id ' . $id . ')';
        }
        return $out === [] ? '(none)' : implode('; ', $out);
    };
    return "\n\nPOLICY DRAFTING (Phase 6.2b): when the user asks you to SET UP, WATCH, MONITOR, CHANGE, or "
         . 'TURN something ON/OFF for devices, ALSO fill the proposal field (kind "policy_doc"); otherwise '
         . 'proposal=null. '
         . 'Rules: (1) doc is a JSON OBJECT WRITTEN AS A STRING (for example: "{\"allow_remote\":false,'
         . '\"monitor_services\":[\"Spooler\"]}"). Put in ONLY the settings you actually need and LEAVE '
         . 'OUT every other one — do not include a setting with a null value. It may use ONLY these '
         . 'settings — metrics_interval_s (whole seconds '
         . '15-3600), allow_remote (true/false), allowed_tools (list of tool names), deny (list of tool '
         . 'names), auto_approve_tiers (list, only "read" and/or "mutate"), max_blast_radius (1-100), '
         . 'monitor_services (list of Windows service names, e.g. Spooler), monitor_processes '
         . '(list of Windows executable names; use only names the user explicitly supplies and never guess), '
         . 'monitor_event_logs ({"enabled": true/false, "interval_minutes": 1-60}; watches Error entries '
         . 'in the System and Application logs and is enabled by default), alert_dependency '
         . '({"gateway_device": a real device id}), sensor_av_posture ({"enabled": true/false, '
         . '"interval_minutes": 5-1440}), sensor_rw_canary ({"enabled": true/false, "interval_minutes": '
         . '1-60} — ransomware canary + write-velocity sensing; detection only, it never takes any '
         . 'response action), sensor_usb_storage ({"enabled": true/false, "interval_minutes": 5-1440} '
         . '— USB storage device presence sensing only). (2) scopes name where '
         . 'it applies: type "device", "group", or "site" with an id from the REAL inventory below, or type '
         . '"global" (id null) meaning EVERY device — propose global ONLY when the user clearly asked for '
         . 'everyone/everything. (3) name = a short label, description = one sentence, human_summary = 2-4 '
         . 'plain sentences covering WHAT it does, WHERE it applies, WHEN it acts, and WHAT it never does. '
         . '(4) If the request is unclear or no real setting fits, set proposal=null and ask a short '
         . "follow-up instead — never invent settings, ids, or names.\n"
         . "SCHEDULE DRAFTING (Phase 6.2c): when the user asks to RUN a saved fix/script ON A TIMER (every N "
         . 'minutes, hourly, daily at a time, weekly on a day), fill proposal with kind "schedule", doc '
         . 'null, script_id from the REAL script library below, recurrence "interval" (with interval_min '
         . '1-43200), "daily" (with at_time "HH:MM" 24-hour UTC), or "weekly" (at_time plus dow 0=Sunday '
         . 'to 6=Saturday), and scopes = EXACTLY ONE entry. The human_summary must say in words WHEN it '
         . 'runs and that it SAVES TURNED OFF — the human approves it and turns it on themselves. If the '
         . "script they mean is not in the library, proposal=null and say so in words.\n"
         . "AUTOMATION DRAFTING (Phase 6.2c r2): when the user asks to FIX, RESTART, CLEAR, or RUN something "
         . 'WHEN/IF a problem happens ("if the spooler stops, restart it", "when disk is low, clean it"), '
         . 'fill proposal with kind "automation", doc null, cadence fields null, script_id from the REAL '
         . 'script library below, match_rule = a fragment of the alert key that should trigger it, '
         . 'match_severity "any"/"warning"/"critical" (default "any"), cooldown_min (default 60), '
         . 'max_per_day (default 10), and scopes = EXACTLY ONE entry. The trigger vocabulary (match_rule '
         . 'is a case-insensitive piece of the alert key): a stopped watched service = "svc_running:" + '
         . 'the service name (e.g. "svc_running:Spooler"); low/failing disk = "disk"; high cpu = "cpu"; '
         . 'high memory = "mem"; device offline = "offline"; antivirus off = "av_rtp_enabled"; '
         . 'out-of-date antivirus signatures = "av_signature_age_days"; abnormal baseline drift = '
         . '"baseline:cpu" or "baseline:mem"; a scheduled script that printed MP-ALERT: = "script_signal". '
         . 'Use the service/device words the user actually said. The human_summary must say in words WHAT '
         . 'triggers it, WHAT it runs, WHERE, HOW OFTEN it may fire (the cooldown and daily cap), and that '
         . 'it SAVES TURNED OFF — the human approves it and turns it on themselves. Never invent triggers '
         . "or scripts; if nothing real fits, proposal=null and ask a short follow-up.\n"
         . "ALERT RULE DRAFTING (Phase 6.2c r3): when the user asks to be TOLD, WARNED, or PAGED when a "
         . 'reading crosses a line ("only page me when disk drops under 5%", "warn me if CPU stays above '
         . '90 for a while"), fill proposal with kind "alert_rule", doc null, script/cadence/trigger '
         . 'fields null, thresholds a LIST with ONE ENTRY PER METRIC you are setting (never two entries '
         . 'for the same metric), and scopes = EXACTLY '
         . 'ONE entry. The metric vocabulary: cpu = processor busy percent; mem = memory used percent; '
         . 'disk_pct = disk full percent; disk_free_gb = free gigabytes left; disk_health = disk failure '
         . 'prediction (1 healthy, 0 failing); svc_running = a watched Windows service (1 running, 0 '
         . 'stopped); av_rtp_enabled = antivirus real-time protection (1 on, 0 off); '
         . 'av_signature_age_days = days since the antivirus signatures updated. Each list entry is '
         . '{"metric","op","warning","critical","for_min","clear_min"}, where metric is one of the keys '
         . 'just listed: op is "gt" (alert when the reading '
         . 'goes ABOVE the line) or "lt" (BELOW it); warning = the courtesy line, critical = the '
         . 'page-me line — set at least one per metric, null the fields you do not need; for_min = how '
         . 'many whole minutes it must HOLD before alerting (0 = right away); clear_min = minutes it '
         . 'must stay good before the alert clears (null = same as for_min). The human_summary must say '
         . 'WHICH metric, the warn/page lines IN WORDS ("warn me over 85%, page me over 95%"), how long '
         . 'it must HOLD, WHERE it applies, that it only ALERTS — it never repairs anything — and that '
         . 'it STARTS WATCHING as soon as it is saved (the human can turn it off or tune it anytime on '
         . 'the Alerts page under Alert rules). Never invent metrics or lines; if nothing real fits, '
         . "proposal=null and ask a short follow-up.\n"
         . 'REAL inventory — devices: ' . $fmt($inventory['devices'] ?? [])
         . '. groups: ' . $fmt($inventory['groups'] ?? [])
         . '. sites: ' . $fmt($inventory['sites'] ?? [])
         . '. REAL script library: ' . $fmt($inventory['scripts'] ?? []) . '.';
}

/**
 * Normalize + validate a Westy proposal — THE dispatcher. PURE given its inputs (no DB). Each kind has
 * its own strict shape rules below; scope EXISTENCE is the caller's job (westy_proposal_resolve_scopes),
 * and schedule-script existence is westy_proposal_resolve_script.
 *
 * Returns one of:
 *   ['ok'=>false, 'error'=>plain] — shape so broken the card should not render at all;
 *   ['ok'=>true, 'proposal'=>[kind,…], 'approvable'=>bool, 'error'=>?plain]
 *   — approvable=false means render the card as "Westy couldn't build that safely" with the plain error.
 */
function westy_proposal_normalize($raw): array
{
    if (!is_array($raw)) return ['ok' => false, 'error' => 'That proposal was not understandable.'];
    $kind = (string)($raw['kind'] ?? '');
    if ($kind === 'policy_doc') return westy_proposal_normalize_policy($raw);
    if ($kind === 'schedule')   return westy_proposal_normalize_schedule($raw);
    if ($kind === 'automation') return westy_proposal_normalize_automation($raw);
    if ($kind === 'alert_rule') return westy_proposal_normalize_alert_rule($raw);
    // A network map fix never goes through here (or through assistant_apply.php): it is checked against the
    // saved map on the chat turn that read it, and an administrator accepts it on network_map_edit.php.
    if ($kind === 'network_map_link') return ['ok' => false, 'error' => 'A network map fix is accepted from the chat card, on the map itself.'];
    return ['ok' => false, 'error' => 'Westy can draft policy settings, scheduled tasks, alert-triggered fixes, and alert rules — not that kind.'];
}

/** Scope shape rules, shared by every kind: v1 allowlist, real positive ids, deduped, capped. PURE. */
function westy_proposal_normalize_scopes($scopesRaw): array
{
    if (!is_array($scopesRaw)) return ['ok' => false, 'error' => 'The proposal scopes are not a list.'];
    $scopes = [];
    foreach ($scopesRaw as $s) {
        if (!is_array($s)) continue;
        $t = (string)($s['type'] ?? '');
        if (!in_array($t, ['global', 'site', 'group', 'device'], true)) {
            return ['ok' => false, 'error' => "Westy can draft device, group, or site scopes — not '" . $t . "'."];
        }
        if ($t === 'global') { $scopes['global'] = ['type' => 'global', 'id' => null]; continue; }
        $idRaw = $s['id'] ?? null;
        $id = (is_int($idRaw) && $idRaw >= 1) ? $idRaw
            : ((is_numeric($idRaw) && (float)$idRaw >= 1 && (float)$idRaw === floor((float)$idRaw)) ? (int)$idRaw : null);
        if ($id === null) return ['ok' => false, 'error' => 'A ' . $t . ' scope needs a real id.'];
        $scopes[$t . ':' . $id] = ['type' => $t, 'id' => $id];
    }
    $scopes = array_values($scopes);
    if ($scopes === []) return ['ok' => false, 'error' => 'The proposal applies nowhere — pick at least one device, group, or site.'];
    if (count($scopes) > 10) return ['ok' => false, 'error' => 'Too many scopes at once (10 max).'];
    return ['ok' => true, 'scopes' => $scopes];
}

/**
 * kind="policy_doc": shape and bounds, then the strict policy validator as THE single final gate
 * (policy_validate_doc — exactly what the Policies page uses), then scope shape.
 */
function westy_proposal_normalize_policy(array $raw): array
{
    $name = mb_substr(trim((string)($raw['name'] ?? '')), 0, 128);
    if ($name === '') return ['ok' => false, 'error' => 'The proposal needs a name.'];
    $desc = mb_substr(trim((string)($raw['description'] ?? '')), 0, 255);
    $summary = mb_substr(trim((string)($raw['human_summary'] ?? '')), 0, 2000);
    if ($summary === '') return ['ok' => false, 'error' => 'The proposal is missing its plain-words summary.'];

    // doc arrives as a JSON STRING from the chat schema (see westy_chat_schema()'s grammar-budget
    // note). Decode it here; a decoded object then takes exactly the same path — and the strict
    // validator below is still the single gate — so a directly-supplied array (the hermetic tests,
    // and any future caller) keeps working unchanged.
    $docRaw = $raw['doc'] ?? null;
    if (is_string($docRaw)) {
        $docRaw = trim($docRaw);
        if ($docRaw === '') return ['ok' => false, 'error' => 'The proposal document is empty.'];
        $decoded = json_decode($docRaw, true);
        if (!is_array($decoded)) {
            return ['ok' => false, 'error' => 'Westy wrote the settings in a form Milepost could not read — ask again and it will re-draft.'];
        }
        $docRaw = $decoded;
    }
    // doc: strip null-valued keys (unused settings may still arrive null), then require a
    // non-empty settings object.
    if (!is_array($docRaw) || !policy_is_assoc($docRaw)) return ['ok' => false, 'error' => 'The proposal document must be a settings object.'];
    $doc = [];
    foreach ($docRaw as $k => $v) { if ($v !== null) $doc[$k] = $v; }
    if (isset($doc['alert_dependency']) && is_array($doc['alert_dependency'])) {
        $gw = $doc['alert_dependency']['gateway_device'] ?? null;
        unset($doc['alert_dependency']);
        if ($gw !== null) $doc['alert_dependency'] = ['gateway_device' => $gw];
    }
    if (isset($doc['sensor_av_posture']) && is_array($doc['sensor_av_posture'])) {
        $en = $doc['sensor_av_posture']['enabled'] ?? null;
        $iv = $doc['sensor_av_posture']['interval_minutes'] ?? null;
        unset($doc['sensor_av_posture']);
        if ($en !== null) {
            $doc['sensor_av_posture'] = ['enabled' => $en];
            if ($iv !== null) $doc['sensor_av_posture']['interval_minutes'] = $iv;
        }
    }
    if ($doc === []) return ['ok' => false, 'error' => 'The proposal sets no settings.'];

    // THE single final gate — the strict allowlist validator, shared with the Policies page.
    $v = policy_validate_doc($doc);

    $scopesN = westy_proposal_normalize_scopes($raw['scopes'] ?? null);
    if (empty($scopesN['ok'])) return ['ok' => false, 'error' => (string)$scopesN['error']];

    $proposal = [
        'kind'          => 'policy_doc',
        'name'          => $name,
        'description'   => $desc,
        'human_summary' => $summary,
        'doc'           => $v['ok'] ? $v['doc'] : $doc,
        'scopes'        => $scopesN['scopes'],
    ];
    if (!$v['ok']) return ['ok' => true, 'proposal' => $proposal, 'approvable' => false, 'error' => (string)$v['error']];
    return ['ok' => true, 'proposal' => $proposal, 'approvable' => true, 'error' => null];
}

/**
 * kind="schedule" (Phase 6.2c): a saved script on a timer. Mirrors schedule_save()'s own input rules
 * EXACTLY (script id, one scope, recurrence shape) so an approvable card can never fail the writer.
 * Script EXISTENCE is resolved separately (westy_proposal_resolve_script). The schedule is always
 * born OFF — enablement stays a human, gated toggle (schedule_set_enabled, Phase 4A.2/4A.4).
 */
function westy_proposal_normalize_schedule(array $raw): array
{
    $name = mb_substr(trim((string)($raw['name'] ?? '')), 0, 128);
    if ($name === '') return ['ok' => false, 'error' => 'The proposal needs a name.'];
    $desc = mb_substr(trim((string)($raw['description'] ?? '')), 0, 255);
    $summary = mb_substr(trim((string)($raw['human_summary'] ?? '')), 0, 2000);
    if ($summary === '') return ['ok' => false, 'error' => 'The proposal is missing its plain-words summary.'];

    $sidRaw = $raw['script_id'] ?? null;
    $sid = (is_int($sidRaw) && $sidRaw >= 1) ? $sidRaw
        : ((is_numeric($sidRaw) && (float)$sidRaw >= 1 && (float)$sidRaw === floor((float)$sidRaw)) ? (int)$sidRaw : null);
    if ($sid === null) return ['ok' => false, 'error' => 'Pick a real script from the library.'];

    $rec = (string)($raw['recurrence'] ?? '');
    if (!in_array($rec, ['interval', 'daily', 'weekly'], true)) {
        return ['ok' => false, 'error' => "A schedule repeats every N minutes, daily, or weekly — not '" . $rec . "'."];
    }
    $intervalMin = null; $atTime = null; $dow = null;
    if ($rec === 'interval') {
        $ivRaw = $raw['interval_min'] ?? null;
        $iv = is_numeric($ivRaw) ? (int)$ivRaw : 0;
        if ($iv < 1 || $iv > 43200) return ['ok' => false, 'error' => 'An interval schedule needs every-how-many-minutes (1 to 43200).'];
        $intervalMin = $iv;
    } else {
        $t = trim((string)($raw['at_time'] ?? ''));
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $t)) {
            return ['ok' => false, 'error' => 'A daily or weekly schedule needs a time (HH:MM, 24-hour UTC).'];
        }
        $atTime = strlen($t) === 5 ? $t . ':00' : $t;
        if ($rec === 'weekly') {
            $dRaw = $raw['dow'] ?? null;
            if (!is_numeric($dRaw) || (int)$dRaw < 0 || (int)$dRaw > 6 || (float)$dRaw !== floor((float)$dRaw)) {
                return ['ok' => false, 'error' => 'A weekly schedule needs a day of the week (0 = Sunday to 6 = Saturday).'];
            }
            $dow = (int)$dRaw;
        }
    }

    $scopesN = westy_proposal_normalize_scopes($raw['scopes'] ?? null);
    if (empty($scopesN['ok'])) return ['ok' => false, 'error' => (string)$scopesN['error']];
    if (count($scopesN['scopes']) !== 1) {
        return ['ok' => false, 'error' => 'A scheduled task applies to exactly one place — one computer, one group, one site, or everyone.'];
    }

    return ['ok' => true, 'approvable' => true, 'error' => null, 'proposal' => [
        'kind'          => 'schedule',
        'name'          => $name,
        'description'   => $desc,
        'human_summary' => $summary,
        'schedule'      => [
            'script_id'    => $sid,
            'recurrence'   => $rec,
            'interval_min' => $intervalMin,
            'at_time'      => $atTime,
            'dow'          => $dow,
        ],
        'scopes'        => $scopesN['scopes'],
    ]];
}

/**
 * kind="automation" (Phase 6.2c r2): an alert-triggered automatic fix. Mirrors automation_save()'s own
 * input rules EXACTLY (script id, one scope, match_rule <= 80 chars, severity allowlist, cooldown/cap
 * bounds) so an approvable card can never fail the writer. Sensible defaults are PRELOADED (cooldown
 * 60 min, daily cap 10 — the writer's own defaults) so the human just clicks through. The rule is
 * always born OFF — enablement stays a human, approval-gated toggle (Phase 4A.2/4A.4), and the
 * prerequisite chain is reported by westy_proposal_fix_prereqs, never bypassed.
 */
function westy_proposal_normalize_automation(array $raw): array
{
    $name = mb_substr(trim((string)($raw['name'] ?? '')), 0, 128);
    if ($name === '') return ['ok' => false, 'error' => 'The proposal needs a name.'];
    $desc = mb_substr(trim((string)($raw['description'] ?? '')), 0, 255);
    $summary = mb_substr(trim((string)($raw['human_summary'] ?? '')), 0, 2000);
    if ($summary === '') return ['ok' => false, 'error' => 'The proposal is missing its plain-words summary.'];

    $sidRaw = $raw['script_id'] ?? null;
    $sid = (is_int($sidRaw) && $sidRaw >= 1) ? $sidRaw
        : ((is_numeric($sidRaw) && (float)$sidRaw >= 1 && (float)$sidRaw === floor((float)$sidRaw)) ? (int)$sidRaw : null);
    if ($sid === null) return ['ok' => false, 'error' => 'Pick a real script from the library.'];

    // A blank trigger would fire on EVERY alert — Westy must always name what it reacts to.
    $rule = mb_substr(trim((string)($raw['match_rule'] ?? '')), 0, 80);
    if ($rule === '') return ['ok' => false, 'error' => 'The fix needs a trigger — the alert it reacts to (e.g. svc_running:Spooler or disk).'];

    $sevRaw = $raw['match_severity'] ?? null;
    $sev = $sevRaw === null ? 'any' : (string)$sevRaw;
    if (!in_array($sev, ['any', 'warning', 'critical'], true)) {
        return ['ok' => false, 'error' => "Severity is 'any', 'warning', or 'critical' — not '" . $sev . "'."];
    }

    $coolRaw = $raw['cooldown_min'] ?? null;
    $cool = $coolRaw === null ? 60 : (is_numeric($coolRaw) ? (int)$coolRaw : -1);
    if ($cool < 0 || $cool > 10080) return ['ok' => false, 'error' => 'The cooldown is 0 to 10080 minutes (a week).'];
    $maxRaw = $raw['max_per_day'] ?? null;
    $maxd = $maxRaw === null ? 10 : (is_numeric($maxRaw) ? (int)$maxRaw : -1);
    if ($maxd < 0 || $maxd > 1000) return ['ok' => false, 'error' => 'The daily cap is 0 to 1000 runs.'];

    $scopesN = westy_proposal_normalize_scopes($raw['scopes'] ?? null);
    if (empty($scopesN['ok'])) return ['ok' => false, 'error' => (string)$scopesN['error']];
    if (count($scopesN['scopes']) !== 1) {
        return ['ok' => false, 'error' => 'An alert-triggered fix applies to exactly one place — one computer, one group, one site, or everyone.'];
    }

    return ['ok' => true, 'approvable' => true, 'error' => null, 'proposal' => [
        'kind'          => 'automation',
        'name'          => $name,
        'description'   => $desc,
        'human_summary' => $summary,
        'automation'    => [
            'script_id'      => $sid,
            'match_rule'     => $rule,
            'match_severity' => $sev,
            'cooldown_min'   => $cool,
            'max_per_day'    => $maxd,
        ],
        'scopes'        => $scopesN['scopes'],
    ]];
}

/**
 * kind="alert_rule" (Phase 6.2c r3): an alert-thresholds rule — the policy-doc `thresholds` carrier
 * the Alerts page manages. Mirrors the rule_save cleaning rules EXACTLY (metric-key allowlist, op
 * vocabulary, numeric warn/critical lines, a line with neither is dropped, hold/clear minutes are
 * whole and non-negative) so an approvable card can never fail the shared writer (alert_rule_save,
 * lib/alerts.php — the SAME function the Alerts page uses). An alert rule EXECUTES NOTHING: it only
 * alerts, never repairs — there is no born-OFF doctrine here because nothing runs; the on/off
 * toggle stays where it always was, on the Alerts page.
 */
function westy_proposal_normalize_alert_rule(array $raw): array
{
    $name = mb_substr(trim((string)($raw['name'] ?? '')), 0, 128);
    if ($name === '') return ['ok' => false, 'error' => 'The proposal needs a name.'];
    $desc = mb_substr(trim((string)($raw['description'] ?? '')), 0, 255);
    $summary = mb_substr(trim((string)($raw['human_summary'] ?? '')), 0, 2000);
    if ($summary === '') return ['ok' => false, 'error' => 'The proposal is missing its plain-words summary.'];

    // thresholds arrive as a LIST of rows from the chat schema, each row naming its own metric (see
    // westy_chat_schema()'s grammar-budget note). Fold the list into the metric-keyed map the rules
    // below have always worked on, so a directly-supplied map (the hermetic tests) still works and
    // every vocabulary/shape rule stays in exactly one place.
    $thrRaw = $raw['thresholds'] ?? null;
    if (is_array($thrRaw) && !policy_is_assoc($thrRaw)) {
        if ($thrRaw === []) {
            return ['ok' => false, 'error' => 'The alert rule sets no thresholds — name at least one warn or page line.'];
        }
        $folded = [];
        foreach ($thrRaw as $row) {
            if (!is_array($row)) return ['ok' => false, 'error' => 'Each threshold line must be an object naming its metric.'];
            $mk = trim((string)($row['metric'] ?? ''));
            if ($mk === '') return ['ok' => false, 'error' => 'Each threshold line must name the metric it watches.'];
            // Two lines for one metric is ambiguous — refuse rather than silently keep one of them.
            if (array_key_exists($mk, $folded)) {
                return ['ok' => false, 'error' => "The draft sets '" . $mk . "' twice — one line per metric."];
            }
            unset($row['metric']);
            $folded[$mk] = $row;
        }
        $thrRaw = $folded;
    }
    if (!is_array($thrRaw) || !policy_is_assoc($thrRaw)) {
        return ['ok' => false, 'error' => 'The alert rule thresholds must be a settings object.'];
    }
    $allowed = westy_alert_rule_metric_keys();
    $clean = [];
    foreach ($thrRaw as $k => $v) {
        // A metric outside the REAL vocabulary is refused outright — never silently dropped. This is
        // also the anti-smuggling gate: operational policy keys (allow_remote and friends) can never
        // ride an alert-rule draft, because they are not metric keys.
        if (!is_string($k) || !in_array($k, $allowed, true)) {
            return ['ok' => false, 'error' => "Westy drafts alert rules for the real metrics only ("
                . implode(', ', $allowed) . ") — not '" . (is_string($k) ? $k : '?') . "'."];
        }
        if ($v === null) continue;
        if (!is_array($v)) return ['ok' => false, 'error' => "The threshold line for $k must be an object (op, warning, critical, for_min)."];
        $opv = $v['op'] ?? null;
        $op = $opv === null ? 'gt' : (string)$opv;
        if (!in_array($op, ['gt', 'lt', 'gte', 'lte', 'eq'], true)) {
            return ['ok' => false, 'error' => "A threshold compares with gt, lt, gte, lte, or eq — not '" . $op . "'."];
        }
        $entry = ['op' => $op];
        foreach (['warning', 'critical'] as $lvl) {
            $val = $v[$lvl] ?? null;
            if ($val !== null) {
                if (!is_numeric($val)) return ['ok' => false, 'error' => "The $lvl line for $k must be a number."];
                $entry[$lvl] = (float)$val;
            }
        }
        foreach (['for_min', 'clear_min'] as $mk) {
            $val = $v[$mk] ?? null;
            if ($val !== null) {
                if (!is_numeric($val) || (float)$val !== floor((float)$val) || (int)$val < 0) {
                    return ['ok' => false, 'error' => "The $mk for $k is whole minutes, 0 or more."];
                }
                $entry[$mk] = (int)$val;
            }
        }
        // The writer's own rule: a line with neither a warning nor a critical compares nothing —
        // drop it (never smuggle it through).
        if (!isset($entry['warning']) && !isset($entry['critical'])) continue;
        $clean[$k] = $entry;
    }
    if ($clean === []) {
        return ['ok' => false, 'error' => 'The alert rule sets no thresholds — name at least one warn or page line.'];
    }

    $scopesN = westy_proposal_normalize_scopes($raw['scopes'] ?? null);
    if (empty($scopesN['ok'])) return ['ok' => false, 'error' => (string)$scopesN['error']];
    if (count($scopesN['scopes']) !== 1) {
        return ['ok' => false, 'error' => 'An alert rule applies to exactly one place — one computer, one group, one site, or everyone.'];
    }

    return ['ok' => true, 'approvable' => true, 'error' => null, 'proposal' => [
        'kind'          => 'alert_rule',
        'name'          => $name,
        'description'   => $desc,
        'human_summary' => $summary,
        'thresholds'    => $clean,
        'scopes'        => $scopesN['scopes'],
    ]];
}

/**
 * NON-PURE prerequisite check for kind="automation" (Phase 6.2c r2, spec §3.9 prerequisite honesty):
 * the chain a fix needs BEFORE a human can turn it on — the script must exist AND be approved at its
 * current revision, and the automatic-fixes master switch must be on. Missing pieces come back as
 * plain sentences with the exact page to visit. This NEVER blocks saving (a save is born OFF and
 * harmless) — it drives the card's "Before it can run:" list. Fails CLOSED and truthful: if the
 * approval library is unavailable, that itself is the reported missing piece.
 * Returns ['ok'=>bool (ready), 'missing'=>[plain…], 'script_label'=>?name].
 */
function westy_proposal_fix_prereqs(int $scriptId): array
{
    $missing = [];
    $script  = westy_proposal_resolve_script($scriptId);
    if (empty($script['ok'])) {
        return ['ok' => false, 'missing' => [(string)$script['error']], 'script_label' => null];
    }
    $label = (string)$script['label'];

    if (!function_exists('automation_approval_state')) {
        $missing[] = 'The approval status cannot be checked right now — treat this fix as not ready until the Approvals page loads.';
    } else {
        try {
            $st = automation_approval_state('script', $scriptId);
            if ((string)($st['state'] ?? '') !== 'approved') {
                $missing[] = "The script '" . $label . "' is not approved at its current version — open the Approvals page (top menu), click its name, and click Approve.";
            }
        } catch (Throwable $e) {
            $missing[] = 'The approval status cannot be checked right now — treat this fix as not ready until the Approvals page loads.';
        }
    }

    if (!function_exists('automation_enabled') || !automation_enabled()) {
        $missing[] = "The automatic-fixes master switch is off (the 'automation.enabled' server setting) — turning fixes on is refused sitewide until an admin enables it.";
    }

    $result = ['ok' => $missing === [], 'missing' => $missing, 'script_label' => $label];
    if (($st['standing_approval']['script'] ?? null) === 'standing') $result['approval_label'] = automation_approval_label($st['state'], 'standing');
    return $result;
}

/**
 * NON-PURE companion for kind="schedule"/"automation" (db-touching, like westy_proposal_resolve_scopes):
 * verify the proposed script actually exists in the library and attach its name for the plan card.
 * Returns ['ok'=>bool, 'label'=>?name, 'error'=>?plain].
 */
function westy_proposal_resolve_script(int $id): array
{
    try {
        $st = tenant_prepare(db(), 'SELECT name FROM scripts WHERE id = ? AND (tenant_id IS NULL OR tenant_id = ?)');
        $st->execute([$id, tenant_require()]);
        $name = (string)($st->fetchColumn() ?: '');
    } catch (TenantScopeMissing|TenantNotScoped $e) {
        throw $e;   // a refusal must never read as "that script does not exist"
    } catch (Throwable $e) {
        return ['ok' => false, 'label' => null, 'error' => 'The script check could not run right now.'];
    }
    if ($name === '') {
        return ['ok' => false, 'label' => null, 'error' => 'Westy named a script that is not in the library — ask Westy to try again with a real one.'];
    }
    return ['ok' => true, 'label' => $name, 'error' => null];
}

/**
 * NON-PURE companion to the normalizer (the ONLY db-touching piece here): verify every proposed
 * scope actually exists (archived devices excluded) and attach a human label for the plan card.
 * Returns ['ok'=>bool, 'scopes'=>[['type','id','label']…], 'error'=>?plain]. Global needs no lookup.
 */
function westy_proposal_resolve_scopes(array $scopes): array
{
    $out = [];
    foreach ($scopes as $s) {
        $t = (string)($s['type'] ?? '');
        if ($t === 'global') { $out[] = ['type' => 'global', 'id' => null, 'label' => 'Every device (global)']; continue; }
        $id = (int)($s['id'] ?? 0);
        $tid = tenant_require();
        try {
            if ($t === 'device') {
                // T-SR: a device scope must belong to this tenant.
                // agents is an inheriting table (R3), not in the closed world, so the predicate is explicit.
                $st = db()->prepare('SELECT display_name, hostname FROM agents WHERE id = ? AND is_archived = 0 AND tenant_id = ?');
                $st->execute([$id, $tid]);
                $row = $st->fetch();
                $label = $row ? (trim((string)$row['display_name']) !== '' ? (string)$row['display_name'] : (string)$row['hostname']) : '';
            } elseif ($t === 'site') {
                // T-SR: sites are scoped; the seam enforces the tenant predicate.
                $st = tenant_prepare(db(),
                    'SELECT s.name AS n FROM sites s JOIN clients c ON c.id = s.client_id AND c.tenant_id = ? WHERE s.id = ?'
                );
                $st->execute([$tid, $id]);
                $label = (string)($st->fetchColumn() ?: '');
            } elseif ($t === 'group') {
                // T-SR: device_groups are scoped; the seam enforces the tenant predicate.
                $st = tenant_prepare(db(),
                    'SELECT g.name AS n FROM device_groups g JOIN clients c ON c.id = g.client_id AND c.tenant_id = ? WHERE g.id = ?'
                );
                $st->execute([$tid, $id]);
                $label = (string)($st->fetchColumn() ?: '');
            } else {
                return ['ok' => false, 'error' => "Unknown scope type '" . $t . "'."];
            }
        } catch (TenantScopeMissing|TenantNotScoped $e) { throw $e; }   // a refusal must never read as "scope not found"
        catch (Throwable $e) {
            return ['ok' => false, 'error' => 'The scope check could not run right now.'];
        }
        if ($label === '') {
            return ['ok' => false, 'error' => 'Westy named a ' . $t . ' that does not exist — ask Westy to try again with a real one.'];
        }
        $out[] = ['type' => $t, 'id' => $id, 'label' => $label];
    }
    return ['ok' => true, 'scopes' => $out, 'error' => null];
}

/**
 * Render the floating bubble + panel on every authed page (called from layout_footer). Emits NOTHING
 * unless a known internal role is logged in AND the assistant is configured — the bubble never teases a
 * Westy that cannot answer. The panel's only endpoint is api/assistant_chat.php (read-only advice).
 */
function westy_bubble_render(): void
{
    if (!function_exists('current_user') || !function_exists('csrf_token') || !function_exists('e')) return;
    // NOTE: there must be NO early return on function_exists('ai_enabled') here — ai.php is NOT loaded on
    // most pages, so that check is false everywhere but the Assistant page and the bubble would silently
    // never render (the 2026-07-29 ghost). The defensive load below must run BEFORE the AI gate.
    $u = current_user();
    if (!is_array($u)) return;
    $role = (string)($u['role'] ?? '');
    if (!in_array($role, ['admin', 'tech'], true)) return;   // internal roles only (future client roles excluded)
    // ai.php is NOT loaded on most pages (only the Assistant page pulls it in), so load it defensively
    // here — field-found 2026-07-29: without this, function_exists('ai_enabled') was false everywhere
    // but the Assistant page and the bubble silently never rendered. Load-only is side-effect free.
    if (!function_exists('ai_enabled')) {
        $__mpAi = __DIR__ . '/ai.php';
        if (is_file($__mpAi)) require_once $__mpAi;
        unset($__mpAi);
    }
    if (!function_exists('ai_enabled') || !ai_enabled()) return;
    $ver = defined('MP_ASSET_VER') ? MP_ASSET_VER : '1';
    ?>
<?php /* data-uid keys the per-tab transcript store so a second sign-in on the same tab can never
         inherit the previous operator's conversation. Not a secret and not an authorization input —
         every endpoint still authorizes from the session, never from this attribute. */ ?>
<div id="westy-root" data-csrf="<?= e(csrf_token()) ?>" data-uid="<?= e((string)(int)($u['id'] ?? 0)) ?>">
  <button type="button" id="westy-bubble" aria-expanded="false" aria-controls="westy-panel"
          aria-label="Ask Westy — Milepost helper"
          title="Ask Westy — Milepost helper"><img src="assets/img/westy-avatar.png?v=<?= e($ver) ?>" alt="Westy" width="56" height="56"></button>
  <section id="westy-panel" hidden aria-label="Chat with Westy">
    <header class="westy-head">
      <img class="westy-head-avatar" src="assets/img/westy-avatar.png?v=<?= e($ver) ?>" alt="" width="28" height="28">
      <b>Westy</b><span class="westy-sub">Milepost help &amp; troubleshooting</span>
      <button type="button" id="westy-close" aria-label="Close chat">&times;</button>
    </header>
    <div class="westy-log" id="westy-log" aria-live="polite"></div>
    <form id="westy-form" autocomplete="off">
      <textarea id="westy-input" rows="1" maxlength="2000" aria-label="Ask Westy" placeholder="Ask how to use Milepost…" required></textarea>
      <button class="btn-sm btn-primary" id="westy-send" type="submit">Send</button>
    </form>
    <nav class="westy-card-actions" aria-label="Westy troubleshooting">
      <a class="btn-sm btn-ghost" href="westy_diag.php">Troubleshoot a computer</a>
      <a class="btn-sm btn-ghost" href="work_queue.php">Review alerts</a>
    </nav>
  </section>
</div>
<script src="assets/js/westy.js?v=<?= e($ver) ?>" defer></script>
<?php /* Shared suite layout: drag + resize, served live from the Westy package
         so a fix reaches every 8 West IT 365 app without a deploy here. It
         loads its own stylesheet, so this is one tag and not two.
         Deliberately NOT stamped with MP_ASSET_VER: the version lives in the
         path (/v1/), the package controls its own cache lifetime, and a query
         string here would only defeat that. Requires #westy-root,
         #westy-bubble, #westy-panel, .westy-head, and the panel positioned
         inside the root — all already true in this app. */ ?>
<script src="https://westy.8westit.com/v1/westy-layout.js" defer></script>
<?php
}
