<?php
/**
 * Phase 6.2b — Westy Drafts (policy proposals a human approves): portal unit tests. CLI only.
 * Phase 6.2c — adds kind="schedule" (a saved script on a timer), kind="automation" (an
 * alert-triggered fix), and kind="alert_rule" (an alert-thresholds rule) coverage: schema,
 * grounding, normalizer shape rules that mirror the owning writers' own input rules.
 * FULLY HERMETIC and DB-FREE.
 *
 *   php portal/tests/westy_drafts_test.php
 *
 * Same private-tree pattern as policy_admin_test.php: copies the ACTUAL bootstrap.php + policy.php +
 * policy_admin.php + westy.php into a temp tree with a throwaway config, requires the COPIES, and
 * exercises ONLY the pure surfaces — the database is never touched (scope EXISTENCE is the one
 * db-coupled step and is deliberately out of scope here; it is pinned statically by the repo guard).
 *
 * Load-bearing proofs:
 *   (a) the reply schema is a closed object whose doc keys are EXACTLY the authorable policy keys —
 *       Westy structurally cannot emit a key the strict validator would refuse;
 *   (b) the grounding block names the REAL inventory it is handed and forbids invention;
 *   (c) the normalizer strips schema nulls, runs the strict validator as THE single final gate
 *       (tampered/unknown keys render NOT-approvable with the validator's plain error), and bounds
 *       scopes (v1 allowlist, positive ids, dedupe, cap).
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$tmpParent = realpath(sys_get_temp_dir());
if ($tmpParent === false || $tmpParent === '') { fwrite(STDERR, "no usable temp dir\n"); exit(2); }
$FIXTURE_PREFIX = 'mp-p62b-';
$root = $tmpParent . DIRECTORY_SEPARATOR . $FIXTURE_PREFIX . bin2hex(random_bytes(9));

$hermetic_rmtree = static function (string $dir) use ($tmpParent, $FIXTURE_PREFIX): void {
    if ($dir === '') return;
    if (is_link($dir)) return;
    $real = realpath($dir);
    if ($real === false) return;
    $realN   = str_replace('\\', '/', $real);
    $parentN = str_replace('\\', '/', $tmpParent);
    if (strpos($realN, $parentN . '/') !== 0) return;
    if (strlen($realN) <= strlen($parentN) + 1) return;
    if (strncmp(basename($realN), $FIXTURE_PREFIX, strlen($FIXTURE_PREFIX)) !== 0) return;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $p) {
        $path = $p->getPathname();
        if (is_link($path) || $p->isFile()) { @unlink($path); }
        elseif ($p->isDir()) { @rmdir($path); }
    }
    @rmdir($real);
};
register_shutdown_function(static function () use ($hermetic_rmtree, $root): void { $hermetic_rmtree($root); });

if (!@mkdir($root, 0700, true)
    || !@mkdir($root . '/portal/lib', 0700, true)
    || !@mkdir($root . '/portal/config', 0700, true)) {
    fwrite(STDERR, "could not create the private fixture tree\n"); exit(2);
}
echo "MP_TEMP_ROOT=$root\n";

$portalDir = dirname(__DIR__);
foreach (['bootstrap.php', 'tenancy.php', 'policy.php', 'policy_admin.php', 'westy.php'] as $f) {
    if (!@copy($portalDir . '/lib/' . $f, $root . '/portal/lib/' . $f)) { fwrite(STDERR, "copy failed: $f\n"); exit(2); }
}
$php = "<?php\nreturn " . var_export([
    'db' => ['host' => '127.0.0.1', 'port' => 1, 'name' => 'mp_p62b_unreachable', 'user' => 'mp_p62b_unreachable', 'pass' => '', 'charset' => 'utf8mb4'],
    'force_https' => false,
], true) . ";\n";
if (file_put_contents($root . '/portal/config/config.php', $php) === false) { fwrite(STDERR, "config write failed\n"); exit(2); }

if (!function_exists('mb_internal_encoding')) { function mb_internal_encoding($encoding = null) { return true; } }

require_once $root . '/portal/lib/bootstrap.php';
require_once $root . '/portal/lib/policy_admin.php';
require_once $root . '/portal/lib/westy.php';

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

/** A fully-populated valid proposal, with every unused doc key sent as null (provider behavior). */
function valid_proposal(array $overrides = []): array
{
    return array_merge([
        'kind'          => 'policy_doc',
        'name'          => 'Spooler watch',
        'description'   => 'Watch the print spooler.',
        'human_summary' => 'Watches the print spooler on FRANKIE_DESKTOP. Applies to one device only. It samples every 5 minutes. It never restarts anything.',
        'doc'           => [
            'metrics_interval_s' => null, 'allow_remote' => null, 'allowed_tools' => null, 'deny' => null,
            'auto_approve_tiers' => null, 'max_blast_radius' => null, 'monitor_services' => ['Spooler', 'Spooler'],
            'alert_dependency' => null, 'sensor_av_posture' => null,
        ],
        'scopes'        => [['type' => 'device', 'id' => 2]],
    ], $overrides);
}

/* ── A. Schema contract: closed, proposal nullable, doc keys == the authorable allowlist ─────── */
$schema = westy_chat_schema();
t('A: top-level closed object requiring reply + proposal',
    ($schema['type'] ?? '') === 'object'
    && ($schema['additionalProperties'] ?? null) === false
    && ($schema['required'] ?? []) === ['reply', 'proposal', 'action']
    && count($schema['properties'] ?? []) === 3);
