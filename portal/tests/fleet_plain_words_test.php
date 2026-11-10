<?php
/**
 * Plain words on the fleet screens.
 *
 * Part 1 runs two real pages (Software, Reports) in a child process behind a synthetic session and
 * reads what a person is shown. Part 2 reads the source of the other pages this pass touched: the new
 * words are there, the system words are gone, and every string another test pins is still exactly as
 * it was. No database, no network. Every name here is made up.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
$count = 0;
function words_check(bool $ok, string $why): void { global $count; if (!$ok) throw new RuntimeException($why); ++$count; }

/* ── Part 1: rendered pages ─────────────────────────────────────────────────────────────────────── */
$root = sys_get_temp_dir() . '/mp-plain-words-' . bin2hex(random_bytes(8));
mkdir($root . '/public', 0700, true); mkdir($root . '/lib', 0700);
$written = ['lib/render.php', 'lib/software.php', 'lib/tenancy.php', 'run.php'];
foreach (['software.php', 'reports.php'] as $page) { copy(__DIR__ . '/../public/' . $page, $root . '/public/' . $page); $written[] = 'public/' . $page; }
register_shutdown_function(static function () use ($root, $written): void {
    foreach ($written as $file) @unlink($root . '/' . $file);
    @rmdir($root . '/public'); @rmdir($root . '/lib'); @rmdir($root);
});
file_put_contents($root . '/lib/render.php', <<<'PHP'
<?php
function enforce_https(): void {}
function require_login(): array { return $GLOBALS['test_user']; }
function csrf_token(): string { return 'synthetic-csrf'; }
function csrf_check(): void {}
function e(mixed $v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function mp_nav_icon(string $name): string { return '<svg></svg>'; }
function layout_header(...$args): void {}
function layout_footer(...$args): void {}
function tenant_require(): int { return 1; }
function db(): PDO { static $p; return $p ??= new PDO('sqlite::memory:'); }
function tenant_query(PDO $p, string $sql, array $args): object {
    return new class { public function fetchAll(): array { return $GLOBALS['test_clients']; } };
}
PHP);
file_put_contents($root . '/lib/tenancy.php', "<?php\n");
file_put_contents($root . '/lib/software.php', <<<'PHP'
<?php
function software_fleet_inventory(?string $q, int $limit): array { return $GLOBALS['test_software']; }
function licenses_list(): array { return $GLOBALS['test_licenses']; }
PHP);
file_put_contents($root . '/run.php', <<<'PHP'
<?php
$input = json_decode(base64_decode($argv[1]), true, 16, JSON_THROW_ON_ERROR);
$GLOBALS['test_user'] = ['id' => 1, 'role' => $input['role'], 'tenant_id' => 1];
$GLOBALS['test_clients'] = $input['clients']; $GLOBALS['test_software'] = $input['software']; $GLOBALS['test_licenses'] = $input['licenses'];
$_GET = []; $_SESSION = []; $_SERVER['REQUEST_METHOD'] = 'GET';
require __DIR__ . '/public/' . $input['page'];
PHP);
$run = static function (string $page, string $role, array $data = []) use ($root): string {
    $arg = base64_encode(json_encode($data + ['page' => $page, 'role' => $role, 'clients' => [], 'software' => [], 'licenses' => []], JSON_THROW_ON_ERROR));
    $pipes = [];
    $proc = proc_open([PHP_BINARY, $root . '/run.php', $arg], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) throw new RuntimeException('Child process unavailable');
    fclose($pipes[0]); $html = stream_get_contents($pipes[1]); fclose($pipes[1]); $err = stream_get_contents($pipes[2]); fclose($pipes[2]);
    if (proc_close($proc) !== 0 || $err !== '') throw new RuntimeException("$page failed: $err$html");
    return $html;
};

$license = ['id' => 4, 'product' => 'Example PDF Pro', 'vendor' => 'Example Co', 'match_name' => 'PDF Pro', 'seats' => 5, 'seats_used' => 6,
            'expires_at' => null, 'license_key' => '', 'notes' => ''];
$app = ['name' => 'Example Browser', 'publisher' => 'Example Co', 'devices' => 12, 'versions' => ['120.1', '119.0']];
$h = $run('software.php', 'admin', ['licenses' => [$license], 'software' => [$app]]);
words_check(str_contains($h, '<th>Counts installs named</th>') && str_contains($h, 'Count installs whose name contains<input name="match_name"'), 'Software: the seat-counting field says what it does');
words_check(!str_contains($h, 'Match text') && !str_contains($h, 'substring'), 'Software: no "match text" or "substring"');
words_check(str_contains($h, '<th>App</th><th>Publisher</th><th>Computers</th><th>Versions</th>'), 'Software: inventory columns say app and computers');
words_check(str_contains($h, 'name="action" value="license_save"') && str_contains($h, 'name="action" value="license_delete"') && str_contains($h, 'name="seats"'), 'Software: both license forms and their fields are unchanged');
words_check(str_contains($h, '<span class="tag tag-sev-critical">6 / 5</span>'), 'Software: an over-used license is still red');
$h = $run('software.php', 'tech', ['licenses' => [$license]]);
words_check(!str_contains($h, 'license_save') && !str_contains($h, 'license_delete'), 'Software: a technician still gets no license forms');
words_check(str_contains($h, 'No apps listed yet. They appear once a computer reports what is installed.'), 'Software: empty inventory says what will appear');

$h = $run('reports.php', 'tech', ['clients' => [['id' => 7, 'name' => 'Harbor Dental'], ['id' => 3, 'name' => 'Bayside Realty']]]);
words_check(preg_match('/href="client_report\.php\?id=7" aria-label="View report for Harbor Dental">View report<\/a>/', $h) === 1, 'Reports: the link text is plain words');
words_check(!str_contains($h, '↗'), 'Reports: no arrow typed into link text');
words_check(strpos($h, 'Bayside Realty') < strpos($h, 'Harbor Dental'), 'Reports: clients are still listed by name');

/* ── Part 2: source of the other pages ──────────────────────────────────────────────────────────── */
$src = static function (string $rel): string {
    $text = file_get_contents(__DIR__ . '/../' . $rel);
    if ($text === false) throw new RuntimeException("Cannot read $rel");
    return str_replace("\r\n", "\n", $text);
};
/** [file, strings that must be there, strings that must be gone] */
$pages = [
    ['public/policies.php',
        ['See rules for a computer</a>', '>Rule sets</a>', '<h3>Rule sets</h3>', '<option value="global">All computers</option>', '<option value="device">Computer</option>',
         'The rule set closest to the computer applies', 'they add up, and a closer rule set can never remove a block set above it.'],
        ['strongest wins', 'Policy documents', 'Scope type', 'Everyone (global)', 'effective-policy preview', ' beats ']],
    ['public/policy_preview.php',
        ["layout_header('Rules for this computer'", '<h2>Rules for this computer</h2>', '<h2>Rules for a computer</h2>', '>See rules</a>', '<th>Set by</th>',
         'Replaces a rule from higher up', '<summary>Technical details</summary>', '<h3>Rules this computer gets</h3>',
         'Milepost could not read the rule sets just now', 'Block lists add up on the way down.'],
        ['Effective policy', 'Inheritance chain', 'Effective values', '>overridden<', '>inherited<', 'Platform default', '>server-only<',
         'Rules in effect', 'No rule sets are stored', 'title="Server-side setting', ' beats ']],
    ['public/baselines.php',
        ["'anomalous' => 'Unusual'", "'elevated' => 'Higher than normal'", "'insufficient' => 'Still learning'", 'usual range', 'It is never counted as healthy.'],
        ['the dispatch cron opens', 'Baselines need hourly', '> anomalous</span>', 'stays anomalous']],
    ['public/security.php',
        ['<th>Protection</th><th>Managed by Milepost</th>', '<dt>Bitdefender app version</dt>', "'linked' => 'Managed by Milepost'"],
        ['<th>Security report</th>', '<th>Milepost link</th>', 'BEST version</dt>', 'No endpoints match']],
    ['public/network.php',
        ['<h2>Network</h2>', 'Network scanning is turned off', '>Add to', '>Sign in with', '>Gateway</span>', 'No online computer on this network to run a scan',
         '\'s own account, then a prompt at <?= e($sender[\'hostname\'] ?: \'the sending computer\') ?></option>'],
        ['<h2>Network discovery</h2>', 'muted">enroll under', 'muted">auth', 'console prompt', '>gw<', 'no online agent on this network', ' node<']],
    ['public/script_library.php',
        ['Scripts built in to Milepost, and scripts other Milepost companies have shared.', "'Shared by another Milepost company'", '<h4>Script</h4>', '<summary>Technical details</summary>'],
        ['immutable script publications', 'Frozen script body', 'between tenants']],
    ['public/client_report.php',
        [' report</h2>', 'Print or save as PDF', '>Open client</a>', '<th>Agent version</th><th>Updates waiting</th>', '$a[\'agent_version\']',
         'Created <span data-utc="<?= e(gmdate(\'Y-m-d H:i\', $report[\'generated_ts\'])) ?>">'],
        ['Executive report', 'Print / PDF', 'Live board', "UTC · Milepost by"]],
    ['public/automation.php',
        ["layout_header('Scripts and fixes'", '<h2>Scripts and fixes</h2>', 'Run a saved fix on a timer.', 'Run a saved fix when an alert opens.', "'Risk not set'", "'PowerShell'", 'Does not check the result', '<summary>Safety limits</summary>',
         "' minutes on each computer'", "' times a day in total'", 'data-local-time="', 'with your own time beside each one'],
        ['<h2>Automatic Fixes</h2>', "layout_header('Automatic Fixes'", 'Times are shown in UTC', 'alarm clocks', 'smoke-alarm', 'Legacy trigger', 'circuit <?=', 'tenant max']],
    ['public/automation_approvals.php',
        ['<p class="page-sub"><b>Nothing automatic can run until a person approves it here.</b>', '<h3>Needs your OK ('],
        ['👉', '👀', 'seatbelt']],
    ['public/bitdefender.php', ["layout_header('Protection'"], ["layout_header('Bitdefender'"]],
    ['lib/bitdefender_workspace_view.php', ['<h1>Protection</h1>', 'Provided by <img class="bd-vendor-logo"', 'alt="Bitdefender"', 'aria-label="Protection sections"'], ['<h1><img', 'aria-label="Bitdefender workspace"']],
    ['lib/unifi_account_view.php', ['UniFi is not set up on this Milepost server yet.'], ['additive database migration']],
    ['public/repair_reconciliation.php', ['class="btn-primary">Record ended'], ['class="btn">']],
];
foreach ($pages as [$file, $present, $gone]) {
    $text = $src($file);
    foreach ($present as $s) words_check(str_contains($text, $s), "$file should say: $s");
    foreach ($gone as $s) words_check(!str_contains($text, $s), "$file should no longer say: $s");
}

// The two areas the owner renamed on 2026-11-10: every page that names them uses the new name.
foreach (['automation_approvals.php', 'automation_closeout.php', 'automation_review.php', 'script_audit.php', 'script_catalog.php',
          'script_library.php', 'script_library_publish_review.php'] as $file) {
    $text = $src('public/' . $file);
    words_check(str_contains($text, 'href="automation.php">Back to Scripts and fixes</a>'), "$file links back to Scripts and fixes");
    words_check(!str_contains($text, 'Back to Automatic Fixes'), "$file no longer says Back to Automatic Fixes");
}
words_check(str_contains($src('public/security.php'), '<a href="bitdefender.php">Protection</a>'), 'Computer security links to Protection by its new name');

// Strings other tests pin stay exactly as they were. Changing any of them is the owner's decision.
$pinned = [
    'public/automation.php'           => ['Outcome-verified v2', 'V2 blocked', '🧭 Setting up "', '🎉 All set!', '<h3>Scheduled tasks</h3>', 'Stop guiding me'],
    'public/automation_approvals.php' => ['Approve current revision', 'Reject current revision', '🧭 Setting up "', '🎉 All set!'],
    'public/automation_review.php'    => ['Phase 4A: Review required — this page approves nothing', 'Phase 4A status', 'Production ready'],
    'public/automation_closeout.php'  => ['Phase 4A: Review required — this page approves nothing'],
    'public/script_audit.php'         => ['Phase 4A: Review required — this page approves nothing', 'Phase 4A status'],
    'public/baselines.php'            => ['no <code>alerts.baseline</code> configured', 'alerting</b> is <b>on</b>', "layout_header('Baselines'"],
    'public/security.php'             => ['<h2>Computer security</h2>', 'pattern="QUICK SCAN"', "hash_equals('QUICK SCAN', \$confirmation)"],
    'public/script_library.php'       => ['<h2>Script Library</h2>', '<dt>Publication</dt>', '<dt>Publisher</dt>'],
    'public/script_catalog.php'       => ['Built-in Script Catalog'],
];
foreach ($pinned as $file => $strings) {
    $text = $src($file);
    foreach ($strings as $s) words_check(str_contains($text, $s), "$file must still say: $s");
}

// Nothing that decides or acts moved: the same gates and handlers are in place.
foreach ([
    'public/policies.php'              => ['$user = require_admin();', "\$action === 'policy_save'", "\$action === 'assign_add'", 'csrf_check();'],
    'public/policy_preview.php'        => ['require_admin()', 'policy_agent_etag($effective)'],
    'public/network.php'               => ["\$action === 'scan_now'", "\$action === 'wol_send'", "in_array(\$action, ['cred_add', 'cred_delete', 'deploy'], true) && !\$isAdmin", 'csrf_check();'],
    'public/security.php'              => ["in_array(\$role, ['admin', 'tech'], true)", 'csrf_check();', "\$action !== 'quick_scan'"],
    'public/automation.php'            => ["\$action === 'schedule_toggle'", "\$action === 'automation_toggle'", 'if (!$isAdmin) {', 'csrf_check();'],
    'public/automation_approvals.php'  => ['require_admin()', 'csrf_check();'],
    'public/client_report.php'         => ["['admin','tech']"],
    'public/repair_reconciliation.php' => ['require_admin()', 'csrf_check();'],
] as $file => $strings) {
    $text = $src($file);
    foreach ($strings as $s) words_check(str_contains($text, $s), "$file keeps: $s");
}

echo "Fleet plain words: $count checks passed\n";
