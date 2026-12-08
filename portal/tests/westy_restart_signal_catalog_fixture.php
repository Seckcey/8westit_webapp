<?php
declare(strict_types=1);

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
