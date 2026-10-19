<?php
/** The terminal v2 migration keeps every legacy row and value, and its new fields keep legacy behaviour. */
declare(strict_types=1);
define('WESTY_POLICY_TEST_BOOTSTRAP',true);
require __DIR__.'/westy_alert_queue_mysql_test.php';
require_once __DIR__.'/sql_file.php';
$terminalStart=$pass;
queue_reset();
// The plain SQL that shipped before terminal v2, in the same order.
foreach(['2026-10-04_westy_tenant_policies.sql','desktop_interactive_sessions_v1.sql','endpoint_shell_v1.sql'] as $file)
    mp_test_execute_sql_file($p,mp_test_migration($file));
// Populated legacy history in every table the terminal migration alters.
$p->exec("INSERT INTO endpoint_shell_presence VALUES(REPEAT('a',32),1,1,1,UTC_TIMESTAMP())");
$p->exec("INSERT INTO endpoint_shell_preferences VALUES(1,1,'fixture',0,UTC_TIMESTAMP())");
$p->exec("INSERT INTO endpoint_shell_actions(action_id,tenant_id,client_id,agent_id,session_id,subject,actor_scope_json,conversation_id,run_id,origin_channel,request_key,request_hash,script_sha256,mode,effect,state,result_json,created_at,expires_at)
 VALUES(REPEAT('a',32),1,1,1,REPEAT('b',32),'fixture',JSON_OBJECT('subject','fixture'),REPEAT('c',32),REPEAT('d',32),'portal',REPEAT('e',32),REPEAT('f',64),REPEAT('1',64),'inspect','Original effect','completed',JSON_OBJECT('output','Original history'),UTC_TIMESTAMP(),UTC_TIMESTAMP())");
$p->exec("INSERT INTO desktop_interactive_sessions(session_id,tenant_id,client_id,agent_id,native_capability_hash,windows_sid,logon_sid,windows_session,last_native_at,created_at,expires_at)
 VALUES(REPEAT('a',32),1,1,1,REPEAT('b',64),'fixture-sid','fixture-logon',1,UTC_TIMESTAMP(),UTC_TIMESTAMP(),UTC_TIMESTAMP())");
$p->exec("INSERT INTO desktop_interactive_actions(action_id,session_id,tenant_id,client_id,agent_id,task_id,subject,conversation_id,origin_channel,request_key,request_hash,state,action_json,result_json,created_at,expires_at)
 VALUES(REPEAT('a',32),REPEAT('a',32),1,1,1,REPEAT('a',32),'fixture',REPEAT('b',32),'portal',REPEAT('c',32),REPEAT('d',64),'executed',JSON_OBJECT('original',true),JSON_OBJECT('ok',true),UTC_TIMESTAMP(),UTC_TIMESTAMP())");
$p->exec("INSERT INTO desktop_interactive_events(tenant_id,client_id,agent_id,session_id,event,details_json,created_at) VALUES(1,1,1,REPEAT('a',32),'fixture',JSON_OBJECT(),UTC_TIMESTAMP())");
$p->exec("INSERT INTO westy_diag_sessions(tenant_id,user_id,agent_id,status) VALUES(1,1,1,'done')");$terminalSession=(int)$p->lastInsertId();
$p->exec("INSERT INTO westy_diag_probes(session_id,seq,script,script_sha256,result_excerpt) VALUES($terminalSession,1,'Original script',REPEAT('a',64),'Original result')");
// Read the legacy columns once, so the comparison after the migration covers exactly the old values.
$legacy=[];
$quote=static fn(array $names):string=>implode(',',array_map(static fn(string $name):string=>'`'.$name.'`',$names));
foreach(['endpoint_shell_presence','endpoint_shell_actions','endpoint_shell_preferences','desktop_interactive_sessions',
    'desktop_interactive_actions','desktop_interactive_events','westy_diag_probes'] as $table){
    $q=$p->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION');
    $q->execute([$table]);$columns=$q->fetchAll(PDO::FETCH_COLUMN);
    $q=$p->prepare("SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND CONSTRAINT_NAME='PRIMARY' ORDER BY ORDINAL_POSITION");
    $q->execute([$table]);$primary=$q->fetchAll(PDO::FETCH_COLUMN);
    $legacy[$table]='SELECT '.$quote($columns).' FROM `'.$table.'` ORDER BY '.$quote($primary);
}
$legacyRows=static function()use($p,$legacy):array{
    $rows=[];foreach($legacy as $table=>$select)$rows[$table]=$p->query($select)->fetchAll(PDO::FETCH_ASSOC);
    return $rows;
};
$before=$legacyRows();
check(array_sum(array_map('count',$before))===7,'every affected history table is populated');
mp_test_execute_sql_file($p,mp_test_migration('endpoint_terminal_v2.sql'));
check($legacyRows()===$before,'terminal migration preserves every legacy row and value');
// New fields start out as legacy behaviour: no terminal data, no tool restrictions, control version 1.
$newFields=[
    'endpoint_shell_actions'=>['terminal_json'=>null,'terminal_progress_json'=>null,'terminal_control_json'=>null,'terminal_dispatched_at'=>null],
    'endpoint_shell_preferences'=>['tool_restrictions_json'=>null,'tool_revision'=>0],
    'desktop_interactive_sessions'=>['control_version'=>1],
    'westy_diag_probes'=>['terminal_review_json'=>null],
];
$changed=0;
foreach($newFields as $table=>$columns){
    $conditions=[];
    foreach($columns as $name=>$value)$conditions[]=$value===null?'`'.$name.'` IS NOT NULL':'`'.$name.'` <> '.(int)$value;
    $changed+=(int)$p->query('SELECT COUNT(*) FROM `'.$table.'` WHERE '.implode(' OR ',$conditions))->fetchColumn();
}
check($changed===0,'new fields preserve legacy mode, opt-out, and null content');
$constraints=$p->query("SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='endpoint_shell_actions' AND CONSTRAINT_TYPE='CHECK'")->fetchAll(PDO::FETCH_COLUMN);
check(in_array('endpoint_terminal_staff_binding',$constraints,true)&&!in_array('endpoint_shell_staff_binding',$constraints,true),'terminal staff-binding constraint replaces the shell one');
echo ($pass-$terminalStart)." endpoint terminal v2 migration checks passed\n";
