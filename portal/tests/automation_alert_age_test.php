<?php
/** DB-free UTC/config boundaries and real automatic-intake recheck. */
declare(strict_types=1);
$ageConfig = [];
function cfg(string $key, mixed $default = null): mixed { global $ageConfig; return $key === 'automation' ? $ageConfig : $default; }
require_once __DIR__ . '/../lib/automation_alert_age.php';
require_once __DIR__ . '/fixtures/tenant_context_memo.php';
$checks = 0;
function age_check(bool $ok, string $name): void { global $checks; if (!$ok) throw new RuntimeException($name); $checks++; }
$now = strtotime('2026-11-16 12:00:00 UTC');
date_default_timezone_set('America/Los_Angeles');
age_check(automation_max_alert_age_min() === 360, 'existing config inherits six hours');
age_check(automation_alert_age_cutoff($now) === '2026-11-16 06:00:00', 'cutoff remains UTC independently of host timezone');
age_check(automation_alert_age_eligible(['opened_at' => '2026-11-16 06:00:00'], $now), 'exact cutoff is eligible');
age_check(!automation_alert_age_eligible(['opened_at' => '2026-11-16 05:59:59'], $now), 'one second older is skipped');
age_check(automation_alert_age_eligible(['opened_at' => '2026-11-16 11:59:59'], $now), 'recent alert is eligible');
$aged = ['opened_at' => '2026-11-16 05:00:00'];
age_check(automation_alert_age_deferred_eligible($aged, '2026-11-16 10:59:59', $now, 360), 'never-started predecessor before expiry permits a late admission');
age_check(automation_alert_age_deferred_eligible($aged, '2026-11-16 11:00:00', $now, 360), 'a queue created exactly at expiry was still fresh');
age_check(!automation_alert_age_deferred_eligible($aged, '2026-11-16 11:00:01', $now, 360), 'a prior over-age queue spends the single late admission');
age_check(!automation_alert_age_deferred_eligible($aged, null, $now, 360), 'an old alert without queue history cannot enter');
age_check(!automation_alert_age_deferred_eligible(['opened_at'=>'invalid'], '2026-11-16 11:00:00', $now, 360), 'invalid alert dates cannot gain an exemption');
age_check(!automation_alert_age_deferred_eligible($aged, '2026-11-16 05:30:01', $now, 30), 'the configured shorter window governs prior admissions');
foreach (['', 'not a date', '2026-02-30 12:00:00', '2026-11-16 12:00:00 private', null] as $invalid) {
    age_check(!automation_alert_age_eligible(['opened_at' => $invalid], $now), 'unmeasurable age is not autonomously selected');
}
foreach ([0, -1, true, false, [], 'bad', null] as $invalid) {
    $ageConfig = ['max_alert_age_min' => $invalid];
    age_check(automation_max_alert_age_min() === 360, 'malformed or nonpositive configuration uses the default');
}
$ageConfig = ['max_alert_age_min' => '30'];
age_check(automation_alert_age_cutoff($now) === '2026-11-16 11:30:00', 'positive configured minutes are honored');
$ageConfig = [];

