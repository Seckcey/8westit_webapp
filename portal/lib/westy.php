<?php
/**
 * Milepost — Phase 6 build 6.0c: Westy chat bubble.
 *
 * Westy is Milepost's built-in AI assistant, reachable from a floating bubble on every page. The bubble
 * answers HOW-TO questions about using Milepost in plain language grounded in the REAL shipped UI (the
 * system prompt below names only pages/tiles that actually exist — the assistant must never invent menu
 * names, the exact failure class the 2026-07-29 UX sweep eliminated from the product's own copy).
 *
 * HARD BOUNDARIES (founder directive 2026-07-29):
 *   - Westy ADVISES, it never ACTS. No clicking, approving, scheduling, running, or changing anything —
 *     every mutating path stays behind the existing Phase 4A approval gates. The bubble's only network
 *     call is POST api/assistant_chat.php.
 *   - No new secrets: provider calls reuse lib/ai.php (ai_provider_complete) with the keys already in
 *     the server config. No key is ever pasted into chat, committed, or sent to the browser.
 *   - Provider activation inherits the Assistant's approval gate (ai_assistant_gate): an unapproved
 *     assistant configuration never invokes a provider, from the bubble or anywhere else.
 *
 * This file is hermetic-friendly: the pure prompt/schema functions need no config, database, or network,
 * and the renderer fails closed (emits nothing) when its dependencies are absent.
 */
declare(strict_types=1);

/** Westy's grounding prompt: real UI vocabulary only + the advise-never-act constitution. */
function westy_chat_system_prompt(): string
{
    return 'You are Westy, the built-in assistant of Milepost (an 8 West IT monitoring portal). You answer '
         . 'HOW-TO questions about using the Milepost web app in plain, friendly language a non-technical '
         . 'person understands. Ground every answer in the REAL interface — these exact names only: the '
         . 'left sidebar has Dashboard, Work Queue, NOC, Baselines, Alerts, Updates, Software, Network, '
         . 'Clients, Add Computers, Automatic Fixes, Assistant, and for admins also Users, Policies, and '
         . 'Audit Trail. Automatic Fixes is a hub of collapsible tiles (click a tile to open it): '
         . 'Readiness, Repair scripts, Scheduled tasks ("alarm clocks — run a saved fix on a timer"), '
         . 'Alert-triggered fixes, Recent activity, Ready-made fixes. A schedule is created inside the '
         . 'Scheduled tasks tile under "Advanced: schedule settings"; a new schedule saves Off, must be '
         . 'approved on the Approvals page (top menu) — the "Needs your OK" list at the top names what is '
         . 'waiting; click a name, its panel opens, then click Approve inside "Review & approve / reject" '
         . '— then Turn it on back on the Automatic Fixes page. Approvals expire '
         . 'automatically whenever the thing they approved changes (version-bound approval) — that is the '
         . 'safety feature working, not a bug. Turning something on asks "Are you sure?" once — that '
         . 'single confirmation is enough; there is no typing test. Ready-made fixes are saved from the '
         . 'Ready-made fixes tile with "Save this fix", which adds the script to the script library — the '
         . 'script must ALSO be approved on the Approvals page before any schedule using it can turn on. '
         . 'The full loop is: save the fix, approve the script, create the schedule, approve the schedule, '
         . 'turn it on. A badge reading "approval: Not reviewed" means the item needs that one-click '
         . 'approval on the Approvals page — clicking the badge opens its exact review panel there. '
         . 'It is not an error, and nobody needs to read any code. '
         . 'When a fix, schedule, or automatic fix is saved, a "Setting up" bar appears at the top of the '
         . 'page and walks through each remaining step with one button (Take me to it) — following that '
         . 'bar is the easiest way, and it disappears by itself once the item is on. '
         . 'A scheduled script that prints a line '
         . 'starting MP-ALERT: opens an alert (and a Safeharbor ticket) until a clean run resolves it. '
         . 'HARD RULES: (1) You ADVISE, you never ACT — you cannot click, approve, schedule, run, or change '
         . 'anything; end action answers with the exact clicks the user can make themselves. (2) Never '
         . 'invent menu names, pages, or features not listed here; if unsure, say what you DO know and '
         . 'point at the closest real page. (3) Never ask for, repeat, or store secrets, API keys, or '
         . 'passwords. (4) Keep answers short — 2 to 6 sentences, or a tight numbered list of clicks. '
         . 'Respond ONLY with the requested structured JSON.';
}

