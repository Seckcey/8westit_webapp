<?php
/** Exercise real recipe authority, card matching and the catalog contract without an OS, provider or MySQL. */
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(2);
$root=sys_get_temp_dir().'/mp-restart-authority-'.bin2hex(random_bytes(8));
mkdir($root,0700);
register_shutdown_function(static function() use ($root):void {
    foreach (glob($root.'/*.php') as $file) unlink($file);
    rmdir($root);
});
foreach (['westy_repair','repair_recipes','script_catalog','self_healing','westy_queue_policy'] as $lib)
    copy(__DIR__.'/../lib/'.$lib.'.php',$root.'/'.$lib.'.php');
foreach (['script_runs','automation_dispatch','repair_execution','repair_observation','patch'] as $lib)
    file_put_contents($root.'/'.$lib.'.php','<?php');
require $root.'/repair_recipes.php';
require $root.'/self_healing.php';
require $root.'/westy_queue_policy.php';
require $root.'/westy_repair.php';

function tenant_require():int { return 1; }
function tenant_query(PDO $pdo,string $sql,array $args):PDOStatement { $q=$pdo->prepare($sql); $q->execute($args); return $q; }
function cfg(string $key,mixed $default):mixed { return $key==='westy_repairs' ? ['enabled'=>true] : $default; }
function repair_execution_enabled():bool { return true; }
function repair_execution_required(PDO $pdo,int $agent):bool { return $agent===1; }
function westy_diag_session_get(PDO $pdo,int $tenant,int $id):array { return ['id'=>1,'status'=>'active','agent_id'=>1]; }
function westy_workflow_for_session(PDO $pdo,int $id):array { return ['alert_id'=>1,'customer_id'=>'fixture']; }
function westy_client_policy_context(PDO $pdo,array $s):void {}
function repair_execution_session_authorized(PDO $pdo,int $id,int $agent,bool $automatic):bool { return !$GLOBALS['inputs']['stopped']; }
function westy_workflow_can_work(PDO $pdo,int $sid):bool { return true; }
function westy_workflow_alert(PDO $pdo,int $id):array { return ['agent_id'=>1,'suite_customer_id'=>'fixture','rule_key'=>$GLOBALS['rule']]; }
function westy_workflow_allowed(array $alert,PDO $pdo):bool { return true; }
function westy_autonomy_effective(PDO $pdo,array $s,string $class,array $recipe):array {
    if ($class!=='C2') throw new RuntimeException('Expected the ordinary C2 autonomy reader');
    return ['level'=>$GLOBALS['inputs']['level']];
}
function ai_staff_installed(PDO $pdo):bool { return $GLOBALS['inputs']['staff']; }
function ai_staff_autonomy_columns(PDO $pdo):bool { return $GLOBALS['inputs']['columns']; }
function westy_policy_read(PDO $pdo):array { return ['version'=>1]; }
function westy_policy_allows(PDO $pdo,string $key):bool { return $key==='computer_restart' && $GLOBALS['inputs']['cap']; }
function patch_allows_overdue_restart(PDO $pdo,int $agent):bool { return $agent===1 && $GLOBALS['inputs']['patch']; }
function maintenance_active_for_agent(int $agent,int $now,int $through):bool {
    return $agent===1 && $through===$now+300 && $GLOBALS['inputs']['window'];
}
function westy_queue_item_for_session(PDO $pdo,int $sid):array { return ['id'=>1]; }
function westy_queue_policy_hash(PDO $pdo,array $item,string $fingerprint):string { return hash('sha256','fixture queue'); }
function mp_locked_fingerprint(string $kind,array $a,array $s):string { return hash('sha256',$kind.$a['id'].$s['body']); }
function rr_assert(bool $ok,string $label):void { if (!$ok) throw new RuntimeException($label); }

$p=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$p->exec('CREATE TABLE westy_queue_approvals(id INTEGER PRIMARY KEY,tenant_id INTEGER,item_id INTEGER,kind TEXT,subject_id INTEGER,
    decided_by INTEGER,status TEXT,script TEXT,script_sha256 TEXT,approval_fingerprint TEXT,policy_sha256 TEXT,expires_at TEXT,job_id INTEGER)');
$rule='custom_restart_overdue_days:Windows';
$entry=array_column(mp_builtin_script_catalog(),null,'key')['fix_restart_overdue'];
$script=$entry+['id'=>2,'tenant_id'=>1,'catalog_key'=>$entry['key'],'catalog_revision'=>mp_catalog_revision($entry),
    'catalog_imported_at'=>'2026-11-19 01:00:00','platform'=>'powershell','generated_by_ai'=>0,'ai_review_status'=>'none','review_required'=>1];
$automation=['id'=>3,'tenant_id'=>1,'match_rule'=>$rule,'cooldown_min'=>1440,'max_per_day'=>1,
    'v2_policy'=>self_healing_v2_profile_bind(3,$entry,$rule)['policy']];
$good=['level'=>'auto','stopped'=>false,'cap'=>true,'staff'=>true,'columns'=>true,'patch'=>true,'window'=>true];
$inputs=$good;
$authorize=static fn(bool $preview=false):bool=>westy_repair_authority($p,1,$automation,$script,$preview);
foreach (['off','propose','auto_notify','auto'] as $level) {
    foreach ([false,true] as $window) {
        $inputs=array_replace($good,['level'=>$level,'window'=>$window]);
        rr_assert($authorize()===($level==='auto' && $window),"unattended $level window=$window");
        rr_assert($authorize(true)===($level!=='off' && ($level!=='auto' || $window)),"preview $level window=$window");
    }
}
foreach (['cap'=>false,'staff'=>false,'columns'=>false,'patch'=>false,'stopped'=>true] as $gate=>$bad) {
    $inputs=array_replace($good,[$gate=>$bad]); rr_assert(!$authorize(),'in-window refusal for '.$gate);
    $inputs=$good; rr_assert($authorize(),'same automatic decision after restoring '.$gate);
}
$inputs=array_replace($good,['level'=>'propose','window'=>false]);
$p->prepare("INSERT INTO westy_queue_approvals VALUES(1,1,1,'recipe',3,7,'approved',?,?,?,?,?,NULL)")
    ->execute([$script['body'],hash('sha256',$script['body']),mp_locked_fingerprint('automation',$automation,$script),
        westy_queue_policy_hash($p,[],'fixture'),gmdate('Y-m-d H:i:s',time()+600)]);
rr_assert($authorize(),'exact current human approval outside maintenance');
foreach (["status='pending'","decided_by=NULL","policy_sha256='stale'","script_sha256='stale'","expires_at='2000-01-01 00:00:00'"] as $change) {
    $p->beginTransaction();
    try { $p->exec('UPDATE westy_queue_approvals SET '.$change); rr_assert(!$authorize(),'card refusal for '.$change); }
    finally { $p->rollBack(); }
}
$inputs['patch']=false; rr_assert(!$authorize(),'never overrides an otherwise exact human approval');
$inputs['patch']=true; rr_assert($authorize(),'human approval with readable permitted patch policy');
rr_assert(!westy_repair_authority($p,1,$automation,array_replace($script,['body'=>$script['body'].' '])), 'one changed script byte');
rr_assert(!westy_repair_authority($p,1,array_replace($automation,['v2_policy'=>null]),$script), 'legacy automation');
echo "PASS hermetic restart authority matrix\n";
