<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(2);
require_once __DIR__.'/../lib/westy_eval_export.php';
require_once __DIR__.'/westy_eval_export_fixture.php';
function tenant_scope(int $id,callable $f):mixed {$GLOBALS['ex_tid']=$id;try{return $f();}finally{unset($GLOBALS['ex_tid']);}}
function tenant_require():int {return $GLOBALS['ex_tid']??throw new LogicException('missing scope');}
function tenant_query(PDO $p,string $sql,array $args):PDOStatement {$s=$p->prepare($sql);$s->execute($args);return $s;}
function ex_check(bool $ok,string $message):void { if (!$ok) throw new RuntimeException($message); }
$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$pdo->sqliteCreateFunction('CONCAT',static fn(...$args)=>implode('',$args));
$now=time();eval_seed($pdo,$now);
$row=['tenant_id'=>1,'agent_id'=>7,'alert_id'=>11,'opened_at'=>gmdate('Y-m-d H:i:s',$now),'rule_key'=>'cpu','message'=>'',
    'os_name'=>'Windows 11','severity'=>'critical','alert_end'=>'open','sessions'=>1,'retries_system'=>0,
    'probes'=>1,'probes_unknown'=>1,'settled'=>0,'tick_errors'=>0]+array_fill_keys([
        'resolved_at','automation_run_id','prestate_json','cause_code','started_at','compare_op','threshold','trigger_value',
        'item_status','item_reason','queue_origin','remote_state','qa_state','repair_state','repair_reason','rollback_state','verify_outcome',
    ],null);
foreach ([['diagnose','diagnose'],[null,null],['fixture_unlisted_stage','other'],[7,'other'],[['unexpected'],'other']] as [$stage,$expected]) {
    $record=westy_eval_record($row+['unknown_stage'=>$stage],'fixture',$now);
    ex_check($record['unknown_stage']===$expected && westy_eval_validate($record)===null,'only schema stage values leave the record builder');
}
$denied=false;
try {tenant_scope(1,static fn()=>westy_eval_export_tenant($pdo,1,90,$now,'first'));} catch (LogicException) {$denied=true;}
ex_check($denied,'a caller must open its snapshot first');
$pdo->beginTransaction();
try {
    $a=tenant_scope(1,static fn()=>westy_eval_export_tenant($pdo,1,90,$now,'first'));
    $b=tenant_scope(2,static fn()=>westy_eval_export_tenant($pdo,2,90,$now,'first'));
    $rotated=tenant_scope(1,static fn()=>westy_eval_export_tenant($pdo,1,90,$now,'second'));
    ex_check(count($a)===1 && count($b)===1 && $a[0]['case']!==$b[0]['case'] && $a[0]['device']!==$b[0]['device'],'scope, window, same alert id in different tenants');
    ex_check($rotated[0]['case']!==$a[0]['case'] && $rotated[0]['device']!==$a[0]['device'],'key rotation');
    ex_check($a[0]['cause_code']==='other' && $a[0]['item_reason']==='other' && $a[0]['repair_reason']==='other'
        && $a[0]['queue_origin']==='staff' && $b[0]['queue_origin']==='automatic' && $b[0]['cause_code']===null,'per-alias ownership and latest matching rows');
    ex_check($a[0]['prestate'] instanceof stdClass && get_object_vars($a[0]['prestate'])===['total_cpu_pct'=>91]
        && $a[0]['prestate_dropped']===2 && $a[0]['verify_outcome']==='not_healed','scrubbed repair measurements');
    ex_check(json_encode($b[0]['prestate'])==='{}','empty prestate is a JSON object');
    ex_check($a[0]['sessions']===1 && $a[0]['probes']===1 && $a[0]['probes_unknown']===1 && $a[0]['settled']===1 && $a[0]['tick_errors']===1,'scoped execution and audit counts');
    ex_check($a[0]['retries_system']===1 && $b[0]['retries_system']===0,'only the bound system activation counts as a retry');
    foreach ([...$a,...$b,...$rotated] as $r) ex_check(!str_contains(json_encode($r),'SENSITIVE') && westy_eval_validate_line(json_encode($r))===null,'canonical scrubbed output');
    $denied=false;
    try { tenant_scope(2,static fn()=>westy_eval_export_tenant($pdo,1,90,$now,'first')); } catch (LogicException) { $denied=true; }
    ex_check($denied,'wrong tenant fails');
    $pdo->exec("UPDATE westy_case_log_entries SET cause_code='svc_running:Spooler' WHERE tenant_id=1");
    $normalized=tenant_scope(1,static fn()=>westy_eval_export_tenant($pdo,1,90,$now,'first'));
    ex_check($normalized[0]['cause_code']==='service_stopped','a stored recipe rule becomes its public cause code');
    $append=$pdo->prepare('INSERT INTO westy_case_log_entries SELECT tenant_id,case_id,?,? FROM westy_case_log_entries WHERE tenant_id=? AND seq=?');
    $append->execute([2,'cpu',1,1]);
    $append->execute([3,'unknown',1,1]);
    $append->execute([4,'escalation:not_verified',1,1]);
    $append->execute([5,'svc_running:Spooler',2,2]);
    $escalated=tenant_scope(1,static fn()=>westy_eval_export_tenant($pdo,1,90,$now,'first'));
    ex_check($escalated[0]['cause_code']==='cpu_helper_runaway','latest substantive cause survives an unknown, an escalation and a newer foreign entry');
    $pdo->exec("UPDATE westy_case_log_entries SET cause_code='unknown' WHERE tenant_id=1 AND seq IN (1,2)");
    $unknown=tenant_scope(1,static fn()=>westy_eval_export_tenant($pdo,1,90,$now,'first'));
    ex_check($unknown[0]['cause_code']==='other','a case with only unknown or escalation entries retains the other category');
} finally {westy_eval_read_only_end($pdo);}
echo "Scrubbed two-tenant export passed\n";
