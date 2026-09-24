<?php
/** Protected native-operations migration: exact pre/post schema, no endpoint action or activation. */
declare(strict_types=1);
const MP_NATIVE_MIGRATION_ID = 'native_agent_operations';
const MP_NATIVE_MIGRATION_PATH = 'portal/db/migrations/2026-09-24_native_agent_operations.sql';
const MP_NATIVE_MIGRATION_SHA256 = '42e3bbce570f5aa33d719f253330b4421f294d83d07bbd65d871c34780f84c96';
const MP_NATIVE_MIGRATION_EXEC_SHA256 = 'fc493a600bdd0e35fcb993231436af2e2faf716246738c3bc3a553e5ee54323c';
const MP_NATIVE_MIGRATION_SIZE = 2642;

function native_mig_enum(bool $new): string
{
    return "enum('powershell','cmd','restart','message','rustdesk_refresh','patch_scan','patch_install','patch_rollback','winget_scan','winget_install','rustdesk_update','lan_scan','wol_send','lan_deploy','host_isolate','host_isolate_lift','bitdefender_install'" . ($new ? ",'linux_operation','macos_operation'" : '') . ')';
}

function native_mig_columns(): array
{
    // type, nullable, default, extra, collation; order is part of the contract.
    $uint = ['int unsigned',false,null,'',null];
    $date = ['datetime',false,null,'',null];
    $text = static fn(int $n): array => ['varchar('.$n.')',false,null,'','ascii_bin'];
    return [
        'native_job_requests' => [
            'id'=>['bigint unsigned',false,null,'auto_increment',null], 'tenant_id'=>$uint, 'client_id'=>$uint, 'agent_id'=>$uint, 'requested_by'=>$uint,
            'request_key'=>['char(32)',false,null,'','ascii_bin'], 'operation'=>$text(32), 'payload_sha256'=>['char(64)',false,null,'','ascii_bin'],
            'job_id'=>['int unsigned',true,null,'',null], 'canceled_at'=>['datetime',true,null,'',null], 'expires_at'=>$date,
            'created_at'=>['datetime',false,'current_timestamp','default_generated',null],
        ],
        'native_telemetry_latest' => ['tenant_id'=>$uint,'agent_id'=>$uint,'client_id'=>$uint,'binding_since'=>$date,'data_json'=>['mediumtext',false,null,'','utf8mb4_bin'],'received_at'=>$date],
    ];
}

function native_mig_indexes(): array
{
    return [
        'native_job_requests' => ['PRIMARY'=>[0,'id'],'uq_native_request'=>[0,'tenant_id,requested_by,request_key'],'uq_native_job'=>[0,'job_id'],
            'ix_native_agent'=>[1,'tenant_id,agent_id,created_at'],'fk_native_req_client'=>[1,'tenant_id,client_id'],'fk_native_req_agent'=>[1,'agent_id'],'fk_native_req_user'=>[1,'requested_by']],
        'native_telemetry_latest' => ['PRIMARY'=>[0,'tenant_id,agent_id'],'fk_native_telemetry_agent'=>[1,'agent_id'],'fk_native_telemetry_client'=>[1,'tenant_id,client_id']],
    ];
}

function native_mig_foreign_keys(): array
{
    return [
        'native_job_requests'=>[
            'fk_native_req_tenant'=>['tenant_id','tenants','id','RESTRICT','NO ACTION'],
            'fk_native_req_client'=>['tenant_id,client_id','clients','tenant_id,id','RESTRICT','NO ACTION'],
            'fk_native_req_agent'=>['agent_id','agents','id','CASCADE','NO ACTION'],
            'fk_native_req_user'=>['requested_by','users','id','RESTRICT','NO ACTION'],
            'fk_native_req_job'=>['job_id','jobs','id','CASCADE','NO ACTION'],
        ],
        'native_telemetry_latest'=>['fk_native_telemetry_tenant'=>['tenant_id','tenants','id','RESTRICT','NO ACTION'],'fk_native_telemetry_agent'=>['agent_id','agents','id','CASCADE','NO ACTION'],'fk_native_telemetry_client'=>['tenant_id,client_id','clients','tenant_id,id','RESTRICT','NO ACTION']],
    ];
}

