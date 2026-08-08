<?php
/**
 * Phase 4A.2 — automation execution containment: portal unit tests. CLI only. FULLY HERMETIC.
 *
 *   php portal/tests/phase4a2_containment_test.php
 *
 * DB-free, web-server-free, and fully ISOLATED FROM THE CHECKOUT. It builds a unique private portal tree
 * beneath the OS temporary directory, copies the ACTUAL current bootstrap.php / scripts.php / automation.php
 * and cron/script_dispatch.php into it, and writes a test-only config.php INSIDE that private tree. It never
 * creates, modifies, requires, reads, or deletes the checkout's real portal/config/config.php, and it does not
 * fail if one already exists. The whole tree is torn down on shutdown (success or failure).
 *
 * The containment policy lives in PURE helpers (scheduled_scripts_enabled, saved_is_enabled_value,
 * mp_toggle_decision), so it is proven here with injected config and NO database.
 *
 * The dispatcher gate is proven BEHAVIOURALLY: the fixture config points at an unreachable database
 * (127.0.0.1:1, obviously-fake name/user, empty password — never a credential). With the gate OFF the
 * dispatcher must exit 0 having printed its status line; if it ever reached db() it would fail loudly
 * instead. The gate-ON control run proves the opposite: db() IS reached the moment the gate is on, so the
 * gate is genuinely the thing standing before all database access. Exit 0 = all pass.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/* ── Build a unique, private, confined temporary portal tree ───────────────────────────────────────── */
$tmpParent = realpath(sys_get_temp_dir());
if ($tmpParent === false || $tmpParent === '') { fwrite(STDERR, "no usable temp dir\n"); exit(2); }
$FIXTURE_PREFIX = 'mp-p4a2-';
$root = $tmpParent . DIRECTORY_SEPARATOR . $FIXTURE_PREFIX . bin2hex(random_bytes(9));

/** Confined recursive delete (identical safety model to the Phase 4A.1 test). */
$hermetic_rmtree = static function (string $dir) use ($tmpParent, $FIXTURE_PREFIX): void {
    if ($dir === '') return;
    if (is_link($dir)) return;                                   // never delete through a symlinked root
    $real = realpath($dir);
    if ($real === false) return;
    $realN   = str_replace('\\', '/', $real);
    $parentN = str_replace('\\', '/', $tmpParent);
    if (strpos($realN, $parentN . '/') !== 0) return;            // must be strictly BELOW the temp parent
    if (strlen($realN) <= strlen($parentN) + 1) return;          // reject empty / root / equal-to-parent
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
    || !@mkdir($root . '/portal/config', 0700, true)
    || !@mkdir($root . '/portal/cron', 0700, true)) {
    fwrite(STDERR, "could not create the private fixture tree\n"); exit(2);
}

echo "MP_TEMP_ROOT=$root\n";   // the repo guard asserts this path no longer exists after the process exits.

$portalDir = dirname(__DIR__);
foreach (['bootstrap.php', 'scripts.php', 'automation.php'] as $f) {
    if (!@copy($portalDir . '/lib/' . $f, $root . '/portal/lib/' . $f)) { fwrite(STDERR, "copy failed: $f\n"); exit(2); }
}
if (!@copy($portalDir . '/cron/script_dispatch.php', $root . '/portal/cron/script_dispatch.php')) {
    fwrite(STDERR, "copy failed: script_dispatch.php\n"); exit(2);
}

/**
 * Write the private fixture config. The `db` block is a DELIBERATELY UNREACHABLE placeholder, never a
 * credential: 127.0.0.1 port 1 refuses instantly, the name/user are obvious fakes, the password is empty.
 * Any db() call therefore fails loudly and immediately — which is exactly what makes the gate provable.
 */
$FIXTURE_CONFIG = static function (array $automation) use ($root): void {
    $php = "<?php\nreturn " . var_export([
        'db' => [
            'host'    => '127.0.0.1',
            'port'    => 1,                       // nothing listens here — a connection attempt fails at once
            'name'    => 'mp_p4a2_unreachable',
            'user'    => 'mp_p4a2_unreachable',
            'pass'    => '',                      // intentionally empty — this fixture must never authenticate
            'charset' => 'utf8mb4',
        ],
        'automation' => $automation,
    ], true) . ";\n";
    if (file_put_contents($root . '/portal/config/config.php', $php) === false) {
        fwrite(STDERR, "could not write the fixture config\n"); exit(2);
    }
};