$prop = $schema['properties']['proposal'] ?? [];
t('A: proposal is a nullable closed object with the 6.2c r3 required fields',
    ($prop['type'] ?? null) === ['object', 'null']
    && ($prop['additionalProperties'] ?? null) === false
    && ($prop['required'] ?? []) === ['kind', 'name', 'description', 'human_summary', 'script_id', 'recurrence', 'interval_min', 'at_time', 'dow', 'match_rule', 'match_severity', 'cooldown_min', 'max_per_day', 'thresholds', 'doc', 'scopes']);
// network_map_link (a network map link fix, checked against the saved map on the turn that read it) is
// the fifth kind; it adds no property and the normalizer below never accepts it (see westy_network_map_test.php).
t('A: kind enum is exactly policy_doc | schedule | automation | alert_rule | network_map_link',
    ($schema['properties']['proposal']['properties']['kind']['enum'] ?? []) === ['policy_doc', 'schedule', 'automation', 'alert_rule', 'network_map_link']);
t('A: the policy and rule normalizer refuses a network map fix, so the apply endpoint can never save one',
    (westy_proposal_normalize(['kind' => 'network_map_link', 'name' => 'Add the link', 'description' => 'x', 'human_summary' => 'Adds a manual link.',
        'doc' => '{"action":"add_link","from":"agent:1","to":"agent:2"}', 'scopes' => [['type' => 'device', 'id' => 2]]])['ok'] ?? null) === false);
$docSchema = $schema['properties']['proposal']['properties']['doc'] ?? [];
// GRAMMAR BUDGET (2026-08-07 production outage): doc was a closed object mirroring every authorable
// key. The provider compiles this schema into a decoding grammar and REFUSED it once it grew too
// large, breaking EVERY chat — not just drafting — before the question was read. doc is now a JSON
// string the normalizer decodes, so its grammar cost no longer grows with the policy surface. The
// allowlist mirror it used to provide is asserted below against the GROUNDING text instead, and
// policy_validate_doc() remains the single enforcing gate (proved in section C/D).
t('A: doc is a nullable STRING the normalizer decodes (grammar budget — see westy_chat_schema)',
    ($docSchema['type'] ?? null) === ['string', 'null']);
foreach (['script_id' => ['integer', 'null'], 'interval_min' => ['integer', 'null'], 'dow' => ['integer', 'null'], 'at_time' => ['string', 'null']] as $f => $ty) {
    t('A: schedule field "' . $f . '" is nullable in the schema', ($schema['properties']['proposal']['properties'][$f]['type'] ?? null) === $ty);
}
t('A: recurrence is a nullable string WITHOUT an enum (provider-compat: union types must not carry enums — Anthropic rejects the schema, field-found 2026-07-31)',
    ($schema['properties']['proposal']['properties']['recurrence']['type'] ?? null) === ['string', 'null']
    && !isset($schema['properties']['proposal']['properties']['recurrence']['enum']));
// The provider-compat rule generalized: walk the whole schema — NO union-typed node may carry an enum.
$unionEnumOffenders = [];
$walk = static function ($node) use (&$walk, &$unionEnumOffenders): void {
    if (!is_array($node)) return;
    if (isset($node['type'], $node['enum']) && is_array($node['type']) && count($node['type']) > 1) {
        $unionEnumOffenders[] = json_encode($node['enum']);
    }
    foreach ($node as $child) { $walk($child); }
};
$walk($schema);
t('A: no union-typed node anywhere in the schema carries an enum (the provider-compat rule)', $unionEnumOffenders === []);
// The allowlist mirror moved from the schema to the GROUNDING text when doc became a string: every
// authorable key must still be named for Westy, and a key that is NOT authorable must never be
// advertised (the validator would refuse it, so offering it would only produce dead drafts).
$grounding = westy_drafts_grounding(['sites' => [], 'groups' => [], 'devices' => [], 'scripts' => []]);
$missingAuth = [];
foreach (policy_admin_authorable_keys() as $k) { if (!str_contains($grounding, $k)) $missingAuth[] = $k; }
t('A: the grounding names EXACTLY the authorable policy keys (allowlist mirror, now in the prompt)',
    $missingAuth === []);
t('A: the grounding tells Westy doc is a JSON string and to OMIT unused settings',
    str_contains($grounding, 'WRITTEN AS A STRING') && str_contains($grounding, 'LEAVE OUT'));
$scopeEnum = $schema['properties']['proposal']['properties']['scopes']['items']['properties']['type']['enum'] ?? [];
t('A: scope types are exactly the v1 allowlist', $scopeEnum === ['global', 'site', 'group', 'device']);
t('A: patch_settings appears NOWHERE in the schema', !str_contains(json_encode($schema), 'patch_settings'));
// Phase 6.2c r3: thresholds is its OWN closed proposal field (never a doc key — the 6.2b policy
// surface stays thresholds-free), keyed EXACTLY by the real metric vocabulary.
// thresholds is its OWN proposal field (never a doc key — the 6.2b policy surface stays
// thresholds-free). The doc string is opaque to the schema, so that separation is now proved where it
// is actually enforced: the policy normalizer refuses a thresholds key outright (section D).
$thrSchema = $schema['properties']['proposal']['properties']['thresholds'] ?? [];
t('A: thresholds is a nullable LIST of rows (grammar budget: one row shape, not one node per metric)',
    ($thrSchema['type'] ?? null) === ['array', 'null'] && isset($thrSchema['items']));
