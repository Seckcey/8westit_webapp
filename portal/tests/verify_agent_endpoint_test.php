<?php
/**
 * api/svc/verify_agent.php at the request level: the REAL endpoint and the real lib/rt_hello.php run in
 * a child process behind stand-in service auth, tenancy, policy and database. No MySQL, no network.
 *
 *   php portal/tests/verify_agent_endpoint_test.php
 *
 * What matters (docs/TERMINAL_USER_SHELL_DESIGN.md §6.1):
 *   - hello v2 ({agent_uid, rt_cred}) is accepted only for the right credential of that agent, never
 *     reads the token, and gives the same answer for an unknown uid and a wrong credential;
 *   - a wrong hello v2 credential changes nothing (it must not be a way to strip an agent's marker);
 *   - a raw-token hello from an agent that has rotated is refused, revokes the marker and is audited;
 *   - a raw-token hello from an older, unrotated agent still works exactly as before.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);

$count = 0;
function verify_check(bool $ok, string $why): void { global $count; if (!$ok) throw new RuntimeException($why); ++$count; }

$root = sys_get_temp_dir() . '/mp-verify-agent-' . bin2hex(random_bytes(8));
mkdir($root . '/public/api/svc', 0700, true); mkdir($root . '/lib', 0700);
copy(__DIR__ . '/../public/api/svc/verify_agent.php', $root . '/public/api/svc/verify_agent.php');
copy(__DIR__ . '/../lib/rt_hello.php', $root . '/lib/rt_hello.php');
copy(__DIR__ . '/../lib/capabilities.php', $root . '/lib/capabilities.php');
$written = ['public/api/svc/verify_agent.php', 'lib/rt_hello.php', 'lib/svc_auth.php', 'lib/policy.php', 'lib/tenancy.php', 'run.php'];
$written[] = 'lib/capabilities.php';
register_shutdown_function(static function () use ($root, $written): void {
    foreach ($written as $file) @unlink($root . '/' . $file);
    @rmdir($root . '/public/api/svc'); @rmdir($root . '/public/api'); @rmdir($root . '/public'); @rmdir($root . '/lib'); @rmdir($root);
});

file_put_contents($root . '/lib/svc_auth.php', <<<'PHP'
<?php
final class VerifyStmt {
    private array $params = [];
    public function __construct(private string $sql) {}
    public function execute(array $p): bool {
        $this->params = $p;
        $GLOBALS['T']['queries'][] = ['sql' => trim((string)preg_replace('/\s+/', ' ', $this->sql)), 'params' => $p];
        if (str_starts_with(ltrim($this->sql), 'UPDATE agents')) {
            foreach ($GLOBALS['FX']['agents'] as $i => $a) {
                if ((int)$a['id'] === (int)$p[1] && (int)$a['tenant_id'] === (int)$p[2] && $a['auth_token_hash'] === $p[3]) {
                    $GLOBALS['FX']['agents'][$i]['capabilities_json'] = $p[0];
                    $GLOBALS['T']['updated'][] = ['id' => (int)$a['id'], 'capabilities_json' => $p[0]];
                }
            }
        }
        return true;
    }
    public function fetch() {
        if (str_contains($this->sql, 'FOR UPDATE')) {
            // The locked re-read: the row as it is NOW. A fixture can say another writer changed
            // the cell between the first read and the lock ('locked_caps').
            foreach ($GLOBALS['FX']['agents'] as $a) {
                if (!empty($a['is_archived'])) continue;
                if ((int)$a['id'] === (int)$this->params[0] && (int)$a['tenant_id'] === (int)$this->params[1] && $a['auth_token_hash'] === $this->params[2]) {
                    return ['capabilities_json' => array_key_exists('locked_caps', $GLOBALS['FX']) ? $GLOBALS['FX']['locked_caps'] : $a['capabilities_json']];
                }
            }
            return false;
        }
        foreach ($GLOBALS['FX']['agents'] as $a) {
            if (!empty($a['is_archived'])) continue;
            if (str_contains($this->sql, 'WHERE agent_uid = ?') && $a['agent_uid'] === $this->params[0]) return $a;
            if (str_contains($this->sql, 'WHERE auth_token_hash = ?') && $a['auth_token_hash'] === $this->params[0]) return $a;
        }
        return false;
    }
}
function enforce_https(): void {}
function require_service(): void { if (empty($GLOBALS['FX']['signed'])) json_err('Service auth failed', 401); }
function read_json_body(): array { return $GLOBALS['FX']['body']; }
function db(): object {
    return new class {
        public function prepare(string $sql): VerifyStmt {
            if (!empty($GLOBALS['FX']['fail_update']) && str_starts_with(ltrim($sql), 'UPDATE agents')) throw new RuntimeException('synthetic write failure');
            return new VerifyStmt($sql);
        }
        public function beginTransaction(): bool { $GLOBALS['T']['queries'][] = ['sql' => 'BEGIN', 'params' => []]; $GLOBALS['TX'] = true; return true; }
        public function commit(): bool { $GLOBALS['T']['queries'][] = ['sql' => 'COMMIT', 'params' => []]; $GLOBALS['TX'] = false; return true; }
        public function rollBack(): bool { $GLOBALS['T']['queries'][] = ['sql' => 'ROLLBACK', 'params' => []]; $GLOBALS['TX'] = false; return true; }
        public function inTransaction(): bool { return !empty($GLOBALS['TX']); }
    };
}
function audit(?int $u, ?int $a, string $action, string $detail = ''): void {
    $GLOBALS['T']['audits'][] = ['agent' => $a, 'action' => $action, 'detail' => $detail];
}
function json_out($data, int $code = 200): void { $GLOBALS['T']['status'] = $code; $GLOBALS['T']['body'] = $data; exit; }
function json_err(string $msg, int $code = 400): void { $GLOBALS['T']['status'] = $code; $GLOBALS['T']['body'] = ['ok' => false, 'error' => $msg]; exit; }
PHP);
file_put_contents($root . '/lib/policy.php', "<?php\nfunction refresh_agent_policy_etag(int \$id): string { return 'etag-computed'; }\n");
file_put_contents($root . '/lib/tenancy.php', <<<'PHP'
<?php
function tenant_of_agent(array $a): int { return (int)$a['tenant_id']; }
function tenant_bind(int $t): void { $GLOBALS['T']['bound'][] = $t; }
PHP);
file_put_contents($root . '/run.php', <<<'PHP'
<?php
declare(strict_types=1);
set_error_handler(static function (int $no, string $msg): bool { $GLOBALS['T']['warnings'][] = $msg; return true; });
$GLOBALS['FX'] = json_decode((string)stream_get_contents(STDIN), true, 32, JSON_THROW_ON_ERROR);
$GLOBALS['T'] = ['status' => null, 'body' => null, 'audits' => [], 'queries' => [], 'updated' => [], 'bound' => [], 'warnings' => []];
$_SERVER['REQUEST_METHOD'] = $GLOBALS['FX']['method'];
register_shutdown_function(static function (): void {
    echo '__TEST_STATE__' . json_encode($GLOBALS['T'] + ['agents' => $GLOBALS['FX']['agents']]);
});
set_exception_handler(static function (Throwable $e): void { $GLOBALS['T']['threw'] = $e->getMessage(); });
require __DIR__ . '/public/api/svc/verify_agent.php';
PHP);

require_once __DIR__ . '/../lib/rt_hello.php';
$tokenOld = 'synthetic-older-agent-credential';        // an agent that never rotated (older build)
$tokenNew = 'synthetic-rotated-agent-credential';      // a 1.27.0 agent that rotated
$uidOld = '00000000-0000-4000-8000-000000000401';
$uidNew = '00000000-0000-4000-8000-000000000402';
$agents = [
    ['id' => 41, 'tenant_id' => 5, 'client_id' => 3, 'site_id' => null, 'site' => 'HQ', 'hostname' => 'OLD-PC', 'display_name' => 'Old PC',
     'policy_etag' => 'p-old', 'agent_uid' => $uidOld, 'auth_token_hash' => hash('sha256', $tokenOld), 'capabilities_json' => '["terminal"]', 'is_archived' => 0],
    ['id' => 42, 'tenant_id' => 5, 'client_id' => 3, 'site_id' => 9, 'site' => 'HQ', 'hostname' => 'NEW-PC', 'display_name' => 'New PC',
     'policy_etag' => '', 'agent_uid' => $uidNew, 'auth_token_hash' => hash('sha256', $tokenNew), 'capabilities_json' => '["terminal","token_rotated_v2"]', 'is_archived' => 0],
];
$run = static function (array $body, array $over = []) use ($root, $agents): array {
    $fx = $over + ['method' => 'POST', 'signed' => true, 'body' => $body, 'agents' => $agents];
    $pipes = [];
    $proc = proc_open([PHP_BINARY, $root . '/run.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) throw new RuntimeException('Child process unavailable');
    fwrite($pipes[0], json_encode($fx, JSON_THROW_ON_ERROR)); fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]); fclose($pipes[1]); $err = stream_get_contents($pipes[2]); fclose($pipes[2]);
    proc_close($proc);
    if ($err !== '' || !str_contains($out, '__TEST_STATE__')) throw new RuntimeException('Endpoint failed: ' . $err . substr($out, -600));
    return json_decode(explode('__TEST_STATE__', $out, 2)[1], true, 32, JSON_THROW_ON_ERROR);
};
$refused = ['ok' => false, 'error' => 'unknown token'];
$untouched = static fn(array $r): bool => $r['updated'] === [] && $r['audits'] === [] && $r['warnings'] === [];
$credNew = mp_rt_hello_cred(hash('sha256', $tokenNew), $uidNew);
$credOld = mp_rt_hello_cred(hash('sha256', $tokenOld), $uidOld);

// Gates before anything else.
$r = $run(['agent_uid' => $uidNew, 'rt_cred' => $credNew], ['signed' => false]);
verify_check($r['status'] === 401 && $r['queries'] === [], 'an unsigned call is refused before any lookup');
$r = $run(['agent_uid' => $uidNew, 'rt_cred' => $credNew], ['method' => 'GET']);
verify_check($r['status'] === 405 && $r['queries'] === [], 'a GET is refused before any lookup');

// Hello v2.
$r = $run(['agent_uid' => $uidNew, 'rt_cred' => $credNew]);
verify_check($r['status'] === 200 && $r['body']['ok'] === true && $r['body']['agent_id'] === 42 && $r['body']['tenant_id'] === 5 && $r['body']['hello'] === 2,
    'the right hello v2 credential is accepted for that agent');
verify_check($r['body']['policy_etag'] === 'etag-computed' && $r['bound'] === [5], 'the identity is the usual one (etag filled in, tenant bound)');
verify_check(count($r['queries']) === 1 && str_contains($r['queries'][0]['sql'], 'WHERE agent_uid = ? AND is_archived = 0')
    && $r['queries'][0]['params'] === [$uidNew] && $untouched($r), 'it looks the agent up by uid only, and changes nothing');
verify_check(!str_contains(json_encode($r['queries']), $tokenNew) && !str_contains(json_encode($r['body']), hash('sha256', $tokenNew)),
    'the token and its hash never appear in the lookup or the answer');
$r = $run(['agent_uid' => $uidOld, 'rt_cred' => $credOld]);
verify_check($r['body']['ok'] === true && $r['body']['agent_id'] === 41 && $r['body']['hello'] === 2, 'hello v2 also works for an agent without the marker');

$unknownUid = $run(['agent_uid' => '00000000-0000-4000-8000-000000000999', 'rt_cred' => $credNew]);
$wrongCred  = $run(['agent_uid' => $uidNew, 'rt_cred' => str_repeat('0', 64)]);
verify_check($unknownUid['body'] === $refused && $wrongCred['body'] === $refused && $unknownUid['status'] === $wrongCred['status'],
    'an unknown uid and a wrong credential get the same answer');
verify_check($untouched($wrongCred) && $wrongCred['agents'][1]['capabilities_json'] === '["terminal","token_rotated_v2"]',
    'a wrong hello v2 credential changes nothing: it cannot be used to strip an agent\'s marker');
foreach ([
    ['agent_uid' => $uidNew, 'rt_cred' => $credOld],                       // another agent's credential
    ['agent_uid' => $uidNew, 'rt_cred' => strtoupper($credNew)],           // upper-case hex
    ['agent_uid' => $uidNew, 'rt_cred' => hash('sha256', $tokenNew)],      // the token hash itself
    ['agent_uid' => $uidNew, 'rt_cred' => ['x']],                          // not a string
    ['agent_uid' => ['x'], 'rt_cred' => $credNew],
    ['agent_uid' => "bad uid'", 'rt_cred' => $credNew],
    ['rt_cred' => $credNew],                                              // no uid
    ['agent_uid' => $uidNew, 'rt_cred' => $credNew, 'token' => $tokenOld], // rt_cred present: judged on it alone
] as $i => $bad) {
    $r = $run($bad);
    if ($i === 7) { verify_check($r['body']['ok'] === true && $r['body']['agent_id'] === 42, 'a hello with rt_cred is judged on it alone, not on a token alongside'); continue; }
    verify_check($r['body'] === $refused && $untouched($r), "malformed or foreign hello v2 #$i is refused and changes nothing");
}
$archived = $agents; $archived[1]['is_archived'] = 1;
$r = $run(['agent_uid' => $uidNew, 'rt_cred' => $credNew], ['agents' => $archived]);
verify_check($r['body'] === $refused, 'an archived agent is refused');

// Hello v1 (raw token).
$r = $run(['token' => $tokenOld]);
verify_check($r['body']['ok'] === true && $r['body']['agent_id'] === 41 && $r['body']['hello'] === 1 && $untouched($r),
    'an older agent that never rotated still signs in with its token, as before');
$r = $run(['token' => implode('-', ['no', 'such', 'value'])]);   // assembled: not a real value
verify_check($r['body'] === $refused && $untouched($r), 'an unknown token is refused');
$r = $run([]);
verify_check($r['body'] === ['ok' => false, 'error' => 'missing token'], 'no token and no credential is refused');
$r = $run(['token' => ['x']]);
verify_check($r['body'] === ['ok' => false, 'error' => 'missing token'] && $r['warnings'] === [], 'a non-string token is refused without a warning');

$r = $run(['token' => $tokenNew]);
verify_check($r['body'] === $refused, 'a raw-token hello from a rotated agent is refused, like an unknown token');
verify_check($r['updated'] === [['id' => 42, 'capabilities_json' => '["terminal"]']], 'and the marker is revoked (only the marker)');
verify_check($r['audits'] === [['agent' => 42, 'action' => 'token_rotation_revoked', 'detail' => 'reason=raw_token_hello']], 'and it is audited, with no token in the row');
verify_check($r['bound'] === [5], 'under that agent\'s tenant');
$upd = array_values(array_filter($r['queries'], static fn($q) => str_starts_with($q['sql'], 'UPDATE agents')));
verify_check(count($upd) === 1 && $upd[0]['sql'] === 'UPDATE agents SET capabilities_json = ? WHERE id = ? AND tenant_id = ? AND auth_token_hash = ?'
    && $upd[0]['params'] === ['["terminal"]', 42, 5, hash('sha256', $tokenNew)], 'the revocation is scoped to that agent, tenant and token');

// The revocation is a read-modify-write under the agent's row lock, in one transaction.
$order = array_column($r['queries'], 'sql');
$lockSql = 'SELECT capabilities_json FROM agents WHERE id = ? AND tenant_id = ? AND auth_token_hash = ? AND is_archived = 0 FOR UPDATE';
verify_check(array_slice($order, 1) === ['BEGIN', $lockSql, $upd[0]['sql'], 'COMMIT'],
    'it begins a transaction, locks the row, writes, and commits, in that order');
$lockQ = array_values(array_filter($r['queries'], static fn($q) => $q['sql'] === $lockSql));
verify_check(count($lockQ) === 1 && $lockQ[0]['params'] === [42, 5, hash('sha256', $tokenNew)], 'the lock is taken on that agent, tenant and token only');

// The list written comes from the LOCKED row, and loses the v2 capabilities with the marker.
$r = $run(['token' => $tokenNew], ['locked_caps' => '["terminal","terminal_v2_capable","terminal_v2","token_rotated_v2","exec"]']);
verify_check($r['body'] === $refused && $r['updated'] === [['id' => 42, 'capabilities_json' => '["terminal","exec"]']],
    'the write is built from the row as it is under the lock: marker, terminal_v2 and terminal_v2_capable all go');
verify_check(count($r['audits']) === 1, 'and it is audited once');

// Another writer (a heartbeat) already revoked the marker between the first read and the lock.
$r = $run(['token' => $tokenNew], ['locked_caps' => '["terminal"]']);
verify_check($r['body'] === $refused && $r['updated'] === [] && $r['audits'] === [],
    'if the marker is already gone under the lock, nothing is written or audited, and the hello is still refused');
verify_check(array_slice(array_column($r['queries'], 'sql'), 1) === ['BEGIN', $lockSql, 'COMMIT'], 'and the transaction is closed');
$r = $run(['token' => $tokenNew], ['locked_caps' => null]);
verify_check($r['body'] === $refused && $r['updated'] === [] && $r['audits'] === [], 'an empty cell under the lock is treated the same way');

// A failed write rolls back and is not reported as a revocation.
$r = $run(['token' => $tokenNew], ['fail_update' => true]);
verify_check(($r['threw'] ?? null) === 'synthetic write failure' && $r['audits'] === [] && $r['updated'] === []
    && array_slice(array_column($r['queries'], 'sql'), -1) === ['ROLLBACK'] && ($r['body']['ok'] ?? null) !== true,
    'a write that fails is rolled back, is not audited, and the hello is not accepted');

$linux = ['os_name'=>'Linux', 'capabilities_json'=>'["linux_realtime_ws","linux_terminal","linux_terminal_key","token_rotated_v2"]'] + $agents[1];
$r = $run(['token'=>$tokenNew], ['agents'=>[$linux]]);
verify_check($r['body'] === $refused && $r['updated'][0]['capabilities_json'] === '["linux_realtime_ws"]', 'a raw Linux hello revokes the marker and terminal readiness');
$linux['capabilities_json'] = '["linux_realtime_ws"]';
$r = $run(['token'=>$tokenNew], ['agents'=>[$linux]]);
verify_check($r['body'] === $refused && $untouched($r), 'a repeated raw Linux hello is also refused');
$r = $run(['agent_uid'=>$uidNew, 'rt_cred'=>$credNew], ['agents'=>[$linux]]);
verify_check($r['body']['ok'] && $r['body']['hello'] === 2, 'Linux can authenticate with its derived credential');
echo "verify_agent endpoint: $count checks passed\n";
