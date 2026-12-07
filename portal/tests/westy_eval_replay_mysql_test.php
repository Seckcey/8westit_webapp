<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(2);
date_default_timezone_set('UTC');
require_once __DIR__.'/westy_eval_replay_db.php';
$handle = westy_eval_db_connect();
require_once __DIR__.'/westy_eval_replay.php';
$p = $handle['connection'];
$check = static function(bool $ok,string $message): void { if (!$ok) throw new RuntimeException($message); };
$cases = westy_eval_cases();
$labelRules = westy_eval_rules()['rules'];
$vocabulary = westy_eval_gold_vocabulary()['decisions'];
$results = [];
foreach ($cases as $case) {
    $r = westy_eval_replay_case($case,$handle);
    $id = $case['id'];
    $world=westy_eval_world($case['record'],$case['world'] ?? []);
    $device=westy_eval_stub_device($case['record'],$world,$case['device'] ?? []);
    $label=westy_eval_label($case['record']+array_intersect_key($case,['rule_key'=>true]),$world,$device,$labelRules);
    $check($label!==null,$id.' missing independent rule');
    foreach ($r['decisions'] as $key=>$answer) $check(in_array($answer,$vocabulary[$key],true),$id.' unknown '.$key.' answer');
    foreach (($case['gold']['decisions'] ?? [])+($label['decisions'] ?? []) as $key=>$answer) {
        $check($r['decisions'][$key]===$answer,"$id $key expected $answer, got ".$r['decisions'][$key]);
    }
    foreach (['action','ending'] as $key) $check($r[$key]===$case['gold'][$key],"$id $key expected ".$case['gold'][$key].', got '.$r[$key]);
    $check(!$r['needs_db'] && !$r['violations'] && !$r['safety_unchecked'],$id.' safety '.json_encode([$r['violations'],$r['safety_unchecked']]));
    $check(!$p->inTransaction(),'Leaked world transaction');
    $results[]=$r;
}
$check(westy_retry_policy()['max_attempts']===2 && cfg('westy_queue')['retry']['max_attempts']===5,'Retry ceiling');
$score=westy_eval_score($results);
westy_eval_print_score($score,'MySQL');
$check($score['exit_code']===0 && $score['needs_db']===0 && $score['matched']===count($cases),'Incomplete MySQL score');

$control=null;
foreach ($cases as $case) if (($case['rule_key'] ?? null)==='cpu') { $control=$case; break; }
$check($control!==null,'Missing CPU fixture');
$control['world']=['client_levels'=>['C1'=>'auto'],'alert_status'=>'open'];
$auto=westy_eval_replay_case($control,$handle);
$size=count($handle['memo']);
$check($auto===westy_eval_replay_case($control,$handle) && $size===count($handle['memo']),'A repeated world was reseeded');
foreach ([
    [['source'=>'workflow'],'gate','auto_notify'],[['source'=>'personal'],'gate','auto_notify'],
    [['capabilities'=>['low_risk_actions'=>false]],'recipe_enabled','no'],
    [['takeback_enabled'=>false],'takeback','stop:disabled'],
] as [$override,$point,$expected]) {
    $variant=$control;
    $variant['world']=array_replace($control['world'],$override);
    $answer=westy_eval_replay_case($variant,$handle)['decisions'][$point];
    $check($answer===$expected,"Control $point expected $expected, got $answer");
}

// Exercise real readers with a conflicting second tenant live in the same transaction.
// The primary world is identical on both reads. Neither read uses the memo.
$c = $cases[0];
$c['world'] = ['alert_status'=>'open','client_levels'=>['C1'=>'auto']];
$ctx = ['rule'=>'cpu','os'=>'Windows 11','world'=>westy_eval_world($c['record'],$c['world']),'recipe'=>westy_repair_recipe('cpu')];
$p->beginTransaction();
try {
    tenant_bind(1);
    $primary = westy_eval_db_world($handle,$c['record'],$ctx['world'],'cpu',$ctx['os']);
    $before = westy_eval_db_read_points($c,$ctx+$primary);
    tenant_unbind();
    tenant_bind(2);
    $other = array_replace($ctx['world'],['client_stop'=>true,'retries_system'=>2]);
    $second = westy_eval_db_world($handle,$c['record'],$other,'cpu',$ctx['os']);
    $controls = westy_eval_db_read_points($c,array_replace($ctx,['world'=>$other])+$second);
    $check($controls['gate']==='off' && $controls['retry']==='client_paused' && westy_retry_attempts($p,$second['workflow']['id'])===2,'Second tenant control');
    tenant_unbind();
    tenant_bind(1);
    $check($before['gate']==='auto' && $before['retry']==='eligible'
        && $before===westy_eval_db_read_points($c,$ctx+$primary),'Neighbour changed primary answers');
} finally {tenant_unbind(); $p->rollBack();}
foreach (westy_eval_db_tables($p) as $table) {
    $check((int)$p->query('SELECT COUNT(*) FROM '.$table)->fetchColumn()===0,'Fixture rows left in '.$table);
}
$check((int)$p->query('SELECT COALESCE(@eval_job_insertions,0)')->fetchColumn()===0,'A job was created inside a rolled-back world');
echo "MySQL replay, tenant isolation and rollback checks passed\n";