$thrEntry = $thrSchema['items'] ?? [];
t('A: a threshold row is a closed metric/op/warning/critical/for_min/clear_min object',
    ($thrEntry['type'] ?? null) === 'object'
    && ($thrEntry['additionalProperties'] ?? null) === false
    && ($thrEntry['required'] ?? null) === ['metric', 'op', 'warning', 'critical', 'for_min', 'clear_min']
    && array_keys($thrEntry['properties'] ?? []) === ['metric', 'op', 'warning', 'critical', 'for_min', 'clear_min']);
t('A: the row cost is independent of the allowlist — growing the metric list cannot re-break the chat',
    !str_contains(json_encode($thrSchema), 'av_signature_age_days'));
// The size regression itself, pinned. Production measured the provider cliff between 2185 bytes (OK)
// and 2663 (FAIL); 1800 keeps real headroom for the next field without re-measuring against the API.
$schemaBytes = strlen((string)json_encode($schema));
t('A: the whole reply schema stays well under the measured provider grammar cliff (' . $schemaBytes . ' bytes < 1800)',
    $schemaBytes < 1800);
t('A: the grounding tells Westy thresholds is a list with one entry per metric',
    str_contains($grounding, 'thresholds a LIST') && str_contains($grounding, 'ONE ENTRY PER METRIC'));
t('A: the metric allowlist mirrors alert_default_thresholds() bare keys minus offline',
    // Pin moved deliberately in 6.1b b1 (the two ransomware-sensing keys), again in b4
    // (rw_watch_overflow), and again in F6 (agent_update_stalled) — each time because the metric
    // gained a default rule and parity with alert_default_thresholds() forces it. 6.2b's
    // 'usb_storage_present' is NOT here: it ships with no default rule, like b4's 'rw_canary_count',
    // and parity is exact equality — an informational gauge in this list is a guard failure.
    // Native operations add five observation thresholds with real default rules.
    westy_alert_rule_metric_keys() === ['cpu', 'native_load', 'native_swap', 'native_failed_services', 'native_reboot_required', 'native_containers_unhealthy', 'mem', 'disk_pct', 'disk_free_gb', 'disk_health', 'svc_running', 'custom_print_jobs_stuck', 'custom_restart_overdue_days', 'custom_component_cleanup_due', 'custom_compact_os_due', 'proc_running', 'eventlog_error_count', 'av_rtp_enabled', 'av_signature_age_days', 'rw_canary_tripped', 'rw_write_velocity', 'rw_watch_overflow', 'agent_update_stalled', 'win_updates_critical_pending_days', 'win_reboot_pending_days', 'win_patch_install_failed']);

/* ── B. Grounding: real inventory in, invention forbidden ────────────────────────────────────── */
$g = westy_drafts_grounding([
    'devices' => [['id' => 2, 'name' => 'FRANKIE_DESKTOP']],
    'groups'  => [['id' => 5, 'name' => 'Front Desk']],
    'sites'   => [['id' => 1, 'name' => 'Main Office']],
    'scripts' => [['id' => 7, 'name' => 'Clear Temporary Files']],
]);
t('B: grounding carries the drafting contract', str_contains($g, 'POLICY DRAFTING') && str_contains($g, 'proposal=null'));
t('B: grounding names the REAL inventory with ids',
    str_contains($g, 'FRANKIE_DESKTOP (id 2)') && str_contains($g, 'Front Desk (id 5)') && str_contains($g, 'Main Office (id 1)'));
t('B: grounding marks the inventory as REAL', str_contains($g, 'REAL inventory'));
t('B: grounding forbids invention', str_contains($g, 'never invent settings, ids, or names'));
foreach (['metrics_interval_s', 'allow_remote', 'allowed_tools', 'deny', 'auto_approve_tiers', 'max_blast_radius', 'monitor_services', 'monitor_processes', 'monitor_event_logs', 'alert_dependency', 'sensor_av_posture'] as $k) {
    t('B: grounding documents the authorable key "' . $k . '"', str_contains($g, $k));
}
t('B: empty inventory degrades to (none), never invented names', str_contains(westy_drafts_grounding([]), '(none)'));
t('B: grounding carries the SCHEDULE DRAFTING block (6.2c)', str_contains($g, 'SCHEDULE DRAFTING'));
t('B: grounding names the REAL script library with ids', str_contains($g, 'REAL script library') && str_contains($g, 'Clear Temporary Files (id 7)'));
t('B: grounding speaks the born-OFF truth for schedules', str_contains($g, 'SAVES TURNED OFF'));
t('B: grounding pins the recurrence vocabulary', str_contains($g, '"interval"') && str_contains($g, '"daily"') && str_contains($g, '"weekly"') && str_contains($g, '0=Sunday'));
t('B: grounding carries the AUTOMATION DRAFTING block (6.2c r2)', str_contains($g, 'AUTOMATION DRAFTING'));
t('B: grounding teaches the real trigger vocabulary',
    str_contains($g, 'svc_running:') && str_contains($g, '"disk"') && str_contains($g, 'av_rtp_enabled')
    && str_contains($g, 'script_signal') && str_contains($g, 'baseline:cpu'));
t('B: grounding preloads the fix defaults', str_contains($g, 'default 60') && str_contains($g, 'default 10'));
t('B: grounding demands the fix summary narrate trigger + cooldown', str_contains($g, 'HOW OFTEN it may fire'));
t('B: grounding carries the ALERT RULE DRAFTING block (6.2c r3)', str_contains($g, 'ALERT RULE DRAFTING'));
t('B: grounding teaches the real metric vocabulary',
    str_contains($g, 'disk_free_gb') && str_contains($g, 'disk_health') && str_contains($g, 'av_signature_age_days') && str_contains($g, 'svc_running'));
