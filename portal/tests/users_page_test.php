<?php
/**
 * users.php, invite first: runs the real page in a child process behind a synthetic admitted session
 * (stubbed render, tenancy and account helpers; SQLite in memory). Checks what each workspace is shown.
 * Changes no decision: the POST handler is exercised to prove it still runs as before.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
$count = 0;
function users_check(bool $ok, string $why): void { global $count; if (!$ok) throw new RuntimeException($why); ++$count; }

$root = sys_get_temp_dir() . '/mp-users-page-' . bin2hex(random_bytes(8));
mkdir($root . '/public', 0700, true); mkdir($root . '/lib', 0700);
copy(__DIR__ . '/../public/users.php', $root . '/public/users.php');
$written = ['public/users.php', 'lib/render.php', 'lib/tenancy.php', 'lib/user_accounts.php', 'run.php'];
register_shutdown_function(static function () use ($root, $written): void {
    foreach ($written as $file) @unlink($root . '/' . $file);
    @rmdir($root . '/public'); @rmdir($root . '/lib'); @rmdir($root);
});
file_put_contents($root . '/lib/render.php', <<<'PHP'
<?php
function enforce_https(): void {}
function require_login(): array { return $GLOBALS['test_user']; }
function require_admin(): array { $u = require_login(); if ($u['role'] !== 'admin') { http_response_code(403); exit('Denied'); } return $u; }
function csrf_check(): void { if (($_POST['csrf'] ?? '') !== 'synthetic-csrf') { http_response_code(403); exit('CSRF'); } }
function csrf_token(): string { return 'synthetic-csrf'; }
function e(mixed $v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function db(): PDO {
    static $p;
    if ($p) return $p;
    $p = new PDO('sqlite::memory:');
    // "no_removed" stands for a database where migration 2026-11-11_users_removed_at.sql has not run yet.
    $p->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, tenant_id INTEGER, username TEXT, full_name TEXT, email TEXT,
              role TEXT, is_active INTEGER, last_login_at TEXT' . (empty($GLOBALS['test_no_removed']) ? ', removed_at TEXT' : '') . ')');
    foreach ($GLOBALS['test_rows'] as $r) {
        $p->prepare('INSERT INTO users (id, tenant_id, username, full_name, email, role, is_active, last_login_at) VALUES (?,?,?,?,?,?,?,?)')
          ->execute([$r['id'], $r['tenant_id'], $r['username'], '', null, $r['role'], $r['is_active'] ?? 1, null]);
        if (isset($r['removed_at'])) $p->prepare('UPDATE users SET removed_at = ? WHERE id = ?')->execute([$r['removed_at'], $r['id']]);
    }
    return $p;
}
function audit(...$args): void {}
function set_password(int $id, string $password): void {}
function time_ago(?string $utc): string { return 'never'; }
function suite_issuer_base_url(): string { return 'https://id.example.test'; }
function layout_header(...$args): void {}
function layout_footer(...$args): void {}
PHP);
file_put_contents($root . '/lib/tenancy.php', <<<'PHP'
<?php
const MP_SINGLE_TENANT_ID = 1;
function tenant_require(): int { return (int)$GLOBALS['test_user']['tenant_id']; }
function tenant_query(PDO $p, string $sql, array $args): PDOStatement { $s = $p->prepare($sql); $s->execute($args); return $s; }
function tenant_prepare(PDO $p, string $sql): PDOStatement { return $p->prepare($sql); }
PHP);
file_put_contents($root . '/lib/user_accounts.php', <<<'PHP'
<?php
function mp_user_create(PDO $p, int $tenant, array $post): array {
    $GLOBALS['creates']++;
    return ($post['username'] ?? '') === 'fails' ? ['ok' => false, 'error' => 'Synthetic failure.']
        : ['ok' => true, 'username' => (string)$post['username'], 'role' => 'tech', 'email' => 'x@example.test'];
}
function mp_user_set_email(PDO $p, int $tenant, int $id, mixed $email): array { $GLOBALS['emails']++; return ['ok' => true, 'email' => null]; }
PHP);
// Removing and restoring a teammate run through the REAL helpers, taken from lib/user_accounts.php.
$realAccounts = (string)file_get_contents(__DIR__ . '/../lib/user_accounts.php');
$removalAt = strpos($realAccounts, '/** Has the removed_at column been added? */');
if ($removalAt === false) throw new RuntimeException('The removal helpers are missing from lib/user_accounts.php');
file_put_contents($root . '/lib/user_accounts.php', "\n" . substr($realAccounts, $removalAt), FILE_APPEND);
file_put_contents($root . '/run.php', <<<'PHP'
<?php
$input = json_decode(base64_decode($argv[1]), true, 16, JSON_THROW_ON_ERROR);
$GLOBALS['test_user'] = $input['user'] + ['id' => 1, 'username' => 'synthetic'];
$GLOBALS['test_rows'] = $input['rows']; $GLOBALS['creates'] = 0; $GLOBALS['emails'] = 0;
$GLOBALS['test_no_removed'] = !empty($input['no_removed']);
$_SESSION = $input['session']; $_POST = $input['post']; $_SERVER['REQUEST_METHOD'] = $input['method'];
register_shutdown_function(static function (): void {
    $people = [];
    foreach (db()->query('SELECT * FROM users ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $row) $people[(int)$row['id']] = $row;
    echo "\n__TEST_STATE__" . json_encode(['status' => http_response_code() ?: 200, 'creates' => $GLOBALS['creates'],
        'emails' => $GLOBALS['emails'], 'flash' => $_SESSION['mp_flash'] ?? null, 'people' => $people]);
});
require __DIR__ . '/public/users.php';
PHP);
$run = static function (array $user, array $session = [], array $post = [], string $method = 'GET', array $rows = [], bool $no_removed = false) use ($root): array {
    $arg = base64_encode(json_encode(compact('user', 'session', 'post', 'method', 'rows', 'no_removed'), JSON_THROW_ON_ERROR));
    $pipes = [];
    $proc = proc_open([PHP_BINARY, $root . '/run.php', $arg], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) throw new RuntimeException('Child process unavailable');
    fclose($pipes[0]); $html = stream_get_contents($pipes[1]); fclose($pipes[1]); $err = stream_get_contents($pipes[2]); fclose($pipes[2]);
    proc_close($proc);
    if ($err !== '' || !str_contains($html, '__TEST_STATE__')) throw new RuntimeException('Handler failed: ' . $err . $html);
    [$html, $state] = explode('__TEST_STATE__', $html, 2);
    return ['html' => $html] + json_decode($state, true, 16, JSON_THROW_ON_ERROR);
};

$invite = 'href="https://id.example.test/users.php"';
$house = ['tenant_id' => 1, 'role' => 'admin'];
$other = ['tenant_id' => 2, 'role' => 'admin'];

// House workspace administrator.
$r = $run($house);
users_check($r['status'] === 200, 'House admin opens the page');
users_check(str_contains($r['html'], '<h2>Team</h2>'), 'Page head keeps its title');
users_check(substr_count($r['html'], $invite) === 1 && str_contains($r['html'], '>Invite a teammate</a>'), 'One Invite a teammate link to 8 West ID');
users_check(preg_match('/class="btn-primary"[^>]*data-users-invite/', $r['html']) === 1, 'The invite link is the primary button');
users_check(str_contains($r['html'], 'People are added once, in 8 West ID.'), 'The info callout explains where people are added');
users_check(preg_match('/<details class="[^"]*users-backup"\s+data-users-backup>/', $r['html']) === 1, 'Backup form is folded away, closed');
users_check(str_contains($r['html'], '<summary>Local Milepost sign-in (backup)</summary>'), 'Backup summary text');
users_check(str_contains($r['html'], 'A username and password that still work if 8 West ID is unreachable.'), 'Backup helper line');
users_check(str_contains($r['html'], 'name="action" value="add"') && str_contains($r['html'], 'name="password"'), 'Same add form fields');
users_check(strpos($r['html'], 'data-users-backup') > strpos($r['html'], '<table class="grid users-grid" data-phone="stack">'), 'Backup form sits below the user table');
users_check(!str_contains($r['html'], 'data-users-no-local'), 'House admin does not get the no-local sentence');

// The backup form reopens after a failed add, and only then.
$r = $run($house, ['mp_flash' => ['err', 'Synthetic failure.', 'add']]);
users_check(preg_match('/<details class="[^"]*users-backup" open data-users-backup>/', $r['html']) === 1, 'A failed add reopens the backup form');
users_check(str_contains($r['html'], 'Synthetic failure.'), 'The failure is still shown');
$r = $run($house, ['mp_flash' => ['err', 'New password must be at least 10 characters.']]);
users_check(preg_match('/<details class="[^"]*users-backup"\s+data-users-backup>/', $r['html']) === 1, 'Another failed action leaves it closed');

// Another workspace's administrator: their local passwords could never sign in, so no form.
$r = $run($other);
users_check($r['status'] === 200 && substr_count($r['html'], $invite) === 1, 'Other-workspace admin gets the invite button');
users_check(str_contains($r['html'], 'Your team signs in with 8 West ID, so there is no local password to set up here.'), 'Other-workspace admin gets the sentence');
users_check(!str_contains($r['html'], 'name="password"') && !str_contains($r['html'], 'value="add"') && !str_contains($r['html'], 'data-users-backup'),
    'Other-workspace admin is shown no add form and no password field');

// Technicians are still refused, in every workspace.
foreach ([1, 2] as $tenant) {
    $r = $run(['tenant_id' => $tenant, 'role' => 'tech']);
    users_check($r['status'] === 403 && !str_contains($r['html'], 'Invite a teammate'), "Technician in workspace $tenant still gets 403");
}

// The POST handler is unchanged: an add still runs, and a failed add marks the flash for the form.
$post = ['csrf' => 'synthetic-csrf', 'action' => 'add', 'username' => 'fails', 'email' => 'x@example.test', 'password' => 'x'];
$r = $run($house, [], $post, 'POST');
users_check($r['creates'] === 1 && $r['flash'] === ['err', 'Synthetic failure.', 'add'], 'A failed add is flashed with its action');
$r = $run($other, [], ['username' => 'ok-user'] + $post, 'POST');
users_check($r['creates'] === 1 && ($r['flash'][0] ?? '') === 'ok', 'Handler unchanged in another workspace');
$r = $run($house, [], ['csrf' => 'forged'] + $post, 'POST');
users_check($r['status'] === 403 && $r['creates'] === 0, 'Forged CSRF still refused');

// ── Removing a teammate (Frankie, 2026-11-11): the row is kept, switched off and stamped ───────────
$team = [
    ['id' => 1, 'tenant_id' => 1, 'username' => 'boss', 'role' => 'admin'],
    ['id' => 5, 'tenant_id' => 1, 'username' => 'tess-the-tech', 'role' => 'tech'],
    ['id' => 9, 'tenant_id' => 2, 'username' => 'other-workspace-tech', 'role' => 'tech'],
];
$delete = ['csrf' => 'synthetic-csrf', 'action' => 'delete', 'id' => '5'];
$r = $run($house, [], $delete, 'POST', $team);
users_check(count($r['people']) === 3 && (int)$r['people'][5]['is_active'] === 0 && !empty($r['people'][5]['removed_at']),
    'Delete keeps the row, switches it off and stamps it');
users_check(($r['flash'][0] ?? '') === 'ok' && str_contains((string)$r['flash'][1], 'can no longer sign in to Milepost, including through 8 West ID'),
    'Delete says what it did');
users_check((int)$r['people'][1]['is_active'] === 1 && empty($r['people'][1]['removed_at']) && (int)$r['people'][9]['is_active'] === 1, 'Nobody else is touched');
$r = $run($house, [], ['id' => '9'] + $delete, 'POST', $team);
users_check((int)$r['people'][9]['is_active'] === 1 && empty($r['people'][9]['removed_at']), 'Another workspace\'s person cannot be removed from here');
$r = $run($house, [], ['id' => '1'] + $delete, 'POST', $team);
users_check(($r['flash'][0] ?? '') === 'err' && (int)$r['people'][1]['is_active'] === 1 && empty($r['people'][1]['removed_at']), 'An administrator cannot remove themself');
$r = $run($house, [], ['csrf' => 'forged'] + $delete, 'POST', $team);
users_check($r['status'] === 403 && empty($r['people'][5]['removed_at']), 'A forged request removes nobody');
$r = $run(['tenant_id' => 1, 'role' => 'tech'], [], $delete, 'POST', $team);
users_check($r['status'] === 403 && empty($r['people'][5]['removed_at']), 'A technician removes nobody');

// A removed person is listed apart, with the one thing that can be done.
$gone = $team;
$gone[1] += ['is_active' => 0, 'removed_at' => '2026-11-10 10:00:00'];
$gone[2] += ['is_active' => 0, 'removed_at' => '2026-11-10 10:00:00'];   // removed from the OTHER workspace
$r = $run($house, [], [], 'GET', $gone);
$teamTable = substr($r['html'], (int)strpos($r['html'], '<table class="grid users-grid"'));
$teamTable = substr($teamTable, 0, (int)strpos($teamTable, '</table>'));
$removedList = substr($r['html'], (int)strpos($r['html'], 'data-users-removed'));
users_check(!str_contains($teamTable, 'tess-the-tech') && str_contains($teamTable, 'boss'), 'A removed person is not on the team list');
users_check(str_contains($r['html'], 'data-users-removed') && str_contains($removedList, 'tess-the-tech')
    && str_contains($removedList, 'name="action" value="restore"') && str_contains($removedList, '>Let back in</button>'), 'They are listed under Removed people with Let back in');
users_check(!str_contains($r['html'], 'other-workspace-tech'), 'Another workspace\'s removed person is not listed');
users_check(!str_contains($run($house, [], [], 'GET', $team)['html'], 'data-users-removed'), 'No Removed people section when nobody was removed');

// Nothing else brings a removed person back: not Enable, not a new password, not a new address.
foreach ([['action' => 'toggle', 'is_active' => '1'], ['action' => 'reset', 'password' => str_repeat('p', 12)], ['action' => 'set_email', 'email' => 'new@example.test']] as $attempt) {
    $r = $run($house, [], ['csrf' => 'synthetic-csrf', 'id' => '5'] + $attempt, 'POST', $gone);
    users_check(($r['flash'][0] ?? '') === 'err' && str_contains((string)$r['flash'][1], 'was removed from the team')
        && (int)$r['people'][5]['is_active'] === 0 && !empty($r['people'][5]['removed_at']) && $r['emails'] === 0,
        'A removed person is not changed by ' . $attempt['action']);
}
// ...except Let back in, in their own workspace only.
$restore = ['csrf' => 'synthetic-csrf', 'action' => 'restore', 'id' => '5'];
$r = $run($house, [], $restore, 'POST', $gone);
users_check((int)$r['people'][5]['is_active'] === 1 && empty($r['people'][5]['removed_at']) && ($r['flash'][0] ?? '') === 'ok', 'Let back in clears the stamp and switches the account on');
users_check((int)$r['people'][9]['is_active'] === 0 && !empty($r['people'][9]['removed_at']), 'Let back in touches nobody else');
$r = $run($house, [], ['id' => '9'] + $restore, 'POST', $gone);
users_check((int)$r['people'][9]['is_active'] === 0 && !empty($r['people'][9]['removed_at']) && ($r['flash'][0] ?? '') === 'err', 'Another workspace\'s removed person cannot be let back in from here');
$r = $run($house, [], ['id' => '1'] + $restore, 'POST', $gone);
users_check(($r['flash'][0] ?? '') === 'err', 'Let back in on someone who was not removed says so');
// Ordinary Disable and Enable still work for people who were not removed.
$r = $run($house, [], ['csrf' => 'synthetic-csrf', 'action' => 'toggle', 'id' => '5', 'is_active' => '0'], 'POST', $team);
users_check((int)$r['people'][5]['is_active'] === 0 && empty($r['people'][5]['removed_at']) && ($r['flash'][1] ?? '') === 'User disabled.', 'Disable is still only Disable');

// Before the migration is applied the page still works, and Delete erases the row as it always did.
$r = $run($house, [], [], 'GET', $team, true);
users_check($r['status'] === 200 && str_contains($r['html'], 'tess-the-tech') && !str_contains($r['html'], 'data-users-removed'), 'Without the column the page opens as before');
$r = $run($house, [], $delete, 'POST', $team, true);
users_check(count($r['people']) === 2 && !isset($r['people'][5]) && ($r['flash'][1] ?? '') === 'User deleted.', 'Without the column Delete erases the row, as before');

echo "Users page: $count checks passed\n";