function native_mig_snapshot(PDO $pdo, string $schema): array
{
    $errors=[]; $exists=[]; $rows=0;
    $enum=$pdo->prepare('SELECT column_type,is_nullable,column_default FROM information_schema.columns WHERE table_schema=? AND table_name="jobs" AND column_name="job_type"');
    $enum->execute([$schema]); $job=$enum->fetch(PDO::FETCH_ASSOC);
    $old=is_array($job)&&strtolower($job['column_type'])===native_mig_enum(false)&&$job['is_nullable']==='NO'&&$job['column_default']==='powershell';
    $new=is_array($job)&&strtolower($job['column_type'])===native_mig_enum(true)&&$job['is_nullable']==='NO'&&$job['column_default']==='powershell';
    $prereq=$pdo->prepare('SELECT table_name FROM information_schema.tables WHERE table_schema=? AND table_name IN ("tenants","clients","agents","users","jobs","agent_metric_samples") AND engine="InnoDB"');
    $prereq->execute([$schema]); $prerequisites=count($prereq->fetchAll(PDO::FETCH_COLUMN))===6&&($old||$new);
    $ix=$pdo->prepare('SELECT GROUP_CONCAT(column_name ORDER BY seq_in_index) FROM information_schema.statistics WHERE table_schema=? AND table_name="clients" AND index_name="uq_clients_tenant_id" AND non_unique=0');
    $ix->execute([$schema]); $prerequisites=$prerequisites&&$ix->fetchColumn()==='tenant_id,id';
    foreach(native_mig_columns() as $table=>$expected) {
        $q=$pdo->prepare('SELECT engine,table_collation FROM information_schema.tables WHERE table_schema=? AND table_name=?');$q->execute([$schema,$table]);$meta=$q->fetch(PDO::FETCH_ASSOC);
        $exists[$table]=is_array($meta); if(!$meta)continue;
        if($meta['engine']!=='InnoDB'||$meta['table_collation']!=='utf8mb4_bin')$errors[]=$table.' engine/collation';
        $q=$pdo->prepare('SELECT column_name,column_type,is_nullable,column_default,extra,collation_name FROM information_schema.columns WHERE table_schema=? AND table_name=? ORDER BY ordinal_position');$q->execute([$schema,$table]);$actual=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC)as$c){$def=$c['column_default'];if(is_string($def)&&in_array(strtolower($def),['current_timestamp','current_timestamp()'],true))$def='current_timestamp';$actual[$c['column_name']]=[strtolower($c['column_type']),$c['is_nullable']==='YES',$def,strtolower($c['extra']),$c['collation_name']];}
        if($actual!==$expected)$errors[]=$table.' columns';
        $q=$pdo->prepare('SELECT index_name,non_unique,GROUP_CONCAT(column_name ORDER BY seq_in_index) AS cols FROM information_schema.statistics WHERE table_schema=? AND table_name=? GROUP BY index_name,non_unique');$q->execute([$schema,$table]);$actual=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC)as$i)$actual[$i['index_name']]=[(int)$i['non_unique'],$i['cols']];$wanted=native_mig_indexes()[$table];ksort($actual);ksort($wanted);if($actual!==$wanted)$errors[]=$table.' indexes';
        $q=$pdo->prepare('SELECT k.constraint_name,GROUP_CONCAT(k.column_name ORDER BY k.ordinal_position) AS cols,k.referenced_table_name,GROUP_CONCAT(k.referenced_column_name ORDER BY k.ordinal_position) AS refs,r.delete_rule,r.update_rule FROM information_schema.key_column_usage k JOIN information_schema.referential_constraints r ON r.constraint_schema=k.constraint_schema AND r.constraint_name=k.constraint_name WHERE k.table_schema=? AND k.table_name=? AND k.referenced_table_name IS NOT NULL GROUP BY k.constraint_name,k.referenced_table_name,r.delete_rule,r.update_rule');$q->execute([$schema,$table]);$actual=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC)as$f)$actual[$f['constraint_name']]=[$f['cols'],$f['referenced_table_name'],$f['refs'],$f['delete_rule'],$f['update_rule']];$wanted=native_mig_foreign_keys()[$table];ksort($actual);ksort($wanted);if($actual!==$wanted)$errors[]=$table.' foreign keys';
        $rows+=(int)$pdo->query('SELECT COUNT(*) FROM `'.$table.'`')->fetchColumn();
    }
    $n=count(array_filter($exists));$state=$n===0&&$old&&$prerequisites?'S0':($n===2&&$new&&$errors===[]&&$prerequisites?'S2':'DRIFT');
    return ['table'=> 'native_job_requests','table_exists'=>$exists['native_job_requests']??false,'row_count'=>$rows,'schema_ok'=>$state==='S2','prerequisites_ok'=>$prerequisites,'partial_create_ok'=>false,'drift'=>$state==='DRIFT','recovery_state'=>$state,'mismatches'=>$errors,'jobs_enum_ok'=>$new];
}

function native_mig_payload(string $sql): array
{
    $sql=str_replace(["\r\n","\r"],"\n",$sql);$exec=strstr($sql,'SET NAMES utf8mb4;');
    if(strlen($sql)!==MP_NATIVE_MIGRATION_SIZE||!hash_equals(MP_NATIVE_MIGRATION_SHA256,hash('sha256',$sql))||!is_string($exec)||!hash_equals(MP_NATIVE_MIGRATION_EXEC_SHA256,hash('sha256',$exec)))throw new RuntimeException('Migration checksum mismatch.');
    $parts=array_values(array_filter(array_map('trim',preg_split('/;\s*(?:\n|$)/',$exec)?:[]),static fn($p)=>$p!==''));
    if(count($parts)!==5)throw new RuntimeException('Migration statement count mismatch.');return$parts;
}