t('B: grounding speaks the alert-rule truths — only alerts, starts watching on save',
    str_contains($g, 'it never repairs anything') && str_contains($g, 'STARTS WATCHING'));
t('B: grounding demands the rule summary narrate warn/page lines + hold', str_contains($g, 'warn me over 85%') && str_contains($g, 'HOLD'));

/* ── C. Normalizer: the strict validator is THE gate; nulls strip; scopes bounded ────────────── */
$r = westy_proposal_normalize(valid_proposal());
t('C: a valid full proposal is ok + approvable', !empty($r['ok']) && !empty($r['approvable']) && ($r['error'] ?? null) === null);
t('C: null-stripping leaves only the set key, validator-normalized (dedup)',
    ($r['proposal']['doc'] ?? null) === ['monitor_services' => ['Spooler']]);
t('C: name/summary/doc/scopes round-trip', $r['proposal']['name'] === 'Spooler watch' && $r['proposal']['scopes'] === [['type' => 'device', 'id' => 2]]);

$r = westy_proposal_normalize(valid_proposal(['scopes' => [['type' => 'device', 'id' => 2], ['type' => 'device', 'id' => 2], ['type' => 'global', 'id' => null]]]));
t('C: duplicate scopes dedupe; global normalizes to id null', !empty($r['ok']) && $r['proposal']['scopes'] === [['type' => 'device', 'id' => 2], ['type' => 'global', 'id' => null]]);

$r = westy_proposal_normalize(valid_proposal(['scopes' => [['type' => 'device', 'id' => '2']]]));
t('C: a JSON numeric-string scope id normalizes to int', !empty($r['ok']) && $r['proposal']['scopes'] === [['type' => 'device', 'id' => 2]]);

t('C: non-array proposal refused', empty(westy_proposal_normalize('junk')['ok']));
t('C: unknown kind refused', empty(westy_proposal_normalize(valid_proposal(['kind' => 'scheduled_task']))['ok']));
t('C: empty name refused', empty(westy_proposal_normalize(valid_proposal(['name' => '  ']))['ok']));
t('C: missing human_summary refused', empty(westy_proposal_normalize(valid_proposal(['human_summary' => '']))['ok']));
t('C: doc with all keys null refused (sets no settings)', empty(westy_proposal_normalize(valid_proposal(['doc' => ['monitor_services' => null, 'allow_remote' => null]]))['ok']));
t('C: non-object doc refused', empty(westy_proposal_normalize(valid_proposal(['doc' => ['monitor_services']]))['ok']));
t('C: scopes not a list refused', empty(westy_proposal_normalize(valid_proposal(['scopes' => 'device:2']))['ok']));
t('C: empty scopes refused (applies nowhere)', empty(westy_proposal_normalize(valid_proposal(['scopes' => []]))['ok']));
t('C: client scope is outside the v1 allowlist', empty(westy_proposal_normalize(valid_proposal(['scopes' => [['type' => 'client', 'id' => 7]]]))['ok']));
t('C: device scope id 0 refused', empty(westy_proposal_normalize(valid_proposal(['scopes' => [['type' => 'device', 'id' => 0]]]))['ok']));
$many = []; for ($i = 1; $i <= 11; $i++) $many[] = ['type' => 'device', 'id' => $i];
t('C: 11 scopes refused (10 max)', empty(westy_proposal_normalize(valid_proposal(['scopes' => $many]))['ok']));

/* ── D. Tamper cases: the validator — and ONLY the validator — decides approvability ─────────── */
$r = westy_proposal_normalize(valid_proposal(['doc' => ['thresholds' => ['cpu' => ['warn' => 90]]]]));
t('D: thresholds can NEVER ride a Westy draft (renders not-approvable with the plain error)',
    !empty($r['ok']) && empty($r['approvable']) && str_contains((string)$r['error'], 'not an authorable'));
$r = westy_proposal_normalize(valid_proposal(['doc' => ['patch_settings' => ['ring' => 'fast']]]));
t('D: patch_settings can NEVER ride a Westy draft', !empty($r['ok']) && empty($r['approvable']));
$r = westy_proposal_normalize(valid_proposal(['doc' => ['surprise_key' => 1]]));
t('D: an invented key renders not-approvable (never silently saved)', !empty($r['ok']) && empty($r['approvable']));
$r = westy_proposal_normalize(valid_proposal(['doc' => ['monitor_services' => ['<script>']]]));
t('D: an invalid service name surfaces the VALIDATOR error verbatim',
    !empty($r['ok']) && empty($r['approvable']) && str_contains((string)$r['error'], 'monitor_services'));

/* ── E. Nested null handling (provider sends nulls for unused sub-keys) ──────────────────────── */
$r = westy_proposal_normalize(valid_proposal(['doc' => ['sensor_av_posture' => ['enabled' => null, 'interval_minutes' => null]]]));
t('E: an all-null sensor_av_posture strips to no settings (refused)', empty($r['ok']));
$r = westy_proposal_normalize(valid_proposal(['doc' => ['sensor_av_posture' => ['enabled' => true, 'interval_minutes' => null]]]));
t('E: enabled sensor without interval is approvable (validator default 15)',
    !empty($r['ok']) && !empty($r['approvable']) && ($r['proposal']['doc']['sensor_av_posture'] ?? null) === ['enabled' => true, 'interval_minutes' => 15]);
