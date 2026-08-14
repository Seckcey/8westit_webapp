<?php
/** Protected applier/verifier for the SNMP client secrets and one-target test extension. CLI only. */
declare(strict_types=1);

const MP_SNMP_CLIENT_MIG_ID='phase7_3_snmp_client_secrets';
const MP_SNMP_CLIENT_MIG_TABLE='network_credential_tests';
const MP_SNMP_CLIENT_MIG_REPO_PATH='portal/db/migrations/2026-08-13_phase7_3_snmp_client_secrets.sql';
const MP_SNMP_CLIENT_MIG_EXEC_SHA256='7613c1bf6031cecae4ef81fd802be1519c317f36be2f6d16dde2a90763244dcd';
const MP_SNMP_CLIENT_MIG_FULL_SHA256='bf799d359ed5d634d4333bfc1705b286f54b386352149ef5b071f4063f24e1c8';
const MP_SNMP_CLIENT_MIG_MODE='100644';
const MP_SNMP_CLIENT_MIG_MARKER='SET NAMES utf8mb4;';
const MP_SNMP_CLIENT_MIG_LOCK='milepost:migration:phase7_3_snmp_client_secrets';

function mp_snmp_client_fail(string$reason):void{fwrite(STDERR,"migration applier: $reason\n");exit(1);}
function mp_snmp_client_emit(array$value):void{echo json_encode($value,JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT),"\n";exit(0);}
function mp_snmp_client_norm_type(string$type):string{$type=strtolower(trim($type));return(string)preg_replace('/^(int|integer|bigint|mediumint|smallint)\(\d+\)/','$1',$type);}
function mp_snmp_client_norm_default($value):?string{return$value===null?null:strtolower(trim((string)$value,'()'));}
function mp_snmp_client_norm_check(string$clause):string{$clause=strtolower(str_replace("\\'","'",$clause));$clause=(string)preg_replace('/(?<![a-z0-9\'])_[a-z0-9]+(?=\')/','',$clause);$clause=(string)preg_replace('/[\s`]+/','',trim($clause));return$clause;}
function mp_snmp_client_column_matches(?array$actual,array$expected):bool{if($actual===null)return false;if(isset($expected['type'])&&mp_snmp_client_norm_type((string)($actual['column_type']??''))!==mp_snmp_client_norm_type((string)$expected['type']))return false;if(array_key_exists('nullable',$expected)&&(bool)$actual['nullable']!==(bool)$expected['nullable'])return false;if(array_key_exists('default',$expected)&&mp_snmp_client_norm_default($actual['default'])!==mp_snmp_client_norm_default($expected['default']))return false;if(isset($expected['extra'])&&strtolower(trim((string)$actual['extra']))!==strtolower(trim((string)$expected['extra'])))return false;if(isset($expected['collation'])&&strtolower((string)$actual['collation'])!==strtolower((string)$expected['collation']))return false;return true;}

function mp_snmp_client_exec_section(string$sql):string{$pos=strpos($sql,MP_SNMP_CLIENT_MIG_MARKER);return$pos===false?'':substr($sql,$pos);}
function mp_snmp_client_exec_sha(string$sql):string{$exec=mp_snmp_client_exec_section(str_replace(["\r\n","\r"],"\n",$sql));return$exec===''?'':hash('sha256',$exec);}
/** @return list<string> */
function mp_snmp_client_split(string$sql):array{$out=[];foreach(preg_split('/;\s*(?:\n|$)/',$sql)?:[]as$statement){$statement=trim($statement);if($statement!=='')$out[]=$statement;}return$out;}
function mp_snmp_client_payload_shape(array$statements):bool{return count($statements)===5
    &&$statements[0]===rtrim(MP_SNMP_CLIENT_MIG_MARKER,';')&&str_starts_with($statements[1],"SET time_zone = '+00:00'")
    &&str_starts_with($statements[2],'ALTER TABLE network_credentials')&&str_contains($statements[2],'ADD COLUMN last_test_code')
    &&str_contains($statements[3],'CREATE TABLE IF NOT EXISTS network_credential_tests')
    &&str_contains($statements[4],'CREATE TABLE IF NOT EXISTS network_credential_receipts');}