// Start with the gate ABSENT entirely (the fail-closed default the live config must behave like).
$FIXTURE_CONFIG([]);

// bootstrap.php calls mb_internal_encoding() at include time; shim only when the extension is absent.
if (!function_exists('mb_internal_encoding')) {
    function mb_internal_encoding($encoding = null) { return true; }
}

/**
 * The same shim for the CHILD dispatcher process (a fresh PHP that does not inherit the one above). It is
 * auto-prepended, declares nothing when mbstring is present (CI, production), and can never redeclare a
 * built-in. It touches only mbstring — it does NOT stub the database, so the gate is still proven against a
 * real db() call path.
 */
$shim = $root . '/mb-shim.php';
if (file_put_contents($shim, "<?php\nif (!function_exists('mb_internal_encoding')) { function mb_internal_encoding(\$e = null) { return true; } }\n") === false) {
    fwrite(STDERR, "could not write the mbstring shim\n"); exit(2);
}

require_once $root . '/portal/lib/automation.php';   // the COPY, confined to the private temp tree

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}
function item(array $snap, string $key): ?array
{
    foreach ($snap['items'] as $it) { if ($it['key'] === $key) return $it; }
    return null;
}

/* ── 1-4. The scheduled master gate: missing / malformed / false => OFF; true => ON ────────────────── */
t('missing scheduled_enabled key => OFF',      scheduled_scripts_enabled([]) === false);
t('missing automation section (null) => OFF',  scheduled_scripts_enabled(null) === false);
t('malformed automation (string) => OFF',      scheduled_scripts_enabled('on') === false);
t('malformed automation (int) => OFF',         scheduled_scripts_enabled(1) === false);
t('malformed automation (bool true) => OFF',   scheduled_scripts_enabled(true) === false);
t('explicit false => OFF',                     scheduled_scripts_enabled(['scheduled_enabled' => false]) === false);
t('explicit 0 => OFF',                         scheduled_scripts_enabled(['scheduled_enabled' => 0]) === false);
t('explicit true => ON',                       scheduled_scripts_enabled(['scheduled_enabled' => true]) === true);
t('explicit 1 => ON',                          scheduled_scripts_enabled(['scheduled_enabled' => 1]) === true);
// The two gates are INDEPENDENT — event automation being on must never imply scheduled dispatch.
t('automation.enabled=true alone does NOT enable scheduled dispatch',
    scheduled_scripts_enabled(['enabled' => true]) === false);
t('scheduled_enabled=true alone does NOT enable event automation',
    phase4_gate_is_on(['scheduled_enabled' => true]) === false);
// Zero-argument runtime call reads the LIVE config and fails closed (fixture has automation => []).
t('zero-arg live call fails closed when the key is absent', scheduled_scripts_enabled() === false);

/* ── 7-11. A save NEVER activates (pure policy; $in is ignored by construction) ────────────────────── */
t('new row saves OFF (no is_enabled submitted)',      saved_is_enabled_value(0, []) === 0);
t('new row saves OFF even when is_enabled=1 posted',  saved_is_enabled_value(0, ['is_enabled' => 1]) === 0);
t('new row saves OFF even when is_enabled="1" posted', saved_is_enabled_value(0, ['is_enabled' => '1']) === 0);
t('new row saves OFF even when is_enabled=true posted', saved_is_enabled_value(0, ['is_enabled' => true]) === 0);
t('new row saves OFF for a negative/garbage id',      saved_is_enabled_value(-5, ['is_enabled' => 1]) === 0);
t('edit leaves is_enabled untouched (null)',          saved_is_enabled_value(7, []) === null);
t('edit leaves is_enabled untouched even when is_enabled=1 posted',
    saved_is_enabled_value(7, ['is_enabled' => 1]) === null);
t('edit NEVER yields an activating value',            saved_is_enabled_value(7, ['is_enabled' => true]) !== 1);
// A crafted POST can never produce 1 from a save path, for any id and any submitted value.
$crafted = [['is_enabled' => 1], ['is_enabled' => '1'], ['is_enabled' => true], ['is_enabled' => 'on'], ['is_enabled' => 99]];
$leak = false;
foreach ([0, 1, 42, -1] as $cid) { foreach ($crafted as $c) { if (saved_is_enabled_value($cid, $c) === 1) $leak = true; } }
t('no crafted is_enabled POST can activate through a save path (any id)', $leak === false);

