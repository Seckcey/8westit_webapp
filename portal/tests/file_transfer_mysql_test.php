<?php
/** Exercise the real job poll/result and both bearer endpoints in a disposable two-tenant portal. */
declare(strict_types=1);
require_once __DIR__ . '/file_transfer_mysql_fixture.php';
[$db,$dbConfig] = ft_test_database();
$root = core_test_root();
$app = "$root/app";
$storage = "$root/store";
mkdir($storage,0700);
mkdir("$app/lib",0700,true);
foreach (glob(__DIR__ . '/../lib/*.php') as $file) copy($file, "$app/lib/" . basename($file));
foreach (['jobs','file_transfer_upload','file_transfer_content'] as $api) {
    core_test_put("$app/public/api/$api.php",file_get_contents(__DIR__ . "/../public/api/$api.php"));
}
core_test_put("$app/cron/script_run_reconcile.php",file_get_contents(__DIR__.'/../cron/script_run_reconcile.php'));
$settings = ['db'=>$dbConfig,'tenancy'=>['mode'=>'pool'],'force_https'=>true,
    'file_transfer'=>['storage_dir'=>$storage],'app_secret'=>bin2hex(random_bytes(32))];
core_test_put("$app/config/config.php",'<?php $c=' . var_export($settings,true)
    . '; if (is_file(dirname(__DIR__)."/disabled")) $c["file_transfer"]["enabled"]=false; return $c;');
require_once "$app/lib/auth.php";
require_once "$app/lib/tenancy.php";
require_once "$app/lib/jobs.php";
require_once "$app/lib/file_transfer.php";
mp_test_execute_sql_file($db,__DIR__ . '/../db/schema.sql');
$db->exec('DROP TABLE file_transfers');
li_test_apply_job_enum($db);
foreach (['2026-07-01_phase2_alerting.sql','2026-07-03_phase4_scripts_automations.sql','2026-08-21_self_healing_v2.sql',
    '2026-11-16_cron_heartbeats.sql'] as $migration) mp_test_execute_sql_file($db,mp_test_migration($migration));
