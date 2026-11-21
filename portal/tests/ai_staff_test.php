<?php
/** S3 hermetic scope, price, reservation, settlement and filter behavior. No provider/network. */
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(2);
if(!in_array('sqlite',PDO::getAvailableDrivers(),true))exit(2);
require_once __DIR__.'/../lib/ai_staff.php';
require_once __DIR__.'/../lib/audit_trail.php';
$tenant=1;$config=['ai'=>['rate_limit'=>20,'max_tokens'=>8000]];$checks=0;
function tenant_require():int{return $GLOBALS['tenant'];}
function cfg(string $key,mixed $default=null):mixed{return $GLOBALS['config'][$key]??$default;}
function ai_config():array{return cfg('ai',[]);}
function tenant_sql_scoped_tables(string $sql):array{return str_contains($sql,'automation_runs')?[]:['fixture'];}
function tenant_query(PDO $p,string $sql,array $args=[]):PDOStatement{$q=$p->prepare($sql);$q->execute($args);return $q;}
function s3_check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException('FAIL '.$label);$GLOBALS['checks']++;echo 'PASS '.$label.PHP_EOL;}
function s3_throws(callable $fn,string $label):void{$thrown=false;try{$fn();}catch(Throwable){$thrown=true;}s3_check($thrown,$label);}
$p=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$p->exec("CREATE TABLE ai_staff_members(id INTEGER PRIMARY KEY,tenant_id INT,role_key TEXT,status TEXT,actor_key TEXT);
 CREATE TABLE ai_staff_caps(tenant_id INT PRIMARY KEY,case_micro_usd INT,client_month_micro_usd INT,tenant_day_micro_usd INT,device_day_actions INT,client_day_actions INT,tenant_day_actions INT);
 CREATE TABLE ai_spend_ledger(id INTEGER PRIMARY KEY,tenant_id INT,ai_staff_id INT,on_behalf_of_user_id INT,session_id INT,client_id INT,agent_id INT,purpose TEXT CHECK(purpose IN ('planner','reviewer','supervisor')),provider TEXT,model TEXT,ai_revision INT,reserve_micro_usd INT,cost_micro_usd INT,usage_json TEXT,case_owner_user_id INT,case_key TEXT,created_at TEXT DEFAULT CURRENT_TIMESTAMP,settled_at TEXT);
 CREATE TABLE agents(id INT PRIMARY KEY,tenant_id INT,client_id INT);
 CREATE TABLE westy_diag_sessions(id INTEGER PRIMARY KEY,tenant_id INT,user_id INT,agent_id INT,problem TEXT,status TEXT,permission_snapshot TEXT,ai_staff_id INT,workflow_key TEXT);
 CREATE TABLE users(id INTEGER PRIMARY KEY,tenant_id INT,is_active INT,role TEXT);
 CREATE TABLE westy_tenant_sponsors(tenant_id INT PRIMARY KEY,user_id INT,accepted_at TEXT,revoked_at TEXT);
 INSERT INTO users VALUES(7,1,1,'tech'),(9,1,1,'admin');
 INSERT INTO westy_tenant_sponsors VALUES(1,9,'2026-01-01 00:00:00',NULL);
 INSERT INTO ai_staff_members VALUES(1,1,'l1_tech','active','ai-staff:one:l1_tech:1'),(2,2,'l1_tech','active','ai-staff:two:l1_tech:1');
 INSERT INTO agents VALUES(1,1,10),(2,2,20);
 INSERT INTO ai_staff_caps VALUES(1,1000000,20000000,10000000,3,10,30),(2,1000000,20000000,10000000,3,10,30);");
$actor=['id'=>1,'tenant_id'=>1,'role_key'=>'l1_tech','actor_key'=>'ai-staff:one:l1_tech:1','session_id'=>11,'agent_id'=>1,'on_behalf_of_user_id'=>7];
$selection=['provider'=>'openai','model'=>'gpt-6-luna','effort'=>'low'];
s3_check(ai_staff_installed($p)&&ai_staff_enabled($p),'T11b installed and default enabled');
$missing=new PDO('sqlite::memory:');s3_check(!ai_staff_installed($missing),'T11b only absent table is uninstalled');
s3_check(ai_staff_current()===null,'T10 no actor before a scope');
ai_staff_scope($p,$actor,static function()use($p):void{
    s3_check(ai_staff_stamp($p,1)===1&&ai_staff_stamp($p,null)===null,'T11 own tenant and platform audit control');
    ai_staff_insert($p,"INSERT INTO westy_diag_sessions(tenant_id,user_id,agent_id,problem,status,permission_snapshot) VALUES(?,?,?,?,'active',?)",[1,7,1,'Synthetic','ask']);
    s3_throws(static fn()=>ai_staff_insert($p,"INSERT INTO westy_diag_sessions(tenant_id,user_id,agent_id,problem,status,permission_snapshot) VALUES(?,?,?,?,'active',?)",[2,7,1,'Synthetic','ask']),'T11 rejects foreign row values even when caller supplies current tenant');
    s3_throws(static fn()=>ai_staff_stamp($p,2),'T11 cross tenant stamp throws');
});
s3_check((int)$p->query('SELECT ai_staff_id FROM westy_diag_sessions')->fetchColumn()===1,'T9 stamp is in the INSERT');
s3_throws(static fn()=>ai_staff_scope($p,$actor,static function():void{throw new RuntimeException('Synthetic');}),'T10 exceptional scope control');
s3_check(ai_staff_current()===null,'T10 finally pops an exceptional scope');
ai_staff_insert($p,"INSERT INTO westy_diag_sessions(tenant_id,user_id,agent_id,problem,status,permission_snapshot) VALUES(?,?,?,?,'active',?)",[1,7,1,'Human','ask']);
s3_check($p->query('SELECT ai_staff_id FROM westy_diag_sessions ORDER BY id DESC LIMIT 1')->fetchColumn()===null,'T10 later human INSERT remains unstamped');
$bound=ai_staff_reserve_amount($selection,'system','user',['type'=>'object'],8000);
s3_check($bound['amount']>0&&array_keys($bound)===['amount'],'T14 catalog price includes complete input and output bound');
$unpriced=null;try{ai_staff_reserve_amount(['provider'=>'synthetic','model'=>'unknown'],'','',[],8000);}catch(AiStaffRefused $e){$unpriced=$e->getMessage();}
s3_check($unpriced==='ai_spend_unavailable','T15 a model the catalog cannot price is refused, never given a guessed reserve');
$usage=['input'=>100,'cached_input'=>0,'cache_write'=>0,'cache_write_1h'=>0,'output'=>100];
$receipt=['provider'=>'openai','model'=>'gpt-6-luna','usage'=>$usage,'cost_micro_usd'=>60];
// Sessions 11 and 12 are one case (a continuation keeps the workflow); 13 has no workflow; 22 is another tenant's.
$p->exec("INSERT INTO westy_diag_sessions(id,tenant_id,user_id,agent_id,problem,status,permission_snapshot,workflow_key) VALUES
 (11,1,7,1,'Case','active','ask','wf-one'),(12,1,7,1,'Continuation','active','ask','wf-one'),(13,1,7,1,'Other','active','ask',NULL),(22,2,8,2,'Foreign','active','ask',NULL)");
$id=ai_staff_spend_reserve($p,$actor,$selection,'planner',$bound);
s3_check(ai_staff_spend_totals($p,'wf-one',10)['case_micro_usd']===$bound['amount'],'T15 unknown usage counts full reserve');
ai_staff_spend_settle($p,$id,['provider'=>'openai','model'=>'gpt-6-luna','usage'=>null,'cost_micro_usd'=>null]);
s3_check(ai_staff_spend_totals($p,'wf-one',10)['case_micro_usd']===$bound['amount'],'T15 empty usage never looks free');
ai_staff_spend_settle($p,$id,$receipt);
s3_check(ai_staff_spend_totals($p,'wf-one',10)['case_micro_usd']===60,'T14 known cost replaces reserve');
ai_staff_spend_settle($p,$id,array_replace($receipt,['cost_micro_usd'=>0,'usage'=>array_fill_keys(array_keys($usage),0)]));
s3_check(ai_staff_spend_totals($p,'wf-one',10)['case_micro_usd']===60,'T14 settlement is one-way');
// M3 the row names the sponsor at the time it was written, apart from the person whose case it is.
$m3=$p->query('SELECT on_behalf_of_user_id,case_owner_user_id,case_key FROM ai_spend_ledger WHERE id='.$id)->fetch(PDO::FETCH_ASSOC);
s3_check((int)$m3['on_behalf_of_user_id']===9&&(int)$m3['case_owner_user_id']===7&&$m3['case_key']==='wf-one','M3 the sponsor and the case owner are recorded separately');
// M6 a continuation session of the same workflow adds to the same case; M3 with no sponsor, nobody is named.
$p->exec("UPDATE westy_tenant_sponsors SET revoked_at='2026-01-02 00:00:00' WHERE tenant_id=1");
$m6=ai_staff_spend_reserve($p,array_replace($actor,['session_id'=>12]),$selection,'planner',$bound);
$m3=$p->query('SELECT on_behalf_of_user_id,case_owner_user_id,case_key FROM ai_spend_ledger WHERE id='.$m6)->fetch(PDO::FETCH_ASSOC);
s3_check($m3['on_behalf_of_user_id']===null&&(int)$m3['case_owner_user_id']===7&&$m3['case_key']==='wf-one','M3 with no sponsor the row names nobody and still names the case owner');
$p->exec('UPDATE westy_tenant_sponsors SET revoked_at=NULL WHERE tenant_id=1');
s3_check(ai_staff_spend_totals($p,'wf-one',10)['case_micro_usd']===60+$bound['amount'],'M6 two sessions of one workflow share one case total');
ai_staff_spend_reserve($p,array_replace($actor,['session_id'=>13]),$selection,'planner',$bound);
s3_check(ai_staff_spend_totals($p,'wf-one',10)['case_micro_usd']===60+$bound['amount']
    &&ai_staff_spend_totals($p,'session:13',10)['case_micro_usd']===$bound['amount'],'M6 an unrelated session has its own case total');
$p->exec('UPDATE ai_staff_caps SET case_micro_usd='.(60+2*$bound['amount']-1).' WHERE tenant_id=1');
$m6Reason=null;try{ai_staff_spend_reserve($p,$actor,$selection,'planner',$bound);}catch(AiStaffRefused $e){$m6Reason=$e->getMessage();}
s3_check($m6Reason==='ai_cap_case','M6 the continuation already spent the case cap, so the first session is refused');
s3_check(ai_staff_spend_reserve($p,array_replace($actor,['session_id'=>13]),$selection,'planner',$bound)>0,'M6 control: the unrelated case is still under the same cap');
s3_throws(static fn()=>ai_staff_spend_reserve($p,array_replace($actor,['session_id'=>404]),$selection,'planner',$bound),'M6 a reservation for a session that does not exist is refused');
// M7 a call refused before any inference settles at zero; a failure that may have been billed keeps its reserve.
$p->exec('DELETE FROM ai_spend_ledger');$p->exec('UPDATE ai_staff_caps SET case_micro_usd=1000000 WHERE tenant_id=1');
$m7=static fn(array $reply):array=>ai_staff_scope($p,$actor,static fn()=>ai_staff_complete($p,'planner','system','user',['type'=>'object'],$selection,static fn():array=>$reply));
$m7Reply=$m7(['ok'=>false,'error'=>'Refused','rejected_before_inference'=>true,'usage'=>null]);
$m7Row=$p->query('SELECT cost_micro_usd,settled_at,usage_json FROM ai_spend_ledger ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
s3_check(($m7Reply['ok']??null)===false&&(string)$m7Row['cost_micro_usd']==='0'&&$m7Row['settled_at']!==null&&$m7Row['usage_json']===null
    &&ai_staff_spend_totals($p,'wf-one',10)['case_micro_usd']===0,'M7 a call refused before inference settles at zero');
$m7(['ok'=>false,'error'=>'Timed out']);
s3_check(ai_staff_spend_totals($p,'wf-one',10)['case_micro_usd']===$bound['amount'],'M7 an uncertain failure keeps its full reserve');
$m7(['ok'=>false,'error'=>'Refused','rejected_before_inference'=>true]+$receipt);
s3_check(ai_staff_spend_totals($p,'wf-one',10)['case_micro_usd']===$bound['amount']+60,'M7 a refusal that reports usage is charged what it used, never zero');
$p->exec('DELETE FROM ai_spend_ledger');
// H1 the same unattended call: a priced model reaches the provider once, an unpriced one never does.
$h1Calls=0;$h1Spy=static function()use(&$h1Calls):array{$h1Calls++;return ['ok'=>true,'data'=>[]];};
$h1Rows=static fn():int=>(int)$p->query('SELECT COUNT(*) FROM ai_spend_ledger')->fetchColumn();
$h1Before=$h1Rows();
$h1Priced=ai_staff_scope($p,$actor,static fn()=>ai_staff_complete($p,'planner','system','user',['type'=>'object'],$selection,$h1Spy));
s3_check(($h1Priced['ok']??false)===true&&$h1Calls===1&&$h1Rows()===$h1Before+1,'H1 control: a priced model is reserved and called once');
$h1Unpriced=ai_staff_scope($p,$actor,static fn()=>ai_staff_complete($p,'planner','system','user',['type'=>'object'],['provider'=>'synthetic','model'=>'unknown'],$h1Spy));
s3_check($h1Unpriced===['ok'=>false,'ai_staff_refusal'=>'ai_spend_unavailable']&&$h1Calls===1&&$h1Rows()===$h1Before+1,'H1 an unpriced model is refused before the provider, with no reservation');
$calls=0;$provider=static function()use(&$calls,$p):array{s3_check(!$p->inTransaction(),'T16 provider called after reserve commit');$calls++;return ['ok'=>true,'data'=>[]];};
$call=static fn()=>ai_staff_scope($p,$actor,static fn()=>ai_staff_complete($p,'planner','system','user',['type'=>'object'],$selection,$provider));
foreach(['case_micro_usd'=>'ai_cap_case','client_month_micro_usd'=>'ai_cap_client','tenant_day_micro_usd'=>'ai_cap_tenant'] as $key=>$reason){
    $p->exec('DELETE FROM ai_spend_ledger');$p->exec('UPDATE ai_staff_caps SET case_micro_usd=1000000000,client_month_micro_usd=1000000000,tenant_day_micro_usd=1000000000');
    $p->exec('UPDATE ai_staff_caps SET '.$key.'='.$bound['amount'].' WHERE tenant_id=1');
    $calls=0;$result=$call();s3_check($result['ok']&&$calls===1,'T16 '.$key.' exact cap positive control');
    $calls=0;$result=$call();s3_check(!$result['ok']&&$result['ai_staff_refusal']===$reason&&$calls===0,'T16 '.$key.' refuses before provider');
}
$reset=static function()use($p):void{$p->exec('DELETE FROM ai_spend_ledger');$p->exec('UPDATE ai_staff_caps SET case_micro_usd=1000000,client_month_micro_usd=20000000,tenant_day_micro_usd=10000000');};
$reset();$calls=0;s3_check($call()['ok']&&$calls===1,'T17 transaction positive control');
$p->beginTransaction();$calls=0;$result=$call();s3_check($result['ai_staff_refusal']==='ai_spend_unavailable'&&$calls===0&&$p->inTransaction(),'T17 existing transaction is not committed or rolled back');$p->rollBack();
foreach(['caps','ledger'] as $missingPart){
    $reset();$calls=0;s3_check($call()['ok']&&$calls===1,'T17 '.$missingPart.' positive control');
    $table=$missingPart==='caps'?'ai_staff_caps':'ai_spend_ledger';$p->exec('ALTER TABLE '.$table.' RENAME TO s3_hidden');
    $calls=0;$result=$call();s3_check($result['ai_staff_refusal']==='ai_spend_unavailable'&&$calls===0,'T17 '.$missingPart.' unavailable refuses provider');
    $p->exec('ALTER TABLE s3_hidden RENAME TO '.$table);
}
$reset();$calls=0;s3_check($call()['ok']&&$calls===1,'T19 readable caps control');
$config['ai_staff']=['caps'=>['case_micro_usd'=>'100']];$calls=0;$result=$call();
s3_check($result['ai_staff_refusal']==='ai_spend_unavailable'&&$calls===0,'T19 malformed config refuses staff');
s3_check(ai_staff_complete($p,'planner','','',[],$selection,$provider)['ok']&&$calls===1,'T19 attended call remains unchanged');
unset($config['ai_staff']);$reset();$calls=0;s3_check($call()['ok']&&$calls===1,'T20 positive rate limit control');
$config['ai']['rate_limit']=0;$calls=0;$result=$call();s3_check($result['ai_staff_refusal']==='ai_rate_limit_required'&&$calls===0,'T20 zero rate limit refuses staff');
s3_check(ai_staff_complete($p,'planner','','',[],$selection,$provider)['ok']&&$calls===1,'T20 zero limit retains personal behavior');$config['ai']['rate_limit']=20;
$reset();$config['ai_staff']=['caps'=>['case_micro_usd'=>500]];s3_check(ai_staff_caps($p)['case_micro_usd']===500,'T19 configured caps lower saved caps');
$config['ai_staff']['caps']['case_micro_usd']=2000000;s3_check(ai_staff_caps($p)['case_micro_usd']===1000000,'T19 config never raises saved caps');unset($config['ai_staff']);
$before=ai_staff_spend_totals($p,'wf-one',10);$tenant=2;$actorB=array_replace($actor,['id'=>2,'tenant_id'=>2,'agent_id'=>2,'session_id'=>22]);
ai_staff_spend_reserve($p,$actorB,$selection,'planner',$bound);$tenant=1;
s3_check(ai_staff_spend_totals($p,'wf-one',10)===$before,'T21 other tenant spend never enters totals');
foreach([['40001',0],['HY000',1213],['HY000',1205]] as [$state,$code]){
    $error=new PDOException('Synthetic retryable error');$error->errorInfo=[$state,$code,'synthetic'];
    s3_check(westy_stop_retryable_database_error($error),'T28 retryable '.$state.'/'.$code);
}
// M1 read rule: a row written before the registry has no actor_type. It is a person when user_id is
// set and Milepost itself when it is not, and it is never AI staff.
$p->exec("CREATE TABLE audit_log(id INTEGER PRIMARY KEY,tenant_id INT,user_id INT,action TEXT,actor_type TEXT,ai_staff_id INT,on_behalf_of_user_id INT);
 INSERT INTO audit_log(tenant_id,user_id,action,actor_type,ai_staff_id) VALUES(1,7,'old_human',NULL,NULL),(1,NULL,'old_system',NULL,NULL),
  (1,7,'new_human','user',NULL),(1,NULL,'new_system','system',NULL),(1,7,'new_staff','ai_staff',1)");
$m1Read=static function(string $actor,bool $installed=true)use($p):array{
    [$where,$bind]=mp_audit_actor_where(mp_audit_actor_filters(['actor_type'=>$actor]),$installed);
    $q=$p->prepare('SELECT action FROM audit_log WHERE tenant_id=1'.$where.' ORDER BY id');$q->execute($bind);return $q->fetchAll(PDO::FETCH_COLUMN);
};
s3_check($m1Read('user')===['old_human','new_human'],'M1 an old row with a user_id reads as a person, beside rows that say so');
s3_check($m1Read('system')===['old_system','new_system'],'M1 an old row with no user_id reads as Milepost itself, beside rows that say so');
s3_check($m1Read('ai_staff')===['new_staff'],'M1 an old row never reads as AI staff');
$f=mp_audit_actor_filters(['actor_type'=>'ai_staff','on_behalf_of_user_id'=>'7']);
[$sql,$bind]=mp_audit_actor_where($f,true);s3_check($bind===['ai_staff',7]&&!str_contains($sql,'7'),'T25 filter values are bound');
[$sql,$bind]=mp_audit_actor_where($f,false);s3_check(str_contains($sql,'1=0')&&$bind===[],'T11b absent migration cannot broaden an AI filter');
$render=mp_audit_normalize([['user_id'=>7,'actor_type'=>'ai_staff','ai_staff_id'=>1,'on_behalf_of_user_id'=>7]], [7=>'Sponsor'],[],[1=>'<Synthetic>']);
s3_check($render[0]['ai_staff_name']==='<Synthetic>'&&$render[0]['on_behalf_name']==='Sponsor','T25 actor and sponsor labels remain distinct');
// The settings page posts spend caps in dollars; only whole dollars and cents convert.
foreach(['1'=>1000000,'1.5'=>1500000,'12.50'=>12500000,'0'=>0,'0.01'=>10000,'1000'=>1000000000,' 2.05 '=>2050000] as $typed=>$micro)
    s3_check(ai_staff_usd_to_micro((string)$typed)===$micro,'T22 dollars convert exactly: '.trim((string)$typed));
foreach(['-1','1.234','abc','','1e3','10000','1,000','.5'] as $typed)s3_check(ai_staff_usd_to_micro($typed)===null,'T22 not a dollar amount: '.var_export($typed,true));
s3_check(ai_staff_usd_to_micro(5)===null&&ai_staff_usd_to_micro(null)===null,'T22 only typed text converts');
// Outside an AI scope a stamped writer is the caller's own INSERT: no stamp and no tenant requirement of its own.
$humanRows=(int)$p->query('SELECT COUNT(*) FROM westy_diag_sessions')->fetchColumn();$tenant=null;
s3_throws(static fn()=>tenant_require(),'T10 control: no tenant is in scope');
ai_staff_insert($p,"INSERT INTO westy_diag_sessions(tenant_id,user_id,agent_id,problem,status,permission_snapshot) VALUES(?,?,?,?,'active',?)",[1,7,1,'No scope','ask']);
s3_throws(static fn()=>ai_staff_scope($p,$actor,static fn()=>null),'T11 control: an AI scope still requires its tenant');
$tenant=1;
s3_check((int)$p->query('SELECT COUNT(*) FROM westy_diag_sessions')->fetchColumn()===$humanRows+1
    &&$p->query('SELECT ai_staff_id FROM westy_diag_sessions ORDER BY id DESC LIMIT 1')->fetchColumn()===null,'T10 unscoped writer needs no tenant of its own and stays unstamped');
// L5 the stamping seam accepts one plain row only, and says so loudly for every caller.
foreach(["INSERT INTO westy_diag_sessions(tenant_id,user_id,agent_id,problem,status,permission_snapshot,created_at) VALUES(?,?,?,?,'active',?,NOW())",
    "INSERT INTO westy_diag_sessions(tenant_id,user_id,agent_id,problem,status,permission_snapshot) VALUES(?,?,?,?,'active',?),(?,?,?,?,'active',?)",
    "INSERT INTO westy_diag_sessions(tenant_id,user_id,agent_id,problem,status,permission_snapshot) VALUES(?,?,?,?,'active',?) ON DUPLICATE KEY UPDATE problem=problem",
    "INSERT INTO users(tenant_id) VALUES(?)"] as $outside){
    $refused=null;try{ai_staff_insert($p,$outside,[1,7,1,'Outside the grammar','ask']);}catch(Throwable $e){$refused=$e;}
    s3_check($refused instanceof LogicException,'L5 a writer outside the reviewed grammar is refused before it runs');
}
s3_check((int)$p->query("SELECT COUNT(*) FROM westy_diag_sessions WHERE problem='Outside the grammar'")->fetchColumn()===0,'L5 a refused writer inserted nothing');
echo 'PASS '.$checks.' S3 hermetic checks'.PHP_EOL;