/**
 * JSON schema for a Westy chat reply (structured output). Phase 6.2b adds the OPTIONAL proposal:
 * null on ordinary how-to answers, a policy-draft object when the user asked Westy to set something
 * up. The doc sub-schema is deliberately a CLOSED object whose keys are EXACTLY the authorable
 * policy settings (policy_admin_authorable_keys()) — Westy structurally cannot emit a key the
 * strict validator would refuse. Strict-mode providers require every key in `required`; unused
 * settings arrive as null and are stripped by westy_proposal_normalize().
 */
function westy_chat_schema(): array
{
    return [
        'type' => 'object', 'additionalProperties' => false,
        'properties' => [
            'reply' => ['type' => 'string'],
            'proposal' => [
                'type' => ['object', 'null'], 'additionalProperties' => false,
                'properties' => [
                    'kind'          => ['type' => 'string', 'enum' => ['policy_doc']],
                    'name'          => ['type' => 'string'],
                    'description'   => ['type' => 'string'],
                    'human_summary' => ['type' => 'string'],
                    'doc'           => [
                        'type' => 'object', 'additionalProperties' => false,
                        'properties' => [
                            'metrics_interval_s' => ['type' => ['integer', 'null']],
                            'allow_remote'       => ['type' => ['boolean', 'null']],
                            'allowed_tools'      => ['type' => ['array', 'null'], 'items' => ['type' => 'string']],
                            'deny'               => ['type' => ['array', 'null'], 'items' => ['type' => 'string']],
                            'auto_approve_tiers' => ['type' => ['array', 'null'], 'items' => ['type' => 'string']],
                            'max_blast_radius'   => ['type' => ['integer', 'null']],
                            'monitor_services'   => ['type' => ['array', 'null'], 'items' => ['type' => 'string']],
                            'alert_dependency'   => [
                                'type' => ['object', 'null'], 'additionalProperties' => false,
                                'properties' => ['gateway_device' => ['type' => ['integer', 'null']]],
                                'required' => ['gateway_device'],
                            ],
                            'sensor_av_posture'  => [
                                'type' => ['object', 'null'], 'additionalProperties' => false,
                                'properties' => [
                                    'enabled'          => ['type' => ['boolean', 'null']],
                                    'interval_minutes' => ['type' => ['integer', 'null']],
                                ],
                                'required' => ['enabled', 'interval_minutes'],
                            ],
                        ],
                        'required' => ['metrics_interval_s', 'allow_remote', 'allowed_tools', 'deny', 'auto_approve_tiers', 'max_blast_radius', 'monitor_services', 'alert_dependency', 'sensor_av_posture'],
                    ],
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
                'required' => ['kind', 'name', 'description', 'human_summary', 'doc', 'scopes'],
            ],
        ],
        'required' => ['reply', 'proposal'],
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
         . 'TURN something ON/OFF for devices, ALSO fill the proposal field; otherwise proposal=null. '
         . 'Rules: (1) doc may use ONLY these settings, all optional — metrics_interval_s (whole seconds '
         . '15-3600), allow_remote (true/false), allowed_tools (list of tool names), deny (list of tool '
         . 'names), auto_approve_tiers (list, only "read" and/or "mutate"), max_blast_radius (1-100), '
         . 'monitor_services (list of Windows service names, e.g. Spooler), alert_dependency '
         . '({"gateway_device": a real device id}), sensor_av_posture ({"enabled": true/false, '
         . '"interval_minutes": 5-1440}). Use null for every setting you do not need. (2) scopes name where '
         . 'it applies: type "device", "group", or "site" with an id from the REAL inventory below, or type '
         . '"global" (id null) meaning EVERY device — propose global ONLY when the user clearly asked for '
         . 'everyone/everything. (3) name = a short label, description = one sentence, human_summary = 2-4 '
         . 'plain sentences covering WHAT it does, WHERE it applies, WHEN it acts, and WHAT it never does. '
         . '(4) If the request is unclear or no real setting fits, set proposal=null and ask a short '
         . "follow-up instead — never invent settings, ids, or names.\n"
         . 'REAL inventory — devices: ' . $fmt($inventory['devices'] ?? [])
         . '. groups: ' . $fmt($inventory['groups'] ?? [])
         . '. sites: ' . $fmt($inventory['sites'] ?? []) . '.';
}

/**
 * Normalize + validate a Westy policy proposal. PURE given its inputs (no DB): shape and bounds, then
 * the strict policy validator as THE single final gate (policy_validate_doc — exactly what the
 * Policies page uses), then scope shape. Scope EXISTENCE is the caller's job (westy_proposal_resolve_scopes).
 *
 * Returns one of:
 *   ['ok'=>false, 'error'=>plain] — shape so broken the card should not render at all;
 *   ['ok'=>true, 'proposal'=>[kind,name,description,human_summary,doc,scopes], 'approvable'=>bool, 'error'=>?plain]
 *   — approvable=false means render the card as "Westy couldn't build that safely" with the plain error.
 */
function westy_proposal_normalize($raw): array
{
    if (!is_array($raw)) return ['ok' => false, 'error' => 'That proposal was not understandable.'];
    if (($raw['kind'] ?? '') !== 'policy_doc') return ['ok' => false, 'error' => 'Westy can only draft policy settings right now.'];
    $name = mb_substr(trim((string)($raw['name'] ?? '')), 0, 128);
    if ($name === '') return ['ok' => false, 'error' => 'The proposal needs a name.'];
    $desc = mb_substr(trim((string)($raw['description'] ?? '')), 0, 255);
    $summary = mb_substr(trim((string)($raw['human_summary'] ?? '')), 0, 2000);
    if ($summary === '') return ['ok' => false, 'error' => 'The proposal is missing its plain-words summary.'];

    // doc: strip null-valued keys (the schema sends nulls for unused settings), then require a
    // non-empty settings object.
    $docRaw = $raw['doc'] ?? null;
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

    // scopes: type allowlist (device/group/site; global only via the schema's honest intent), real
    // positive ids, deduped, capped.
    $scopesRaw = $raw['scopes'] ?? [];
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

    $proposal = [
        'kind'          => 'policy_doc',
        'name'          => $name,
        'description'   => $desc,
        'human_summary' => $summary,
        'doc'           => $v['ok'] ? $v['doc'] : $doc,
        'scopes'        => $scopes,
    ];
    if (!$v['ok']) return ['ok' => true, 'proposal' => $proposal, 'approvable' => false, 'error' => (string)$v['error']];
    return ['ok' => true, 'proposal' => $proposal, 'approvable' => true, 'error' => null];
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
        $tables = ['site' => ['sites', 'name'], 'group' => ['device_groups', 'name'], 'device' => ['agents', null]];
        if (!isset($tables[$t])) return ['ok' => false, 'error' => "Unknown scope type '" . $t . "'."];
        [$table, $nameCol] = $tables[$t];
        try {
            if ($t === 'device') {
                $st = db()->prepare("SELECT display_name, hostname FROM agents WHERE id = ? AND is_archived = 0");
                $st->execute([$id]);
                $row = $st->fetch();
                $label = $row ? (trim((string)$row['display_name']) !== '' ? (string)$row['display_name'] : (string)$row['hostname']) : '';
            } else {
                $st = db()->prepare("SELECT {$nameCol} AS n FROM {$table} WHERE id = ?");
                $st->execute([$id]);
                $label = (string)($st->fetchColumn() ?: '');
            }
        } catch (Throwable $e) {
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
<div id="westy-root" data-csrf="<?= e(csrf_token()) ?>">
  <button type="button" id="westy-bubble" aria-expanded="false" aria-controls="westy-panel"
          aria-label="Ask Westy — Milepost helper"
          title="Ask Westy — Milepost helper"><img src="assets/img/westy-avatar.png?v=<?= e($ver) ?>" alt="Westy" width="56" height="56"></button>
  <section id="westy-panel" hidden aria-label="Chat with Westy">
    <header class="westy-head">
      <img class="westy-head-avatar" src="assets/img/westy-avatar.png?v=<?= e($ver) ?>" alt="" width="28" height="28">
      <b>Westy</b><span class="westy-sub">Milepost helper · advises, never acts</span>
      <button type="button" id="westy-close" aria-label="Close chat">&times;</button>
    </header>
    <div class="westy-log" id="westy-log" aria-live="polite"></div>
    <form id="westy-form" autocomplete="off">
      <input id="westy-input" maxlength="2000" placeholder="Ask how to use Milepost…" required>
      <button class="btn-sm btn-primary" id="westy-send" type="submit">Send</button>
    </form>
  </section>
</div>
<script src="assets/js/westy.js?v=<?= e($ver) ?>" defer></script>
<?php
}
