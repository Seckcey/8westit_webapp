<?php
/**
 * JSON: Westy chat (session-authed, CSRF-checked). POST only.
 *   message  — the user's question (<= 2000 chars)
 *   history  — optional JSON array of recent {q,a} pairs (<= 6, each side <= 500 chars) for context
 *
 * A normal response may suggest a settings action. A separate current-message-only confirmation,
 * followed by tenant-bound server checks, is required before an administrator's request can be saved.
 *
 * One derived write: on a network question (administrator, Network map capability on), reading the
 * client's map through network_map_for_page() can build a map that does not exist yet or refresh one
 * older than 30 minutes (after the response, or by the cron). That writes only Milepost's own derived
 * map tables (network_maps, network_map_nodes), never an edit, a device, a job or an alert, and needs
 * no AI provider. A map fix Westy suggests is only a proposal; an administrator applies it through
 * network_map_edit.php.
 *
 * Access + cost discipline mirrors assistant_action.php: internal roles only; ai_enabled required;
 * the Assistant's version-bound approval gate runs BEFORE validation/rate-limit so an unapproved
 * assistant configuration never invokes a provider; chat exchanges count toward the same per-user
 * sliding-window budget as generate/analyze. The usage audit counts attached guides and records the
 * lengths of the message and reply without storing their text.
 */
declare(strict_types=1);
require_once __DIR__ . '/../../lib/auth.php';    // current_user()/csrf_check() live here (api/ is TWO levels below portal/)
require_once __DIR__ . '/../../lib/ai.php';
require_once __DIR__ . '/../../lib/westy.php';
require_once __DIR__ . '/../../lib/help_westy.php';
require_once __DIR__ . '/../../lib/help_gap_questions.php';
require_once __DIR__ . '/../../lib/tenancy.php';   // Phase 7 / T-1: the scoping seam
require_once __DIR__ . '/../../lib/westy_failure.php';
enforce_https();

$user = current_user();
if (!$user) json_err('Unauthorized', 401);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') json_err('POST required', 405);
csrf_check();

$uid  = (int)$user['id'];
$role = (string)($user['role'] ?? '');

// Internal-only: deny anything that isn't a known internal role (future client/customer roles get 403).
if (!in_array($role, ['admin', 'tech'], true)) json_err('Your account cannot use Westy.', 403);
if (!ai_enabled()) json_err('Westy is not set up on this Milepost installation.', 503);

// The approval gate runs BEFORE validation/rate-limit/audit: an unapproved assistant must never invoke
// the provider, consume budget, or write an assistant_chat audit row.
$gate = ai_assistant_gate((string)(ai_assistant_approval_state()['state'] ?? ''));
if (empty($gate['ok'])) json_err((string)$gate['error'], 403);

$typedMessage = (string)($_POST['message'] ?? '');
$msg = trim($typedMessage);
if ($msg === '') json_err('Say something first.', 400);
if (mb_strlen($msg) > 2000) json_err('Keep it under 2000 characters.', 400);

// Optional short-term memory: the last few exchanges, sent by the client each time (session-only —
// nothing is stored server-side). Hard-bounded so history can never become a payload.
$hist = [];
$rawH = (string)($_POST['history'] ?? '');
if ($rawH !== '') {
    $dec = json_decode($rawH, true);
    if (is_array($dec)) {
        foreach (array_slice($dec, -6) as $h) {
            if (!is_array($h)) continue;
            $q = mb_substr(trim((string)($h['q'] ?? '')), 0, 500);
            $a = mb_substr(trim((string)($h['a'] ?? '')), 0, 500);
            if ($q !== '' && $a !== '') $hist[] = ['q' => $q, 'a' => $a];
        }
    }
}

// Rate limit: chat exchanges share the generate/analyze per-user budget (audit_log sliding window).
// Phase 6.3 §7: diagnostics turns ('assistant_diag') count toward the same budget too.
$chatRateAvailable = static function () use ($uid): bool {
    $c      = ai_config();
    $limit  = (int)($c['rate_limit'] ?? 20);
    $window = max(1, (int)($c['rate_window_min'] ?? 60));
    if ($limit <= 0) return true;
    $cutoff = gmdate('Y-m-d H:i:s', time() - $window * 60);
    $st = db()->prepare(
            "SELECT COUNT(*) FROM audit_log
              WHERE user_id = ? AND action IN ('ai_generate','ai_analyze','assistant_chat','assistant_diag') AND created_at >= ?"
    );
    $st->execute([$uid, $cutoff]);
    return (int)$st->fetchColumn() < $limit;
};
if (!$chatRateAvailable()) {
    json_err('Westy needs a breather — the assistant rate limit is reached. Try again a little later.', 429);
}