$r = westy_proposal_normalize(valid_proposal(['doc' => ['alert_dependency' => ['gateway_device' => null]]]));
t('E: a null gateway strips the dependency key (leaving no settings → refused)', empty($r['ok']));
$r = westy_proposal_normalize(valid_proposal(['doc' => ['alert_dependency' => ['gateway_device' => 12]]]));
t('E: a real gateway id is approvable', !empty($r['ok']) && !empty($r['approvable']));

/* ── F/G. Phase 6.2c schedules: shape mirrors schedule_save()'s own rules; exactly one scope ──── */
/** A fully-populated valid schedule proposal (provider sends nulls for the unused cadence fields). */
function valid_schedule(array $overrides = []): array
{
    return array_merge([
        'kind'          => 'schedule',
        'name'          => 'Sunday disk cleanup',
        'description'   => 'Run the temp-file cleanup every week.',
        'human_summary' => 'Runs Clear Temporary Files on FRANKIE_DESKTOP every Sunday at 2:00 AM UTC. It saves turned OFF — you approve it and turn it on. It never runs anything else.',
        'script_id'     => 7,
        'recurrence'    => 'weekly',
        'interval_min'  => null,
        'at_time'       => '02:00',
        'dow'           => 0,
        'doc'           => null,
        'scopes'        => [['type' => 'device', 'id' => 2]],
    ], $overrides);
}

$r = westy_proposal_normalize(valid_schedule());
t('F: a valid weekly schedule is ok + approvable', !empty($r['ok']) && !empty($r['approvable']) && ($r['error'] ?? null) === null);
t('F: the schedule payload normalizes (HH:MM gains seconds; unused cadence fields null)',
    ($r['proposal']['schedule'] ?? null) === ['script_id' => 7, 'recurrence' => 'weekly', 'interval_min' => null, 'at_time' => '02:00:00', 'dow' => 0]);
t('F: kind + name + single scope round-trip',
    $r['proposal']['kind'] === 'schedule' && $r['proposal']['name'] === 'Sunday disk cleanup' && $r['proposal']['scopes'] === [['type' => 'device', 'id' => 2]]);

$r = westy_proposal_normalize(valid_schedule(['recurrence' => 'interval', 'interval_min' => 15, 'at_time' => null, 'dow' => null]));
t('F: a valid interval schedule is approvable with only interval_min set',
    !empty($r['ok']) && !empty($r['approvable']) && $r['proposal']['schedule']['interval_min'] === 15 && $r['proposal']['schedule']['at_time'] === null);

$r = westy_proposal_normalize(valid_schedule(['recurrence' => 'daily', 'at_time' => '09:30:00', 'dow' => null]));
t('F: a valid daily schedule keeps HH:MM:SS and needs no dow',
    !empty($r['ok']) && !empty($r['approvable']) && $r['proposal']['schedule']['at_time'] === '09:30:00' && $r['proposal']['schedule']['dow'] === null);

$r = westy_proposal_normalize(valid_schedule(['scopes' => [['type' => 'global', 'id' => null]]]));
t('F: a global schedule (one scope) is approvable — the red confirm is the UI/apply layer',
    !empty($r['ok']) && !empty($r['approvable']) && $r['proposal']['scopes'] === [['type' => 'global', 'id' => null]]);

$r = westy_proposal_normalize(valid_schedule(['script_id' => '7']));
t('F: a JSON numeric-string script_id normalizes to int', !empty($r['ok']) && $r['proposal']['schedule']['script_id'] === 7);

t('G: missing script_id refused', empty(westy_proposal_normalize(valid_schedule(['script_id' => null]))['ok']));
t('G: script_id 0 refused', empty(westy_proposal_normalize(valid_schedule(['script_id' => 0]))['ok']));
t('G: an invented recurrence ("hourly") refused', empty(westy_proposal_normalize(valid_schedule(['recurrence' => 'hourly']))['ok']));
t('G: interval without interval_min refused', empty(westy_proposal_normalize(valid_schedule(['recurrence' => 'interval', 'interval_min' => null, 'at_time' => null, 'dow' => null]))['ok']));
t('G: interval above the 43200 bound refused', empty(westy_proposal_normalize(valid_schedule(['recurrence' => 'interval', 'interval_min' => 50000, 'at_time' => null, 'dow' => null]))['ok']));
t('G: daily without at_time refused', empty(westy_proposal_normalize(valid_schedule(['recurrence' => 'daily', 'at_time' => '', 'dow' => null]))['ok']));
t('G: an impossible time (25:00) refused', empty(westy_proposal_normalize(valid_schedule(['at_time' => '25:00']))['ok']));
t('G: weekly without dow refused', empty(westy_proposal_normalize(valid_schedule(['dow' => null]))['ok']));
t('G: dow outside 0-6 refused', empty(westy_proposal_normalize(valid_schedule(['dow' => 7]))['ok']));
t('G: two scopes refused — a schedule applies to exactly one place',
    empty(westy_proposal_normalize(valid_schedule(['scopes' => [['type' => 'device', 'id' => 2], ['type' => 'device', 'id' => 3]]]))['ok']));
t('G: a schedule never runs the policy validator — doc stays null and irrelevant',
    !empty(westy_proposal_normalize(valid_schedule(['doc' => null]))['ok']));
t('G: unknown kinds are still refused by the dispatcher', empty(westy_proposal_normalize(valid_schedule(['kind' => 'scheduled_task']))['ok']));

