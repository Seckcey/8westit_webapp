<?php
/** Real alert reservation against a human decision or policy save, in the disposable CI repair fixture. */
declare(strict_types=1);
require_once __DIR__ . '/automation_standing_race_cases.php';

$base = (string)getenv('MILEPOST_TEST_DB_NAME');
if (PHP_SAPI !== 'cli' || getenv('CI') !== 'true' || getenv('MILEPOST_TEST_DB_ALLOW_DROP') !== 'YES'
    || !in_array(getenv('MILEPOST_TEST_DB_HOST'), ['localhost', '127.0.0.1'], true)
    || !preg_match('/\Amilepost_[a-z0-9_]*test[a-z0-9_]*\z/D', $base)) exit(2);

if (($argv[1] ?? '') === 'request') {
    [, , $root, $action, $position] = $argv;
    if (dirname($root) !== sys_get_temp_dir() || !preg_match('/\Amp-repair-[a-f0-9]{12}\z/D', basename($root))) exit(2);
    require_once __DIR__ . '/westy_s1_fixture.php';
    require $root . '/lib/westy_diag_driver.php';
    tenant_bind(1);
    $pdo = db();
    if (!preg_match('/\A' . preg_quote($base, '/') . '_repair_[a-f0-9]{6}\z/D', $pdo->query('SELECT DATABASE()')->fetchColumn())) exit(2);
    $fp = automation_approval_current_fingerprint('automation', 1);
    $GLOBALS['s1_fixture_user'] = $pdo->query('SELECT * FROM users WHERE id=1 AND tenant_id=1')->fetch();
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['csrf'=>'synthetic-s1-csrf'];
    $request = match ($action) {
        'reject' => static fn() => automation_approval_record('automation', 1, 'rejected', 'Operator review', 1, $fp)['ok'],
        'lower' => static fn() => automation_standing_set_by_admin($pdo, 'low', 1)['ok'],
        'dispatch' => static function (): bool {
            $result = automation_dispatch_candidate(1, ['id'=>1, 'agent_id'=>1]);
            if (!in_array($result['reason'], ['fired', 'approval_blocked'], true)) {
                throw new RuntimeException('Unexpected dispatch result: ' . $result['reason']);
            }
            return $result['ok'];
        },
    };
    standing_race_participant($pdo, $position === 'first', $request);
    return;
}

if (($argv[1] ?? '') !== '--standing' || !in_array($argv[2] ?? '', ['reject-dispatch','dispatch-reject','lower-dispatch','dispatch-lower'], true)) exit(2);
[$first, $second] = explode('-', $argv[2]);
define('WESTY_PRESTATE_TEST_BOOTSTRAP', true);
require __DIR__ . '/repair_execution_mysql_test.php';
// The full repair fixture starts with a case. This race exercises the ordinary sessionless alert dispatcher.
$p->exec('DELETE FROM westy_alert_workflows WHERE alert_id=1');
$p->exec("UPDATE westy_diag_sessions SET status='done',closed_at=UTC_TIMESTAMP() WHERE id=1");
$p->exec("ALTER TABLE automation_approval_decisions ADD note VARCHAR(500), ADD decided_by INT UNSIGNED,
    ADD decided_at DATETIME DEFAULT CURRENT_TIMESTAMP");
$command = static fn(string $action) => [PHP_BINARY, __FILE__, 'request', $root, $action];
[$firstOk, $secondOk] = standing_race_pair($p, $schema, $command($first), $command($second), 'check');
$reserved = $first === 'dispatch';
check($firstOk && $secondOk === $reserved, "$first then $second observes the committed decision");
$counts = $other->query('SELECT (SELECT COUNT(*) FROM jobs), (SELECT COUNT(*) FROM automation_runs),
    (SELECT COUNT(*) FROM automation_run_outcomes), (SELECT COUNT(*) FROM repair_executions)')->fetch(PDO::FETCH_NUM);
check(array_map('intval', $counts) === array_fill(0, 4, (int)$reserved), 'all reservation records follow the winning order');
if ($reserved) {
    $linked = $other->query("SELECT COUNT(*) FROM jobs j JOIN automation_runs r ON r.job_id=j.id
        JOIN automation_run_outcomes o ON o.automation_run_id=r.id JOIN repair_executions e ON e.job_id=j.id
        WHERE r.automation_id=1 AND r.alert_id=1 AND j.status='queued'")->fetchColumn();
    check((int)$linked === 1, 'one queued job is linked to the run, outcome and repair');
}
check(repair_test_policy_audits($other) === ($reserved ? ['automation#1 script#1 item=standing script=standing rev=1'] : []),
    'only a committed reservation audited the policy');
$rejected = $first === 'reject' || $second === 'reject';
$history = automation_approval_decisions_for('automation', 1);
check(array_column($history, 'decision') === ($rejected ? ['rejected'] : []), 'only the human recorder wrote a rejection');
$policy = automation_standing_read($other);
check($policy['max_risk'] === ($rejected ? 'medium' : 'low') && (int)$policy['revision'] === ($rejected ? 1 : 2),
    'the saved ceiling and revision are current');
$next = automation_dispatch_candidate(1, ['id'=>1, 'agent_id'=>1]);
check(!$next['ok'] && $next['reason'] === 'approval_blocked', 'the next real reservation sees the committed rejection or lower ceiling');
echo "PASS $first against $second ($pass checks)\n";