// Fold the bounded history into the single user turn (the provider call is stateless).
$userTurn = $msg;
if ($hist) {
    $lines = [];
    foreach ($hist as $h) { $lines[] = 'User: ' . $h['q'] . "\nWesty: " . $h['a']; }
    $userTurn = "Earlier in this chat:\n" . implode("\n", $lines) . "\n\nCurrent question: " . $msg;
}

// Phase 6.2b: seed the drafting grounding with the REAL scope inventory (read-only, capped) so a
// proposal can only name real devices/groups/sites. Failure degrades to an empty inventory — Westy
// then answers without proposing rather than proposing against invented targets.
// Phase 6.2c: the REAL script library joins the inventory so schedules can only name real scripts.
$inv = ['sites' => [], 'groups' => [], 'devices' => [], 'scripts' => []];
try {
    // T-7 (pre-flight finding #4): the model narrates whatever these reads return, so every one is
    // tenant-bounded — the assistant must never ground itself in another MSP's site/group/device
    // names. sites/device_groups reach their tenant through clients; agents carries its own column.
    $gtid = tenant_require();
    $siteSt = tenant_prepare(db(), 'SELECT s.id, s.name FROM sites s JOIN clients c ON c.id = s.client_id AND c.tenant_id = ? ORDER BY s.name LIMIT 150');
    $siteSt->execute([$gtid]);
    $inv['sites'] = $siteSt->fetchAll();
    $grpSt = tenant_prepare(db(), 'SELECT g.id, g.name FROM device_groups g JOIN clients c ON c.id = g.client_id AND c.tenant_id = ? ORDER BY g.name LIMIT 150');
    $grpSt->execute([$gtid]);
    $inv['groups'] = $grpSt->fetchAll();
    $devSt = db()->prepare("SELECT id, COALESCE(NULLIF(display_name, ''), hostname) AS name FROM agents WHERE is_archived = 0 AND tenant_id = ? ORDER BY name LIMIT 150");
    $devSt->execute([$gtid]);
    $inv['devices'] = $devSt->fetchAll();
    $inv['scripts'] = tenant_query(db(), 'SELECT id, name FROM scripts WHERE tenant_id IS NULL OR tenant_id = ? ORDER BY name LIMIT 150', [$gtid])->fetchAll();
} catch (TenantScopeMissing|TenantNotScoped $e) {
    throw $e;   // a refusal must never degrade to "ground the model in nothing" while answering 200
} catch (Throwable $e) { $inv = ['sites' => [], 'groups' => [], 'devices' => [], 'scripts' => []]; }

