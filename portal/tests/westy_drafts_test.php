<?php
/**
 * Phase 6.2b — Westy Drafts (policy proposals a human approves): portal unit tests. CLI only.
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
foreach (['bootstrap.php', 'policy.php', 'policy_admin.php', 'westy.php'] as $f) {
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
    && ($schema['required'] ?? []) === ['reply', 'proposal']
    && count($schema['properties'] ?? []) === 2);
$prop = $schema['properties']['proposal'] ?? [];
t('A: proposal is a nullable closed object with the six required fields',
    ($prop['type'] ?? null) === ['object', 'null']
    && ($prop['additionalProperties'] ?? null) === false
    && ($prop['required'] ?? []) === ['kind', 'name', 'description', 'human_summary', 'doc', 'scopes']);
$docKeys = array_keys($schema['properties']['proposal']['properties']['doc']['properties'] ?? []);
$authKeys = policy_admin_authorable_keys();
sort($docKeys); sort($authKeys);
t('A: doc schema keys are EXACTLY the authorable policy keys (allowlist mirror)', $docKeys === $authKeys);
$scopeEnum = $schema['properties']['proposal']['properties']['scopes']['items']['properties']['type']['enum'] ?? [];
t('A: scope types are exactly the v1 allowlist', $scopeEnum === ['global', 'site', 'group', 'device']);
t('A: thresholds/patch_settings appear NOWHERE in the schema', !str_contains(json_encode($schema), 'thresholds') && !str_contains(json_encode($schema), 'patch_settings'));

/* ── B. Grounding: real inventory in, invention forbidden ────────────────────────────────────── */
$g = westy_drafts_grounding([
    'devices' => [['id' => 2, 'name' => 'FRANKIE_DESKTOP']],
    'groups'  => [['id' => 5, 'name' => 'Front Desk']],
    'sites'   => [['id' => 1, 'name' => 'Main Office']],
]);
t('B: grounding carries the drafting contract', str_contains($g, 'POLICY DRAFTING') && str_contains($g, 'proposal=null'));
t('B: grounding names the REAL inventory with ids',
    str_contains($g, 'FRANKIE_DESKTOP (id 2)') && str_contains($g, 'Front Desk (id 5)') && str_contains($g, 'Main Office (id 1)'));
t('B: grounding marks the inventory as REAL', str_contains($g, 'REAL inventory'));
t('B: grounding forbids invention', str_contains($g, 'never invent settings, ids, or names'));
foreach (['metrics_interval_s', 'allow_remote', 'allowed_tools', 'deny', 'auto_approve_tiers', 'max_blast_radius', 'monitor_services', 'alert_dependency', 'sensor_av_posture'] as $k) {
    t('B: grounding documents the authorable key "' . $k . '"', str_contains($g, $k));
}
t('B: empty inventory degrades to (none), never invented names', str_contains(westy_drafts_grounding([]), '(none)'));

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

echo "\n$PASS passed, $FAIL failed\n";
exit($FAIL > 0 ? 1 : 0);