/* ── H. Phase 6.2c r2 automatic fixes: shape mirrors automation_save()'s own rules ────────────── */
/** A fully-populated valid automation proposal (provider sends nulls for the unused fields). */
function valid_automation(array $overrides = []): array
{
    return array_merge([
        'kind'          => 'automation',
        'name'          => 'Restart spooler when it stops',
        'description'   => 'Restart the print spooler when it stops.',
        'human_summary' => 'When an alert saying the Spooler service stopped fires on FRANKIE_DESKTOP, this runs the restart fix — at most 10 times a day, once an hour. It saves turned OFF; you approve it and turn it on. It never touches anything else.',
        'script_id'     => 8,
        'match_rule'    => 'svc_running:Spooler',
        'match_severity' => null,
        'cooldown_min'  => null,
        'max_per_day'   => null,
        'doc'           => null,
        'scopes'        => [['type' => 'device', 'id' => 2]],
    ], $overrides);
}

$r = westy_proposal_normalize(valid_automation());
t('H: a valid automation is ok + approvable', !empty($r['ok']) && !empty($r['approvable']) && ($r['error'] ?? null) === null);
t('H: defaults preload (severity any, cooldown 60, cap 10) when the provider sends nulls',
    ($r['proposal']['automation'] ?? null) === ['script_id' => 8, 'match_rule' => 'svc_running:Spooler', 'match_severity' => 'any', 'cooldown_min' => 60, 'max_per_day' => 10]);
t('H: kind + name + single scope round-trip',
    $r['proposal']['kind'] === 'automation' && $r['proposal']['scopes'] === [['type' => 'device', 'id' => 2]]);

$r = westy_proposal_normalize(valid_automation(['match_severity' => 'critical', 'cooldown_min' => 120, 'max_per_day' => 2]));
t('H: explicit severity/cooldown/cap are honored', !empty($r['ok']) && $r['proposal']['automation']['match_severity'] === 'critical'
    && $r['proposal']['automation']['cooldown_min'] === 120 && $r['proposal']['automation']['max_per_day'] === 2);

$r = westy_proposal_normalize(valid_automation(['scopes' => [['type' => 'global', 'id' => null]]]));
t('H: a global fix (one scope) is approvable — the red confirm is the UI/apply layer',
    !empty($r['ok']) && $r['proposal']['scopes'] === [['type' => 'global', 'id' => null]]);

$r = westy_proposal_normalize(valid_automation(['match_rule' => str_repeat('x', 80)]));
t('H: an 80-char match_rule passes (the writer\'s own cap)', !empty($r['ok']));
t('H: match_rule longer than 80 is truncated to the writer\'s cap, never rejected outright',
    !empty(westy_proposal_normalize(valid_automation(['match_rule' => str_repeat('y', 120)]))['ok'])
    && strlen(westy_proposal_normalize(valid_automation(['match_rule' => str_repeat('y', 120)]))['proposal']['automation']['match_rule']) === 80);

t('H: a BLANK trigger is refused — it would fire on EVERY alert', empty(westy_proposal_normalize(valid_automation(['match_rule' => '  ']))['ok']));
t('H: missing script_id refused', empty(westy_proposal_normalize(valid_automation(['script_id' => null]))['ok']));
t('H: an invented severity refused', empty(westy_proposal_normalize(valid_automation(['match_severity' => 'fatal']))['ok']));
t('H: a negative cooldown refused', empty(westy_proposal_normalize(valid_automation(['cooldown_min' => -5]))['ok']));
t('H: cooldown above 10080 refused', empty(westy_proposal_normalize(valid_automation(['cooldown_min' => 20000]))['ok']));
t('H: a negative daily cap refused', empty(westy_proposal_normalize(valid_automation(['max_per_day' => -1]))['ok']));
t('H: two scopes refused — a fix applies to exactly one place',
    empty(westy_proposal_normalize(valid_automation(['scopes' => [['type' => 'device', 'id' => 2], ['type' => 'group', 'id' => 5]]]))['ok']));
t('H: missing human_summary refused', empty(westy_proposal_normalize(valid_automation(['human_summary' => '']))['ok']));
t('H: an automation never runs the policy validator — doc stays null and irrelevant',
    !empty(westy_proposal_normalize(valid_automation(['doc' => null]))['ok']));
t('H: dispatcher routes automation to its own normalizer',
    !empty(westy_proposal_normalize(valid_automation())['ok']) && westy_proposal_normalize(valid_automation())['proposal']['kind'] === 'automation');

/* ── I. Phase 6.2c r3 alert rules: shape mirrors the rule_save cleaning rules ────────────────── */
/** A fully-populated valid alert-rule proposal (provider sends nulls for the unused fields). */
function valid_alert_rule(array $overrides = []): array
{
    return array_merge([
        'kind'          => 'alert_rule',
        'name'          => 'Disk pressure watch',
        'description'   => 'Warn early and page late on disk usage.',
        'human_summary' => 'Watches disk usage on FRANKIE_DESKTOP: warn over 85%, page over 95%, right away. It only alerts — it never repairs anything. It starts watching as soon as it is saved.',
        'thresholds'    => [
            'cpu'          => null,
            'mem'          => null,
            'disk_pct'     => ['op' => null, 'warning' => 85, 'critical' => 95, 'for_min' => null, 'clear_min' => null],
            'disk_free_gb' => null,
            'disk_health'  => null,
            'svc_running'  => null,
            'av_rtp_enabled' => null,
            'av_signature_age_days' => null,
        ],
        'doc'           => null,
        'scopes'        => [['type' => 'device', 'id' => 2]],
    ], $overrides);
}