// Westy's read-only network tool (get_network_topology). It is bound to this session's tenant and to
// the client of the page the chat is open on (client_id, resolved through the tenant-scoped lookup),
// never to anything the message or the model names. It runs only for an administrator, only for a
// network question and only when the tenant has turned the Network map capability on (it is off by
// default). It reads the client's saved automatic map with administrators' edits applied, or the SNMP
// diagram model until the map tables are installed. Device-reported text reaches the model only inside
// the escaped untrusted_network_data block; the drawing is built by Milepost, never written by the model.
$networkTool = 'none';
$networkBlock = '';
$networkSystem = '';
$networkDiagram = null;
$tool = null;
$rawClientId = $_POST['client_id'] ?? '';
if ($rawClientId !== '' && $role !== 'admin') {
    // A technician's chat never touches client_id: no lookup and no 404, so the answer is identical
    // whether that client exists or not, and nothing about it reaches the model.
    require_once __DIR__ . '/../../lib/westy_network_tool.php';
    if (westy_network_question($msg)) {
        $networkTool = 'admin_only';
        $networkSystem = ' The network map is for workspace administrators only, and this user is a technician, so you '
            . 'cannot see any client\'s network devices or links. If asked about them, say that a technician can\'t view '
            . 'the network map and an administrator can.';
    }
} elseif ($rawClientId !== '') {
    require_once __DIR__ . '/../../lib/westy_network_tool.php';
    $boundClientId = is_string($rawClientId) && preg_match('/^[1-9][0-9]{0,9}$/D', $rawClientId) === 1 ? (int)$rawClientId : 0;
    if ($boundClientId === 0 || client_dashboard_find_client(db(), $boundClientId) === null) {
        json_err('That client is not available.', 404);
    }
    if (westy_network_question($msg)) {
        try {
            $tool = westy_tool_get_network_topology(db(), tenant_require(), $boundClientId, $role);
        } catch (TenantScopeMissing|TenantNotScoped $e) {
            throw $e;
        } catch (Throwable $e) {
            $tool = ['ok' => false, 'reason' => 'unavailable'];
        }
        $networkTool = !empty($tool['ok']) ? 'ran' : (string)($tool['reason'] ?? 'unavailable');
        if (!empty($tool['ok'])) {
            // Before the map tables exist the tool reads the SNMP diagram model, which has its own fixed rules.
            $networkFallback = !westy_network_is_map($tool);
            $networkBlock = westy_network_prompt_block($tool);
            $networkSystem = $networkFallback ? westy_network_snmp_system_rules() : westy_network_system_rules();
            $networkDiagram = westy_network_diagram_payload($tool);
        } elseif ($networkTool === 'restricted') {
            $networkSystem = ' The network map is turned off in this workspace\'s Westy settings (Network map, off by '
                . 'default), so you cannot see this client\'s network devices or links. If asked about them, say the network '
                . 'map is turned off in Westy settings and an administrator can turn it on there.';
        } elseif ($networkTool === 'unavailable') {
            $networkSystem = ' This client\'s network map could not be read right now, so you cannot see its network devices '
                . 'or links. If asked about them, say plainly that the network map is not available right now and suggest '
                . 'opening the client\'s network page.';
        }
    }
}

$sys = westy_chat_system_prompt() . westy_drafts_grounding($inv);
// Both are empty unless the network tool ran (or was restricted): fixed rules go to the system prompt,
// device data only to the user turn.
$sys .= $networkSystem ?? '';
$userTurn .= $networkBlock ?? '';
$matches = mp_help_westy_matches($user, $msg, null, $helpAvailable);
if ($matches) {
    $sys .= mp_help_westy_rules();
    $userTurn .= "\n\n".mp_help_westy_block($matches);
}
$selection = ai_resolve_selection([]);
$provider = (string)$selection['provider'];
$model = (string)$selection['model'];
$reportProviderFailure = (string)(ai_config()['provider'] ?? '') !== 'stub';
$providerCallWasEligible = $reportProviderFailure && ai_provider_ready($provider);
$r = ai_provider_complete($sys, $userTurn, westy_chat_schema(), $selection);
if (empty($r['ok'])) {
    // Record WHY, server-side only. ai_provider_complete() always returns a real sentence here — a
    // missing key, the provider's own error text, a truncation, an unreadable response. This line used
    // to audit a fixed 'provider call failed' and DISCARD that sentence, and on 2026-08-07 that cost a
    // full diagnostic session on the production host: every chat was failing on "The compiled grammar
    // is too large", and nothing anywhere recorded it. The reason is provider-authored, so it is
    // length-capped, and it never contains the API key (ai.php builds these strings from status codes
    // and the provider's message field, never from config).
    $why = trim((string)($r['error'] ?? ''));
    // Some providers echo the input in their failure message. Keep it out of the usage audit.
    if (mb_strlen($msg, 'UTF-8') >= 8) {
        $prefix = mb_substr($msg, 0, 60, 'UTF-8');
        $echoes = [];
        foreach (array_unique([$msg, $prefix]) as $part) {
            $echoes[] = $part;
            $echoes[] = substr(json_encode($part, JSON_INVALID_UTF8_SUBSTITUTE), 1, -1);
        }
        $why = str_ireplace(array_unique($echoes), '[question omitted]', $why);
    }
    $safeWhy = mp_westy_failure_scrub_detail($why === '' ? 'Provider call failed.' : $why);
    $reportState = 'not_applicable';
    if ($providerCallWasEligible && empty($r['refusal'])) {
        try {
            mp_westy_failure_record(
                db(), $gtid, mp_westy_failure_uuidv4(), $provider, $model,
                'provider_call_failed'
            );
            $reportState = 'queued';
        } catch (Throwable $e) {
            // Failure reporting must never change the existing browser failure contract. The bounded
            // audit flag tells an operator the durable reporter itself needs attention.
            $reportState = 'not_recorded';
        }
    }
    audit($uid, null, 'assistant_chat', 'error: ' . mb_substr($safeWhy, 0, 300)
        . ' safeharbor_report=' . $reportState);
    // The BROWSER still gets the same generic sentence — provider detail is for the operator log only.
    json_err('Westy is unavailable right now — try again in a minute.', 502);
}
$reply = trim((string)($r['data']['reply'] ?? ''));
if ($reply === '') {
    $reportState = 'not_recorded';
    if ($reportProviderFailure) {
        try {
            mp_westy_failure_record(
                db(), $gtid, mp_westy_failure_uuidv4(), $provider, $model,
                'empty_response'
            );
            $reportState = 'queued';
        } catch (Throwable $e) { }
    }
    audit($uid, null, 'assistant_chat', 'error: empty reply safeharbor_report=' . $reportState);
    json_err('Westy came back speechless — try rephrasing the question.', 502);
}
$healthState = 'not_recorded';
try {
    if ($reportProviderFailure) {
        mp_westy_failure_record_success(db(), $gtid, $provider, $model);
        $healthState = 'recorded';
    }
} catch (Throwable $e) { }

