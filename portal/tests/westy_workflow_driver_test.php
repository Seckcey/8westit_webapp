<?php
/** Execute the real driver against isolated provider/transport fixtures; no application config or network. */
declare(strict_types=1);
function westy_repair_step(PDO $pdo, array $session): bool { return false; }
function westy_queue_item_for_session(PDO $pdo,int $sid): ?array { return null; }
function westy_queue_session_can_dispatch(PDO $pdo,int $sid): bool { return true; }
function westy_adaptive_has_stages(PDO $pdo,int $sid):bool{return false;} // Historical pre-v3 fixture.
// Policy persistence/revocation is exercised by the real MySQL suite; this
// transport/provider fixture models the pre-policy permission boundary.
function westy_policy_allows(PDO $pdo,string $capability):bool{return true;}
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../lib/westy_workflow_policy.php';
$root = sys_get_temp_dir() . '/mp-westy-driver-' . bin2hex(random_bytes(8));
mkdir($root, 0700, true);
copy(__DIR__ . '/../lib/westy_diag_driver.php', $root . '/westy_diag_driver.php');
foreach (['ai.php','tenancy.php','realtime.php','job_dispatch.php','westy_failure.php','westy_diag.php','westy_workflow.php', 'westy_repair.php','westy_alert_queue.php','westy_adaptive.php'] as $file) {
    file_put_contents($root . '/' . $file, '<?php');
}
// This fixture exercises historical pre-v2 devices. The real upgraded SYSTEM
// route and its authority/review/fence behavior run in endpoint_terminal_alert_mysql_test.php.
file_put_contents($root.'/endpoint_terminal_alert.php','<?php function endpoint_terminal_alert_target(PDO $pdo,array $agent):bool{return false;}');
register_shutdown_function(static function () use ($root): void {
    $path = realpath($root); $base = realpath(sys_get_temp_dir());
    if (!$path || !$base || !str_starts_with($path, $base . DIRECTORY_SEPARATOR) || !str_starts_with(basename($path), 'mp-westy-driver-')) return;
    foreach (glob($path . '/*.php') ?: [] as $file) unlink($file);
    rmdir($path);
});
$fixture = [];
final class WorkflowDriverStatement extends PDOStatement {
    public function __construct(private bool $actor = false) {}
    public function execute(?array $params = null): bool { return true; }
    public function fetchColumn(int $column = 0): mixed {
        global $fixture;
        return $this->actor ? ($fixture['actor'] ? 9 : false) : 0;
    }
}
final class WorkflowDriverPdo extends PDO {
    public function __construct() {}
    public function prepare(string $query, array $options = []): PDOStatement|false { return new WorkflowDriverStatement; }
}
function db(): PDO { static $pdo; return $pdo ??= new WorkflowDriverPdo; }
function tenant_prepare(PDO $pdo, string $query, ?int $tid = null): PDOStatement { return new WorkflowDriverStatement(true); }
function tenant_require(): int { return 7; }
function ai_config(): array { return ['rate_limit'=>20]; }
function ai_enabled(): bool { global $fixture; return $fixture['enabled']; }
function ai_assistant_approval_state(): array { global $fixture; return ['state'=>$fixture['approval'] ? 'approved' : 'stale']; }
function ai_assistant_gate(string $state): array { return ['ok'=>$state === 'approved']; }
function ai_resolve_selection(array $args): array { return ['_tenant_ai_revision'=>42]; }
function ai_provider_complete(string $prompt, string $turn, array $schema, array $selection,?int $tenantId=null,?int $expectedRevision=null): array {
    if($tenantId!==7||$expectedRevision!==42)throw new RuntimeException('Driver must pin tenant and AI revision');
    global $fixture;
    $fixture['provider_calls']++;
    $fixture['prompt'] = $prompt;
    if ($fixture['on_provider_response']) ($fixture['on_provider_response'])();
    return ['ok'=>true,'data'=>['hypothesis'=>'Synthetic investigation','explanation'=>'Synthetic expected impact and reversal',
        'probe_script'=>$fixture['script'],'done'=>$fixture['done'],'report'=>$fixture['done'] ? 'Synthetic report' : null]];
}
function westy_workflow_for_session(PDO $pdo, int $sid): array { return ['id'=>'synthetic-workflow']; }
function westy_case_recall(PDO $pdo, array $session): array { return ['cases'=>[],'context'=>'Synthetic historical outcomes (not permission)']; }
function westy_workflow_can_work(PDO $pdo, int $sid): bool {
    global $fixture;
    $fixture['ownership_checks']++;
    if ($fixture['ownership_checks'] === 2) {
        if ($fixture['after_provider']) ($fixture['after_provider'])();
        return $fixture['ownership_after'];
    }
    return $fixture['ownership_before'];
}
function westy_diag_user_turn(array $session, array $probes, string $context, ?string $note): string { return 'Synthetic context'; }
function westy_diag_device_context(array $agent, array $alerts): string { return 'Synthetic device'; }
function westy_diag_probes_for(PDO $pdo, int $sid): array { return []; }
function westy_diag_probe_count(PDO $pdo, int $sid): int { return 0; }
function westy_diag_cap_reached(int $count): bool { return $count >= 8; }
function westy_diag_schema(): array { return []; }
function westy_diag_turn_normalize(mixed $data): array { return ['ok'=>true,'turn'=>$data]; }
function westy_diag_system_prompt(): string { throw new RuntimeException('Workflow must not use legacy diagnostic prompt.'); }
function westy_probe_classify(string $script): array { return ['class'=>'read_only']; }
function westy_diag_fresh_level(PDO $pdo, int $uid): string { global $fixture; return $fixture['level']; }
function westy_diag_probe_gate(string $level, string $class): string { throw new RuntimeException('Workflow must not use legacy YOLO policy.'); }
function westy_diag_probe_add(PDO $pdo, int $sid, int $seq, string $hyp, string $explanation, string $script, string $class, string $decision): array {
    global $fixture;
    $fixture['proposals'][] = compact('script','decision');
    return ['id'=>51,'script_sha256'=>hash('sha256',$script)];
}
function westy_diag_session_set_open(PDO $pdo, int $tid, int $sid, string $state): bool { global $fixture; $fixture['state']=$state; return true; }
function westy_diag_session_get(PDO $pdo, int $tid, int $sid): ?array {
    global $fixture;
    return $fixture['session_exists'] ? ['id'=>$sid,'tenant_id'=>$tid,'agent_id'=>$fixture['agent_id'],'status'=>$fixture['state']] : null;
}
function westy_diag_session_close(PDO $pdo, int $tid, int $sid, string $state, ?string $report): bool {
    global $fixture;
    $fixture['closes'][]=compact('state','report'); $fixture['state']=$state; return true;
}
function mp_job_dispatch_rt(PDO $pdo, int $agentId, int $uid, string $type, string $script, array $args): array {
    global $fixture;
    $fixture['dispatches'][]=compact('agentId','uid','type','script');
    return ['job_id'=>61,'path'=>'fixture'];
}
function westy_diag_probe_attach_job(PDO $pdo, int $probeId, int $jobId): bool { global $fixture; $fixture['links'][]=[$probeId,$jobId]; return true; }
function audit(?int $uid, ?int $agentId, string $action, string $details): void {}
require $root . '/westy_diag_driver.php';
$passed=0;
function driver_check(bool $ok, string $name): void {
    global $passed;
    if (!$ok) { fwrite(STDERR,'FAIL ' . $name . "\n"); exit(1); }
    $passed++; echo 'PASS ' . $name . "\n";
}
function driver_run(array $overrides=[]): array {
    global $fixture;
    $fixture=array_replace(['script'=>array_values(westy_workflow_checks())[0],'level'=>'auto','actor'=>true,
        'enabled'=>true,'approval'=>true,'ownership_before'=>true,'ownership_after'=>true,'after_provider'=>null,
        'on_provider_response'=>null,'done'=>false,'session_exists'=>true,'agent_id'=>71,'closes'=>[],
        'provider_calls'=>0,'ownership_checks'=>0,'proposals'=>[],'dispatches'=>[],'links'=>[],'state'=>'active'], $overrides);
    $fixture['error']=diag_advance(db(),7,9,['id'=>10,'agent_id'=>71,'problem'=>'Synthetic alert'],['id'=>71],null);
    return $fixture;
}
$result=driver_run();
driver_check(count($result['dispatches'])===1 && $result['links']===[[51,61]],'reviewed exact check dispatches once and records its real job link');
driver_check($result['dispatches'][0]['agentId']===71 && $result['dispatches'][0]['uid']===9,'execution preserves the selected computer and staff identity');
driver_check($result['prompt']===WESTY_WORKFLOW_PROMPT && $result['ownership_checks']===2,'workflow prompt and pre/post-provider ownership checks are used');
foreach (['Get-Process','Restart-Service -Name Spooler'] as $script) {
    $result=driver_run(['script'=>$script,'level'=>'yolo']);
    driver_check($result['dispatches']===[] && $result['state']==='awaiting_approval' && $result['proposals'][0]['decision']==='pending',
        'even a classifier read-only verdict cannot auto-run generated script under YOLO: '.$script);
}
$result=driver_run(['ownership_before'=>false]);
driver_check($result['provider_calls']===0 && $result['dispatches']===[],'unconfirmed initial ticket ownership prevents provider and command work');
$result=driver_run(['ownership_after'=>false]);
driver_check($result['provider_calls']===1 && $result['proposals']===[] && $result['dispatches']===[],'takeover during provider work discards the proposed command');
foreach (['actor','enabled','approval'] as $gate) {
    $result=driver_run(['after_provider'=>static function () use ($gate): void { global $fixture; $fixture[$gate]=false; }]);
    driver_check($result['proposals']===[] && $result['dispatches']===[],'changed '.$gate.' after provider work prevents dispatch');
}
$result=driver_run(['after_provider'=>static function (): void { global $fixture; $fixture['level']='ask'; }]);
driver_check($result['dispatches']===[] && $result['state']==='awaiting_approval','permission tightened during ownership refresh requires approval for reviewed checks');
foreach (['aborted','done','error','awaiting_approval'] as $state) {
    $result=driver_run(['on_provider_response'=>static function () use ($state): void { global $fixture; $fixture['state']=$state; }]);
    driver_check($result['proposals']===[] && $result['dispatches']===[] && $result['state']===$state,
        'session changed to '.$state.' during provider work prevents a proposal or dispatch');
}
$result=driver_run(['done'=>true,'on_provider_response'=>static function (): void { global $fixture; $fixture['state']='aborted'; }]);
driver_check($result['closes']===[] && $result['state']==='aborted','late provider report cannot overwrite a stopped session');
$result=driver_run(['after_provider'=>static function (): void { global $fixture; $fixture['state']='aborted'; }]);
driver_check($result['proposals']===[] && $result['dispatches']===[] && $result['state']==='aborted',
    'session stopped during the final ownership refresh cannot dispatch');
$result=driver_run(['on_provider_response'=>static function (): void { global $fixture; $fixture['agent_id']=72; }]);
driver_check($result['proposals']===[] && $result['dispatches']===[],'changed session computer discards a provider response');
$result=driver_run(['session_exists'=>false]);
driver_check($result['provider_calls']===0 && $result['dispatches']===[],'missing current session cannot start provider work');

$fixture=array_replace($fixture,['session_exists'=>true,'state'=>'awaiting_approval','agent_id'=>71]);
driver_check(diag_session_matches_state(db(),7,10,71,'awaiting_approval'),
    'approval accepts the current awaiting session on its original computer');
$fixture['state']='aborted';
driver_check(!diag_session_matches_state(db(),7,10,71,'awaiting_approval'),
    'approval refuses a session stopped during its ownership refresh');
$fixture['state']='awaiting_approval'; $fixture['agent_id']=72;
driver_check(!diag_session_matches_state(db(),7,10,71,'awaiting_approval'),
    'approval refuses a changed session computer after its ownership refresh');
$fixture['session_exists']=false;
driver_check(!diag_session_matches_state(db(),7,10,71,'awaiting_approval'),
    'approval refuses a missing current session');

echo "Westy workflow driver: $passed passed.\n";
