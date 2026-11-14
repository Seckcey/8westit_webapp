<?php
/**
 * The client filter that stays across Alerts, Updates, Software and Network (lib/client_filter.php,
 * audit D, D12).
 *
 * Hermetic: the REAL source of lib/client_filter.php and of e() (lib/bootstrap.php) runs against SQLite in
 * memory, with a recording stand-in for the tenancy seam. No database server, no configuration. Names are
 * made up.
 *
 * What it proves:
 *   - ?client=<id> chooses one of the acting tenant's clients and remembers it for this sign-in;
 *   - another tenant's client, an unknown id, junk and a non-string are dropped and every client is shown;
 *   - ?client=all and an empty value show every client again and forget the choice;
 *   - client 0 (a page's own "Unassigned") is never remembered and leaves the memory as it was;
 *   - a page opened without ?client uses the memory, and says so (from_memory), so it can write it back
 *     into the address; a memory from another tenant, or of a client that is gone, is dropped;
 *   - the clients are read through the seam with the tenant bound as a parameter;
 *   - the chip, the "Show all clients" link, the address script and the picker are escaped.
 *
 *   php portal/tests/client_filter_test.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
if (!extension_loaded('pdo_sqlite')) { fwrite(STDERR, "pdo_sqlite is required\n"); exit(2); }

$checks = 0;
function cf_check(bool $ok, string $why): void { global $checks; if (!$ok) throw new RuntimeException($why); ++$checks; }

// ── stand-ins for the seam ──
$GLOBALS['test_tenant'] = 1;
$GLOBALS['test_sql'] = [];
function tenant_require(): int { return (int)$GLOBALS['test_tenant']; }
function db(): PDO {
    static $pdo;
    if ($pdo) return $pdo;
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('CREATE TABLE clients (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, name TEXT NOT NULL)');
    $pdo->exec("INSERT INTO clients VALUES (10, 1, 'Cedar Ridge Dental'), (20, 1, 'Harbor <b>&\"Law</b>'), (30, 2, 'Another MSP client')");
    return $pdo;
}
function tenant_query(PDO $pdo, string $sql, array $params = []): PDOStatement {
    $GLOBALS['test_sql'][] = [$sql, $params];
    $st = $pdo->prepare($sql); $st->execute($params); return $st;
}

$root = dirname(__DIR__);
$bootstrap = (string)file_get_contents($root . '/lib/bootstrap.php');
if (!preg_match('/^function e\(string \$s\): string\R\{\R.*?^\}/ms', $bootstrap, $encoder)) throw new RuntimeException('e() not found');
eval($encoder[0]);
$source = (string)file_get_contents($root . '/lib/client_filter.php');
cf_check(substr_count($source, "require_once __DIR__ . '/tenancy.php';") === 1, 'the helper loads the tenancy seam');
eval('?>' . str_replace(["require_once __DIR__ . '/tenancy.php';", 'declare(strict_types=1);'], '', $source));

$clients = mp_client_filter_clients();
cf_check(array_column($clients, 'id') === [10, 20], 'only the acting tenant\'s clients are offered: ' . json_encode($clients));
[$sql, $params] = $GLOBALS['test_sql'][0];
cf_check(str_contains($sql, 'FROM clients WHERE tenant_id = ?') && $params === [1], 'they are read through the seam, with the tenant bound');

// ── the pure rule ──
$r = static fn (array $get, $mem) => mp_client_filter_resolve($get, $mem, $clients, 1);
$cedar = ['id' => 10, 'name' => 'Cedar Ridge Dental'];
$memCedar = ['tenant' => 1, 'id' => 10];
cf_check($r(['client' => '10'], null) === ['client' => $cedar, 'remember' => $memCedar, 'from_memory' => false], 'a client of this tenant is chosen and remembered');
cf_check($r(['client' => '20'], $memCedar)['remember'] === ['tenant' => 1, 'id' => 20], 'a new choice replaces the memory');
foreach (['30' => 'another tenant\'s client', '99' => 'an unknown id', '10abc' => 'junk', '-10' => 'a negative', ' ' => 'a space', 'all' => 'all', '' => 'empty'] as $raw => $what) {
    cf_check($r(['client' => (string)$raw], $memCedar) === ['client' => null, 'remember' => null, 'from_memory' => false], "$what shows every client and forgets the choice");
}
cf_check($r(['client' => ['10']], $memCedar) === ['client' => null, 'remember' => null, 'from_memory' => false], 'a non-string is dropped');
cf_check($r(['client' => '0'], $memCedar) === ['client' => null, 'remember' => $memCedar, 'from_memory' => false], 'client 0 is the page\'s own and leaves the memory as it was');
cf_check($r(['client' => '0'], null)['remember'] === null, 'and never becomes the memory');
cf_check($r([], $memCedar) === ['client' => $cedar, 'remember' => $memCedar, 'from_memory' => true], 'no ?client: the memory is used, and the page is told so');
cf_check($r(['q' => 'chrome'], $memCedar)['client'] === $cedar, 'other parameters do not touch it');
cf_check($r([], ['tenant' => 2, 'id' => 10])['client'] === null && $r([], ['tenant' => 2, 'id' => 10])['remember'] === null, 'a memory from another tenant is dropped');
cf_check($r([], ['tenant' => 1, 'id' => 30])['remember'] === null, 'a memory of a client this tenant does not have is dropped');
cf_check($r([], ['tenant' => 1, 'id' => 99])['remember'] === null, 'a memory of a client that is gone is dropped');
cf_check($r([], 'garbage')['remember'] === null && $r([], null)['client'] === null, 'anything else in the session is ignored');
cf_check(mp_client_filter_resolve(['client' => '10'], null, $clients, 0)['client'] === null, 'without a tenant nothing is chosen');

// ── the session ──
$_SESSION = [];
$_GET = ['client' => '10'];
$f = mp_client_filter();
cf_check($f['client'] === $cedar && $_SESSION[MP_CLIENT_FILTER_SESSION_KEY] === $memCedar, 'a choice is remembered in the session');
$_GET = [];
$f = mp_client_filter();
cf_check($f['client'] === $cedar && $f['from_memory'] === true, 'the next list opens on it');
$_GET = ['client' => 'all'];
$f = mp_client_filter();
cf_check($f['client'] === null && !array_key_exists(MP_CLIENT_FILTER_SESSION_KEY, $_SESSION), 'Show all clients forgets it');
$_GET = ['client' => '30'];
mp_client_filter();
cf_check(!array_key_exists(MP_CLIENT_FILTER_SESSION_KEY, $_SESSION), 'another tenant\'s client is never remembered');
$GLOBALS['test_tenant'] = 2;
$_GET = ['client' => '10'];
cf_check(mp_client_filter()['client'] === null, 'tenant 1\'s client means nothing to tenant 2');
$_SESSION[MP_CLIENT_FILTER_SESSION_KEY] = $memCedar;
$_GET = [];
cf_check(mp_client_filter()['client'] === null && !array_key_exists(MP_CLIENT_FILTER_SESSION_KEY, $_SESSION), 'and tenant 1\'s memory is dropped for tenant 2');
$GLOBALS['test_tenant'] = 1;

// ── only Milepost's own pages change the memory (Sec-Fetch-Site) ──
foreach ([[null, true], ['', true], ['same-origin', true], ['SAME-ORIGIN', true], ['cross-site', false], ['same-site', false], ['none', false]] as [$header, $may]) {
    cf_check(mp_client_filter_may_remember($header) === $may, 'Sec-Fetch-Site ' . var_export($header, true) . ($may ? ' may' : ' may not') . ' change the memory');
}
$_SESSION = [MP_CLIENT_FILTER_SESSION_KEY => $memCedar];
$_SERVER['HTTP_SEC_FETCH_SITE'] = 'cross-site';
$_GET = ['client' => '20'];
$f = mp_client_filter();
cf_check($f['client']['id'] === 20 && $_SESSION[MP_CLIENT_FILTER_SESSION_KEY] === $memCedar, 'a link from another site shows its client on this page, and the memory stays as it was');
$_GET = ['client' => 'all'];
mp_client_filter();
cf_check($_SESSION[MP_CLIENT_FILTER_SESSION_KEY] === $memCedar, 'and it cannot clear the memory either');
$_SERVER['HTTP_SEC_FETCH_SITE'] = 'same-origin';
$_GET = ['client' => '20'];
mp_client_filter();
cf_check($_SESSION[MP_CLIENT_FILTER_SESSION_KEY] === ['tenant' => 1, 'id' => 20], 'Milepost\'s own pages change it');
unset($_SERVER['HTTP_SEC_FETCH_SITE']);

// ── addresses ──
cf_check(mp_client_filter_href('patches.php', null) === 'patches.php?client=all', 'Show all clients');
cf_check(mp_client_filter_href('software.php', 10, ['q' => 'chrome', 'app' => '', 'client' => '20']) === 'software.php?client=10&q=chrome', 'the page\'s own parameters are kept, empty ones and an old client dropped');
cf_check(mp_client_filter_href('https://evil.example/x.php', 10) === 'index.php?client=10' && mp_client_filter_href('../x.php', 10) === 'index.php?client=10', 'only a plain page name is used');

// ── the chip ──
$harbor = ['client' => ['id' => 20, 'name' => 'Harbor <b>&"Law</b>'], 'from_memory' => false, 'clients' => $clients];
$chip = mp_client_filter_chip($harbor, 'software.php', ['q' => 'a"b']);
cf_check(str_contains($chip, 'Client: <b>Harbor &lt;b&gt;&amp;&quot;Law&lt;/b&gt;</b>') && !str_contains($chip, '<b>&"'), 'the client\'s name is text');
cf_check(str_contains($chip, '<a class="client-filter-clear" href="software.php?client=all&amp;q=a%22b">Show all clients</a>'), 'Show all clients keeps the search');
cf_check(!str_contains($chip, '<script'), 'a choice made in the address needs no address script');
$remembered = mp_client_filter_chip(['client' => $cedar, 'from_memory' => true, 'clients' => $clients], 'patches.php', ['x' => '</script><b>']);
$expectedUrl = json_encode('patches.php?client=10&x=%3C%2Fscript%3E%3Cb%3E', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);
cf_check(str_contains($remembered, '<script>try{history.replaceState(history.state,"",' . $expectedUrl . ')}catch(e){}</script>')
    && substr_count($remembered, '</script>') === 1 && !str_contains($remembered, '&x='), 'a remembered choice is written into the address, encoded: ' . $remembered);
$pick = mp_client_filter_chip(['client' => null, 'from_memory' => false, 'clients' => $clients], 'patches.php', ['tab' => 'x"y', 'bad key' => 'z', 'client' => '10']);
cf_check(str_contains($pick, '<form method="get" class="client-filter client-filter-pick" action="patches.php">') && str_contains($pick, '<option value="all">All clients</option>')
    && str_contains($pick, '<option value="20">Harbor &lt;b&gt;&amp;&quot;Law&lt;/b&gt;</option>') && !str_contains($pick, '"30"'), 'every client of this tenant can be picked, as text');
cf_check(str_contains($pick, '<input type="hidden" name="tab" value="x&quot;y">') && !str_contains($pick, 'bad key') && !str_contains($pick, 'name="client" value'), 'the picker keeps the page\'s own parameters, safely');
cf_check(mp_client_filter_chip(['client' => null, 'from_memory' => false, 'clients' => $clients], 'software.php', [], false) === '', 'a page with its own picker prints nothing when every client is shown');
cf_check(mp_client_filter_chip(['client' => null, 'from_memory' => false, 'clients' => []], 'patches.php') === '', 'no clients, no picker');

echo "Client filter: $checks checks passed\n";