// Load the actual automatic intake with inert dependencies; return an old row even if SQL would
// exclude it, then age a second candidate between selection and the protected final intake pass.
$root = sys_get_temp_dir() . '/mp-age-intake-' . bin2hex(random_bytes(8));
if (!mkdir($root, 0700)) throw new RuntimeException('Unable to create intake fixture');
try {
    copy(__DIR__ . '/../lib/westy_automatic_queue.php', $root . '/westy_automatic_queue.php');
    foreach(['ai_staff.php','westy_stop.php','westy_routes.php','westy_queue_policy.php'] as $file)copy(__DIR__.'/../lib/'.$file,$root.'/'.$file);
    // The actual age helper is already loaded above; do not redeclare it through a second path.
    file_put_contents($root . '/automation_alert_age.php', '<?php');
    file_put_contents($root . '/westy_adaptive.php', '<?php');
    require $root . '/westy_automatic_queue.php';
    $phase = 0; $selected = []; $candidateSql = ''; $candidateParams = []; $pauseReads = [];
    final class AgeTestPDO extends PDO {
        public function __construct() {}
        public function inTransaction(): bool { return true; }
        public function getAttribute(int $attribute): mixed {
            if ($attribute !== PDO::ATTR_DRIVER_NAME) throw new LogicException('Unexpected fixture attribute');
            return 'mysql';
        }
    }
    final class AgeTestRows {
        public function __construct(private array $rows = [], private mixed $column = false) {}
        public function fetchAll(int $mode = PDO::FETCH_ASSOC): array { return $this->rows; }
        public function fetchColumn(): mixed { return $this->column; }
    }
    function tenant_require(): int { return 1; }
    function westy_policy_read(PDO $pdo, bool $lock = false): array { return ['revision' => 1, 'capabilities' => ['alert_automation' => true, 'diagnostics' => true, 'automatic_diagnostics' => true]]; }
    function westy_queue_enabled(): bool { return true; }
    function westy_queue_active(PDO $pdo): ?array { return null; }
    function westy_intake_state(PDO $pdo, bool $lock = false): array { return ['stopped' => false, 'revision' => 1, 'after_alert_id' => 0]; }
    function ai_tenant_readiness(int $tenant): array { return ['ready' => true]; }
    function westy_policy_user_level(PDO $pdo, int $id, string $level): string { return 'auto'; }
    // S1: the automatic queue's owner is the named sponsor, never a personal preference.
    function westy_sponsor_active(PDO $pdo, bool $lock = false): ?array { return ['user_id' => 1]; }
    function tenant_query(PDO $pdo, string $sql, array $params = []): AgeTestRows {
        global $candidateSql, $candidateParams, $phase, $pauseReads;
        if(str_contains($sql,'FROM ai_staff_members')){$e=new PDOException('Pre-S3 fixture');$e->errorInfo=['42S02',1146,'absent'];throw $e;}
        if (str_contains($sql,'FROM client_autonomy_policies')) {
            $pauseReads[]=[$phase,$params,str_ends_with($sql,' FOR UPDATE')];
            $e=new PDOException('Pre-S4 fixture'); $e->errorInfo=['42S02',1146,'absent']; throw $e;
        }
        if (str_contains($sql, 'SELECT id,westy_permission')) return new AgeTestRows([['id' => 1, 'westy_permission' => 'auto']]);
        if (str_contains($sql, 'SELECT al.id FROM alerts')) { $candidateSql = $sql; $candidateParams = $params; return new AgeTestRows([1, 2, 3]); }
        if (preg_match('/\b(?:UPDATE|DELETE)\s+alerts\b/i', $sql)) throw new RuntimeException('Intake must leave alerts untouched');
        return new AgeTestRows();
    }
    function westy_queue_alert(PDO $pdo, int $id): array {
        global $phase;
        return ['alert' => ['id' => $id, 'rule_key' => 'cpu', 'suite_customer_id' => 'synthetic',
            'opened_at' => gmdate('Y-m-d H:i:s', time() - ($id === 2 || ($id === 3 && $phase === 1) ? 21601 : 60))],
            'agent' => ['id' => 1, 'client_id' => 1]];
    }
    function westy_adaptive_intake_ready(PDO $pdo, array $agent): bool { return true; }
    function westy_queue_readiness(PDO $pdo, array $context, bool $live = false): array { return []; }
    function mp_active_tenant_write(PDO $pdo, int $tenant, callable $fn): mixed {
        global $phase;
        age_check(ai_tenant_context_memo_scope() instanceof ArrayObject, 'the final intake transaction has a request memo');
        $phase = 1;
        return $fn();
    }
    function westy_policy_allows(PDO $pdo, string $capability): bool { return true; }
    function westy_intake_update(PDO $pdo, int $revision, int $cursor, bool $stopped): void {}
    function westy_queue_start(PDO $pdo, int $user, array $ids, string $request, bool $automatic = false): array { global $selected; $selected = $ids; return ['id' => 1]; }
    function westy_workflow_uuid(): string { return 'synthetic-request'; }
    function westy_queue_event(PDO $pdo, array $queue, string $event, string $reason, int $user): void {}
    $result = westy_automatic_queue_start(new AgeTestPDO());
    age_check(ai_tenant_context_memo_scope() === null, 'the intake memo is released after reservation');
    age_check($result === ['id' => 1] && $selected === [1], 'old selection and a candidate aged before final intake cannot start a queue');
    age_check($pauseReads === [[0,[1,1],false],[1,[1,1],true],[1,[1,1],true]],
        'one preview read per client and a fresh locked read for each candidate in the admission transaction');
    age_check(str_contains($candidateSql, 'al.opened_at>=?') && str_contains($candidateSql,'LIMIT 50')
        && $candidateParams === [1,1,0,1,$candidateParams[4],$candidateParams[4],360,1,1]
        && abs(strtotime($candidateParams[4].' UTC')-(time()-21600))<=2, 'both bounded SQL age branches bind the same UTC cutoff and cursor');
} finally {
    foreach (['westy_automatic_queue.php', 'automation_alert_age.php', 'westy_adaptive.php','ai_staff.php','westy_stop.php','westy_routes.php','westy_queue_policy.php'] as $file) { if (is_file($root . '/' . $file)) unlink($root . '/' . $file); }
    rmdir($root);
}
echo "AUTOMATION ALERT AGE TESTS PASSED: $checks checks\n";