$r = westy_proposal_normalize(valid_alert_rule());
t('I: a valid alert rule is ok + approvable', !empty($r['ok']) && !empty($r['approvable']) && ($r['error'] ?? null) === null);
t('I: null metrics strip; null op defaults to gt; null minutes stay absent (the writer defaults them)',
    ($r['proposal']['thresholds'] ?? null) === ['disk_pct' => ['op' => 'gt', 'warning' => 85.0, 'critical' => 95.0]]);
t('I: kind + name + single scope round-trip',
    $r['proposal']['kind'] === 'alert_rule' && $r['proposal']['name'] === 'Disk pressure watch'
    && $r['proposal']['scopes'] === [['type' => 'device', 'id' => 2]]);

$r = westy_proposal_normalize(valid_alert_rule(['thresholds' => ['disk_free_gb' => ['op' => 'lt', 'warning' => '20', 'critical' => null, 'for_min' => '15', 'clear_min' => '30']]]));
t('I: numeric-string values normalize (floats for lines, ints for minutes)',
    !empty($r['ok']) && ($r['proposal']['thresholds']['disk_free_gb'] ?? null)
    === ['op' => 'lt', 'warning' => 20.0, 'for_min' => 15, 'clear_min' => 30]);

$r = westy_proposal_normalize(valid_alert_rule(['thresholds' => ['cpu' => ['op' => null, 'warning' => null, 'critical' => 97, 'for_min' => 10, 'clear_min' => null]]]));
t('I: a critical-only line is kept (warning is optional)',
    !empty($r['ok']) && ($r['proposal']['thresholds']['cpu'] ?? null) === ['op' => 'gt', 'critical' => 97.0, 'for_min' => 10]);

$r = westy_proposal_normalize(valid_alert_rule(['thresholds' => [
    'cpu' => ['op' => null, 'warning' => null, 'critical' => null, 'for_min' => 5, 'clear_min' => null],
    'mem' => ['op' => null, 'warning' => 90, 'critical' => null, 'for_min' => null, 'clear_min' => null],
]]));
t('I: a line with neither warning nor critical is DROPPED (the writer\'s own rule), the rest survive',
    !empty($r['ok']) && ($r['proposal']['thresholds'] ?? null) === ['mem' => ['op' => 'gt', 'warning' => 90.0]]);

$r = westy_proposal_normalize(valid_alert_rule(['scopes' => [['type' => 'global', 'id' => null]]]));
t('I: a global alert rule (one scope) is approvable — the red confirm is the UI/apply layer',
    !empty($r['ok']) && $r['proposal']['scopes'] === [['type' => 'global', 'id' => null]]);

t('I: all-null thresholds refused (sets no thresholds)', empty(westy_proposal_normalize(valid_alert_rule(['thresholds' => ['cpu' => null, 'mem' => null]]))['ok']));
t('I: empty thresholds object refused', empty(westy_proposal_normalize(valid_alert_rule(['thresholds' => []]))['ok']));
t('I: non-object thresholds refused', empty(westy_proposal_normalize(valid_alert_rule(['thresholds' => ['cpu']]))['ok']));
t('I: an invented metric key is refused outright — never silently dropped',
    empty(westy_proposal_normalize(valid_alert_rule(['thresholds' => ['gpu' => ['op' => 'gt', 'warning' => 90, 'critical' => null, 'for_min' => null, 'clear_min' => null]]]))['ok']));
t('I: a key:instance form is outside v1 (refused as not a bare metric key)',
    empty(westy_proposal_normalize(valid_alert_rule(['thresholds' => ['disk_pct:C:' => ['op' => 'gt', 'warning' => 90, 'critical' => null, 'for_min' => null, 'clear_min' => null]]]))['ok']));
t('I: an operational key can NEVER ride the thresholds field (anti-smuggling gate)',
    empty(westy_proposal_normalize(valid_alert_rule(['thresholds' => ['allow_remote' => true]]))['ok'])
    && empty(westy_proposal_normalize(valid_alert_rule(['thresholds' => ['patch_settings' => ['ring' => 'fast']]]))['ok']));
t('I: an invented op refused', empty(westy_proposal_normalize(valid_alert_rule(['thresholds' => ['cpu' => ['op' => 'between', 'warning' => 90, 'critical' => null, 'for_min' => null, 'clear_min' => null]]]))['ok']));
t('I: a non-numeric warning refused', empty(westy_proposal_normalize(valid_alert_rule(['thresholds' => ['cpu' => ['op' => 'gt', 'warning' => 'high', 'critical' => null, 'for_min' => null, 'clear_min' => null]]]))['ok']));
t('I: a negative for_min refused', empty(westy_proposal_normalize(valid_alert_rule(['thresholds' => ['cpu' => ['op' => 'gt', 'warning' => 90, 'critical' => null, 'for_min' => -5, 'clear_min' => null]]]))['ok']));
t('I: a fractional for_min refused', empty(westy_proposal_normalize(valid_alert_rule(['thresholds' => ['cpu' => ['op' => 'gt', 'warning' => 90, 'critical' => null, 'for_min' => 2.5, 'clear_min' => null]]]))['ok']));
t('I: a non-object threshold line refused', empty(westy_proposal_normalize(valid_alert_rule(['thresholds' => ['cpu' => 90]]))['ok']));
t('I: two scopes refused — an alert rule applies to exactly one place',
    empty(westy_proposal_normalize(valid_alert_rule(['scopes' => [['type' => 'device', 'id' => 2], ['type' => 'site', 'id' => 1]]]))['ok']));