/* ── 12-14. Toggle policy: OFF always allowed; ON refused unless the master gate is on ─────────────── */
t('schedule OFF allowed while its gate is OFF',    mp_toggle_decision('schedule', false, false)['ok'] === true);
t('schedule OFF allowed while its gate is ON',     mp_toggle_decision('schedule', false, true)['ok'] === true);
t('automation OFF allowed while its gate is OFF',  mp_toggle_decision('automation', false, false)['ok'] === true);
t('automation OFF allowed while its gate is ON',   mp_toggle_decision('automation', false, true)['ok'] === true);
t('schedule ON REFUSED while its gate is OFF',     mp_toggle_decision('schedule', true, false)['ok'] === false);
t('automation ON REFUSED while its gate is OFF',   mp_toggle_decision('automation', true, false)['ok'] === false);
t('schedule ON allowed once its gate is ON',       mp_toggle_decision('schedule', true, true)['ok'] === true);
t('automation ON allowed once its gate is ON',     mp_toggle_decision('automation', true, true)['ok'] === true);
// A refusal must carry an operator-safe explanation; a permit must carry no error at all.
$refS = mp_toggle_decision('schedule', true, false);
$refA = mp_toggle_decision('automation', true, false);
t('schedule refusal explains the scheduled-script master switch',
    is_string($refS['error']) && stripos((string)$refS['error'], 'master switch') !== false
    && stripos((string)$refS['error'], 'scheduled') !== false);
t('automation refusal explains the event-automation master switch',
    is_string($refA['error']) && stripos((string)$refA['error'], 'master switch') !== false);
t('an allowed toggle carries no error', mp_toggle_decision('schedule', false, false)['error'] === null);
// The refusal message must never leak config internals (a path, a key/value dump, or a secret).
foreach (['refS' => $refS, 'refA' => $refA] as $lbl => $r) {
    $m = (string)$r['error'];
    t("$lbl refusal leaks no config path or dump",
        strpos($m, 'config.php') === false && strpos($m, '/') === false
        && stripos($m, 'password') === false && stripos($m, 'api_key') === false);
}

/* ── Toggle-outcome classification: transition vs confirmed no-op vs failure (PURE, DB-free) ──────────
   mp_classify_toggle() is the single source of truth mp_set_row_enabled() defers its verdict to, so the
   whole transition/no-op/failure distinction is proven here without a database. Its facts are: the
   affected-row count from the conditional `UPDATE … WHERE is_enabled <> ?`, whether the row exists on
   read-back, the confirmed final state, and the requested state. */
// Real transition: exactly one row changed and landed on the requested state.
$cOn  = mp_classify_toggle(1, true, 1, 1);
$cOff = mp_classify_toggle(1, true, 0, 0);
t('turning ON with one affected row => ok, changed',  $cOn['ok'] === true && $cOn['changed'] === true && $cOn['error'] === null);
t('turning OFF with one affected row => ok, changed', $cOff['ok'] === true && $cOff['changed'] === true && $cOff['error'] === null);
// Confirmed no-op: zero rows changed because the row was ALREADY in the requested state.
$nOn  = mp_classify_toggle(0, true, 1, 1);
$nOff = mp_classify_toggle(0, true, 0, 0);
t('already ON (0 affected, confirmed on) => ok, NOT changed',   $nOn['ok'] === true && $nOn['changed'] === false && $nOn['error'] === null);
t('already OFF (0 affected, confirmed off) => ok, NOT changed', $nOff['ok'] === true && $nOff['changed'] === false && $nOff['error'] === null);
// Missing row on read-back is a failure, whatever the affected count claims.
t('missing row (0 affected) => fail, not changed', mp_classify_toggle(0, false, null, 1) === ['ok' => false, 'changed' => false, 'error' => 'Update failed.']);
t('missing row (1 affected) => fail, not changed', mp_classify_toggle(1, false, null, 0) === ['ok' => false, 'changed' => false, 'error' => 'Update failed.']);
// Final state does not match what was requested => failure (never a false success).
t('final-state mismatch (0 affected) => fail', mp_classify_toggle(0, true, 0, 1)['ok'] === false && mp_classify_toggle(0, true, 0, 1)['changed'] === false);
t('final-state mismatch (1 affected) => fail', mp_classify_toggle(1, true, 0, 1)['ok'] === false);
// An affected-row count outside {0,1} is impossible for a single id and must be refused.
t('impossible affected count 2 => fail',  mp_classify_toggle(2, true, 1, 1)['ok'] === false && mp_classify_toggle(2, true, 1, 1)['changed'] === false);
t('impossible affected count -1 => fail', mp_classify_toggle(-1, true, 1, 1)['ok'] === false);
// A failure is ALWAYS the generic operator-safe message — never a driver string, never changed=true.
foreach ([mp_classify_toggle(2, true, 1, 1), mp_classify_toggle(0, false, null, 1), mp_classify_toggle(1, true, 0, 1)] as $f) {
    t('every classifier failure is the generic message and not changed', $f['error'] === 'Update failed.' && $f['changed'] === false);
}
// mp_set_row_enabled() rejects a bad table / non-positive id BEFORE any DB work, returning the full triad.
t('mp_set_row_enabled rejects a non-whitelisted table', mp_set_row_enabled('users', 1, true) === ['ok' => false, 'changed' => false, 'error' => 'Update failed.']);
t('mp_set_row_enabled rejects id<=0',                   mp_set_row_enabled('script_schedules', 0, true) === ['ok' => false, 'changed' => false, 'error' => 'Update failed.']);

