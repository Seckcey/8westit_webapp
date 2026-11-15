<?php
/** PR 1 pure contracts. No bootstrap/config, database, admission or job execution. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../lib/script_runs.php';

$checks = 0;
function sr_check(bool $ok, string $name): void
{
    global $checks;
    if (!$ok) throw new RuntimeException($name);
    $checks++;
}
function sr_throws(callable $call, string $name): void
{
    try { $call(); } catch (InvalidArgumentException | LogicException | JsonException $e) { sr_check(true, $name); return; }
    throw new RuntimeException('Expected refusal: ' . $name);
}

// Inclusion does not load a config/bootstrap or initialize tenant/approval/runtime state.
sr_check(!defined('APP_ROOT') && !function_exists('db') && !function_exists('cfg'), 'standalone include is inert');
sr_check(script_run_target_ids([2, '1', 2]) === [1, 2], 'strict sorted deduplicated IDs');
sr_check(script_run_target_ids([1]) === [1], 'one target');
sr_check(count(script_run_target_ids(range(1, 500))) === 500, '500 targets');
sr_throws(fn() => script_run_target_ids([]), 'zero targets');
sr_throws(fn() => script_run_target_ids(range(1, 501)), '501 targets');
foreach ([0, -1, true, 1.5, null, '01', '1e2', ' 1', '1 ', '4294967296', [], '1 OR 1=1'] as $bad) {
    sr_throws(fn() => script_run_target_ids([$bad]), 'invalid target');
}
sr_check(script_run_id('4294967295') === 4294967295, 'uint32 upper bound');
sr_check(script_run_approval_id('18446744073709551615') === '18446744073709551615', 'exact unsigned BIGINT decision identity');
sr_throws(fn() => script_run_approval_id('18446744073709551616'), 'oversized approval identity');
sr_check(script_run_options([]) === ['offline_policy' => 'wait', 'concurrency_limit' => 10,
    'deadline_seconds' => 86400, 'pilot_agent_id' => null], 'defaults');
foreach ([['offline_policy' => 'later'], ['concurrency_limit' => 0], ['concurrency_limit' => 26],
    ['concurrency_limit' => '10'], ['deadline_seconds' => 300], ['deadline_seconds' => '3600'],
    ['concurrency_limit' => null], ['body' => 'raw']] as $bad) {
    sr_throws(fn() => script_run_options($bad), 'invalid option');
}
foreach ([3600, 14400, 86400, 604800] as $seconds) {
    sr_check(script_run_options(['deadline_seconds' => $seconds])['deadline_seconds'] === $seconds, 'deadline choice');
}

$user = ['id' => 7, 'tenant_id' => 1, 'role' => 'admin', 'is_active' => 1, 'suite_subject' => 'synthetic-person',
    'full_name' => 'Morgan Example', 'password_hash' => 'excluded', 'token' => 'excluded'];
$actor = script_run_actor_snapshot(1, $user);
sr_check($actor['id'] === 7 && count($actor) === 5 && !str_contains(script_run_canonical_json($actor), 'excluded'), 'actor whitelist');
sr_check(script_run_actor_snapshot(1, array_replace($user, ['role' => 'tech']))['role'] === 'tech', 'snapshot can preserve tech identity without granting permission');
foreach ([['tenant_id' => 2], ['role' => 'viewer'], ['is_active' => 0]] as $change) {
    sr_throws(fn() => script_run_actor_snapshot(1, array_replace($user, $change)), 'invalid actor');
}

$fp = str_repeat('a', 64);
$script = ['id' => 3, 'tenant_id' => 1, 'name' => 'Synthetic script', 'description' => 'Fixture only',
    'language' => 'powershell', 'platform' => 'windows', 'version' => 4, 'risk_level' => 'low', 'body' => "Write-Output 'hello'\r\n"];
$approval = ['id' => 9, 'tenant_id' => 1, 'subject_type' => 'script', 'subject_id' => 3, 'decision' => 'approved',
    'fingerprint' => $fp, 'decided_by' => 7, 'decided_at' => '2026-11-15 10:00:00', 'approver_name' => 'Morgan Example'];
$snapshot = script_run_script_snapshot(1, $script, $approval, $fp);
sr_check($snapshot['script_body'] === $script['body'] && $snapshot['script_sha256'] === hash('sha256', $script['body']), 'exact bytes including CRLF are frozen');
sr_check($snapshot['script_sha256'] !== script_run_script_snapshot(1,
    array_replace($script,['body'=>str_replace("\r\n","\n",$script['body'])]),$approval,$fp)['script_sha256'], 'body-byte changes change frozen hash');
sr_check(json_decode($snapshot['approval_snapshot_json'], true)['decision_id'] === '9', 'approval evidence frozen');
sr_check(script_run_script_snapshot(1, array_replace($script, ['tenant_id' => null]), $approval, $fp) === $snapshot, 'built-in catalog accepted as snapshot input');
foreach ([['tenant_id' => 2], ['language' => 'bash'], ['version' => 0], ['name' => str_repeat('x', 161)], ['body' => "x\0y"]] as $change) {
    sr_throws(fn() => script_run_script_snapshot(1, array_replace($script, $change), $approval, $fp), 'bad script snapshot');
}
foreach ([['tenant_id' => 2], ['subject_id' => 4], ['subject_type' => 'schedule'], ['decision' => 'rejected'],
    ['fingerprint' => str_repeat('b', 64)], ['decided_at' => '2026-02-30 10:00:00']] as $change) {
    sr_throws(fn() => script_run_script_snapshot(1, $script, array_replace($approval, $change), $fp), 'bad approval snapshot');
}
$agent = ['id' => 1, 'tenant_id' => 1, 'client_id' => 2, 'site_id' => null, 'group_id' => null,
    'agent_uid' => 'synthetic-device', 'hostname' => 'Fixture PC', 'auth_token_hash' => str_repeat('c', 64), 'token' => 'excluded'];
$target = script_run_target_snapshot(1, $agent, 'Synthetic client');
sr_check($target['computer_name'] === 'Fixture PC' && $target['client_id_snapshot'] === 2, 'computer snapshot retains labels');
sr_check(!str_contains(script_run_canonical_json($target), $agent['auth_token_hash']) && !isset($target['token']), 'credential source not retained');
sr_check($target['credential_sha256'] !== script_run_credential_sha256('replacement-device', $agent['auth_token_hash']), 'UID changes binding');
sr_check($target['credential_sha256'] !== script_run_credential_sha256($agent['agent_uid'], str_repeat('d', 64)), 'token reset changes binding');
sr_check($target['credential_sha256'] !== hash('sha256', $agent['agent_uid'] . $agent['auth_token_hash']), 'purpose-separated credential digest');
sr_throws(fn() => script_run_target_snapshot(2, $agent, 'Foreign'), 'foreign target refused');

$target2 = script_run_target_snapshot(1, array_replace($agent, ['id' => 2]), 'Synthetic client');
$hash = script_run_request_sha256($snapshot, [$target, $target2], []);
$reversedSnapshot = array_reverse($snapshot, true);
sr_check($hash === script_run_request_sha256($reversedSnapshot, [$target2, $target], script_run_options([])), 'request canonical across map and target ordering/defaults');
sr_check($hash !== script_run_request_sha256($snapshot, [$target], []), 'target selection changes hash');
sr_check($hash !== script_run_request_sha256(array_replace($snapshot, ['script_version' => 5]), [$target, $target2], []), 'version changes hash');
sr_check($hash !== script_run_request_sha256($snapshot, [$target, $target2], ['concurrency_limit' => 1]), 'options change hash');
sr_check($hash !== script_run_request_sha256($snapshot, [$target, $target2], [], ['use_latest' => true]), 'explicit version selection changes hash');
sr_throws(fn() => script_run_request_sha256($snapshot, [$target, $target], []), 'duplicate snapshots refused');
sr_throws(fn() => script_run_request_sha256($snapshot, [$target], ['pilot_agent_id' => 2]), 'unselected pilot refused');
sr_throws(fn() => script_run_canonical_json(['value' => new stdClass()]), 'object refused');
sr_throws(fn() => script_run_canonical_json(['value' => 1.5]), 'float refused');
sr_throws(fn() => script_run_canonical_json(['value' => "\xff"]), 'invalid UTF-8 refused');
$nested = []; for ($i = 0; $i < 18; $i++) $nested = [$nested];
sr_throws(fn() => script_run_canonical_json($nested), 'excess depth refused');
$key = '01234567-89ab-4def-8123-456789abcdef';
$run = ['tenant_id' => '1', 'created_by' => '7', 'request_key' => $key, 'request_sha256' => $hash];
sr_check(script_run_idempotency_matches($run, 1, 7, $key, $hash), 'same accepted request');
foreach ([['tenant_id' => 2], ['created_by' => 8], ['created_by' => null], ['request_sha256' => str_repeat('0', 64)]] as $change) {
    sr_check(!script_run_idempotency_matches(array_replace($run, $change), 1, 7, $key, $hash), 'request ownership conflict');
}
sr_throws(fn() => script_run_request_key('bad-key'), 'malformed request key');
foreach ([['done', 0, 'succeeded'], ['done', 1, 'failed'], ['error', 0, 'failed'], ['error', -2, 'failed'],
    ['error', -3, 'failed'], ['done', null, 'unknown'], ['error', null, 'unknown']] as [$status, $exit, $expected]) {
    sr_check(script_run_result_state($status, $exit) === $expected, 'nullable result vocabulary');
}
sr_throws(fn() => script_run_result_state('running', null), 'nonterminal result refused');

foreach ([[0,0,0,false], [0,1,0,true], [4,1,0,true], [9,2,0,false], [17,3,0,true]] as [$s,$f,$u,$expected]) {
    sr_check(script_run_should_pause($s,$f,$u) === $expected, 'initial threshold');
}
foreach ([1=>5, 4=>5, 5=>5, 240=>5, 251=>6, 500=>10] as $remaining=>$floor) {
    sr_check(script_run_resume_floor($remaining) === $floor, 'frozen floor boundary');
    sr_check(!script_run_should_pause(0,$floor-1,0,$floor), 'failures below floor wait');
    sr_check(script_run_should_pause(0,$floor,0,$floor), 'failures at floor pause');
    sr_check(!script_run_should_pause(0,0,2,$floor), 'two unknowns wait');
    sr_check(script_run_should_pause(0,0,3,$floor), 'three unknowns pause without any receipt');
}
sr_check(!script_run_should_pause(100,2,2,5), 'successes do not advance bad-outcome floor');
sr_check(script_run_should_pause(100,3,2,5), 'failures plus unknowns advance floor');
sr_check(script_run_should_pause(100,0,3,10), 'third unknown independent of percentage and floor');
sr_check(!script_run_should_pause(0,1,0,5), 'no immediate one-failure repause');
sr_throws(fn() => script_run_resume_floor(0), 'no remainder continuation');
sr_throws(fn() => script_run_should_pause(-1,0,0), 'negative counts refused');
sr_throws(fn() => script_run_should_pause(501,0,0), 'unbounded counts refused');

// Audit collaborator double verifies same connection, explicit tenant and required storage contract.
final class ScriptRunAuditPDO extends PDO
{
    public bool $active = false;
    public function __construct() {}
    public function inTransaction(): bool { return $this->active; }
}
$scope = 1; $auditCalls = [];
function tenant_require(): int
{
    global $scope;
    if ($scope === null) throw new LogicException('missing scope');
    return $scope;
}
function mp_audit_write(PDO $pdo, ?int $tenantId, ?int $userId, ?int $agentId, string $action,
    string $detail = '', ?string $ip = null, bool $tenantColumnRequired = false): void
{
    global $auditCalls;
    $auditCalls[] = [$pdo, $tenantId, $userId, $agentId, $action, $detail, $tenantColumnRequired];
}
$pdo = new ScriptRunAuditPDO();
sr_throws(fn() => script_run_audit($pdo,7,null,'created',['run_id'=>1]), 'audit requires transaction');
$pdo->active = true;
script_run_audit($pdo,7,null,'created',['run_id'=>1,'selected'=>2]);
sr_check($auditCalls[0] === [$pdo,1,7,null,'script_run_created','{"run_id":1,"selected":2}',true], 'same PDO, tenant and required audit storage');
sr_throws(fn() => script_run_audit($pdo,7,null,'created',['run_id'=>1,'script_body'=>'excluded']), 'audit refuses body');
sr_throws(fn() => script_run_audit($pdo,7,null,'created',['run_id'=>1,'output'=>'excluded']), 'audit refuses output');
sr_throws(fn() => script_run_audit($pdo,7,null,'unknown_event',['run_id'=>1]), 'audit event allowlist');
$oversizedFacts = array_fill_keys(['run_id','job_id','script_id','source_run_id','actor_id','creator_id','admission_revision',
    'selected','runnable','skipped','remaining','failed','unknown','succeeded','received','evaluated','review_epoch','floor','revision','rows'],4294967295);
$oversizedFacts['script_sha256'] = $fp;
$oversizedFacts['approval_fingerprint'] = $fp;
sr_throws(fn() => script_run_audit($pdo,7,null,'created',$oversizedFacts), 'audit cannot silently truncate material');
$scope = null;
sr_throws(fn() => script_run_audit($pdo,7,null,'created',['run_id'=>1]), 'audit refuses missing scope');
sr_check(count($auditCalls) === 1, 'refused audit calls write nothing');
echo "SCRIPT RUN FOUNDATION TESTS PASSED ($checks checks)\n";
