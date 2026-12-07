<?php
declare(strict_types=1);
require_once __DIR__.'/../lib/westy_case_verdict.php';
require_once __DIR__.'/../lib/script_catalog_pins.php';
function signal_expect(bool $ok,string $message):void { if (!$ok) throw new RuntimeException($message); }
$rule='script_signal';
$key='diag_restart_signal_state';
$entry=array_column(mp_builtin_script_catalog(),null,'key')[$key];
signal_expect(westy_case_verdict_checks('restart_signal')===[$rule=>['check'=>$key,'kind'=>'restart_signal']],
    'only the script signal route uses this read-only check');
signal_expect($entry['risk_level']==='low' && !isset($entry['self_heal']) && westy_repair_recipe($rule)===null
    && MP_SCRIPT_CATALOG_PINS[$key]===hash('sha256',$entry['body']),'pinned read-only check');
$base=['workstation'=>true,'cbs_pending'=>false,'wu_pending'=>false,'file_renames'=>false,'rename_pending'=>false,'uptime_days'=>10];
$context=['restart_alert_open'=>false,'restart_check_fresh'=>false];
$parse=static fn(array $v):array=>westy_case_check_parse('restart_signal','script_signal','MP-CHECK-V1 '.json_encode($v));
foreach ([
    [[],[],'seen_no_action','not_pending_now'],
    [['workstation'=>false],[],'person','not_workstation'],
    [['file_renames'=>true],[],'person','other_restart_reason'],
    [['rename_pending'=>true],[],'person','other_restart_reason'],
    [['cbs_pending'=>true],['restart_alert_open'=>true],'seen_no_action','deferred'],
    [['wu_pending'=>true,'file_renames'=>true],['restart_check_fresh'=>true],'seen_no_action','watched'],
    [['wu_pending'=>true],[],'person','restart_check_missing'],
] as [$over,$ctx,$verdict,$reason]) {
    signal_expect(westy_case_verdict($rule,$parse(array_replace($base,$over)),array_replace($context,$ctx))===compact('verdict','reason'),$reason);
    signal_expect(westy_case_verdict_sentence($reason,'restart_signal')!=='','fixed sentence');
}
signal_expect(westy_case_verdict($rule,[],[])===['verdict'=>'person','reason'=>'unreadable'],'missing typed evidence');
signal_expect(westy_case_verdict_sentence('watched','restart_signal')===
    'A restart is pending. The restart-overdue check reported on this computer in the last three hours and has not raised its alert. No action was taken.',
    'the close states the observed check and its result');
for ($mask=0;$mask<32;++$mask) {
    $v=$base;
    foreach (array_slice(array_keys($v),0,5) as $i=>$field) $v[$field]=(bool)($mask & (1<<$i));
    foreach ([true,false] as $open) foreach ([true,false] as $fresh)
        signal_expect(westy_case_verdict($rule,$parse($v),['restart_alert_open'=>$open,'restart_check_fresh'=>$fresh])['verdict']!=='repair','no restart verdict');
}
if (($argv[1]??'')==='--parse-checks') {
    $lines=file('php://stdin',FILE_IGNORE_NEW_LINES);
    signal_expect(count($lines)===6,'six PowerShell fixture results');
    foreach ($lines as $i=>$line) {
        $parsed=westy_case_check_parse('restart_signal',$rule,$line);
        signal_expect($i<5 ? $parsed['state']==='captured' && 'MP-CHECK-V1 '.$parsed['json']===$line
            : $line==='The Windows restart indicators could not be read.' && $parsed['state']==='missing','check line '.$i);
    }
}
function tenant_require():int {return 1;}
function tenant_query(PDO $p,string $sql,array $args):PDOStatement { $q=$p->prepare($sql); $q->execute($args); return $q; }
$p=new PDO('sqlite::memory:');
$p->exec('CREATE TABLE scripts(id,tenant_id INTEGER,name,description,body,language,platform,risk_level,review_required,generated_by_ai,
    ai_review_status,catalog_key,catalog_revision,catalog_imported_at)');
$source=array_column(mp_builtin_script_catalog(),null,'key')['diag_pending_reboot'];
$p->prepare('INSERT INTO scripts VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute(['12',1,$source['name'],$source['description'],
    $source['body'],'powershell','powershell','low',0,0,'none',$source['key'],mp_catalog_revision($source),'2026-12-01 00:00:00']);
$a=['tenant_id'=>1,'rule_key'=>$rule,'metric_key'=>'script#12','message'=>'Reboot pending'];
signal_expect(westy_restart_signal_alert($p,$a),'tenant-owned exact import');
foreach (['script#012','script#0','script#12x','script#12345678910'] as $bad)
    signal_expect(!westy_restart_signal_alert($p,['metric_key'=>$bad]+$a),'invalid source identity');
signal_expect(!westy_restart_signal_alert($p,['tenant_id'=>2]+$a),'foreign alert');
$p->exec("UPDATE scripts SET body=body || ' '");
signal_expect(!westy_restart_signal_alert($p,$a),'edited import with identical message');
$p->exec("UPDATE scripts SET catalog_key=NULL");
signal_expect(!westy_restart_signal_alert($p,$a),'custom script message cannot select the check');
echo "Restart signal verdicts passed.\n";
