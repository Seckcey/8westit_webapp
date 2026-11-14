<?php
/**
 * users.php, invite first: runs the real page in a child process behind a synthetic admitted session
 * (stubbed render, tenancy and account helpers; SQLite in memory). Checks what each workspace is shown.
 * Changes no decision: the POST handler is exercised to prove it still runs as before.
 */
declare(strict_types=1);
require_once __DIR__ . '/page_head_standin.php';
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
          ->execute([$r['id'], $r['tenant_id'], $r['username'], '', $r['email'] ?? null, $r['role'], $r['is_active'] ?? 1, null]);
        if (isset($r['removed_at'])) $p->prepare('UPDATE users SET removed_at = ? WHERE id = ?')->execute([$r['removed_at'], $r['id']]);
    }
    return $p;
}
function audit(...$args): void { $GLOBALS['audits'][] = $args[2] . ' ' . ($args[3] ?? ''); }
function set_password(int $id, string $password): void { $GLOBALS['passwords'][] = $id; }
function time_ago(?string $utc): string { return 'never'; }
function mp_name_initials(string $name): string { return strtoupper(substr(trim($name), 0, 1)) ?: '?'; }
function suite_issuer_base_url(): string { return 'https://id.example.test'; }
function layout_header(...$args): void {}
function layout_footer(...$args): void {}
PHP . "
" . page_head_source());
file_put_contents($root . '/lib/tenancy.php', <<<'PHP'
<?php
const MP_SINGLE_TENANT_ID = 1;
function tenant_require(): int { return (int)$GLOBALS['test_user']['tenant_id']; }
// "test_break" names a piece of SQL whose statement fails, as a database that went away would.
function tenant_query(PDO $p, string $sql, array $args): PDOStatement {
    if (($GLOBALS['test_break'] ?? '') !== '' && str_contains($sql, $GLOBALS['test_break'])) throw new RuntimeException('database went away');
    $s = $p->prepare($sql); $s->execute($args); return $s;
}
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
$removalAt = strpos($realAccounts, '/** Is this database error "that column is not there"?');
if ($removalAt === false) throw new RuntimeException('The removal helpers are missing from lib/user_accounts.php');
file_put_contents($root . '/lib/user_accounts.php', "\n" . substr($realAccounts, $removalAt), FILE_APPEND);
file_put_contents($root . '/run.php', <<<'PHP'
<?php
$input = json_decode(base64_decode($argv[1]), true, 16, JSON_THROW_ON_ERROR);
$GLOBALS['test_user'] = $input['user'] + ['id' => 1, 'username' => 'synthetic'];
$GLOBALS['test_rows'] = $input['rows']; $GLOBALS['creates'] = 0; $GLOBALS['emails'] = 0;
$GLOBALS['test_no_removed'] = !empty($input['no_removed']);
$GLOBALS['test_break'] = (string)($input['break'] ?? ''); $GLOBALS['audits'] = []; $GLOBALS['passwords'] = [];
$_SESSION = $input['session']; $_POST = $input['post']; $_SERVER['REQUEST_METHOD'] = $input['method'];
register_shutdown_function(static function (): void {
    $people = [];
    foreach (db()->query('SELECT * FROM users ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $row) $people[(int)$row['id']] = $row;
    echo "\n__TEST_STATE__" . json_encode(['status' => http_response_code() ?: 200, 'creates' => $GLOBALS['creates'],
        'emails' => $GLOBALS['emails'], 'flash' => $_SESSION['mp_flash'] ?? null, 'people' => $people, 'audits' => $GLOBALS['audits'],
        'passwords' => $GLOBALS['passwords']]);
});
require __DIR__ . '/public/users.php';
PHP);
$run = static function (array $user, array $session = [], array $post = [], string $method = 'GET', array $rows = [], bool $no_removed = false, string $break = '') use ($root): array {
    $arg = base64_encode(json_encode(compact('user', 'session', 'post', 'method', 'rows', 'no_removed', 'break'), JSON_THROW_ON_ERROR));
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
users_check(str_contains($r['html'], '<h1>Team</h1>'), 'Page head keeps its title, as the one h1 on the page');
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
    ['id' => 5, 'tenant_id' => 1, 'username' => 'tess-the-tech', 'role' => 'tech', 'email' => 'tess@example.test'],
    ['id' => 6, 'tenant_id' => 1, 'username' => 'dana-disabled', 'role' => 'tech', 'is_active' => 0],
    ['id' => 9, 'tenant_id' => 2, 'username' => 'other-workspace-tech', 'role' => 'tech'],
];
$same = static fn(array $r, int $id, int $active, bool $removed): bool
    => isset($r['people'][$id]) && (int)$r['people'][$id]['is_active'] === $active && !empty($r['people'][$id]['removed_at']) === $removed;
$logged = static fn(array $r, string $action): int => count(array_filter($r['audits'], static fn(string $a): bool => str_starts_with($a, $action . ' ')));
$delete = ['csrf' => 'synthetic-csrf', 'action' => 'delete', 'id' => '5'];
$r = $run($house, [], $delete, 'POST', $team);
users_check(count($r['people']) === 4 && $same($r, 5, 0, true), 'Delete keeps the row, switches it off and stamps it');
users_check(($r['flash'][0] ?? '') === 'ok' && str_contains((string)$r['flash'][1], 'can no longer sign in to Milepost, including through 8 West ID'),
    'Delete says what it did');
users_check($logged($r, 'user_delete') === 1, 'A removal is logged once');
users_check($same($r, 1, 1, false) && $same($r, 9, 1, false), 'Nobody else is touched');

// Nothing is logged or confirmed when nobody was removed.
foreach (['9' => 'another workspace\'s person', '999' => 'a number that is nobody', '1' => 'the administrator themself'] as $id => $who) {
    $r = $run($house, [], ['id' => $id] + $delete, 'POST', $team);
    users_check(($r['flash'][0] ?? '') === 'err' && !str_contains((string)$r['flash'][1], 'Removed.') && $logged($r, 'user_delete') === 0
        && count($r['people']) === 4 && $same($r, 9, 1, false) && $same($r, 1, 1, false), "Delete on $who removes nobody, says so, and logs nothing");
}
$r = $run($house, [], ['csrf' => 'forged'] + $delete, 'POST', $team);
users_check($r['status'] === 403 && $same($r, 5, 1, false) && $logged($r, 'user_delete') === 0, 'A forged request removes nobody');
$r = $run(['tenant_id' => 1, 'role' => 'tech'], [], $delete, 'POST', $team);
users_check($r['status'] === 403 && $same($r, 5, 1, false), 'A technician removes nobody');

// A removed person is listed apart, with the one thing that can be done.
$gone = $team;
$gone[1] += ['is_active' => 0, 'removed_at' => '2026-11-10 10:00:00'];
$gone[3] += ['is_active' => 0, 'removed_at' => '2026-11-10 10:00:00'];   // removed from the OTHER workspace
$r = $run($house, [], $delete, 'POST', $gone);
users_check(($r['flash'][0] ?? '') === 'err' && str_contains((string)$r['flash'][1], 'Nobody was removed') && $logged($r, 'user_delete') === 0,
    'Delete on someone already removed removes nobody and logs nothing');
$r = $run($house, [], [], 'GET', $gone);
$teamTable = substr($r['html'], (int)strpos($r['html'], '<table class="grid users-grid"'));
$teamTable = substr($teamTable, 0, (int)strpos($teamTable, '</table>'));
$removedList = substr($r['html'], (int)strpos($r['html'], 'data-users-removed'));
users_check(!str_contains($teamTable, 'tess-the-tech') && str_contains($teamTable, 'boss'), 'A removed person is not on the team list');
users_check(str_contains($r['html'], 'data-users-removed') && str_contains($removedList, 'tess-the-tech')
    && str_contains($removedList, 'name="action" value="restore"') && str_contains($removedList, '>Put back on the team</button>'),
    'They are listed under Removed people with Put back on the team');
users_check(!str_contains($r['html'], 'other-workspace-tech'), 'Another workspace\'s removed person is not listed');
users_check(!str_contains($run($house, [], [], 'GET', $team)['html'], 'data-users-removed'), 'No Removed people section when nobody was removed');

// Nothing else brings a removed person back: not Enable, not a new password, not a new address.
$attempts = [['action' => 'toggle', 'is_active' => '1'], ['action' => 'reset', 'password' => str_repeat('p', 12)], ['action' => 'set_email', 'email' => 'new@example.test']];
foreach ($attempts as $attempt) {
    $r = $run($house, [], ['csrf' => 'synthetic-csrf', 'id' => '5'] + $attempt, 'POST', $gone);
    users_check(($r['flash'][0] ?? '') === 'err' && str_contains((string)$r['flash'][1], 'was removed from the team')
        && $same($r, 5, 0, true) && $r['emails'] === 0 && $r['audits'] === [], 'A removed person is not changed by ' . $attempt['action']);
    $r = $run($house, [], ['csrf' => 'synthetic-csrf', 'id' => '999'] + $attempt, 'POST', $gone);
    users_check(($r['flash'][0] ?? '') === 'err' && str_contains((string)$r['flash'][1], 'not on this team') && $r['emails'] === 0,
        $attempt['action'] . ' on a number that is nobody says so instead of claiming success');
}
// Adding them again is answered with "put them back", whatever the letters' case, and adds nobody.
$add = ['csrf' => 'synthetic-csrf', 'action' => 'add', 'password' => 'x'];
foreach ([['username' => 'tess-the-tech', 'email' => 'someone.else@example.test'], ['username' => 'TESS-The-Tech', 'email' => 'someone.else@example.test'],
          ['username' => 'brand-new-name', 'email' => 'tess@example.test'], ['username' => 'brand-new-name', 'email' => 'Tess@Example.TEST']] as $again) {
    $r = $run($house, [], $again + $add, 'POST', $gone);
    users_check($r['creates'] === 0 && ($r['flash'][0] ?? '') === 'err' && str_contains((string)$r['flash'][1], 'was removed from the team')
        && ($r['flash'][2] ?? '') === 'add' && count($r['people']) === 4, 'A removed person is not added again as ' . $again['username'] . ' / ' . $again['email']);
}
$r = $run($house, [], ['username' => 'really-new', 'email' => 'really.new@example.test'] + $add, 'POST', $gone);
users_check($r['creates'] === 1 && ($r['flash'][0] ?? '') === 'ok', 'Somebody else can still be added');
$r = $run($other, [], ['username' => 'tess-the-tech', 'email' => 'tess@example.test'] + $add, 'POST', $gone);
users_check($r['creates'] === 1, 'A person removed from one workspace does not block that name in another on this page');

// Put back on the team: the stamp is cleared, and the account stays switched off.
$restore = ['csrf' => 'synthetic-csrf', 'action' => 'restore', 'id' => '5'];
$r = $run($house, [], $restore, 'POST', $gone);
users_check($same($r, 5, 0, false) && ($r['flash'][0] ?? '') === 'ok' && str_contains((string)$r['flash'][1], 'still switched off')
    && $logged($r, 'user_restore') === 1, 'Put back on the team clears the stamp, leaves the account switched off, and is logged');
users_check($same($r, 9, 0, true), 'It touches nobody else');
foreach (['9' => 'another workspace\'s removed person', '1' => 'someone who was not removed', '999' => 'a number that is nobody'] as $id => $who) {
    $r = $run($house, [], ['id' => $id] + $restore, 'POST', $gone);
    users_check(($r['flash'][0] ?? '') === 'err' && $logged($r, 'user_restore') === 0 && $same($r, 9, 0, true) && $same($r, 1, 1, false),
        "Put back on $who changes nothing and logs nothing");
}
// Someone who was Disabled before being removed does not come back enabled.
$r = $run($house, [], ['id' => '6'] + $delete, 'POST', $team);
users_check($same($r, 6, 0, true), 'A disabled person can be removed');
$disabledThenRemoved = $team;
$disabledThenRemoved[2]['removed_at'] = '2026-11-10 10:00:00';
$r = $run($house, [], ['id' => '6'] + $restore, 'POST', $disabledThenRemoved);
users_check($same($r, 6, 0, false), 'Put back, they are still disabled: nobody is enabled by being put back');
// Enable is then its own step, and ordinary Disable is still only Disable.
$r = $run($house, [], ['csrf' => 'synthetic-csrf', 'action' => 'toggle', 'id' => '6', 'is_active' => '1'], 'POST', $team);
users_check($same($r, 6, 1, false) && ($r['flash'][1] ?? '') === 'Access turned back on. They can open Milepost again.', 'Enable works for a person who is on the team');
$r = $run($house, [], ['csrf' => 'synthetic-csrf', 'action' => 'toggle', 'id' => '5', 'is_active' => '0'], 'POST', $team);
users_check($same($r, 5, 0, false) && ($r['flash'][1] ?? '') === 'Access turned off. They can no longer open Milepost.', 'Disable is still only Disable');

// ── The list: a person a row, and one Manage menu that holds what the row's buttons held ───────────
$r = $run($house, [], [], 'GET', $team);
$html = $r['html'];
$teamTable = substr($html, (int)strpos($html, '<table class="grid users-grid"'));
$teamTable = substr($teamTable, 0, (int)strpos($teamTable, '</table>'));
$n = static fn(string $needle): int => substr_count($teamTable, $needle);
users_check(str_contains($teamTable, '<th>Person</th><th>Role</th><th>Last signed in</th>') && !str_contains($teamTable, '<th>Status</th>')
    && !str_contains($teamTable, '<th>Sign-in email</th>') && !str_contains($teamTable, '<th>Actions</th>'), 'Three columns and the menu');
users_check($n('data-users-manage') === 2 && $n('<summary class="btn-sm btn-ghost" aria-label="Manage ') === 2, 'One Manage menu a row for everyone else, named for its person');
users_check(str_contains($teamTable, 'aria-label="Manage tess-the-tech"') && str_contains($teamTable, 'aria-label="Manage dana-disabled"'), 'The menu says whose it is');
users_check($n('<span class="users-avatar" aria-hidden="true">') === 3, 'Initials beside each name, hidden from a screen reader that already hears the name');
users_check($n('name="action" value="toggle"') === 2 && $n('name="action" value="delete"') === 2, 'Turn off and Remove are offered for everyone but the signed-in administrator');
// Your own row: nothing that could lock you out is offered, and it points at where your own account is changed.
$own = substr($teamTable, (int)strpos($teamTable, '<span class="tag">you</span>'));
$own = substr($own, 0, (int)strpos($own, '</tr>'));
users_check(!str_contains($teamTable, 'aria-label="Manage boss"') && !str_contains($own, 'data-users-manage') && !str_contains($own, '<form')
    && !str_contains($own, 'data-reset-toggle') && !str_contains($own, 'data-email-toggle'), 'Your own row has no menu and no form');
users_check(substr_count($own, '<a class="btn-sm btn-ghost" href="account.php" data-users-own>My preferences</a>') === 1 && $n('data-users-own') === 1,
    'It links to My preferences, and only your own row does');
users_check(!str_contains($teamTable, 'id="reset-row-1"') && !str_contains($teamTable, 'id="email-row-1"') && !str_contains($teamTable, 'name="id" value="1"'),
    'No row and no hidden field anywhere in the list carries your own number');
users_check($n('data-reset-toggle="') === 2 && $n('data-email-toggle="') === 2 && $n('class="reset-row"') === 2 && $n('class="email-row"') === 2,
    'Everyone else has a password row and an email row of their own');
users_check($n(' hidden>') === 4 && $n('name="action" value="set_email"') === 2 && $n('name="action" value="reset"') === 2, 'Both rows start closed, and are the forms they were');
users_check($n('>Turn off access</button>') === 1 && $n('>Turn access back on</button>') === 1 && $n('<span class="tag">Access off</span>') === 1,
    'Someone whose access is off says so beside the name, and their menu offers to turn it back on');
users_check($n('<input type="hidden" name="is_active" value="0">') === 1 && $n('<input type="hidden" name="is_active" value="1">') === 1, 'The switch still posts the state it asks for, never a flip');
users_check($n('>Remove from the team</button>') === 2 && $n('data-confirm-delete') === 2
    && $n('They are signed out and cannot sign in to Milepost again, by password or through 8 West ID, until someone puts them back.') === 2, 'Remove says what it does, where it is chosen');
users_check($n('<div class="small muted users-quiet">tess@example.test</div>') === 1 && $n('<div class="small muted users-quiet">No sign-in email</div>') === 2,
    'What a person signs in with is under their name; someone with no address says so');
users_check($n('>Not yet</td>') === 3 && !str_contains($teamTable, 'Never signed in'), 'Someone who has not signed in reads "Not yet"');
users_check($n('Can manage users, keys, and settings') === 1 && $n('Can view all clients and run approved actions') === 2, 'Each role still says what it may do');
users_check(!str_contains($teamTable, 'other-workspace-tech'), 'Another workspace\'s person is not on the list');
users_check(str_contains($html, 'Roles are set in 8 West ID.') && str_contains($html, 'choose Manage, then Turn off access')
    && str_contains($html, 'choose Manage, then Remove from the team') && str_contains($html, 'remove them in 8 West ID'), 'The page says how to take someone off the team');
users_check(preg_match_all('/<form method="post"/', $teamTable) === 8, 'Eight forms in the list: two switches, two removals, two emails, two passwords');
users_check(substr_count($teamTable, 'name="csrf" value="synthetic-csrf"') === 8, 'Every one of them carries the request token');

// ── Your own account cannot be changed from this page (the server refuses; hiding is not the rule) ──
$ownReset = ['csrf' => 'synthetic-csrf', 'action' => 'reset', 'id' => '1', 'password' => str_repeat('p', 12)];
$ownEmail = ['csrf' => 'synthetic-csrf', 'action' => 'set_email', 'id' => '1', 'email' => 'new.address@example.test'];
foreach ([$house, $other] as $who) {
    $where = 'workspace ' . $who['tenant_id'];
    $r = $run($who, [], $ownReset, 'POST', $team);
    users_check(($r['flash'][0] ?? '') === 'err' && str_contains((string)$r['flash'][1], "can't set your own backup password") && $r['passwords'] === [] && $r['audits'] === [],
        "A new password for your own account is refused, set nowhere and not logged ($where)");
    $r = $run($who, [], ['password' => 'short'] + $ownReset, 'POST', $team);
    users_check(str_contains((string)($r['flash'][1] ?? ''), "can't set your own backup password") && $r['passwords'] === [], "It is refused before the password is even looked at ($where)");
    $r = $run($who, [], $ownEmail, 'POST', $team);
    users_check(($r['flash'][0] ?? '') === 'err' && str_contains((string)$r['flash'][1], "can't change your own sign-in email") && $r['emails'] === 0 && $r['audits'] === [],
        "A new sign-in email for your own account is refused, saved nowhere and not logged ($where)");
    $r = $run($who, [], ['email' => ''] + $ownEmail, 'POST', $team);
    users_check(($r['flash'][0] ?? '') === 'err' && str_contains((string)$r['flash'][1], "can't change your own sign-in email") && $r['emails'] === 0, "Clearing it is refused the same way ($where)");
}
$r = $run($house, [], $ownEmail, 'POST', $gone, false, 'SELECT removed_at FROM users WHERE tenant_id');
users_check(str_contains((string)($r['flash'][1] ?? ''), "can't change your own sign-in email") && $r['emails'] === 0, 'It is refused whatever else the page can or cannot check');
// Everyone else is as before.
$r = $run($house, [], ['id' => '5'] + $ownReset, 'POST', $team);
users_check(($r['flash'] ?? null) === ['ok', 'Password reset.'] && $r['passwords'] === [5] && $logged($r, 'password_reset') === 1, 'A backup password is still set for someone else, once, and logged');
$r = $run($house, [], ['id' => '5'] + $ownEmail, 'POST', $team);
users_check(($r['flash'][0] ?? '') === 'ok' && $r['emails'] === 1 && $logged($r, 'user_set_email') === 1, 'A sign-in email is still saved for someone else');
$r = $run($house, [], ['id' => '5', 'password' => 'short'] + $ownReset, 'POST', $team);
users_check(str_contains((string)($r['flash'][1] ?? ''), 'at least 10 characters') && $r['passwords'] === [], 'A short password for someone else is still turned down for its length');
$r = $run(['tenant_id' => 1, 'role' => 'tech'], [], ['id' => '5'] + $ownReset, 'POST', $team);
users_check($r['status'] === 403 && $r['passwords'] === [], 'A technician still sets nobody\'s password');
$pageSource = (string)file_get_contents(__DIR__ . '/../public/users.php');
$handlers = substr($pageSource, 0, (int)strpos($pageSource, '// PRG'));
users_check(substr_count($handlers, "if (\$id === (int)\$user['id']) {") === 4, 'All four actions on one person refuse your own number first: switch, password, email, removal');
// The backup-password item is in the menu in every workspace. Hiding it where a local password cannot
// sign in is an identity decision that has not been made, so this page does not make it.
$r = $run($other, [], [], 'GET', $team);
users_check(str_contains($r['html'], 'aria-label="Manage other-workspace-tech"') && str_contains($r['html'], '>Set backup password</button>')
    && !str_contains($r['html'], 'tess-the-tech') && !str_contains($r['html'], 'data-users-backup'), 'Another workspace sees its own person, with the same menu, and still no add form');
// Words that went with the old buttons are gone from the page.
$source = (string)file_get_contents(__DIR__ . '/../public/users.php');
users_check(!preg_match('/>(Disable|Enable|Delete|Reset password)<|Use Enable|can Disable|Confirm delete/', $source), 'The page no longer says Disable, Enable, Delete or Reset password');

// ── Never erase, and fail closed ───────────────────────────────────────────────────────────────────
// Before the migration: the page opens, Disable still works, and Delete removes nobody. It does NOT erase.
$r = $run($house, [], [], 'GET', $team, true);
users_check($r['status'] === 200 && str_contains($r['html'], 'tess-the-tech') && !str_contains($r['html'], 'data-users-removed'), 'Without the column the page opens as before');
$r = $run($house, [], $delete, 'POST', $team, true);
users_check(count($r['people']) === 4 && isset($r['people'][5]) && (int)$r['people'][5]['is_active'] === 1 && ($r['flash'][0] ?? '') === 'err'
    && str_contains((string)$r['flash'][1], 'needs a database update') && $logged($r, 'user_delete') === 0, 'Without the column Delete erases nobody, removes nobody, and says why');
$r = $run($house, [], ['csrf' => 'synthetic-csrf', 'action' => 'toggle', 'id' => '5', 'is_active' => '0'], 'POST', $team, true);
users_check((int)$r['people'][5]['is_active'] === 0 && ($r['flash'][1] ?? '') === 'Access turned off. They can no longer open Milepost.', 'Without the column Disable still works');
$r = $run($house, [], $restore, 'POST', $team, true);
users_check(($r['flash'][0] ?? '') === 'err', 'Without the column nobody can be put back, because nobody was removed');

// The check for the column fails for some other reason (the database went away): nobody is changed.
$columnCheck = 'SELECT removed_at FROM users WHERE tenant_id';
$r = $run($house, [], $delete, 'POST', $team, false, $columnCheck);
users_check(count($r['people']) === 4 && $same($r, 5, 1, false) && ($r['flash'][0] ?? '') === 'err' && str_contains((string)$r['flash'][1], 'could not check')
    && $logged($r, 'user_delete') === 0, 'A failed column check erases nobody and removes nobody');
foreach ($attempts as $attempt) {
    $r = $run($house, [], ['csrf' => 'synthetic-csrf', 'id' => '5'] + $attempt, 'POST', $gone, false, $columnCheck);
    users_check(($r['flash'][0] ?? '') === 'err' && str_contains((string)$r['flash'][1], 'could not check') && $same($r, 5, 0, true) && $r['emails'] === 0,
        'A failed column check lets ' . $attempt['action'] . ' reach nobody');
}
$r = $run($house, [], $restore, 'POST', $gone, false, $columnCheck);
users_check($same($r, 5, 0, true) && ($r['flash'][0] ?? '') === 'err', 'A failed column check puts nobody back');

// The read of one person's state fails: Enable, Reset password and the email box reach nobody.
$stateCheck = 'SELECT removed_at FROM users WHERE id';
foreach ($attempts as $attempt) {
    $r = $run($house, [], ['csrf' => 'synthetic-csrf', 'id' => '5'] + $attempt, 'POST', $gone, false, $stateCheck);
    users_check(($r['flash'][0] ?? '') === 'err' && str_contains((string)$r['flash'][1], 'could not check') && $same($r, 5, 0, true) && $r['emails'] === 0
        && $r['audits'] === [], 'A failed read of a person\'s state lets ' . $attempt['action'] . ' reach nobody (a removed person stays removed)');
}
// The removal itself fails: nothing is logged or confirmed.
$r = $run($house, [], $delete, 'POST', $team, false, 'UPDATE users SET is_active = 0, removed_at');
users_check($same($r, 5, 1, false) && ($r['flash'][0] ?? '') === 'err' && str_contains((string)$r['flash'][1], 'could not be removed') && $logged($r, 'user_delete') === 0,
    'A removal that fails is not logged or confirmed');
// The read behind "add again" fails: nobody is added.
$r = $run($house, [], ['username' => 'really-new', 'email' => 'really.new@example.test'] + $add, 'POST', $gone, false, 'removed_at IS NOT NULL');
users_check($r['creates'] === 0 && ($r['flash'][0] ?? '') === 'err', 'A failed read behind Add adds nobody');
// The page's source erases no person at all.
$source = (string)file_get_contents(__DIR__ . '/../public/users.php');
users_check(preg_match('/DELETE\s+FROM\s+users/i', $source) === 0 && preg_match('/DELETE\s+FROM\s+users/i', $realAccounts) === 0, 'Neither the page nor its helpers contain a statement that erases a person');

echo "Users page: $count checks passed\n";