// Phase 6.2b: an optional policy-draft proposal rides the reply. It is validated HERE, server-side,
// before it is ever shown as approvable — the strict policy validator is the single final gate, and
// scope existence is re-checked against the DB. The browser receives only the normalized result.
// Phase 6.2c: kind="schedule" proposals take the same ride — the schedule shape rules mirror
// schedule_save()'s own input rules, and script existence is re-checked against the library.
$proposalOut = null;
$rawProp = $r['data']['proposal'] ?? null;
$proposalNote = '';
$rawKind = is_array($rawProp) ? ($rawProp['kind'] ?? null) : null;
if ($networkTool === 'ran') {
    // A turn that carried device-reported network data never produces a policy, schedule, automation or
    // alert-rule draft: text a network device supplied must not be able to steer Westy into a card an
    // administrator could apply. The one proposal such a turn may carry is a network map link fix, and it
    // is checked against the saved map read on this turn. Anything else is dropped unseen; the audit says so.
    if ($rawProp !== null) {
        $mapFix = $rawKind === 'network_map_link' ? westy_network_map_proposal($rawProp, $tool) : null;
        if (!empty($mapFix['ok'])) {
            $proposalOut = $mapFix['proposal'] + ['can_apply' => ($role === 'admin')];
        } else {
            $proposalNote = $mapFix === null ? ' proposal_dropped=network_turn' : ' proposal_refused=network_map_link';
        }
    }
    $rawProp = null;
} elseif ($rawKind === 'network_map_link') {
    // A map fix only ever rides the turn that read the map it names.
    $proposalNote = ' proposal_dropped=not_network_turn';
    $rawProp = null;
}
if (is_array($rawProp)) {
    if (!function_exists('policy_validate_doc')) require_once __DIR__ . '/../../lib/policy_admin.php';
    $norm = westy_proposal_normalize($rawProp);
    if (!empty($norm['ok'])) {
        $p    = $norm['proposal'];
        $res  = westy_proposal_resolve_scopes($p['scopes']);
        $safe = !empty($norm['approvable']);
        $err  = $safe ? null : (string)$norm['error'];
        if ($safe && empty($res['ok'])) { $safe = false; $err = (string)$res['error']; }
        $proposalOut = [
            'kind'          => (string)$p['kind'],
            'name'          => $p['name'],
            'description'   => $p['description'],
            'human_summary' => $p['human_summary'],
            'scopes'        => !empty($res['ok']) ? $res['scopes'] : $p['scopes'],
            'approvable'    => $safe,
            'can_apply'     => ($role === 'admin'),   // authoring is admin-only (mirrors the owning pages)
            'error'         => $err,
        ];
        if ($p['kind'] === 'policy_doc') {
            $proposalOut['doc'] = $p['doc'];
        } elseif ($p['kind'] === 'schedule') {
            $script = westy_proposal_resolve_script((int)$p['schedule']['script_id']);
            if ($safe && empty($script['ok'])) {
                $proposalOut['approvable'] = false;
                $proposalOut['error']      = (string)$script['error'];
            }
            $proposalOut['schedule']     = $p['schedule'];
            $proposalOut['script_label'] = !empty($script['ok']) ? $script['label'] : null;
        } elseif ($p['kind'] === 'automation') {
            // Phase 6.2c r2: prerequisite honesty (spec §3.9) — the chain the fix needs BEFORE a human
            // can turn it on, narrated on the card. Never blocks saving (born OFF); never bypassed.
            if (!function_exists('automation_approval_state')) {
                $__ap = __DIR__ . '/../../lib/automation_approval.php';
                if (is_file($__ap)) require_once $__ap;
                unset($__ap);
            }
            if (!function_exists('automation_enabled')) {
                $__au = __DIR__ . '/../../lib/automation.php';
                if (is_file($__au)) require_once $__au;
                unset($__au);
            }
            $script = westy_proposal_resolve_script((int)$p['automation']['script_id']);
            if ($safe && empty($script['ok'])) {
                $proposalOut['approvable'] = false;
                $proposalOut['error']      = (string)$script['error'];
            }
            $pre = westy_proposal_fix_prereqs((int)$p['automation']['script_id']);
            $proposalOut['automation']   = $p['automation'];
            $proposalOut['script_label'] = !empty($script['ok']) ? $script['label'] : null;
            $proposalOut['ready']        = !empty($pre['ok']);
            $proposalOut['missing']      = $pre['missing'];
            if (isset($pre['approval_label'])) $proposalOut['approval_label'] = $pre['approval_label'];
        } elseif ($p['kind'] === 'alert_rule') {
            // Phase 6.2c r3: the normalized thresholds ride the card payload (already strict-checked
            // against the real metric vocabulary); there is nothing further to resolve — the shared
            // writer re-cleans server-side on apply, exactly as a hand-saved rule.
            $proposalOut['alert_rule'] = ['thresholds' => $p['thresholds']];
        }
    }
}