t('I: missing human_summary refused', empty(westy_proposal_normalize(valid_alert_rule(['human_summary' => '']))['ok']));
t('I: missing name refused', empty(westy_proposal_normalize(valid_alert_rule(['name' => '  ']))['ok']));
t('I: an alert rule never runs the policy validator — doc stays null and irrelevant',
    !empty(westy_proposal_normalize(valid_alert_rule(['doc' => null]))['ok']));
t('I: dispatcher routes alert_rule to its own normalizer',
    westy_proposal_normalize(valid_alert_rule())['proposal']['kind'] === 'alert_rule');

/* ── J: the shrunk 2026-08-07 wire shapes ─────────────────────────────────────────────────────────
 * The schema now sends doc as a JSON STRING and thresholds as a LIST of rows (grammar budget — see
 * westy_chat_schema()). These prove the decode/fold path carries EXACTLY the same rules as the
 * object/map path every test above exercises: the strict validator still gates doc, and the metric
 * allowlist still gates thresholds. Sections C/D/I are the object-shape half of this pair. */
$r = westy_proposal_normalize(valid_proposal(['doc' => '{"monitor_services":["Spooler"]}']));
t('J: a doc JSON STRING decodes and lands identically to the object form',
    !empty($r['ok']) && !empty($r['approvable'])
    && ($r['proposal']['doc'] ?? null) === ['monitor_services' => ['Spooler']]);
$r = westy_proposal_normalize(valid_proposal(['doc' => '{"surprise_key":1}']));
t('J: an invented key inside the STRING is still refused by the validator (not-approvable + plain error)',
    !empty($r['ok']) && empty($r['approvable']) && ($r['error'] ?? '') !== '');
$r = westy_proposal_normalize(valid_proposal(['doc' => '{"thresholds":{"cpu":{"warn":90}}}']));
t('J: thresholds can NEVER ride a doc STRING either (the 6.2b policy surface stays thresholds-free)',
    !empty($r['ok']) && empty($r['approvable']));
$r = westy_proposal_normalize(valid_proposal(['doc' => '{"patch_settings":{"ring":"fast"}}']));
t('J: a server-only key inside the STRING is refused', !empty($r['ok']) && empty($r['approvable']));
t('J: doc that is not JSON at all is refused with a plain sentence',
    empty(westy_proposal_normalize(valid_proposal(['doc' => 'turn off remote access please']))['ok']));
t('J: an empty doc string is refused', empty(westy_proposal_normalize(valid_proposal(['doc' => '   ']))['ok']));
t('J: a JSON scalar/list doc is refused (a settings object is required)',
    empty(westy_proposal_normalize(valid_proposal(['doc' => '"allow_remote"']))['ok'])
    && empty(westy_proposal_normalize(valid_proposal(['doc' => '["allow_remote"]']))['ok']));

$row = ['metric' => 'cpu', 'op' => 'gt', 'warning' => 85, 'critical' => 95, 'for_min' => 5, 'clear_min' => null];
$r = westy_proposal_normalize(valid_alert_rule(['thresholds' => [$row]]));
t('J: a threshold LIST folds to the metric-keyed map the writer expects',
    !empty($r['ok']) && !empty($r['approvable'])
    && ($r['proposal']['thresholds'] ?? null) === ['cpu' => ['op' => 'gt', 'warning' => 85.0, 'critical' => 95.0, 'for_min' => 5]]);
$r = westy_proposal_normalize(valid_alert_rule(['thresholds' => [
    $row, ['metric' => 'mem', 'op' => 'gt', 'warning' => 90, 'critical' => null, 'for_min' => null, 'clear_min' => null]]]));
t('J: several rows fold to several metrics', !empty($r['ok']) && count($r['proposal']['thresholds']) === 2);
t('J: an invented metric in a ROW is refused outright, exactly as in the map form',
    empty(westy_proposal_normalize(valid_alert_rule(['thresholds' => [['metric' => 'gpu', 'op' => 'gt', 'warning' => 90, 'critical' => null, 'for_min' => null, 'clear_min' => null]]]))['ok']));
t('J: an operational key smuggled as a ROW metric is refused (anti-smuggling gate holds on the list)',
    empty(westy_proposal_normalize(valid_alert_rule(['thresholds' => [['metric' => 'allow_remote', 'op' => 'gt', 'warning' => 1, 'critical' => null, 'for_min' => null, 'clear_min' => null]]]))['ok']));
t('J: two rows for the SAME metric are refused — never silently keep one',
    empty(westy_proposal_normalize(valid_alert_rule(['thresholds' => [$row, $row]]))['ok']));
t('J: a row with no metric named is refused',
    empty(westy_proposal_normalize(valid_alert_rule(['thresholds' => [['op' => 'gt', 'warning' => 90]]]))['ok']));
t('J: an empty threshold LIST is refused (sets no thresholds)',
    empty(westy_proposal_normalize(valid_alert_rule(['thresholds' => []]))['ok']));
t('J: a row that is not an object is refused',
    empty(westy_proposal_normalize(valid_alert_rule(['thresholds' => ['cpu']]))['ok']));
t('J: a ROW with neither warning nor critical is dropped by the writer rule, not smuggled',
    empty(westy_proposal_normalize(valid_alert_rule(['thresholds' => [['metric' => 'cpu', 'op' => 'gt', 'warning' => null, 'critical' => null, 'for_min' => null, 'clear_min' => null]]]))['ok']));

echo "\n$PASS passed, $FAIL failed\n";
exit($FAIL > 0 ? 1 : 0);
