<?php
/** Read-only desk findings from synthetic tenant-bound monitoring rows. */
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(2);
require_once __DIR__.'/../lib/westy_desk_findings.php';
function tenant_require(): int { return 1; }
function tenant_prepare(PDO $pdo,string $sql): PDOStatement { return $pdo->prepare($sql); }
function alert_dependency_reason(PDO $pdo,int $id,?bool &$available=null): ?string {
    $available=empty($GLOBALS['gateway_lookup_failed']);return $GLOBALS['gateway']??null;
}
function desk_check(bool $condition,string $name):void { if(!$condition)throw new RuntimeException($name); }
$p=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$p->exec("CREATE TABLE agents(id INTEGER,tenant_id INTEGER,client_id INTEGER,is_archived INTEGER,last_seen_at TEXT,heartbeat_secs INTEGER);
    CREATE TABLE alerts(id INTEGER,agent_id INTEGER,rule_key TEXT,status TEXT,opened_at TEXT,last_val REAL);
    CREATE TABLE reported_jobs(id INTEGER,agent_id INTEGER,job_type TEXT,picked_at TEXT,delivered_via TEXT,status TEXT,exit_code INTEGER,finished_at TEXT,payload TEXT);
    CREATE VIEW jobs AS SELECT * FROM reported_jobs;
    CREATE TABLE agent_metrics_latest(agent_id INTEGER,uptime_secs INTEGER);
    CREATE TABLE native_telemetry_latest(agent_id INTEGER,tenant_id INTEGER,client_id INTEGER,received_at TEXT,binding_since TEXT,data_json TEXT);
    INSERT INTO agents VALUES(1,1,7,0,'2026-12-01 09:55:00',60),(2,2,7,0,'2026-12-01 09:56:00',60),
        (3,1,7,1,'2026-12-01 09:55:00',60),(4,1,8,0,'2026-12-01 09:55:00',60);
    INSERT INTO alerts VALUES(11,1,'offline','open','2026-12-01 10:00:00',0),(12,1,'native_failed_services','acked','2026-12-01 09:52:00',3);
    INSERT INTO agent_metrics_latest VALUES(1,86500)");
$now=strtotime('2026-12-01 10:05:00 UTC');
$device=['id'=>1];$al=['id'=>11,'agent_id'=>1,'rule_key'=>'offline'];
$read=static fn()=>westy_desk_facts($p,1,$al,$device,$now);
$messages=[];
$expect=static function(string $cause)use($read,&$messages):array{
    $facts=$read();desk_check(westy_desk_likely_cause($facts)===$cause,$cause);
    $summary=westy_desk_summary($facts);desk_check($summary!=='' && !str_contains($summary,'SENSITIVE'),$cause.' summary');
    $messages[]=$summary;return $facts;
};
$facts=$expect('single_device');
desk_check($facts['peer_count']===0 && $facts['minutes_since_seen']===10 && $facts['uptime_secs']===86500,'isolated peer counts and timestamps');
$GLOBALS['gateway_lookup_failed']=true;desk_check($read()===[],'an unavailable gateway read gives no desk note');unset($GLOBALS['gateway_lookup_failed']);
$p->exec("INSERT INTO agents VALUES(5,1,7,0,'2026-12-01 09:56:00',60)");
$expect('site_outage');$GLOBALS['gateway']='SENSITIVE gateway agent id';$expect('gateway_down');unset($GLOBALS['gateway']);
$p->exec("DELETE FROM agents WHERE id=5");
$p->exec("INSERT INTO reported_jobs VALUES(1,1,'restart','2026-12-01 09:52:00','poll','done',0,'2026-12-01 09:53:00','SENSITIVE')");
$facts=$expect('after_restart_job');desk_check($facts['job_age_minutes']===13,'age of delivered job');
$p->prepare("INSERT INTO reported_jobs VALUES(2,1,'linux_operation','2026-12-01 09:54:00','poll','running',NULL,NULL,?)")
    ->execute([json_encode(['schema'=>'milepost.native_job.v1','operation'=>'agent_update'])]);
$expect('after_agent_update');
$p->exec("INSERT INTO reported_jobs VALUES(3,1,'powershell','2026-12-01 09:55:00','poll','running',NULL,NULL,'SENSITIVE')");
$expect('single_device');
$p->exec("UPDATE agents SET last_seen_at='2026-12-01 10:01:00' WHERE id=1");$expect('unknown');
$p->exec('UPDATE agents SET last_seen_at=NULL WHERE id=1');$expect('unknown');
$native=['services'=>['failed_count'=>3,'failed_units'=>['SENSITIVE']],'updates'=>['reboot_required'=>true]];
$p->prepare("INSERT INTO native_telemetry_latest VALUES(1,1,7,'2026-12-01 09:55:00','2026-11-01',?)")->execute([json_encode($native)]);
$failed=westy_desk_facts($p,1,['id'=>12,'agent_id'=>1,'rule_key'=>'native_failed_services'],$device,$now);
desk_check($failed['failed_count']===3 && $failed['restart_required']===true && $failed['sample_age_minutes']===10
    && $failed['since']==='2026-12-01 09:52:00' && !str_contains(json_encode($failed),'SENSITIVE'),'closed service facts');
$expected=['Only this computer appears to have stopped checking in around this time.',
    'Other computers for this client stopped checking in around the same time.','The network gateway for this computer is offline.',
    'The computer stopped checking in shortly after receiving a restart command.','The computer stopped checking in shortly after receiving an agent update.',
    'There is too little check-in history to identify a likely cause.'];
desk_check(array_values(array_unique($messages))===$expected && westy_desk_summary($failed)==='The computer reported failed services and a restart is pending.'
    && westy_desk_summary([])==='','fixed summaries');
$p->exec('UPDATE agents SET is_archived=1 WHERE id=1');desk_check($read()===[],'archived device omitted');
$p->exec("UPDATE agents SET is_archived=0,last_seen_at='2026-12-01 09:55:00' WHERE id=1");$p->exec('DROP VIEW jobs');
desk_check(westy_desk_summary($read())==='','failed read gives no note');
$pageAgents=$p->query('SELECT * FROM agents')->fetchAll(PDO::FETCH_ASSOC);
$items=$pageAlerts=[];
for ($id=1;$id<=WESTY_DESK_DETAIL_LIMIT+1;++$id) {
    $items[]=['kind'=>'alert','agent_id'=>1,'alert_id'=>$id];
    $pageAlerts[]=['id'=>$id,'agent_id'=>1,'status'=>'open','rule_key'=>'offline','opened_at'=>'2026-12-01 10:00:00'];
}
foreach (['2026-12-01 09:55:00'=>'The computer has not checked in since this alert opened.',
    '2026-12-01 10:01:00'=>'The computer checked in after this alert opened.'] as $seen=>$expectedNote) {
    foreach ($pageAgents as &$agent) if ((int)$agent['id']===1) $agent['last_seen_at']=$seen;
    unset($agent);
    $notes=westy_desk_page_notes($p,1,$items,$pageAlerts,$pageAgents);
    desk_check(end($notes)===$expectedNote,'bounded hints use the actual check-in and ignore foreign and archived peers');
}
echo "Desk findings cases passed.\n";
