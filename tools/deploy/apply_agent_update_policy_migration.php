<?php
/** Fixed additive migration; protected remote_migrate owns backups, intent and receipts. */
declare(strict_types=1);
const AUP_ID = 'agent_update_policy';
const AUP_PATH = 'portal/db/migrations/2026-10-07_agent_update_policy.sql';
const AUP_FULL = 'f16e021a34c74e8b8f405ebb6d7a76daa0c504775177f433aa1e89110c98c6b7';
const AUP_EXEC = '0d2aff1bbfce922a50ebb8cf39deaf7244dfd814b3e4a36c2d31a8bc16338c8b';
const AUP_SIZE = 1957;

function aup_columns(): array
{
    return ['update_held' => ['tinyint unsigned','NO','0',''],
        'update_hold_reason' => ['varchar(255)','NO','',''],
        'update_policy_revision' => ['bigint unsigned','NO','0',''],
        'update_policy_changed_at' => ['datetime','YES',null,'']];
}

function aup_snapshot(PDO $p, string $schema): array
{
    $q = $p->prepare("SELECT table_name FROM information_schema.tables WHERE table_schema=? AND table_name IN ('agents','clients','tenants','jobs','audit_log') AND engine='InnoDB'");
    $q->execute([$schema]); $prereq = count($q->fetchAll(PDO::FETCH_COLUMN)) === 5;
    $q = $p->prepare("SELECT column_name,column_type,is_nullable,column_default,extra FROM information_schema.columns WHERE table_schema=? AND table_name='agents' AND column_name IN ('update_held','update_hold_reason','update_policy_revision','update_policy_changed_at') ORDER BY ordinal_position");
    $q->execute([$schema]); $columns = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $c) $columns[$c['column_name']] = [strtolower($c['column_type']),$c['is_nullable'],$c['column_default'],strtolower($c['extra'])];
    $q = $p->prepare("SELECT engine,table_collation FROM information_schema.tables WHERE table_schema=? AND table_name='agent_auto_updates'");
    $q->execute([$schema]); $table = $q->fetch(PDO::FETCH_ASSOC); $exists = is_array($table); $errors = [];
    if ($columns !== [] && $columns !== aup_columns()) $errors[] = 'agent policy columns';
    if ($exists) {
        if ($table['engine'] !== 'InnoDB' || $table['table_collation'] !== 'utf8mb4_bin') $errors[] = 'receipt engine/collation';
        $q = $p->prepare("SELECT column_name,column_type,is_nullable,column_default,extra,collation_name FROM information_schema.columns WHERE table_schema=? AND table_name='agent_auto_updates' ORDER BY ordinal_position");
        $q->execute([$schema]); $actual = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $default = $c['column_default'];
            if (is_string($default) && in_array(strtolower($default), ['current_timestamp','current_timestamp()'], true)) $default = 'current_timestamp';
            $actual[$c['column_name']] = [strtolower($c['column_type']),$c['is_nullable'],$default,strtolower($c['extra']),$c['collation_name']];
        }
        $uint = ['int unsigned','NO',null,'',null];
        $expected = ['id'=>['bigint unsigned','NO',null,'auto_increment',null], 'tenant_id'=>$uint,'client_id'=>$uint,'agent_id'=>$uint,
            'platform'=>['varchar(8)','NO',null,'','ascii_bin'], 'target_version'=>['varchar(32)','NO',null,'','ascii_bin'],
            'release_sha256'=>['char(64)','NO',null,'','ascii_bin'],'payload_sha256'=>['char(64)','NO',null,'','ascii_bin'],
            'job_id'=>['int unsigned','YES',null,'',null], 'superseded_job_id'=>['int unsigned','YES',null,'',null], 'superseded_by'=>['bigint unsigned','YES',null,'',null], 'superseded_at'=>['datetime','YES',null,'',null], 'created_at'=>['datetime','NO','current_timestamp','default_generated',null]];
        if ($actual !== $expected) $errors[] = 'receipt columns';
        $q = $p->prepare("SELECT index_name,non_unique,GROUP_CONCAT(column_name ORDER BY seq_in_index) cols FROM information_schema.statistics WHERE table_schema=? AND table_name='agent_auto_updates' GROUP BY index_name,non_unique");
        $q->execute([$schema]); $actual=[];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $i) $actual[$i['index_name']] = [(int)$i['non_unique'],$i['cols']];
        $expected=['PRIMARY'=>[0,'id'],'uq_auto_update_release'=>[0,'tenant_id,agent_id,platform,target_version'],'uq_auto_update_job'=>[0,'job_id'],'ix_auto_update_client'=>[1,'tenant_id,client_id'],'ix_auto_update_agent'=>[1,'agent_id'],'ix_auto_update_superseded'=>[1,'superseded_by']];
        ksort($actual);ksort($expected);if($actual!==$expected)$errors[]='receipt indexes';
        $q=$p->prepare("SELECT k.constraint_name,GROUP_CONCAT(k.column_name ORDER BY k.ordinal_position) cols,k.referenced_table_name,GROUP_CONCAT(k.referenced_column_name ORDER BY k.ordinal_position) refs,r.delete_rule,r.update_rule FROM information_schema.key_column_usage k JOIN information_schema.referential_constraints r ON r.constraint_schema=k.constraint_schema AND r.constraint_name=k.constraint_name WHERE k.table_schema=? AND k.table_name='agent_auto_updates' AND k.referenced_table_name IS NOT NULL GROUP BY k.constraint_name,k.referenced_table_name,r.delete_rule,r.update_rule");
        $q->execute([$schema]);$actual=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC)as$f)$actual[$f['constraint_name']]=[$f['cols'],$f['referenced_table_name'],$f['refs'],$f['delete_rule'],$f['update_rule']];
        $expected=['fk_auto_update_tenant'=>['tenant_id','tenants','id','RESTRICT','NO ACTION'], 'fk_auto_update_client'=>['tenant_id,client_id','clients','tenant_id,id','RESTRICT','NO ACTION'], 'fk_auto_update_agent'=>['agent_id','agents','id','CASCADE','NO ACTION'], 'fk_auto_update_job'=>['job_id','jobs','id','RESTRICT','NO ACTION'],'fk_auto_update_successor'=>['superseded_by','agent_auto_updates','id','RESTRICT','NO ACTION']];
        ksort($actual);ksort($expected);if($actual!==$expected)$errors[]='receipt foreign keys';
    }
    $state = !$prereq || $errors !== [] ? 'DRIFT' : ($columns === [] && !$exists ? 'S0' : ($columns === aup_columns() ? ($exists ? 'S2' : 'S1') : 'DRIFT'));
    return ['table'=>'agent_auto_updates','table_exists'=>$exists,'row_count'=>$exists ? (int)$p->query('SELECT COUNT(*) FROM agent_auto_updates')->fetchColumn() : 0,
        'schema_ok'=>$state==='S2','prerequisites_ok'=>$prereq,'partial_create_ok'=>false,'drift'=>$state==='DRIFT','recovery_state'=>$state,'mismatches'=>$errors];
}

