<?php
/**
 * Phase 1.6 slice 3 — RT-first dispatch orchestration: portal unit tests. CLI only. HERMETIC and
 * DB-FREE.
 *
 *   php portal/tests/job_dispatch_test.php
 *
 * lib/job_dispatch.php requires only the pure lib/jobs.php and takes injectable RT probes, so this
 * proves the whole decision tree with fakes and a capture-only PDO double: the pre-claimed online
 * mint, the delivered path, the guarded demotion on non-delivery (SAME row, never a second mint),
 * the offline shapes (bare queue_job style vs tool_invoke's explicit poll+link), and the option
 * passthrough (tool link + timeout reach the dispatch callable).
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once dirname(__DIR__) . '/lib/jobs.php';
require_once dirname(__DIR__) . '/lib/job_dispatch.php';

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

/* ── The capture double (same pattern as jobs_lib_test). ────────────────────────────────────── */
final class CaptureStmt extends PDOStatement
{
    public array $rec;
    private CapturePdo $pdo;
    public function __construct(CapturePdo $pdo, string $sql)
    {
        $this->pdo = $pdo;
        $this->rec = ['sql' => $sql, 'params' => null];
    }
    public function execute(?array $params = null): bool
    {
        $this->rec['params'] = $params;
        $this->pdo->executed[] = $this->rec;
        return true;
    }
}
final class CapturePdo extends PDO
{
    public array $executed = [];
    public string $insertId = '55';
    public function __construct() {}
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new CaptureStmt($this, $query);
    }
    public function lastInsertId(?string $name = null): string|false
    {
        return $this->insertId;
    }
}
function sqlnorm(string $sql): string { return trim(preg_replace('/\s+/', ' ', $sql)); }

$online  = static fn (int $aid): bool => true;
$offline = static fn (int $aid): bool => false;

/* ── A. Online + delivered: pre-claimed mint, one statement, path realtime. ─────────────────── */
$pdo = new CapturePdo();
$calls = [];
$deliver = static function ($aid, $jid, $type, $payload, $timeout, $tool) use (&$calls) {
    $calls[] = func_get_args();
    return ['delivered' => true];
};
$r = mp_job_dispatch_rt($pdo, 7, 3, 'powershell', 'Get-Date', [], $online, $deliver);
t('A: result is realtime', $r === ['job_id' => 55, 'via' => 'realtime', 'path' => 'realtime']);
t('A: exactly one statement (the pre-claimed mint, no demotion)', count($pdo->executed) === 1);
t('A: mint is pre-claimed RT', strpos($pdo->executed[0]['sql'], "'running',NOW(),NOW(),'realtime'") !== false);
t('A: dispatch got the minted id + payload', $calls[0][0] === 7 && $calls[0][1] === 55 && $calls[0][3] === 'Get-Date');
t('A: no tool/timeout by default', $calls[0][4] === null && $calls[0][5] === null);

/* ── B. Online + NOT delivered: guarded demotion of the SAME row, path rt_fallback. ─────────── */
$pdo = new CapturePdo();
$r = mp_job_dispatch_rt($pdo, 7, 3, 'cmd', 'ipconfig', [], $online, static fn () => []);
t('B: result is rt_fallback on the polling floor', $r === ['job_id' => 55, 'via' => 'poll', 'path' => 'rt_fallback']);
t('B: two statements — mint then demotion, never a second mint', count($pdo->executed) === 2
    && strpos($pdo->executed[0]['sql'], 'INSERT INTO jobs') === 0
    && sqlnorm($pdo->executed[1]['sql']) === "UPDATE jobs SET status='queued', picked_at=NULL, delivered_via='poll' WHERE id=? AND status='running'");
t('B: the demotion targets the minted row', $pdo->executed[1]['params'] === [55]);

/* ── C. Offline, classic queue_job shape: bare four-column mint. ────────────────────────────── */
$pdo = new CapturePdo();
$r = mp_job_dispatch_rt($pdo, 7, 3, 'powershell', 'x', [], $offline, static function () {
    throw new RuntimeException('dispatch must never be called offline');
});
t('C: result is poll', $r === ['job_id' => 55, 'via' => 'poll', 'path' => 'poll']);
t('C: bare mint (DB defaults; queued_at stays NULL)',
    sqlnorm($pdo->executed[0]['sql']) === 'INSERT INTO jobs (agent_id, created_by, job_type, payload) VALUES (?,?,?,?)');

/* ── D. Offline, tool_invoke shape: explicit poll + tool link. ──────────────────────────────── */
$pdo = new CapturePdo();
mp_job_dispatch_rt($pdo, 7, 3, 'powershell', 'x',
    ['tool_action_id' => 'flush_dns', 'timeout_secs' => 300, 'offline_explicit_poll' => true],
    $offline, static fn () => []);
t('D: offline tool mint keeps the explicit poll + link shape',
    sqlnorm($pdo->executed[0]['sql'])
    === "INSERT INTO jobs (agent_id, created_by, job_type, payload, delivered_via, tool_action_id) VALUES (?,?,?,?,'poll',?)");

/* ── E. Online tool dispatch: link on the mint AND the push; timeout forwarded. ─────────────── */
$pdo = new CapturePdo();
$calls = [];
mp_job_dispatch_rt($pdo, 7, 3, 'powershell', 'x',
    ['tool_action_id' => 'flush_dns', 'timeout_secs' => 300],
    $online, static function (...$a) use (&$calls) { $calls[] = $a; return ['delivered' => true]; });
t('E: RT mint carries the tool link', strpos($pdo->executed[0]['sql'], 'tool_action_id') !== false
    && $pdo->executed[0]['params'] === [7, 3, 'powershell', 'x', 'flush_dns']);
t('E: dispatch got timeout + tool', $calls[0][4] === 300 && $calls[0][5] === 'flush_dns');

/* ── F. The injected online probe is authoritative (no global RT calls in tests). ───────────── */
$probed = [];
$probe = static function (int $aid) use (&$probed): bool { $probed[] = $aid; return false; };
mp_job_dispatch_rt(new CapturePdo(), 42, null, 'cmd', '', [], $probe, static fn () => []);
t('F: the probe is consulted with the agent id', $probed === [42]);

echo "\n";
if ($FAIL > 0) { echo "PHASE 1.6.3 DISPATCH TESTS FAILED: $FAIL of " . ($PASS + $FAIL) . " failed.\n"; exit(1); }
echo "PHASE 1.6.3 DISPATCH TESTS PASSED: all $PASS checks passed.\n";
exit(0);