// Bounded usage audit: lengths, guide count and provider, tool and proposal metadata.
audit($uid, null, 'assistant_chat', 'msg_len=' . mb_strlen($msg) . ' reply_len=' . mb_strlen($reply)
    . ' help=' . count($matches)
    . ' provider_health=' . $healthState
    . ($proposalOut !== null ? ' proposal=' . (string)$proposalOut['kind'] . ' approvable=' . (!empty($proposalOut['approvable']) ? '1' : '0') : '')
    . ($networkTool !== 'none' ? ' tool=get_network_topology result=' . $networkTool : '')
    . $proposalNote);
$changed = false;
if (($r['data']['action'] ?? null) !== null) {
    $confirm = static function (string $system, string $typed, array $schema) use ($selection,$chatRateAvailable,$uid): array {
        // The ordinary call's usage audit is already durable and counts towards this same limit.
        if (!$chatRateAvailable()) return ['ok'=>false,'reason'=>'rate_limit'];
        try {
            return ai_provider_complete($system, $typed, $schema, $selection);
        } finally {
            audit($uid, null, 'assistant_chat', 'settings_confirmation msg_len=' . mb_strlen($typed));
        }
    };
    $setting = westy_admin_chat_action(db(), $user, $typedMessage, $r['data']['action'], $networkTool === 'ran', $confirm,
        ($_POST['settings_suggest_only'] ?? null) === '1');
    $reply = $setting['message'];
    $changed = $setting['changed'];
    if ($changed) $proposalOut = null;
}
if ($helpAvailable) mp_help_gap_record($user, $msg, $matches);
json_out(['ok' => true, 'reply' => $reply, 'proposal' => $proposalOut, 'diagram' => $networkDiagram,
    'settings_saved' => $changed, 'help_sources' => mp_help_westy_sources($matches)]);