/* ── 21. The readiness snapshot represents automation.scheduled_enabled ────────────────────────────── */
$offAll = phase4_readiness_snapshot(['automation' => ['enabled' => false, 'scheduled_enabled' => false], 'ai' => ['enabled' => false]]);
$schedOn = phase4_readiness_snapshot(['automation' => ['enabled' => false, 'scheduled_enabled' => true],  'ai' => ['enabled' => false]]);
$evtOn   = phase4_readiness_snapshot(['automation' => ['enabled' => true,  'scheduled_enabled' => false], 'ai' => ['enabled' => false]]);
$empty   = phase4_readiness_snapshot([]);
t('scheduled surface is gated on automation.scheduled_enabled',
    item($offAll, 'scheduled_scripts')['gate'] === 'automation.scheduled_enabled');
t('missing config => scheduled gate_off',            item($empty, 'scheduled_scripts')['status'] === 'gate_off');
t('malformed automation => scheduled gate_off',      item(phase4_readiness_snapshot(['automation' => 'yes']), 'scheduled_scripts')['status'] === 'gate_off');
t('scheduled_enabled=false => scheduled gate_off',   item($offAll, 'scheduled_scripts')['status'] === 'gate_off');
t('scheduled_enabled=true => gate_on_unverified',    item($schedOn, 'scheduled_scripts')['status'] === 'gate_on_unverified');
t('scheduled switch_on mirrors the gate',            item($schedOn, 'scheduled_scripts')['switch_on'] === true
                                                     && item($offAll, 'scheduled_scripts')['switch_on'] === false);
t('gates carry automation.scheduled_enabled',        $schedOn['gates']['automation.scheduled_enabled'] === true
                                                     && $offAll['gates']['automation.scheduled_enabled'] === false);
// The gates stay independent in the snapshot, and ON is still never production-ready.
t('event ON does not flip the scheduled surface on', item($evtOn, 'scheduled_scripts')['status'] === 'gate_off'
                                                     && item($evtOn, 'event_automations')['status'] === 'gate_on_unverified');
t('scheduled ON does not flip the event surface on', item($schedOn, 'event_automations')['status'] === 'gate_off');
t('scheduled gate ON is still NOT production-ready', $schedOn['production_ready'] === false);
// 22: no secret can reach the panel through the new gate.
$SENTINEL = 'FAKE_SECRET_MUST_NOT_LEAK';
$withSecret = phase4_readiness_snapshot([
    'automation' => ['enabled' => true, 'scheduled_enabled' => true, 'secret' => $SENTINEL],
    'ai'         => ['enabled' => false],
]);
t('snapshot carries no injected secret value', strpos((string)json_encode($withSecret), $SENTINEL) === false);
t('every gate value is strictly boolean', (static function () use ($withSecret): bool {
    foreach ($withSecret['gates'] as $v) { if (!is_bool($v)) return false; }
    return true;
})());

/* ── 5-6. The dispatcher gate, proven behaviourally against an UNREACHABLE database ────────────────── */
$dispatch = $root . '/portal/cron/script_dispatch.php';
$run = static function () use ($dispatch, $shim): array {
    $out = []; $rc = 1;
    $cmd = escapeshellarg(PHP_BINARY)
         . ' -d ' . escapeshellarg('auto_prepend_file=' . $shim)
         . ' ' . escapeshellarg($dispatch) . ' 2>&1';
    exec($cmd, $out, $rc);
    return [$rc, implode("\n", $out)];
};