foreach (['users','clients','automations','audit_log'] as $table) $db->exec("ALTER TABLE $table ADD tenant_id INT UNSIGNED DEFAULT 1");
$db->exec("ALTER TABLE agents ADD tenant_id INT UNSIGNED NOT NULL DEFAULT 1, ADD capabilities_json JSON,
    ADD site_id INT UNSIGNED, ADD group_id INT UNSIGNED, ADD isolated TINYINT DEFAULT 0");
$db->exec("ALTER TABLE jobs ADD queued_at DATETIME, ADD delivered_via VARCHAR(16) NOT NULL DEFAULT 'poll', ADD tool_action_id VARCHAR(64)");
// Pool mode requires the reserved registry anchor. Take its seed from the shipped migration.
$registry=file_get_contents(mp_test_migration('2026-08-10_phase7_t2_tenancy.sql'));
$seeds=array_filter(mp_test_sql_statements($registry),static fn(string $sql): bool=>
    preg_match('/^INSERT IGNORE INTO tenants \(/im',$sql)===1);
ft_check(count($seeds)===1,'unique reserved tenant seed');
$db->exec(reset($seeds));
$db->exec("UPDATE tenants SET name='One' WHERE id=1");
$db->exec("INSERT INTO tenants(id,slug,name) VALUES(2,'two','Two')");
$db->exec("INSERT INTO users(id,tenant_id,username,password_hash,role) VALUES(1,1,'a','','admin'),(2,2,'b','','admin'),
    (3,1,'c','','tech'),(4,1,'d','','admin')");
$tokens = [];
$agent = $db->prepare("INSERT INTO agents(id,tenant_id,agent_uid,auth_token_hash,os_name,agent_version,capabilities_json)
    VALUES(?,?,UUID(),?,'Windows','1.32.0','[\"file_transfer\"]')");
foreach ([1=>1,2=>2,3=>1,4=>1,5=>1,6=>1] as $id=>$tenant) {
    $tokens[$id] = bin2hex(random_bytes(32));
    $agent->execute([$id,$tenant,hash('sha256',$tokens[$id])]);
}
tenant_bind(1);
$baseline=ft_test_baseline($root);
$reference="$root/reference";
mkdir("$reference/lib",0700,true);
foreach (glob("$baseline/lib/*.php") as $lib) copy($lib,"$reference/lib/".basename($lib));
foreach (['public/api/jobs.php','cron/script_run_reconcile.php'] as $entry) core_test_put("$reference/$entry",file_get_contents("$baseline/$entry"));
core_test_put("$reference/config/config.php",'<?php return '.var_export($settings,true).';');
ft_check($db->query("SHOW TABLES LIKE 'file_transfers'")->fetchColumn()===false
    && !str_contains($db->query("SHOW COLUMNS FROM jobs LIKE 'job_type'")->fetch()['Type'],'file_push'),'pre-migration fixture');
$observations=[];
$preOrphanDir="$storage/23";
mkdir($preOrphanDir,0700);
$preOrphan=$preOrphanDir.'/'.bin2hex(random_bytes(16));
file_put_contents($preOrphan,'unreferenced'); touch($preOrphan,time()-86401);
foreach ([$reference,$app] as $portal) {
    $address=ft_test_http_start($portal);
    $db->exec("UPDATE agents SET capabilities_json='[\"powershell_jobs\"]' WHERE id=1");
    $ordinary=mp_job_insert($db,1,1,'message','ordinary');
    $claim=ft_claim_http();
    ft_check((int)$claim['id']===$ordinary && $claim['job_type']==='message' && $claim['payload']==='ordinary','ordinary poll on predecessor schema');
    [$status,$wire]=ft_test_http('jobs.php',1,json_encode(['job_id'=>$ordinary,'status'=>'done','exit_code'=>0,'output'=>'ordinary result']),
        ['Content-Type: application/json']);
    ft_check($status===200 && json_decode($wire,true)===['ok'=>true] && ft_job($ordinary)['output']==='ordinary result'
        && ft_job($ordinary)['status']==='done','ordinary receipt on predecessor schema');
    $refused=mp_job_insert($db,1,1,'message','ordinary');
    $db->exec("UPDATE agents SET capabilities_json='[]' WHERE id=1");
    ft_check(ft_claim_http()===null && ft_job($refused)['status']==='expired','unsupported ordinary poll on predecessor schema');
    $tick=ft_test_tick($portal);
    $heartbeat=$db->query("SELECT last_exit FROM cron_heartbeats WHERE job_name='script_run_reconcile'")->fetchColumn();
    ft_check($tick['internal_error']===0 && $heartbeat==='ok' && is_file($preOrphan),'old-schema cron and heartbeat');
    unset($claim['id']);
    $observations[]=[$claim,$status,$wire,ft_job($refused)['output'],$tick,$heartbeat,ft_test_errors($portal)];
}
ft_check($observations[0]===$observations[1],'old-schema poll, result, refusal, sweep and PHP error log match main');
$db->exec("UPDATE agents SET capabilities_json='[\"file_transfer\"]' WHERE id=1");
mp_test_execute_sql_file($db,mp_test_migration('2026-12-10_file_transfers.sql'));

function ft_record(int $id): array
{
    global $db;
    return li_test_row($db,'SELECT * FROM file_transfers WHERE id=?',[$id]);
}
function ft_job(int $id): array
{
    global $db;
    return li_test_row($db,'SELECT * FROM jobs WHERE id=?',[$id]);
}
function ft_claim_http(): ?array
{
    [$code,$wire] = ft_test_http('jobs.php');
    ft_check($code===200,'poll succeeded');
    return json_decode($wire,true,8,JSON_THROW_ON_ERROR)['job'];
}
function ft_receipt(int $job, array $result, string $status='done', ?array &$reply=null): int
{
    [$code,$wire]=ft_test_http('jobs.php',1,json_encode(['job_id'=>$job,'status'=>$status,'exit_code'=>$status==='done'?0:1,
        'output'=>json_encode($result)]),['Content-Type: application/json']);
    $reply=json_decode($wire,true,8,JSON_THROW_ON_ERROR);
    return $code;
}
function ft_refused(callable $work, int $code): FtRefused
{
    try { $work(); } catch (FtRefused $e) { ft_check($e->getCode()===$code,'expected refusal status'); return $e; }
    throw new RuntimeException('operation unexpectedly admitted');
}
function ft_disk(int $id): string
{
    global $storage;
    $row=ft_record($id);
    return "$storage/{$row['tenant_id']}/{$row['storage_name']}";
}
function ft_push_fixture(string $body): array
{
    global $db;
    $id=ft_begin_push($db,1,1,'report.txt',strlen($body));
    if ($body!=='') ft_append_browser_chunk($db,1,$id,0,$body);
    return [$id,ft_complete_push($db,1,$id,hash('sha256',$body))];
}
function ft_pull_fixture(): array
{
    global $db;
    $id=ft_request_pull($db,1,1,'C:\\Reports\\report.txt');
    return [$id,(int)ft_record($id)['job_id']];
}
function ft_uploaded(string $url, int $offset, string $body, int $code, int $expected): void
{
    [$actual,$wire]=ft_test_http("$url&offset=$offset",1,$body,['Content-Type: application/octet-stream']);
    ft_check($actual===$code && json_decode($wire,true)['bytes']===$expected,'offset, replay and bounded response');
}

$body = random_bytes(73);
$size = strlen($body);
$hash = hash('sha256',$body);
$pushResult = ['ok'=>true,'bytes'=>$size,'sha256'=>$hash,'saved_as'=>FT_SEND_DIR.'\\report.txt'];
$pullResult = ['ok'=>true,'bytes'=>$size,'sha256'=>$hash,'name'=>'report.txt'];
$priorJobs=(int)$db->query('SELECT COUNT(*) FROM jobs')->fetchColumn();
foreach ([str_repeat("\u{754C}",41),str_repeat('x',117).'.pdf'] as $longName) {
    ft_refused(fn()=>ft_begin_push($db,1,1,$longName,0),400);
    ft_refused(fn()=>ft_request_pull($db,1,1,'D:\\'.$longName),400);
}
ft_check((int)$db->query('SELECT COUNT(*) FROM file_transfers')->fetchColumn()===0
    && (int)$db->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===$priorJobs && !is_dir("$storage/1"),
    'long names create no row, job, or private file');
ft_refused(fn()=>ft_begin_push($db,1,3,'test',1),404);
ft_refused(fn()=>ft_begin_push($db,2,1,'test',1),404);
ft_refused(fn()=>ft_begin_push($db,1,1,'test',FT_MAX_BYTES+1),413);
ft_refused(fn()=>ft_request_pull($db,1,1,'C:\\Windows\\System32\\config\\SAM'),400);
foreach (['file_push','file_pull'] as $type) {
    try { mp_job_insert($db,1,1,$type,'{}'); throw new LogicException('generic mint succeeded'); }
    catch (MpJobContractRefused) {}
}
$id=ft_begin_push($db,1,1,'report.txt',$size);
ft_refused(fn()=>ft_append_browser_chunk($db,4,$id,0,$body),404);
tenant_unbind(); tenant_bind(2);
ft_refused(fn()=>ft_complete_push($db,2,$id,$hash),404);
tenant_unbind(); tenant_bind(1);
ft_check(ft_append_browser_chunk($db,1,$id,0,$body)===$size
    && ft_append_browser_chunk($db,1,$id,0,$body)===$size,'browser last-chunk replay');
ft_refused(fn()=>ft_append_browser_chunk($db,1,$id,0,str_repeat('x',$size)),409);
ft_refused(fn()=>ft_complete_push($db,1,$id,hash('sha256','different')),410);
ft_check(ft_record($id)['state']==='failed' && ft_record($id)['job_id']===null && !is_file(ft_disk($id)),'bad browser hash never mints');
$id=ft_begin_push($db,1,1,'report.txt',$size);
ft_refused(fn()=>ft_complete_push($db,1,$id,$hash),409);
ft_check(ft_append_browser_chunk($db,1,$id,0,substr($body,0,3))===3,'resume empty early finish');
ft_refused(fn()=>ft_complete_push($db,1,$id,$hash),409);
ft_check(ft_record($id)['state']==='uploading' && ft_record($id)['job_id']===null
    && file_get_contents(ft_disk($id))===substr($body,0,3),'partial finish preserves bytes and reservation');
ft_append_browser_chunk($db,1,$id,3,substr($body,3));
// The original 410 assertion covers a complete upload whose physical size has actually changed.
file_put_contents(ft_disk($id),'');
ft_refused(fn()=>ft_complete_push($db,1,$id,$hash),410);
[$emptyId,$emptyJob]=ft_push_fixture('');
ft_check((int)ft_claim_http()['id']===$emptyJob,'empty send poll');
$emptyUrl="file_transfer_content.php?job=$emptyJob";
[$code,$zero,$headers]=ft_test_http($emptyUrl);
ft_check($code===200 && $zero==='' && $headers['content-length']==='0'
    && ft_test_http($emptyUrl,1,null,['Range: bytes=0-'])[0]===416,'empty stream and unsatisfiable resume');
ft_check(ft_receipt($emptyJob,array_replace($pushResult,['bytes'=>0,'sha256'=>hash('sha256','')]))===200
    && ft_record($emptyId)['state']==='done','empty send completion');
[$id,$job]=ft_push_fixture($body);
$file=ft_disk($id);
ft_check((fileperms($file)&0777)===0600 && (fileperms(dirname($file))&0777)===0700,'private storage modes');
ft_refused(fn()=>ft_request_pull($db,1,1,'C:\\report.txt'),409);
$content="file_transfer_content.php?job=$job";
$upload="file_transfer_upload.php?job=$job";
ft_check(ft_test_http($content)[0]===404 && ft_test_http($content,0)[0]===401,'queued and unauthenticated refusals');
ft_check(ft_test_http($content,1,'')[0]===405 && ft_test_http($upload.'&offset=0')[0]===405,'HTTP methods');
ft_check(ft_test_http('file_transfer_content.php?job[]=1')[0]===400,'strict query shape');
ft_check(json_decode(ft_test_http("jobs.php?job_id=$job")[1],true)['job']===null,'by-id wake cannot deliver');
ft_check((int)ft_claim_http()['id']===$job && ft_record($id)['state']==='delivering','poll claims atomically');
$db->prepare("UPDATE jobs SET delivered_via='realtime' WHERE id=?")->execute([$job]);
$wake=json_decode(ft_test_http("jobs.php?job_id=$job")[1],true);
ft_check($wake['job']===null && $wake['reason']==='polling_required'
    && ft_test_http($content)[0]===404 && ft_receipt($job,$pushResult)===404,'realtime row cannot deliver, read or settle');
$db->prepare("UPDATE jobs SET delivered_via='poll' WHERE id=?")->execute([$job]);
$db->prepare('UPDATE jobs SET script_run_id=? WHERE id=?')->execute([82,$job]);
ft_check(ft_receipt($job,$pushResult)===404 && ft_job($job)['output']===null,'a conflicting saved-run link cannot route raw output');
$db->prepare('UPDATE jobs SET script_run_id=NULL WHERE id=?')->execute([$job]);
[$code,$wire,$headers]=ft_test_http($content);
ft_check($code===200 && $wire===$body && $headers['content-length']===(string)$size
    && $headers['content-type']==='application/octet-stream' && str_contains($headers['cache-control'],'no-store')
    && $headers['x-content-type-options']==='nosniff','verified complete stream');
[$code,$wire,$headers]=ft_test_http($content,1,null,['Range: bytes=7-']);
ft_check($code===206 && $wire===substr($body,7) && $headers['content-range']==='bytes 7-72/73','open range');
foreach (['bytes=73-','bytes=1-2','bytes=1-,3-'] as $range) {
    ft_check(ft_test_http($content,1,null,["Range: $range"])[0]===416,'unsupported range');
}
foreach ([2,3] as $other) {
    $foreign=ft_test_http($content,$other);
    $absent=ft_test_http('file_transfer_content.php?job=99999',$other);
    ft_check($foreign[0]===404 && array_slice($foreign,0,2)===array_slice($absent,0,2),'indistinguishable content denial');
}
ft_check(ft_test_http($upload.'&offset=0',1,'x')[0]===404,'wrong upload direction');
$db->exec("UPDATE users SET role='tech' WHERE id=1");
ft_check(ft_test_http($content)[0]===404,'revoked requester cannot authorize content');
$db->exec("UPDATE users SET role='admin' WHERE id=1");
$hold=ft_hold($db,1,1);
ft_check(ft_test_http($content)[0]===429,'per-agent cap');
ft_release($db,$hold);
$holds=[ft_hold($db,1,3),ft_hold($db,1,4)];
ft_refused(fn()=>ft_hold($db,1,5),429);
tenant_unbind(); tenant_bind(2);
$otherTransfer=ft_begin_push($db,2,2,'share.txt',$size);
ft_append_browser_chunk($db,2,$otherTransfer,0,$body);
$otherJob=ft_complete_push($db,2,$otherTransfer,$hash);
ft_check((int)json_decode(ft_test_http('jobs.php',2)[1],true)['job']['id']===$otherJob,'tenant B claims independently');
[$otherCode,$otherBody]=ft_test_http("file_transfer_content.php?job=$otherJob",2);
ft_check($otherCode===200 && $otherBody===$body,'real content endpoint serves B while A holds both slots');
ft_cancel($db,2,$otherTransfer);
// Wait for the single-threaded fixture to release B's stream slot before taking a synthetic hold.
ft_check(ft_test_http('file_transfer_content.php?job=0',2)[0]===400,'B stream finished');
tenant_unbind(); tenant_bind(1);
$holds[]=ft_hold($db,2,2);
ft_check(count($holds)===3,'tenant B gets a slot while tenant A is full');
$holds[]=ft_hold($db,2,7);
ft_refused(fn()=>ft_hold($db,3,8),429);
ft_check(ft_test_http($content)[0]===429,'global cap');
foreach ($holds as $held) ft_release($db,$held);
// Simulate a PHP worker blocked in output: its SQL session stays completely idle during the wait.
$leaseDb=new PDO("mysql:host={$dbConfig['host']};port={$dbConfig['port']};dbname={$dbConfig['name']}",
    $dbConfig['user'],$dbConfig['pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$stuck=ft_hold($leaseDb,1,1);
ft_check((int)$leaseDb->query('SELECT @@SESSION.wait_timeout')->fetchColumn()===FT_SLOT_IDLE_SECONDS,'server owns the slot deadline');
$leaseDb->exec('SET SESSION wait_timeout=1');
ft_refused(fn()=>ft_hold($db,1,1),429);
$until=microtime(true)+6;
do {
    usleep(100000);
    try { $replacement=ft_hold($db,1,1); break; }
    catch (FtRefused $e) { ft_check($e->getCode()===429,'busy while stalled session lives'); }
} while (microtime(true)<$until);
ft_check(isset($replacement),'idle database session gives its slots back with the PHP worker still alive');
ft_release($leaseDb,$stuck);
ft_refused(fn()=>ft_hold($db,1,1),429);
ft_release($db,$replacement);
$in=fopen('php://temp','w+b'); fwrite($in,$body); rewind($in);
$hold=ft_hold($db,1,1);
ft_check(ft_read_upload($db,$hold,$in,$size)===$body,'bounded reader preserves chunk bytes');
rewind($in);
ft_refused(fn()=>ft_read_upload($db,$hold,$in,$size+1),400);
fclose($in); ft_release($db,$hold);
touch("$app/disabled");
ft_check(ft_test_http($content)[0]===503,'kill switch stops content');
unlink("$app/disabled");
ft_check(ft_receipt($job,$pushResult)===200 && !file_exists($file) && ft_record($id)['state']==='done','push result purges immediately');
ft_check(json_decode(ft_job($job)['output'],true)===$pushResult,'only bounded push metadata');
ft_check(ft_test_http($content)[0]===404 && ft_receipt($job,['ok'=>false,'reason'=>'timed_out'],'done',$reply)===404
    && $reply===['ok'=>false,'error'=>'Transfer unavailable'] && ft_record($id)['reason_code']===null
    && ft_job($job)['status']==='done' && json_decode(ft_job($job)['output'],true)===$pushResult,'terminal is immutable');

[$id,$job]=ft_pull_fixture();
$upload="file_transfer_upload.php?job=$job";
ft_check(ft_test_http($upload.'&offset=0',1,'x')[0]===404,'queued upload');
ft_check((int)ft_claim_http()['id']===$job && ft_record($id)['state']==='receiving','receiving only after poll');
ft_check(ft_test_http($upload.'&offset=0&last_progress_at=1',1,'x')[0]===400,'caller cannot set the progress clock');
ft_check(ft_test_http("file_transfer_content.php?job=$job")[0]===404,'wrong content direction');
foreach ([2,3] as $other) {
    $foreign=ft_test_http($upload.'&offset=0',$other,'x');
    $absent=ft_test_http('file_transfer_upload.php?job=99999&offset=0',$other,'x');
    ft_check($foreign[0]===404 && array_slice($foreign,0,2)===array_slice($absent,0,2),'indistinguishable upload denial');
}
ft_check(ft_test_http($upload.'&offset=0',1,str_repeat('x',FT_CHUNK_BYTES+1))[0]===413,'chunk cap');
touch("$app/disabled");
ft_check(ft_test_http($upload.'&offset=0',1,'x')[0]===503,'kill switch stops upload');
unlink("$app/disabled");
ft_uploaded($upload,1,$body,409,0);
ft_uploaded($upload,0,substr($body,0,5),200,5);
ft_uploaded($upload,0,'wrong',409,5);
ft_uploaded($upload,0,substr($body,0,5),200,5);
file_put_contents(ft_disk($id),'uncommitted',FILE_APPEND);
ft_uploaded($upload,5,substr($body,5),200,$size);
ft_uploaded($upload,0,substr($body,0,5),409,$size);
$final="$upload&offset=$size&final=1&sha256=$hash&bytes=$size";
ft_check(ft_test_http($final,1,'')[0]===200 && ft_test_http($final,1,'')[0]===200,'idempotent final verification');
ft_check(ft_test_http("$upload&offset=5&final=1&sha256=$hash&bytes=$size",1,substr($body,5))[0]===200,
    'sealed replay with the exact final data chunk');
ft_refused(fn()=>ft_open_download($db,1,$id),404);
ft_check(ft_test_http($upload."&offset=$size",1,'extra')[0]===409,'sealed bytes are immutable');
ft_check(ft_test_http("$upload&offset=$size&final=1&sha256=".hash('sha256','different')."&bytes=$size",1,'')[0]===409,
    'conflicting retry cannot replace an accepted seal');
ft_check(ft_receipt($job,$pullResult)===200 && ft_record($id)['state']==='ready','both receipts needed');
ft_refused(fn()=>ft_open_download($db,4,$id),404);
tenant_unbind(); tenant_bind(2);
ft_refused(fn()=>ft_open_download($db,2,$id),404);
ft_refused(fn()=>ft_append_browser_chunk($db,2,$id,0,'x'),404);
tenant_unbind(); tenant_bind(1);
foreach ([1,2] as $_) {
    $open=ft_open_download($db,1,$id);
    ft_check(stream_get_contents($open['handle'])===$body && ft_record($id)['state']==='downloaded','requester can repeat download');
    fclose($open['handle']);
}
$file=ft_disk($id);
$db->prepare('UPDATE file_transfers SET expires_at=UTC_TIMESTAMP() WHERE id=?')->execute([$id]);
ft_refused(fn()=>ft_open_download($db,1,$id),404);
tenant_unbind(); tenant_bind(2);
ft_sweep($db);
ft_check(is_file($file) && ft_record($id)['state']==='downloaded','tenant sweep cannot expire a foreign transfer');
tenant_unbind(); tenant_bind(1);
$old=dirname($file).'/'.bin2hex(random_bytes(16));
$young=dirname($file).'/'.bin2hex(random_bytes(16));
file_put_contents($old,'old'); touch($old,time()-86410); file_put_contents($young,'young');
$CONFIG['file_transfer']['enabled']=false;
ft_refused(fn()=>ft_request_pull($db,1,1,'C:\\report.txt'),503);
ft_sweep($db);
ft_check(!is_file($old) && is_file($young) && !is_file($file) && ft_record($id)['state']==='expired','retention and orphan cleanup while disabled');
unset($CONFIG['file_transfer']['enabled']);
$removedDir="$storage/19";
mkdir($removedDir,0700);
$orphan=$removedDir.'/'.bin2hex(random_bytes(16));
file_put_contents($orphan,'orphan'); touch($orphan,time()-FT_RETENTION_SECONDS-5);
ft_sweep($db);
ft_check(is_file($orphan),'single tenant sweep cannot inspect another storage directory');
tenant_unbind();
ft_sweep_removed_tenants($db);
ft_check(!is_file($orphan) && is_file($young),'cron removes old orphans left by a removed tenant');
tenant_bind(1);

foreach (['demotion','inactive','disabled','expired','pin','disk','version','capability'] as $case) {
    [$id,$job]=ft_push_fixture($body);
    if ($case==='demotion') $db->exec("UPDATE users SET role='tech' WHERE id=1");
    if ($case==='inactive') $db->exec('UPDATE users SET is_active=0 WHERE id=1');
    if ($case==='disabled') touch("$app/disabled");
    if ($case==='expired') $db->prepare('UPDATE file_transfers SET expires_at=UTC_TIMESTAMP() WHERE id=?')->execute([$id]);
    if ($case==='pin') $db->prepare("UPDATE jobs SET payload=REPLACE(payload,'report.txt','other.txt') WHERE id=?")->execute([$job]);
    if ($case==='disk') file_put_contents(ft_disk($id),str_repeat('x',$size));
    if ($case==='version') $db->exec("UPDATE agents SET agent_version='1.31.0' WHERE id=1");
    if ($case==='capability') $db->exec("UPDATE agents SET capabilities_json='[]' WHERE id=1");
    ft_check(ft_claim_http()===null && !in_array(ft_job($job)['status'],['queued','running'],true)
        && in_array(ft_record($id)['state'],['failed','expired'],true) && !is_file(ft_disk($id)), 'claim refusal: '.$case);
    $reason=match ($case) {
        'demotion','inactive'=>'requester_inactive','disabled'=>'disabled','expired'=>'expired',
        'pin'=>'invalid_payload','disk'=>'hash_mismatch','version','capability'=>'unsupported_agent'
    };
    ft_check(ft_job($job)['status']===($case==='expired'?'expired':'error')
        && ft_record($id)['state']===($case==='expired'?'expired':'failed') && ft_record($id)['reason_code']===$reason
        && json_decode(ft_job($job)['output'],true)===['ok'=>false,'reason'=>$reason],'exact claim refusal: '.$case);
    $audits=$db->prepare("SELECT COUNT(*) FROM audit_log WHERE action='file_transfer_refused' AND agent_id=1 AND detail LIKE ?");
    $audits->execute(["transfer=$id %"]);
    ft_check((int)$audits->fetchColumn()===1,'exactly one typed refusal audit');
    $db->exec("UPDATE users SET role='admin',is_active=1 WHERE id=1");
    $db->exec("UPDATE agents SET capabilities_json='[\"file_transfer\"]',agent_version='1.32.0' WHERE id=1");
    if ($case==='disabled') unlink("$app/disabled");
}
foreach (['truncated','corrupt','missing','payload','transfer','size','digest','symlink','hardlink'] as $case) {
    [$id,$job]=ft_push_fixture($body); ft_claim_http();
    if ($case==='missing') unlink(ft_disk($id));
    elseif ($case==='payload') $db->prepare("UPDATE jobs SET payload='{}' WHERE id=?")->execute([$job]);
    elseif (in_array($case,['transfer','size','digest'],true)) {
        $pin=json_decode(ft_job($job)['payload'],true,8,JSON_THROW_ON_ERROR);
        $pin=match ($case) {
            'transfer'=>array_replace($pin,['transfer'=>$id+1]), 'size'=>array_replace($pin,['bytes'=>$size+1]),
            'digest'=>array_replace($pin,['sha256'=>hash('sha256','different')])
        };
        $db->prepare('UPDATE jobs SET payload=? WHERE id=?')->execute([json_encode($pin),$job]);
    } elseif (in_array($case,['symlink','hardlink'],true)) {
        $outside="$root/independent";
        file_put_contents($outside,$body);
        chmod($outside,0600);
        unlink(ft_disk($id));
        ft_check($case==='symlink'?symlink($outside,ft_disk($id)):link($outside,ft_disk($id)),'link fixture');
    }
    else file_put_contents(ft_disk($id),$case==='corrupt'?str_repeat('x',$size):'short');
    ft_check(ft_test_http("file_transfer_content.php?job=$job")[0]===410 && ft_record($id)['state']==='failed',
        'content integrity refusal: '.$case);
    if (in_array($case,['symlink','hardlink'],true)) ft_check(file_get_contents($outside)===$body,'link target preserved');
}
[$id,$job]=ft_pull_fixture();
$db->exec("UPDATE agents SET capabilities_json='[\"powershell_jobs\"]' WHERE id=1");
$ordinary=mp_job_insert($db,1,1,'message','fixture');
$db->prepare('UPDATE file_transfers SET expires_at=UTC_TIMESTAMP() WHERE id=?')->execute([$id]);
ft_check(ft_claim_http()===null && ft_job($ordinary)['status']==='queued'
    && json_decode(ft_job($job)['output'],true)===['ok'=>false,'reason'=>'expired'],
    'an expired unsupported transfer emits only the typed refusal and leaves other work queued');
$db->prepare("UPDATE jobs SET status='expired' WHERE id=?")->execute([$ordinary]);
$db->exec("UPDATE agents SET capabilities_json='[\"file_transfer\"]' WHERE id=1");
foreach (['unsealed','final_hash','final_size','result_hash','result_bytes','extra'] as $case) {
    [$id,$job]=ft_pull_fixture(); ft_claim_http();
    $url="file_transfer_upload.php?job=$job&offset=0";
    if ($case!=='unsealed') {
        $digest=$case==='final_hash'?str_repeat('a',64):$hash;
        $bytes=$case==='final_size'?$size+1:$size;
        $http=ft_test_http("$url&final=1&bytes=$bytes&sha256=$digest",1,$body)[0];
        ft_check($http===(str_starts_with($case,'final_')?410:200),'final call with body');
    }
    if (!str_starts_with($case,'final_')) {
        $result=match($case) {
            'result_hash'=>array_replace($pullResult,['sha256'=>str_repeat('a',64)]),
            'result_bytes'=>array_replace($pullResult,['bytes'=>$size+1]),
            'extra'=>$pullResult+['debug'=>'discard-fixture-content'], default=>$pullResult};
        ft_check(ft_receipt($job,$result)===200,'typed failure receipt stored');
    }
    ft_check(ft_record($id)['state']==='failed' && !is_file(ft_disk($id)) && ft_job($job)['status']==='error','failed pull is unreachable');
    ft_check(array_keys(json_decode(ft_job($job)['output'],true))===['ok','reason'],'bounded job error');
}
[$id,$job]=ft_push_fixture($body); ft_claim_http();
ft_receipt($job,array_replace($pushResult,['bytes'=>1]));
ft_check(ft_record($id)['state']==='failed' && !is_file(ft_disk($id)),'mismatched push receipt');
[$id,$job]=ft_pull_fixture(); ft_claim_http();
$final="file_transfer_upload.php?job=$job&offset=$size&final=1&bytes=$size&sha256=$hash";
ft_uploaded("file_transfer_upload.php?job=$job",0,$body,200,$size);
ft_check(ft_test_http($final,1,'')[0]===200,'seal the verified pull before tampering');
file_put_contents(ft_disk($id),'tail',FILE_APPEND);
ft_check(ft_test_http($final,1,'')[0]===410 && ft_record($id)['state']==='failed' && !is_file(ft_disk($id)),
    'seal retries cannot repair or silently alter a changed sealed file');
[$id,$job]=ft_push_fixture($body); ft_claim_http();
$file=ft_disk($id);
$db->prepare('DELETE FROM file_transfers WHERE id=?')->execute([$id]);
ft_check(ft_test_http("file_transfer_content.php?job=$job")[0]===404 && ft_receipt($job,$pushResult)===404
    && json_decode(ft_job($job)['output'],true)===['ok'=>false,'reason'=>'transfer_missing'],
    'a missing running transfer produces only a bounded refusal');
touch($file,time()-FT_RETENTION_SECONDS-5);
ft_sweep($db);
[$id,$job]=ft_push_fixture($body);
$file=ft_disk($id);
$db->prepare('DELETE FROM file_transfers WHERE id=?')->execute([$id]);
ft_check(ft_claim_http()===null && ft_job($job)['status']==='error'
    && json_decode(ft_job($job)['output'],true)['reason']==='transfer_missing','missing transfer closes only its job');
touch($file,time()-FT_RETENTION_SECONDS-5);
ft_sweep($db);
ft_check(!file_exists($file),'unreferenced job bytes removed');
[$id,$job]=ft_pull_fixture(); ft_claim_http();
$db->exec('UPDATE users SET is_active=0 WHERE id=1');
ft_check(ft_test_http("file_transfer_upload.php?job=$job&offset=0",1,$body)[0]===404,'revoked requester cannot write');
$db->exec('UPDATE users SET is_active=1 WHERE id=1');
$db->prepare("UPDATE jobs SET status='expired' WHERE id=?")->execute([$job]);
ft_check(ft_test_http("file_transfer_upload.php?job=$job&offset=0",1,$body)[0]===404
    && ft_receipt($job,$pullResult,'done',$reply)===404 && $reply===['ok'=>false,'error'=>'Transfer unavailable'],'cancelled job cannot reopen');
ft_sweep($db);
ft_check(ft_record($id)['state']==='failed' && ft_record($id)['reason_code']==='job_closed' && !is_file(ft_disk($id))
    && ft_job($job)['status']==='expired' && ft_job($job)['output']===null,'cancel cleanup');
tenant_unbind(); tenant_bind(2);
$id=ft_request_pull($db,2,2,'C:\\report.txt');
$job=(int)ft_record($id)['job_id'];
[$code,$wire]=ft_test_http('jobs.php',2);
ft_check($code===200 && (int)json_decode($wire,true)['job']['id']===$job,'second tenant claims its own transfer');
$file=ft_disk($id);
$db->prepare('UPDATE file_transfers SET expires_at=UTC_TIMESTAMP() WHERE id=?')->execute([$id]);
$db->exec("UPDATE tenants SET status='suspended' WHERE id=2");
ft_check(ft_test_http("file_transfer_upload.php?job=$job&offset=0",2,$body)[0]===404,'suspended tenant cannot write');
$CONFIG['file_transfer']['storage_dir']="$root/missing";
ft_refused(fn()=>ft_sweep($db),503);
// Hold due work in two tenants on an unavailable volume. The independent sweep logs only once.
tenant_unbind(); tenant_bind(1);
$CONFIG['file_transfer']['storage_dir']=$storage;
$otherDue=ft_begin_push($db,1,1,'tick',0);
$db->prepare('UPDATE file_transfers SET expires_at=UTC_TIMESTAMP() WHERE id=?')->execute([$otherDue]);
tenant_unbind(); tenant_bind(2);
$beforeLog=count(ft_test_errors($app));
rename($storage,"$root/offline");
try {
    $tick=ft_test_tick($app);
    ft_check($tick['internal_error']===0 && $db->query("SELECT last_exit FROM cron_heartbeats WHERE job_name='script_run_reconcile'")->fetchColumn()==='ok',
        'sweep failure preserves script-run heartbeat');
    ft_check(array_slice(ft_test_errors($app),$beforeLog)===['File transfer cleanup pending.'],'one fixed warning for all tenants');
} finally { rename("$root/offline",$storage); }
tenant_unbind(); tenant_bind(1); ft_sweep($db); tenant_unbind(); tenant_bind(2);
ft_check(ft_record($id)['state']==='receiving' && ft_record($id)['purged_at']===null && is_file($file),
    'unavailable storage preserves proof of pending erasure');
$CONFIG['file_transfer']['storage_dir']=$storage;
ft_sweep($db);
ft_check(ft_record($id)['state']==='expired' && !is_file($file),'suspended tenant cleanup retries successfully');
$db->exec("UPDATE tenants SET status='active' WHERE id=2");
tenant_unbind(); tenant_bind(1);
[$id,$job]=ft_pull_fixture(); ft_claim_http();
$file=ft_disk($id);
$sparse=fopen($file,'r+b'); ftruncate($sparse,FT_MAX_BYTES); fclose($sparse);
clearstatcache(true,$file);
$db->prepare('UPDATE file_transfers SET stored_bytes=? WHERE id=?')->execute([FT_MAX_BYTES,$id]);
ft_check(ft_test_http("file_transfer_upload.php?job=$job&offset=".FT_MAX_BYTES,1,'x')[0]===413 && filesize($file)===FT_MAX_BYTES,'total limit before writing');
$db->prepare('UPDATE file_transfers SET expires_at=UTC_TIMESTAMP() WHERE id=?')->execute([$id]);
ft_sweep($db);
ft_check(ft_record($id)['state']==='expired' && ft_job($job)['status']==='expired' && !file_exists($file),'expiry cancels unfinished job');
$db->exec("SET time_zone='-07:00'");
$id=ft_begin_push($db,1,1,'sample',0);
$row=ft_record($id);
ft_check(strtotime($row['expires_at'].' UTC')-strtotime($row['created_at'].' UTC')===FT_RETENTION_SECONDS,
    'creation and expiry use the same UTC clock');
$db->exec("SET time_zone='+00:00'");
$db->prepare('UPDATE file_transfers SET expires_at=UTC_TIMESTAMP() WHERE id=?')->execute([$id]);
ft_sweep($db);
$ids=[];
$id=ft_begin_push($db,1,1,'cancel.txt',1);
ft_append_browser_chunk($db,1,$id,0,'x');
$db->exec("UPDATE users SET role='tech' WHERE id=1");
ft_refused(fn()=>ft_cancel($db,1,$id),404);
$db->exec("UPDATE users SET role='admin' WHERE id=1");
$CONFIG['file_transfer']['storage_dir']="$root/missing";
ft_refused(fn()=>ft_cancel($db,1,$id),503);
ft_check(ft_record($id)['state']==='failed' && ft_record($id)['purged_at']===null && file_exists(ft_disk($id)),
    'cancellation revokes access and records unavailable erasure');
$CONFIG['file_transfer']['storage_dir']=$storage;
ft_sweep($db); ft_cancel($db,1,$id);
ft_check(ft_record($id)['job_id']===null && ft_record($id)['reason_code']==='cancelled' && !is_file(ft_disk($id)),
    'cancel an abandoned browser upload before mint');
[$id,$job]=ft_push_fixture($body); ft_claim_http();
$device=li_test_row($db,'SELECT * FROM agents WHERE id=?',[1]);
$opened=ft_content($db,$device,$job);
ft_cancel($db,1,$id);
ft_check(fstat($opened['handle'])['nlink']===0 && ft_job($job)['status']==='error','cancellation unlinks an open send');
ft_refused(fn()=>ft_stream_progress($db,$device,$job,$id),404);
fclose($opened['handle']);
$id=ft_begin_push($db,1,1,'resume.txt',$size);
ft_append_browser_chunk($db,1,$id,0,substr($body,0,3));
ft_refused(fn()=>ft_complete_push($db,1,$id,$hash),409);
ft_append_browser_chunk($db,1,$id,3,substr($body,3));
$job=ft_complete_push($db,1,$id,$hash);
ft_check(ft_job($job)['status']==='queued' && ft_record($id)['state']==='queued','resuming an early finish mints a normal push');
ft_cancel($db,1,$id);
foreach (['uploading','queued','delivering','receiving'] as $state) {
    if ($state==='uploading') {
        $id=ft_begin_push($db,1,1,'report.txt',$size); $job=null;
    } elseif ($state==='delivering') {
        [$id,$job]=ft_push_fixture($body); ft_claim_http();
    } else {
        [$id,$job]=ft_pull_fixture();
        if ($state==='receiving') ft_claim_http();
    }
    $disk=ft_disk($id);
    ft_check(ft_record($id)['state']===$state,'stall case starts in '.$state);
    $old=$db->prepare('UPDATE file_transfers SET created_at=TIMESTAMPADD(HOUR,-2,UTC_TIMESTAMP()),
        last_progress_at=TIMESTAMPADD(SECOND,?,UTC_TIMESTAMP()) WHERE id=?');
    $old->execute([-(FT_IDLE_SECONDS-10),$id]);
    $before=ft_record($id)['last_progress_at'];
    if ($state==='uploading') ft_append_browser_chunk($db,1,$id,0,$body);
    if ($state==='receiving') ft_uploaded("file_transfer_upload.php?job=$job",0,$body,200,$size);
    if ($state==='delivering') {
        ft_check(ft_test_http("file_transfer_content.php?job=$job",1,null,['Range: bytes=999-'])[0]===416
            && ft_record($id)['last_progress_at']===$before,'invalid range produces no progress');
        ft_check(ft_test_http("file_transfer_content.php?job=$job",1,null,['Range: bytes=1-'])[0]===206,'stream bytes');
        // The client can finish reading Content-Length before the server commits its final progress checkpoint.
        ft_check(ft_test_http('file_transfer_content.php?job=0')[0]===400,'serial HTTP fixture completed the stream');
    }
    ft_sweep($db);
    ft_check(ft_record($id)['state']===$state && ($state==='queued' || ft_record($id)['last_progress_at']>$before),
        'active transfer stays open: '.$state);
    $old->execute([-(FT_IDLE_SECONDS-10),$id]);
    $before=ft_record($id)['last_progress_at'];
    if ($state==='uploading') ft_append_browser_chunk($db,1,$id,0,$body);
    if ($state==='receiving') ft_uploaded("file_transfer_upload.php?job=$job",0,$body,200,$size);
    ft_check(ft_record($id)['last_progress_at']===$before,'retries do not renew the activity window');
    $old->execute([-FT_IDLE_SECONDS-1,$id]);
    ft_sweep($db); ft_sweep($db);
    ft_check(ft_record($id)['state']==='failed' && ft_record($id)['reason_code']==='stalled' && !is_file($disk)
        && ($job===null || (ft_job($job)['status']==='error' && json_decode(ft_job($job)['output'],true)===['ok'=>false,'reason'=>'stalled'])),
        'stall purges and closes '.$state);
    $count=$db->prepare("SELECT COUNT(*) FROM audit_log WHERE action='file_transfer_result' AND detail LIKE ?");
    $count->execute(["transfer=$id %reason=stalled%"]);
    ft_check((int)$count->fetchColumn()===1,'one stall audit');
    // Each stalled state frees the same device immediately.
    [$id,$job]=ft_pull_fixture();
    $disk=ft_disk($id);
    $denied=ft_refused(fn()=>ft_cancel($db,4,$id),404);
    $missing=ft_refused(fn()=>ft_cancel($db,4,999999),404);
    ft_check($denied->getMessage()===$missing->getMessage() && $denied->bytes===$missing->bytes,'same-tenant refusal matches missing');
    tenant_unbind(); tenant_bind(2);
    $denied=ft_refused(fn()=>ft_cancel($db,2,$id),404);
    $missing=ft_refused(fn()=>ft_cancel($db,2,999999),404);
    ft_check($denied->getMessage()===$missing->getMessage() && $denied->bytes===$missing->bytes,'foreign-tenant refusal matches missing');
    tenant_unbind(); tenant_bind(1);
    if ($state==='receiving') ft_claim_http();
    ft_cancel($db,1,$id); ft_cancel($db,1,$id);
    ft_check(ft_record($id)['reason_code']==='cancelled' && ft_record($id)['state']==='failed' && !is_file($disk)
        && ft_job($job)['status']==='error' && json_decode(ft_job($job)['output'],true)===['ok'=>false,'reason'=>'cancelled'],
        'owner cancels unfinished pull');
    $count->execute(["transfer=$id %reason=cancelled%"]);
    ft_check((int)$count->fetchColumn()===1,'repeated cancellation records exactly one audit');
}
foreach ([1,3,4,5] as $agentId) $ids[]=ft_begin_push($db,$agentId,1,'sample',1);
ft_refused(fn()=>ft_begin_push($db,6,1,'sample',1),429);
foreach ($ids as $id) $db->prepare('UPDATE file_transfers SET expires_at=UTC_TIMESTAMP() WHERE id=?')->execute([$id]);
ft_sweep($db);
// Simulate retained full-size completed files. MySQL reservations determine the remaining capacity.
for ($n=0; $n<intdiv(FT_TENANT_BYTES,FT_MAX_BYTES); $n++) {
    [$id,$job]=ft_pull_fixture(); ft_claim_http();
    $empty=hash('sha256','');
    ft_test_http("file_transfer_upload.php?job=$job&offset=0&final=1&bytes=0&sha256=$empty",1,'');
    ft_check(ft_receipt($job,['ok'=>true,'bytes'=>0,'sha256'=>$empty,'name'=>'report.txt'])===200,'zero-byte pull');
    $db->prepare('UPDATE file_transfers SET file_bytes=?,stored_bytes=? WHERE id=?')->execute([FT_MAX_BYTES,FT_MAX_BYTES,$id]);
}
ft_refused(fn()=>ft_request_pull($db,1,1,'C:\\report.txt'),429);
$CONFIG['file_transfer']['storage_dir']="$root/missing";
ft_refused(fn()=>ft_begin_push($db,1,1,'sample',0),503);
ft_check(!is_dir("$root/missing"),'never create the base');
foreach ([$app,"$app/public",$root] as $unsafe) {
    $CONFIG['file_transfer']['storage_dir']=$unsafe;
    ft_refused(fn()=>ft_begin_push($db,1,1,'sample',0),503);
}
$disclosures=$db->query('SELECT detail FROM audit_log UNION ALL SELECT payload FROM jobs UNION ALL SELECT output FROM jobs')->fetchAll(PDO::FETCH_COLUMN);
foreach ($disclosures as $text) {
    foreach ([$body,base64_encode($body),bin2hex($body),'discard-fixture-content'] as $forbidden) {
        ft_check(!str_contains((string)$text,$forbidden),'no bytes or free-form result in durable evidence');
    }
}
echo "File transfer MySQL and HTTP tests passed\n";