function aup_payload(string $sql): array
{
    $sql=str_replace(["\r\n","\r"],"\n",$sql);$exec=strstr($sql,'SET NAMES utf8mb4;');
    if(strlen($sql)!==AUP_SIZE || !hash_equals(AUP_FULL,hash('sha256',$sql)) || !is_string($exec) || !hash_equals(AUP_EXEC,hash('sha256',$exec))) throw new RuntimeException('Pinned migration mismatch.');
    $parts=array_values(array_filter(array_map('trim',preg_split('/;\s*(?:\n|$)/',$exec)?:[])));
    if(count($parts)!==4)throw new RuntimeException('Statement count mismatch.');return $parts;
}

function aup_main(array $argv): void
{
    $arg=static function(string $name)use($argv):?string{$i=array_search($name,$argv,true);return $i===false?null:($argv[$i+1]??null);};
    $command=$argv[1]??'';
    if($command==='validate-manifest') {
        $path=$arg('--manifest');if(!$path||!is_file($path)||is_link($path))throw new RuntimeException('Manifest unavailable.');
        $m=json_decode((string)file_get_contents($path),true,32,JSON_THROW_ON_ERROR);
        $expected=['kind'=>'milepost-migration-package','schemaVersion'=>'1.0.0','migrationId'=>AUP_ID,'repoPath'=>AUP_PATH,'fileName'=>basename(AUP_PATH),'fullSha256'=>AUP_FULL,'execSha256'=>AUP_EXEC,'mode'=>'100644','sizeBytes'=>AUP_SIZE];
        foreach($expected as$k=>$v)if(($m[$k]??null)!==$v)throw new RuntimeException('Manifest mismatch.');
        if(count($m)!==10||preg_match('/^[a-f0-9]{40}$/D',(string)($m['targetSha']??''))!==1)throw new RuntimeException('Manifest target mismatch.');echo $m['targetSha'],"\n";return;
    }
    $root=$arg('--portal-root');if(!$root||!is_file($root.'/config/config.php'))throw new RuntimeException('Configuration unavailable.');
    $config=require $root.'/config/config.php';$db=$config['db']??null;
    if(!is_array($db)||preg_match('/^[A-Za-z0-9_]{1,64}$/D',(string)($db['name']??''))!==1)throw new RuntimeException('Database unavailable.');
    if($command==='backup-defaults') {
        $out=$arg('--out');if(!$out||file_exists($out)||is_link($out))throw new RuntimeException('Backup defaults path refused.');
        $quote=static fn($v)=>'"'.str_replace(['\\','"'],['\\\\','\\"'],(string)$v).'"';
        $text="[client]\nhost=".$quote($db['host'])."\nuser=".$quote($db['user'])."\n".'pass'.'word='.$quote($db['pass'])."\nport=".(int)($db['port']??3306)."\n";
        $old=umask(0077);try{$h=fopen($out,'x');if(!$h)throw new RuntimeException('Backup defaults unavailable.');fwrite($h,$text);fclose($h);chmod($out,0600);}finally{umask($old);}echo $db['name'],"\n";return;
    }
    $p=new PDO('mysql:host='.$db['host'].';port='.(int)($db['port']??3306).';dbname='.$db['name'].';charset=utf8mb4',$db['user'],$db['pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_CASE=>PDO::CASE_LOWER,PDO::ATTR_EMULATE_PREPARES=>false]);
    $p->exec('SET SESSION lock_wait_timeout=10');$p->exec('SET SESSION innodb_lock_wait_timeout=10');
    if(in_array($command,['plan','introspect','verify'],true)) {
        $s=aup_snapshot($p,$db['name']);if($command==='verify'&&!$s['schema_ok'])throw new RuntimeException('Schema not exact.');
        echo json_encode(['action'=>$command]+$s,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES),"\n";return;
    }
    if($command!=='apply')throw new RuntimeException('Unknown migration command.');
    $path=$arg('--migration-file');if(!$path||!is_file($path)||is_link($path))throw new RuntimeException('Migration file unavailable.');$parts=aup_payload((string)file_get_contents($path));
    if((int)$p->query("SELECT GET_LOCK('milepost:migration:agent_update_policy',10)")->fetchColumn()!==1)throw new RuntimeException('Migration lock unavailable.');
    try {
        if(aup_snapshot($p,$db['name'])['recovery_state']!=='S0')throw new RuntimeException('Requires pristine S0; partial state needs reviewed recovery.');
        foreach($parts as$sql)$p->exec($sql);$after=aup_snapshot($p,$db['name']);
        if(!$after['schema_ok']||$after['row_count']!==0)throw new RuntimeException('Postflight failed.');
        echo json_encode(['action'=>'apply','ok'=>true]+$after,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES),"\n";
    } finally {$p->query("SELECT RELEASE_LOCK('milepost:migration:agent_update_policy')");}
}
if(realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {
    if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
    try{aup_main($_SERVER['argv']??[]);}catch(Throwable $e){fwrite(STDERR,"Agent update migration refused; retain backup and inspect exact schema.\n");exit(1);}
}