// (a) Gate ABSENT (fail-closed): must exit 0, announce the gate, and never reach the database.
[$rcOff, $outOff] = $run();
t('gate absent: dispatcher exits 0',                 $rcOff === 0);
t('gate absent: prints one OFF status line',         stripos($outOff, 'scheduled scripts are OFF') !== false);
t('gate absent: no database access (would fail loudly otherwise)',
    stripos($outOff, 'PDO') === false && stripos($outOff, 'SQLSTATE') === false && stripos($outOff, 'Fatal') === false);
t('gate absent: no schedule was queried',            stripos($outOff, 'enabled schedules:') === false);
t('gate absent: nothing was claimed, stamped, or dispatched',
    stripos($outOff, 'claimed') === false && stripos($outOff, 'fired on') === false && stripos($outOff, 'done.') === false);

// (b) Gate explicitly FALSE: identical containment.
$FIXTURE_CONFIG(['enabled' => true, 'scheduled_enabled' => false]);   // event gate ON must NOT open scheduling
[$rcFalse, $outFalse] = $run();
t('gate false: dispatcher exits 0',                  $rcFalse === 0);
t('gate false: prints the OFF status line',          stripos($outFalse, 'scheduled scripts are OFF') !== false);
t('gate false: no database access',                  stripos($outFalse, 'PDO') === false && stripos($outFalse, 'SQLSTATE') === false);
t('gate false: no schedule queried or dispatched',   stripos($outFalse, 'enabled schedules:') === false && stripos($outFalse, 'fired on') === false);
t('automation.enabled=true does NOT open scheduled dispatch', stripos($outFalse, 'scheduled scripts are OFF') !== false);

// (c) CONTROL — gate ON: the dispatcher now proceeds to db() and fails on the unreachable fixture DB. This
//     proves the gate really is the only thing standing before database access (the OFF runs above were not
//     silently passing for some unrelated reason).
$FIXTURE_CONFIG(['scheduled_enabled' => true]);
[$rcOn, $outOn] = $run();
t('control: gate ON reaches the database (fails on the unreachable fixture DB)', $rcOn !== 0);
t('control: gate ON does NOT print the OFF line',    stripos($outOn, 'scheduled scripts are OFF') === false);

/* ── Never queue a job at a device that cannot run it ──────────────────────────
 * Measured 2026-08-08: agent 9 (a Mac) held 32 PowerShell jobs queued since 2026-07-30 that it will
 * never claim. Five of the six enabled schedules are `global` scope, and schedule_scope_agents()
 * returned every non-archived agent — including the Mac, which by design has no execution surface
 * at all (no jobs, no remote-in; that is Phase 7 slice 7.2). The jobs sit forever, grow daily, and
 * make queue depth lie. */

$win = ['id' => 2, 'os_name' => 'Microsoft Windows 11 Pro'];
$srv = ['id' => 10, 'os_name' => 'Microsoft Windows Server 2016 Standard'];
$mac = ['id' => 9, 'os_name' => 'macOS'];

t('windows agents are eligible for powershell', schedule_eligible_agents([$win, $srv], 'powershell') === [2, 10]);
t('a mac is never eligible for powershell', schedule_eligible_agents([$mac], 'powershell') === []);
t('a mac is filtered out of a mixed fleet', schedule_eligible_agents([$win, $mac, $srv], 'powershell') === [2, 10]);
t('a mac is not eligible for cmd either', schedule_eligible_agents([$mac], 'cmd') === []);
// The rule is "no execution surface", not "powershell specifically" — a Mac runs NO jobs today, so
// inventing a language it might accept would queue work nothing claims.
t('a mac is not eligible for any language', schedule_eligible_agents([$mac], 'bash') === []);
t('an unknown OS is still eligible (only Macs are known to have no surface)',
    schedule_eligible_agents([['id' => 5, 'os_name' => '']], 'powershell') === [5]);
t('an empty fleet yields nothing', schedule_eligible_agents([], 'powershell') === []);
t('the os test is case-insensitive', schedule_eligible_agents([['id' => 9, 'os_name' => 'MACOS 15']], 'powershell') === []);

echo "\n";
if ($FAIL > 0) { echo "PHASE 4A.2 CONTAINMENT TESTS FAILED: $FAIL of " . ($PASS + $FAIL) . " failed.\n"; exit(1); }
echo "PHASE 4A.2 CONTAINMENT TESTS PASSED: all $PASS checks passed.\n";
exit(0);