function native_mig_main(array $argv): void
{
    $arg=static function(string$n)use($argv):?string{$i=array_search($n,$argv,true);return$i===false?null:($argv[$i+1]??null);};$command=$argv[1]??'';
    if($command==='validate-manifest'){
        $path=$arg('--manifest');if(!$path||!is_file($path)||is_link($path))throw new RuntimeException('Manifest unavailable.');$m=json_decode((string)file_get_contents($path),true,32,JSON_THROW_ON_ERROR);
        $expected=['kind'=>'milepost-migration-package','schemaVersion'=>'1.0.0','migrationId'=>MP_NATIVE_MIGRATION_ID,'repoPath'=>MP_NATIVE_MIGRATION_PATH,'fileName'=>basename(MP_NATIVE_MIGRATION_PATH),'fullSha256'=>MP_NATIVE_MIGRATION_SHA256,'execSha256'=>MP_NATIVE_MIGRATION_EXEC_SHA256,'mode'=>'100644','sizeBytes'=>MP_NATIVE_MIGRATION_SIZE];
        foreach($expected as$k=>$v)if(($m[$k]??null)!==$v)throw new RuntimeException('Manifest mismatch.');if(count($m)!==10||preg_match('/^[a-f0-9]{40}$/D',(string)($m['targetSha']??''))!==1)throw new RuntimeException('Manifest target mismatch.');echo$m['targetSha'],"\n";return;
    }
    $root=$arg('--portal-root');if(!$root||!is_file($root.'/config/config.php'))throw new RuntimeException('Portal configuration unavailable.');$config=require$root.'/config/config.php';$db=$config['db']??null;
    if(!is_array($db)||preg_match('/^[A-Za-z0-9_]{1,64}$/D',(string)($db['name']??''))!==1)throw new RuntimeException('Database configuration unavailable.');
    if($command==='backup-defaults'){
        $out=$arg('--out');if(!$out||file_exists($out)||is_link($out))throw new RuntimeException('Backup defaults path refused.');$quote=static fn($v)=>'"'.str_replace(['\\','"'],['\\\\','\\"'],(string)$v).'"';
        $text="[client]\nhost=".$quote($db['host'])."\nuser=".$quote($db['user'])."\n".'pass'.'word='.$quote($db['pass'])."\n";if(!empty($db['port']))$text.='port='.(int)$db['port']."\n";$old=umask(0077);try{if(file_put_contents($out,$text,LOCK_EX)===false)throw new RuntimeException('Backup defaults write failed.');chmod($out,0600);}finally{umask($old);}echo$db['name'],"\n";return;
    }
    $pdo=new PDO('mysql:host='.$db['host'].';port='.(int)($db['port']??3306).';dbname='.$db['name'].';charset=utf8mb4',$db['user'],$db['pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_CASE=>PDO::CASE_LOWER,PDO::ATTR_EMULATE_PREPARES=>false]);
    $pdo->exec("SET time_zone = '+00:00'");$pdo->exec('SET SESSION lock_wait_timeout=10');$pdo->exec('SET SESSION innodb_lock_wait_timeout=10');
    if(in_array($command,['plan','introspect','verify'],true)){$snapshot=native_mig_snapshot($pdo,$db['name']);if($command==='verify'&&!$snapshot['schema_ok'])throw new RuntimeException('Exact native schema verification failed.');echo json_encode(['action'=>$command]+$snapshot,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES),"\n";return;}
    if($command!=='apply')throw new RuntimeException('Unknown migration command.');$path=$arg('--migration-file');if(!$path||!is_file($path)||is_link($path))throw new RuntimeException('Migration file unavailable.');$statements=native_mig_payload((string)file_get_contents($path));
    $lock=$pdo->query("SELECT GET_LOCK('milepost:migration:native_agent_operations',10)");if((int)$lock->fetchColumn()!==1)throw new RuntimeException('Migration lock unavailable.');
    try{
        if(native_mig_snapshot($pdo,$db['name'])['recovery_state']!=='S0')throw new RuntimeException('Native migration requires pristine S0.');
        foreach($statements as$sql)$pdo->exec($sql);$after=native_mig_snapshot($pdo,$db['name']);if(!$after['schema_ok']||$after['row_count']!==0)throw new RuntimeException('Exact native migration postflight failed.');
        echo json_encode(['action'=>'apply','ok'=>true]+$after,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES),"\n";
    }finally{$pdo->query("SELECT RELEASE_LOCK('milepost:migration:native_agent_operations')");}
}
if(realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__){if(PHP_SAPI!=='cli'){http_response_code(404);exit;}try{native_mig_main($_SERVER['argv']??[]);}catch(Throwable$e){fwrite(STDERR,"Native migration refused; retain the verified backup and inspect exact schema.\n");exit(1);}}