function mp_snmp_client_db_config(string$portalRoot):array{$path=rtrim($portalRoot,'/\\').'/config/config.php';if(!is_file($path))mp_snmp_client_fail('config.php not found under the portal root');$config=require$path;if(!is_array($config)||!isset($config['db'])||!is_array($config['db']))mp_snmp_client_fail('config.php has no db section');foreach(['host','name','user','pass']as$key)if(!array_key_exists($key,$config['db']))mp_snmp_client_fail('config.php db section is incomplete');return$config['db'];}
function mp_snmp_client_connect(array$db):PDO{$port=!empty($db['port'])?';port='.(int)$db['port']:'';$charset=$db['charset']??'utf8mb4';try{$pdo=new PDO("mysql:host={$db['host']}{$port};dbname={$db['name']};charset={$charset}",$db['user'],$db['pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);$pdo->exec("SET time_zone = '+00:00'");return$pdo;}catch(Throwable$e){mp_snmp_client_fail('database connection failed');}}
function mp_snmp_client_table_exists(PDO$pdo,string$schema,string$table):bool{$st=$pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_NAME=?');$st->execute([$schema,$table]);return(int)$st->fetchColumn()>0;}
function mp_snmp_client_table_collation(PDO$pdo,string$schema,string$table):string{$st=$pdo->prepare('SELECT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_NAME=?');$st->execute([$schema,$table]);return strtolower((string)$st->fetchColumn());}
function mp_snmp_client_columns(PDO$pdo,string$schema,string$table):array{$st=$pdo->prepare('SELECT COLUMN_NAME AS column_name,COLUMN_TYPE AS column_type,IS_NULLABLE AS is_nullable,COLUMN_DEFAULT AS column_default,EXTRA AS extra,COLLATION_NAME AS collation_name FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? ORDER BY ORDINAL_POSITION');$st->execute([$schema,$table]);$out=[];foreach($st->fetchAll()as$row)$out[(string)$row['column_name']]=['column_type'=>strtolower((string)$row['column_type']),'nullable'=>strcasecmp((string)$row['is_nullable'],'YES')===0,'default'=>$row['column_default'],'extra'=>strtolower(trim((string)$row['extra'])),'collation'=>strtolower((string)($row['collation_name']??''))];return$out;}
function mp_snmp_client_indexes(PDO$pdo,string$schema,string$table):array{$st=$pdo->prepare('SELECT INDEX_NAME AS index_name,COLUMN_NAME AS column_name,SEQ_IN_INDEX AS seq_in_index,NON_UNIQUE AS non_unique FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? ORDER BY INDEX_NAME,SEQ_IN_INDEX');$st->execute([$schema,$table]);$out=[];foreach($st->fetchAll()as$row){$name=(string)$row['index_name'];$out[$name]['columns'][]=(string)$row['column_name'];$out[$name]['unique']=(int)$row['non_unique']===0;}return$out;}
function mp_snmp_client_fks(PDO$pdo,string$schema,string$table):array{$st=$pdo->prepare('SELECT k.CONSTRAINT_NAME AS constraint_name,k.COLUMN_NAME AS column_name,k.REFERENCED_TABLE_NAME AS referenced_table_name,k.REFERENCED_COLUMN_NAME AS referenced_column_name,r.DELETE_RULE AS delete_rule FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA=k.TABLE_SCHEMA AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME WHERE k.TABLE_SCHEMA=? AND k.TABLE_NAME=? AND k.REFERENCED_TABLE_NAME IS NOT NULL ORDER BY k.CONSTRAINT_NAME,k.ORDINAL_POSITION');$st->execute([$schema,$table]);$out=[];foreach($st->fetchAll()as$row){$name=(string)$row['constraint_name'];$out[$name]['columns'][]=(string)$row['column_name'];$out[$name]['table']=(string)$row['referenced_table_name'];$out[$name]['ref'][]=(string)$row['referenced_column_name'];$out[$name]['delete']=strtoupper((string)$row['delete_rule']);}return$out;}
function mp_snmp_client_checks(PDO$pdo,string$schema,string$table):array{$st=$pdo->prepare("SELECT tc.CONSTRAINT_NAME AS constraint_name,cc.CHECK_CLAUSE AS check_clause FROM information_schema.TABLE_CONSTRAINTS tc JOIN information_schema.CHECK_CONSTRAINTS cc ON cc.CONSTRAINT_SCHEMA=tc.CONSTRAINT_SCHEMA AND cc.CONSTRAINT_NAME=tc.CONSTRAINT_NAME WHERE tc.CONSTRAINT_SCHEMA=? AND tc.TABLE_NAME=? AND tc.CONSTRAINT_TYPE='CHECK' AND tc.ENFORCED='YES' ORDER BY tc.CONSTRAINT_NAME");$st->execute([$schema,$table]);$out=[];foreach($st->fetchAll()as$row)$out[(string)$row['constraint_name']]=mp_snmp_client_norm_check((string)$row['check_clause']);return$out;}

/** @return array<string,list<string>> */
function mp_snmp_client_orders():array{return[
 'network_credential_tests'=>['id','tenant_id','client_id','credential_id','profile_id','agent_id','target_cidr','request_status','result_code','lease_token_hash','lease_generation','lease_acquired_at','lease_renewed_at','lease_expires_at','requested_by','requested_at','started_at','finished_at','active_agent_id'],
 'network_credential_receipts'=>['id','tenant_id','client_id','credential_id','profile_id','agent_id','test_id','event_type','target_cidr','outcome_code','actor_user_id','occurred_at'],
];}
function mp_snmp_client_critical():array{$id=['type'=>'bigint unsigned','nullable'=>false,'default'=>null,'extra'=>'auto_increment'];$tenant=['type'=>'int unsigned','nullable'=>false,'default'=>null];return[
 'network_credential_tests'=>['id'=>$id,'tenant_id'=>$tenant,'client_id'=>$tenant,'credential_id'=>$tenant,'profile_id'=>$tenant,'agent_id'=>$tenant,
  'target_cidr'=>['type'=>'varchar(18)','nullable'=>false,'default'=>null,'collation'=>'ascii_bin'],
  'request_status'=>['type'=>"enum('queued','running','completed','cancelled')",'nullable'=>false,'default'=>'queued','collation'=>'utf8mb4_bin'],
  'result_code'=>['type'=>"enum('none','passed','timeout','auth_report_rejected','transport_error','protocol_error')",'nullable'=>false,'default'=>'none','collation'=>'utf8mb4_bin'],
  'lease_token_hash'=>['type'=>'char(64)','nullable'=>true,'default'=>null,'collation'=>'ascii_bin'],'lease_generation'=>['type'=>'bigint unsigned','nullable'=>false,'default'=>'0'],
  'active_agent_id'=>['type'=>'int unsigned','nullable'=>true,'default'=>null,'extra'=>'stored generated']],
 'network_credential_receipts'=>['id'=>$id,'tenant_id'=>$tenant,'client_id'=>$tenant,'credential_id'=>$tenant,
  'event_type'=>['type'=>"enum('created','rotated','disabled','bound','test_requested','test_completed','test_cancelled')",'nullable'=>false,'default'=>null,'collation'=>'utf8mb4_bin'],
  'outcome_code'=>['type'=>"enum('none','passed','timeout','auth_report_rejected','transport_error','protocol_error','cancelled')",'nullable'=>false,'default'=>'none','collation'=>'utf8mb4_bin']],
];}
function mp_snmp_client_expected_indexes():array{$one=static fn(array$c,bool$u):array=>['columns'=>$c,'unique'=>$u];return[
 'network_credential_tests'=>['PRIMARY'=>$one(['id'],true),'fk_netcredtest_agent'=>$one(['agent_id'],false),'fk_netcredtest_client'=>$one(['client_id'],false),'fk_netcredtest_credential'=>$one(['tenant_id','client_id','credential_id'],false),'fk_netcredtest_profile'=>$one(['tenant_id','client_id','profile_id'],false),'fk_netcredtest_user'=>$one(['requested_by'],false),'idx_netcredtest_claim'=>$one(['tenant_id','agent_id','request_status','requested_at'],false),'uq_netcredtest_one_active_agent'=>$one(['tenant_id','active_agent_id'],true),'uq_netcredtest_owner_id'=>$one(['tenant_id','client_id','id'],true)],
 'network_credential_receipts'=>['PRIMARY'=>$one(['id'],true),'fk_netcredreceipt_agent'=>$one(['agent_id'],false),'fk_netcredreceipt_client'=>$one(['client_id'],false),'fk_netcredreceipt_credential'=>$one(['tenant_id','client_id','credential_id'],false),'fk_netcredreceipt_profile'=>$one(['tenant_id','client_id','profile_id'],false),'fk_netcredreceipt_test'=>$one(['tenant_id','client_id','test_id'],false),'fk_netcredreceipt_user'=>$one(['actor_user_id'],false),'idx_netcredreceipt_client_time'=>$one(['tenant_id','client_id','occurred_at','id'],false)],
];}
function mp_snmp_client_expected_fks():array{$one=static fn(array$c,string$t,array$r,string$d):array=>['columns'=>$c,'table'=>$t,'ref'=>$r,'delete'=>$d];return[
 'network_credential_tests'=>['fk_netcredtest_agent'=>$one(['agent_id'],'agents',['id'],'RESTRICT'),'fk_netcredtest_client'=>$one(['client_id'],'clients',['id'],'RESTRICT'),'fk_netcredtest_credential'=>$one(['tenant_id','client_id','credential_id'],'network_credentials',['tenant_id','client_id','id'],'RESTRICT'),'fk_netcredtest_profile'=>$one(['tenant_id','client_id','profile_id'],'network_scan_profiles',['tenant_id','client_id','id'],'RESTRICT'),'fk_netcredtest_tenant'=>$one(['tenant_id'],'tenants',['id'],'RESTRICT'),'fk_netcredtest_user'=>$one(['requested_by'],'users',['id'],'SET NULL')],
 'network_credential_receipts'=>['fk_netcredreceipt_agent'=>$one(['agent_id'],'agents',['id'],'SET NULL'),'fk_netcredreceipt_client'=>$one(['client_id'],'clients',['id'],'RESTRICT'),'fk_netcredreceipt_credential'=>$one(['tenant_id','client_id','credential_id'],'network_credentials',['tenant_id','client_id','id'],'RESTRICT'),'fk_netcredreceipt_profile'=>$one(['tenant_id','client_id','profile_id'],'network_scan_profiles',['tenant_id','client_id','id'],'RESTRICT'),'fk_netcredreceipt_tenant'=>$one(['tenant_id'],'tenants',['id'],'RESTRICT'),'fk_netcredreceipt_test'=>$one(['tenant_id','client_id','test_id'],'network_credential_tests',['tenant_id','client_id','id'],'RESTRICT'),'fk_netcredreceipt_user'=>$one(['actor_user_id'],'users',['id'],'SET NULL')],
];}
function mp_snmp_client_expected_checks():array{return[
 'network_credential_tests'=>['ck_netcredtest_lease'=>['lease_token_hash','lease_generation=0','lease_generation>=1','lease_expires_at>lease_acquired_at'],'ck_netcredtest_result'=>['request_status','result_code','finished_at'],'ck_netcredtest_target'=>['target_cidr','/32']],
 'network_credential_receipts'=>['ck_netcredreceipt_outcome'=>['event_type','outcome_code','test_completed','test_cancelled'],'ck_netcredreceipt_target'=>['target_cidr','/32']],
];}

function mp_snmp_client_table_exact(PDO$pdo,string$schema,string$table,array&$m):bool{
 if(!mp_snmp_client_table_exists($pdo,$schema,$table))return false;$ok=mp_snmp_client_table_collation($pdo,$schema,$table)==='utf8mb4_bin';if(!$ok)$m[]="$table collation mismatch";
 $columns=mp_snmp_client_columns($pdo,$schema,$table);if(array_keys($columns)!==mp_snmp_client_orders()[$table]){$ok=false;$m[]="$table column set or order mismatch";}
 foreach(mp_snmp_client_critical()[$table]as$name=>$spec)if(!mp_snmp_client_column_matches($columns[$name]??null,$spec)){$ok=false;$m[]="$table column $name mismatch";}
 $got=mp_snmp_client_indexes($pdo,$schema,$table);$want=mp_snmp_client_expected_indexes()[$table];ksort($got);ksort($want);if($got!==$want){$ok=false;$m[]="$table index set mismatch";}
 $got=mp_snmp_client_fks($pdo,$schema,$table);$want=mp_snmp_client_expected_fks()[$table];ksort($got);ksort($want);if($got!==$want){$ok=false;$m[]="$table foreign key set mismatch";}
 $got=mp_snmp_client_checks($pdo,$schema,$table);$want=mp_snmp_client_expected_checks()[$table];if(array_keys($got)!==array_keys($want)){$ok=false;$m[]="$table check set mismatch";}foreach($want as$name=>$fragments)foreach($fragments as$fragment)if(!isset($got[$name])||!str_contains($got[$name],mp_snmp_client_norm_check($fragment))){$ok=false;$m[]="$table check $name mismatch";break;}
 return$ok;
}

function mp_snmp_client_snapshot(PDO$pdo,string$schema):array{
 $m=[];$credentialExists=mp_snmp_client_table_exists($pdo,$schema,'network_credentials');$columns=$credentialExists?mp_snmp_client_columns($pdo,$schema,'network_credentials'):[];
 $columnExists=isset($columns['last_test_code']);$columnOk=$columnExists&&mp_snmp_client_column_matches($columns['last_test_code'],['type'=>"enum('none','passed','timeout','auth_report_rejected','transport_error','protocol_error')",'nullable'=>false,'default'=>'none','collation'=>'utf8mb4_bin']);
 $keys=array_keys($columns);$statusPos=array_search('last_test_status',$keys,true);$codePos=array_search('last_test_code',$keys,true);$columnOk=$columnOk&&$statusPos!==false&&$codePos===$statusPos+1;if($columnExists&&!$columnOk)$m[]='network_credentials.last_test_code mismatch';
 $tables=['network_credential_tests','network_credential_receipts'];$present=[];$exact=[];$rows=0;$rowsBy=[];foreach($tables as$table){if(mp_snmp_client_table_exists($pdo,$schema,$table)){$present[]=$table;$exact[$table]=mp_snmp_client_table_exact($pdo,$schema,$table,$m);$rowsBy[$table]=(int)$pdo->query('SELECT COUNT(*) FROM `'.$table.'`')->fetchColumn();$rows+=$rowsBy[$table];}else$exact[$table]=false;}
 $stage=0;if($columnOk)$stage=1;if($stage===1&&$exact['network_credential_tests'])$stage=2;if($stage===2&&$exact['network_credential_receipts'])$stage=3;
 $prefix=($stage===0&&!$columnExists&&$present===[])||($stage===1&&$present===[])||($stage===2&&$present===['network_credential_tests'])||$stage===3;
 $schemaOk=$stage===3;$drift=!$credentialExists||!$prefix||($columnExists&&!$columnOk)||in_array(false,array_intersect_key($exact,array_flip($present)),true);
 return['table_exists'=>in_array(MP_SNMP_CLIENT_MIG_TABLE,$present,true),'schema_ok'=>$schemaOk,'row_count'=>$rows,
  'column_exists'=>$columnExists,'column_ok'=>$columnOk,'partial_create_ok'=>$prefix&&!$schemaOk,'present_tables'=>$present,
  'rows_by_table'=>$rowsBy,'drift'=>$drift,'mismatches'=>array_slice($m,0,30)];
}

function mp_snmp_client_arg(array$argv,string$name):?string{$i=array_search($name,$argv,true);return$i===false||!isset($argv[$i+1])?null:(string)$argv[$i+1];}
function mp_snmp_client_lock(PDO$pdo):bool{$st=$pdo->prepare('SELECT GET_LOCK(?,0)');return$st->execute([MP_SNMP_CLIENT_MIG_LOCK])&&(int)$st->fetchColumn()===1;}
function mp_snmp_client_unlock(PDO$pdo):void{try{$st=$pdo->prepare('SELECT RELEASE_LOCK(?)');$st->execute([MP_SNMP_CLIENT_MIG_LOCK]);}catch(Throwable$e){}}

if(defined('MP_SNMP_CLIENT_APPLIER_PURE_TESTS'))return;
$argv=$_SERVER['argv']??[];$sub=$argv[1]??'';
if($sub==='introspect'){$portal=mp_snmp_client_arg($argv,'--portal-root');if($portal===null||$portal==='')mp_snmp_client_fail('--portal-root is required');$db=mp_snmp_client_db_config($portal);$pdo=mp_snmp_client_connect($db);mp_snmp_client_emit(['action'=>'introspect']+mp_snmp_client_snapshot($pdo,(string)$db['name']));}
if($sub==='validate-manifest'){
 $path=mp_snmp_client_arg($argv,'--manifest');if($path===null||!is_file($path))mp_snmp_client_fail('--manifest is required');
 try{$manifest=json_decode((string)file_get_contents($path),true,32,JSON_THROW_ON_ERROR);}catch(Throwable$e){mp_snmp_client_fail('manifest is not valid JSON');}
 $keys=['kind','schemaVersion','migrationId','targetSha','repoPath','fileName','fullSha256','execSha256','mode','sizeBytes'];
 if(!is_array($manifest)||array_keys($manifest)!==$keys)mp_snmp_client_fail('manifest key set or order mismatch');
 if($manifest['kind']!=='milepost-migration-package'||$manifest['schemaVersion']!=='1.0.0'
  ||$manifest['migrationId']!==MP_SNMP_CLIENT_MIG_ID||$manifest['repoPath']!==MP_SNMP_CLIENT_MIG_REPO_PATH
  ||$manifest['fileName']!==basename(MP_SNMP_CLIENT_MIG_REPO_PATH)
  ||$manifest['fullSha256']!==MP_SNMP_CLIENT_MIG_FULL_SHA256||$manifest['execSha256']!==MP_SNMP_CLIENT_MIG_EXEC_SHA256
  ||$manifest['mode']!==MP_SNMP_CLIENT_MIG_MODE||!is_int($manifest['sizeBytes'])||$manifest['sizeBytes']<=0
  ||!is_string($manifest['targetSha'])||preg_match('/^[0-9a-f]{40}$/D',$manifest['targetSha'])!==1)mp_snmp_client_fail('manifest values mismatch');
 echo$manifest['targetSha'],"\n";exit(0);
}
if($sub==='backup-defaults'){
 $portal=mp_snmp_client_arg($argv,'--portal-root');$out=mp_snmp_client_arg($argv,'--out');
 if($portal===null||$out===null||$out===''||is_file($out)||is_link($out))mp_snmp_client_fail('backup defaults arguments are invalid');
 $db=mp_snmp_client_db_config($portal);$quote=static fn(string$v):string=>'"'.str_replace(['\\','"'],['\\\\','\\"'],$v).'"';
 $lines=['[client]','host='.$quote((string)$db['host'])];if(!empty($db['port']))$lines[]='port='.(int)$db['port'];
 $lines[]='user='.$quote((string)$db['user']);
 $lines[]='pass'.'word='.$quote((string)$db['pass']);
 $old=umask(0077);$ok=@file_put_contents($out,implode("\n",$lines)."\n");umask($old);
 if($ok===false)mp_snmp_client_fail('could not write backup options file');@chmod($out,0600);echo(string)$db['name'],"\n";exit(0);
}
if($sub==='apply'){$portal=mp_snmp_client_arg($argv,'--portal-root');$file=mp_snmp_client_arg($argv,'--migration-file');if($portal===null||$portal===''||$file===null||!is_file($file))mp_snmp_client_fail('apply arguments are invalid');$sql=file_get_contents($file);if($sql===false||hash('sha256',$sql)!==MP_SNMP_CLIENT_MIG_FULL_SHA256||mp_snmp_client_exec_sha($sql)!==MP_SNMP_CLIENT_MIG_EXEC_SHA256)mp_snmp_client_fail('migration payload checksum mismatch: refused');$statements=mp_snmp_client_split(mp_snmp_client_exec_section(str_replace(["\r\n","\r"],"\n",$sql)));if(!mp_snmp_client_payload_shape($statements))mp_snmp_client_fail('migration payload statement shape mismatch: refused');$db=mp_snmp_client_db_config($portal);$pdo=mp_snmp_client_connect($db);$schema=(string)$db['name'];if(!mp_snmp_client_lock($pdo))mp_snmp_client_fail('migration advisory lock is already held: refused');try{foreach(['tenants','users','clients','sites','agents','network_credentials','network_scan_profiles','network_collectors']as$required)if(!mp_snmp_client_table_exists($pdo,$schema,$required))throw new RuntimeException("missing prerequisite $required");$pre=mp_snmp_client_snapshot($pdo,$schema);if(!empty($pre['drift']))throw new RuntimeException('existing object drift');$pdo->exec($statements[0]);$pdo->exec($statements[1]);if(empty($pre['column_exists']))$pdo->exec($statements[2]);$present=array_flip($pre['present_tables']);if(!isset($present['network_credential_tests']))$pdo->exec($statements[3]);if(!isset($present['network_credential_receipts']))$pdo->exec($statements[4]);}catch(Throwable$e){mp_snmp_client_unlock($pdo);if(str_starts_with($e->getMessage(),'missing prerequisite '))mp_snmp_client_fail($e->getMessage().' - apply the SNMP foundation first');if($e->getMessage()==='existing object drift')mp_snmp_client_fail('an existing SNMP client-secrets object is not an exact resumable prefix');mp_snmp_client_fail('migration execution failed');}$snapshot=mp_snmp_client_snapshot($pdo,$schema);mp_snmp_client_unlock($pdo);mp_snmp_client_emit(['action'=>'apply','ok'=>$snapshot['schema_ok']]+$snapshot);}
mp_snmp_client_fail('unknown subcommand');
