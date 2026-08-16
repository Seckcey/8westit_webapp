<?php
/** Protected applier/verifier for default-off typed SNMP interface rules. CLI only. */
declare(strict_types=1);

define('MP_SNMP_IFH_MIG_APPLIER_PURE_TESTS',true);
require_once __DIR__.'/apply_snmp_interface_history_migration.php';

const MP_SNMP_NRULE_MIG_ID='phase7_3_snmp_network_rules';
const MP_SNMP_NRULE_MIG_TABLE='network_rule_policies';
const MP_SNMP_NRULE_MIG_REPO_PATH='portal/db/migrations/2026-08-16_phase7_3_snmp_network_rules.sql';
const MP_SNMP_NRULE_MIG_EXEC_SHA256='031533e21bd3575fbd866938b1b606ed8cc2c258cf47a03978de3e604c33e8b3';
const MP_SNMP_NRULE_MIG_FULL_SHA256='63853b7ec1fb9791df9ed013c666c904f2aead246b1ec2e6f29c957a46e856fb';
const MP_SNMP_NRULE_MIG_MODE='100644';
const MP_SNMP_NRULE_MIG_MARKER='SET NAMES utf8mb4;';
const MP_SNMP_NRULE_MIG_LOCK='milepost:migration:phase7_3_snmp_network_rules';

function mp_snmp_nrule_mig_fail(string$reason):void
{fwrite(STDERR,"migration applier: $reason\n");exit(1);}
function mp_snmp_nrule_mig_emit(array$value):void
{echo json_encode($value,JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT),"\n";exit(0);}

/** @return list<string> */
function mp_snmp_nrule_mig_tables():array
{return['network_rule_policies','network_rule_states','network_rule_alerts','network_rule_deliveries'];}

/** @return array<string,array<string,array<string,mixed>>> */
function mp_snmp_nrule_mig_expected_columns():array
{
    $int=['type'=>'int unsigned','nullable'=>false,'default'=>null];
    $big=['type'=>'bigint unsigned','nullable'=>false,'default'=>null];
    $date=['type'=>'datetime','nullable'=>false,'default'=>null];
    $current=['type'=>'datetime','nullable'=>false,'default'=>'current_timestamp'];
    $updated=['type'=>'datetime','nullable'=>false,'default'=>'current_timestamp','extra'=>'on update current_timestamp'];
    $binary='utf8mb4_bin';
    return[
        'network_rule_policies'=>[
            'id'=>['type'=>'bigint unsigned','nullable'=>false,'default'=>null,'extra'=>'auto_increment'],
            'tenant_id'=>$int,'device_id'=>$big,'if_index'=>$int,
            'rule_kind'=>['type'=>"enum('link_down','utilization','error_rate','discard_rate')",'nullable'=>false,'default'=>null,'collation'=>$binary],
            'direction'=>['type'=>"enum('any','in','out')",'nullable'=>false,'default'=>'any','collation'=>$binary],
            'severity'=>['type'=>"enum('warning','critical')",'nullable'=>false,'default'=>'warning','collation'=>$binary],
            'threshold_value'=>['type'=>'decimal(30,6) unsigned','nullable'=>true,'default'=>null],
            'clear_threshold_value'=>['type'=>'decimal(30,6) unsigned','nullable'=>true,'default'=>null],
            'sustain_count'=>['type'=>'smallint unsigned','nullable'=>false,'default'=>'3'],
            'clear_count'=>['type'=>'smallint unsigned','nullable'=>false,'default'=>'2'],
            'is_enabled'=>['type'=>'tinyint(1)','nullable'=>false,'default'=>'0'],
            'notifications_enabled'=>['type'=>'tinyint(1)','nullable'=>false,'default'=>'0'],
            'created_at'=>$current,'updated_at'=>$updated,
        ],
        'network_rule_states'=>[
            'tenant_id'=>$int,'policy_id'=>$big,'device_id'=>$big,'if_index'=>$int,
            'last_interface_run_id'=>$big,
            'condition_state'=>['type'=>"enum('unknown','hold','clear','breach')",'nullable'=>false,'default'=>'unknown','collation'=>$binary],
            'breach_streak'=>['type'=>'smallint unsigned','nullable'=>false,'default'=>'0'],
            'clear_streak'=>['type'=>'smallint unsigned','nullable'=>false,'default'=>'0'],
            'observed_value'=>['type'=>'decimal(30,6) unsigned','nullable'=>true,'default'=>null],
            'last_evaluated_at'=>$date,'updated_at'=>$updated,
        ],
        'network_rule_alerts'=>[
            'id'=>['type'=>'bigint unsigned','nullable'=>false,'default'=>null,'extra'=>'auto_increment'],
            'tenant_id'=>$int,'policy_id'=>$big,'device_id'=>$big,'if_index'=>$int,
            'rule_kind'=>['type'=>"enum('link_down','utilization','error_rate','discard_rate')",'nullable'=>false,'default'=>null,'collation'=>$binary],
            'direction'=>['type'=>"enum('any','in','out')",'nullable'=>false,'default'=>null,'collation'=>$binary],
            'severity'=>['type'=>"enum('warning','critical')",'nullable'=>false,'default'=>null,'collation'=>$binary],
            'status'=>['type'=>"enum('open','acked','resolved')",'nullable'=>false,'default'=>'open','collation'=>$binary],
            'notification_snapshot_enabled'=>['type'=>'tinyint(1)','nullable'=>false,'default'=>'0'],
            'opened_interface_run_id'=>$big,'last_interface_run_id'=>$big,
            'threshold_snapshot'=>['type'=>'decimal(30,6) unsigned','nullable'=>true,'default'=>null],
            'clear_threshold_snapshot'=>['type'=>'decimal(30,6) unsigned','nullable'=>true,'default'=>null],
            'opened_value'=>['type'=>'decimal(30,6) unsigned','nullable'=>false,'default'=>null],
            'observed_value'=>['type'=>'decimal(30,6) unsigned','nullable'=>false,'default'=>null],
            'message'=>['type'=>'varchar(255)','nullable'=>false,'default'=>'','collation'=>$binary],
            'opened_at'=>$date,'last_observed_at'=>$date,
            'acked_at'=>['type'=>'datetime','nullable'=>true,'default'=>null],
            'acked_by'=>['type'=>'int unsigned','nullable'=>true,'default'=>null],
            'resolved_at'=>['type'=>'datetime','nullable'=>true,'default'=>null],
            'resolution_reason'=>['type'=>"enum('','recovered','policy_disabled','policy_changed','retired')",'nullable'=>false,'default'=>'','collation'=>$binary],
            'active_policy_id'=>['type'=>'bigint unsigned','nullable'=>true,'default'=>null,
                'extra'=>'stored generated','generation'=>"CASE WHEN status IN ('open','acked') THEN policy_id ELSE NULL END"],
        ],
        'network_rule_deliveries'=>[
            'id'=>['type'=>'bigint unsigned','nullable'=>false,'default'=>null,'extra'=>'auto_increment'],
            'tenant_id'=>$int,'network_rule_alert_id'=>$big,
            'event'=>['type'=>"enum('open','resolve')",'nullable'=>false,'default'=>null,'collation'=>$binary],
            'channel'=>['type'=>"enum('email','webhook')",'nullable'=>false,'default'=>null,'collation'=>$binary],
            'target'=>['type'=>'varchar(255)','nullable'=>false,'default'=>'','collation'=>$binary],
            'status'=>['type'=>"enum('pending','sent','failed','skipped')",'nullable'=>false,'default'=>'pending','collation'=>$binary],
            'attempts'=>['type'=>'int unsigned','nullable'=>false,'default'=>'0'],
            'last_error'=>['type'=>'varchar(255)','nullable'=>false,'default'=>'','collation'=>$binary],
            'created_at'=>$current,'next_try_at'=>['type'=>'datetime','nullable'=>true,'default'=>null],
            'sent_at'=>['type'=>'datetime','nullable'=>true,'default'=>null],
        ],
    ];
}

/** @return array<string,array<string,array<string,mixed>>> */
function mp_snmp_nrule_mig_expected_indexes():array
{
    $one=static fn(array$columns,bool$unique):array=>[
        'columns'=>array_map(static fn(string$name):array=>['name'=>$name,'sub_part'=>null,'order'=>'A','expression'=>null],$columns),
        'unique'=>$unique,'type'=>'BTREE','visible'=>true,'comment'=>'','index_comment'=>''];
    return[
        'network_rule_policies'=>[
            'PRIMARY'=>$one(['id'],true),
            'uq_netrulepolicy_tenant_id'=>$one(['tenant_id','id'],true),
            'uq_netrulepolicy_exact'=>$one(['tenant_id','device_id','if_index','rule_kind','direction'],true),
            'uq_netrulepolicy_owner_id'=>$one(['tenant_id','device_id','if_index','id'],true),
            'fk_netrulepolicy_interface'=>$one(['tenant_id','device_id','if_index'],false),
        ],
        'network_rule_states'=>[
            'PRIMARY'=>$one(['tenant_id','policy_id'],true),
            'uq_netrulestate_owner_policy'=>$one(['tenant_id','device_id','if_index','policy_id'],true),
            'fk_netrulestate_interface'=>$one(['tenant_id','device_id','if_index'],false),
        ],
        'network_rule_alerts'=>[
            'PRIMARY'=>$one(['id'],true),
            'uq_netrulealert_tenant_id'=>$one(['tenant_id','id'],true),
            'uq_netrulealert_active'=>$one(['tenant_id','active_policy_id'],true),
            'idx_netrulealert_status_time'=>$one(['tenant_id','status','opened_at','id'],false),
            'fk_netrulealert_policy'=>$one(['tenant_id','device_id','if_index','policy_id'],false),
            'fk_netrulealert_interface'=>$one(['tenant_id','device_id','if_index'],false),
            'fk_netrulealert_user'=>$one(['acked_by'],false),
        ],
        'network_rule_deliveries'=>[
            'PRIMARY'=>$one(['id'],true),
            'uq_netruledelivery_event_target'=>$one(['tenant_id','network_rule_alert_id','event','channel','target'],true),
            'idx_netruledelivery_pending'=>$one(['tenant_id','status','next_try_at','id'],false),
            'fk_netruledelivery_alert'=>$one(['tenant_id','network_rule_alert_id'],false),
        ],
    ];
}

/** @return array<string,array<string,array<string,mixed>>> */
function mp_snmp_nrule_mig_expected_fks(string$schema):array
{
    $schema=strtolower($schema);
    $one=static fn(array$columns,string$table,array$ref,string$delete,string$unique):array=>[
        'columns'=>$columns,'constraint_schema'=>$schema,'schema'=>$schema,'table'=>$table,'ref'=>$ref,
        'unique_schema'=>$schema,'unique'=>$unique,'update'=>'NO ACTION','delete'=>$delete,'match'=>'NONE'];
    return[
        'network_rule_policies'=>[
            'fk_netrulepolicy_tenant'=>$one(['tenant_id'],'tenants',['id'],'RESTRICT','PRIMARY'),
            'fk_netrulepolicy_device'=>$one(['tenant_id','device_id'],'network_devices',['tenant_id','id'],'RESTRICT','uq_netdev_tenant_id'),
            'fk_netrulepolicy_interface'=>$one(['tenant_id','device_id','if_index'],'network_interfaces',['tenant_id','device_id','if_index'],'RESTRICT','PRIMARY'),
        ],
        'network_rule_states'=>[
            'fk_netrulestate_tenant'=>$one(['tenant_id'],'tenants',['id'],'RESTRICT','PRIMARY'),
            'fk_netrulestate_policy'=>$one(['tenant_id','device_id','if_index','policy_id'],'network_rule_policies',['tenant_id','device_id','if_index','id'],'CASCADE','uq_netrulepolicy_owner_id'),
            'fk_netrulestate_interface'=>$one(['tenant_id','device_id','if_index'],'network_interfaces',['tenant_id','device_id','if_index'],'RESTRICT','PRIMARY'),
        ],
        'network_rule_alerts'=>[
            'fk_netrulealert_tenant'=>$one(['tenant_id'],'tenants',['id'],'RESTRICT','PRIMARY'),
            'fk_netrulealert_policy'=>$one(['tenant_id','device_id','if_index','policy_id'],'network_rule_policies',['tenant_id','device_id','if_index','id'],'RESTRICT','uq_netrulepolicy_owner_id'),
            'fk_netrulealert_interface'=>$one(['tenant_id','device_id','if_index'],'network_interfaces',['tenant_id','device_id','if_index'],'RESTRICT','PRIMARY'),
            'fk_netrulealert_user'=>$one(['acked_by'],'users',['id'],'SET NULL','PRIMARY'),
        ],
        'network_rule_deliveries'=>[
            'fk_netruledelivery_tenant'=>$one(['tenant_id'],'tenants',['id'],'RESTRICT','PRIMARY'),
            'fk_netruledelivery_alert'=>$one(['tenant_id','network_rule_alert_id'],'network_rule_alerts',['tenant_id','id'],'CASCADE','uq_netrulealert_tenant_id'),
        ],
    ];
}

/** @return array<string,array<string,string>> */
function mp_snmp_nrule_mig_expected_checks():array
{
    $policy="if_index BETWEEN 1 AND 2147483647 AND sustain_count BETWEEN 1 AND 12"
        ." AND clear_count BETWEEN 1 AND 12 AND is_enabled IN (0,1) AND notifications_enabled IN (0,1)"
        ." AND (is_enabled = 1 OR notifications_enabled = 0) AND ((rule_kind = 'link_down' AND direction = 'any'"
        ." AND threshold_value IS NULL AND clear_threshold_value IS NULL) OR (rule_kind = 'utilization'"
        ." AND direction IN ('in','out','any') AND threshold_value > 0 AND threshold_value <= 100"
        ." AND clear_threshold_value >= 0 AND clear_threshold_value < threshold_value) OR"
        ." (rule_kind IN ('error_rate','discard_rate') AND direction IN ('in','out','any')"
        ." AND threshold_value > 0 AND clear_threshold_value >= 0 AND clear_threshold_value < threshold_value))";
    $state="if_index BETWEEN 1 AND 2147483647 AND last_interface_run_id >= 1"
        ." AND breach_streak <= 12 AND clear_streak <= 12 AND ((condition_state = 'unknown'"
        ." AND breach_streak = 0 AND clear_streak = 0 AND observed_value IS NULL) OR (condition_state = 'hold'"
        ." AND breach_streak = 0 AND clear_streak = 0 AND observed_value IS NOT NULL) OR (condition_state = 'breach'"
        ." AND breach_streak >= 1 AND clear_streak = 0 AND observed_value IS NOT NULL) OR (condition_state = 'clear'"
        ." AND breach_streak = 0 AND clear_streak >= 1 AND observed_value IS NOT NULL))";
    $alertShape="if_index BETWEEN 1 AND 2147483647 AND notification_snapshot_enabled IN (0,1)"
        ." AND opened_interface_run_id >= 1 AND last_interface_run_id >= opened_interface_run_id"
        ." AND opened_value >= 0 AND observed_value >= 0 AND ((rule_kind = 'link_down' AND direction = 'any'"
        ." AND threshold_snapshot IS NULL AND clear_threshold_snapshot IS NULL) OR (rule_kind = 'utilization'"
        ." AND direction IN ('in','out','any') AND threshold_snapshot > 0 AND threshold_snapshot <= 100"
        ." AND clear_threshold_snapshot >= 0 AND clear_threshold_snapshot < threshold_snapshot) OR"
        ." (rule_kind IN ('error_rate','discard_rate') AND direction IN ('in','out','any')"
        ." AND threshold_snapshot > 0 AND clear_threshold_snapshot >= 0 AND clear_threshold_snapshot < threshold_snapshot))";
    return[
        'network_rule_policies'=>['ck_netrulepolicy_shape'=>$policy],
        'network_rule_states'=>['ck_netrulestate_shape'=>$state],
        'network_rule_alerts'=>[
            'ck_netrulealert_shape'=>$alertShape,
            'ck_netrulealert_lifecycle'=>"(acked_by IS NULL OR acked_at IS NOT NULL) AND ((status = 'open'"
                ." AND acked_at IS NULL AND resolved_at IS NULL AND resolution_reason = '') OR (status = 'acked'"
                ." AND acked_at IS NOT NULL AND resolved_at IS NULL AND resolution_reason = '') OR"
                ." (status = 'resolved' AND resolved_at IS NOT NULL AND resolution_reason <> ''))",
            'ck_netrulealert_times'=>'last_observed_at >= opened_at AND (acked_at IS NULL OR acked_at >= opened_at)'
                .' AND (resolved_at IS NULL OR resolved_at >= opened_at)'
                .' AND (resolved_at IS NULL OR acked_at IS NULL OR resolved_at >= acked_at)'
                .' AND (resolved_at IS NULL OR resolved_at = last_observed_at)',
        ],
        'network_rule_deliveries'=>[
            'ck_netruledelivery_attempts'=>'attempts <= 1000',
            'ck_netruledelivery_state'=>"(status = 'sent' AND sent_at IS NOT NULL)"
                ." OR (status <> 'sent' AND sent_at IS NULL)",
        ],
    ];
}

function mp_snmp_nrule_mig_exec_section(string$sql):string
{$pos=strpos($sql,MP_SNMP_NRULE_MIG_MARKER);return$pos===false?'':substr($sql,$pos);}
function mp_snmp_nrule_mig_exec_sha(string$sql):string
{$exec=mp_snmp_nrule_mig_exec_section(str_replace(["\r\n","\r"],"\n",$sql));return$exec===''?'':hash('sha256',$exec);}
/** @return list<string> */
function mp_snmp_nrule_mig_split(string$sql):array
{$out=[];foreach(preg_split('/;\s*(?:\n|$)/',$sql)?:[]as$statement){$statement=trim($statement);if($statement!=='')$out[]=$statement;}return$out;}
/** @param list<string> $statements */
function mp_snmp_nrule_mig_payload_shape(array$statements):bool
{
    if(count($statements)!==6||$statements[0]!==rtrim(MP_SNMP_NRULE_MIG_MARKER,';')
        ||!str_starts_with($statements[1],"SET time_zone = '+00:00'"))return false;
    foreach(mp_snmp_nrule_mig_tables()as$index=>$table)
        if(!str_contains($statements[$index+2],'CREATE TABLE IF NOT EXISTS '.$table))return false;
    return true;
}

/** @return array<string,mixed> */
function mp_snmp_nrule_mig_snapshot(PDO$pdo,string$schema):array
{
    $expectedColumns=mp_snmp_nrule_mig_expected_columns();$expectedIndexes=mp_snmp_nrule_mig_expected_indexes();
    $expectedFks=mp_snmp_nrule_mig_expected_fks($schema);$expectedChecks=mp_snmp_nrule_mig_expected_checks();
    $tables=mp_snmp_nrule_mig_tables();$mismatches=[];$exact=[];$present=[];$rowsByTable=[];$nonempty=0;
    foreach($tables as$table){
        if(!mp_snmp_ifh_mig_table_exists($pdo,$schema,$table)){$exact[$table]=false;continue;}
        $present[]=$table;$ok=true;$hasRows=(int)$pdo->query('SELECT EXISTS(SELECT 1 FROM `'.$table.'` LIMIT 1)')->fetchColumn();
        $rowsByTable[$table]=$hasRows;$nonempty+=$hasRows;
        if(mp_snmp_ifh_mig_table_meta($pdo,$schema,$table)!==['engine'=>'innodb','collation'=>'utf8mb4_bin'])
            {$ok=false;$mismatches[]="$table engine or collation mismatch";}
        $columns=mp_snmp_ifh_mig_columns($pdo,$schema,$table);
        if(array_keys($columns)!==array_keys($expectedColumns[$table])){$ok=false;$mismatches[]="$table column set or order mismatch";}
        foreach($expectedColumns[$table]as$name=>$spec)if(!mp_snmp_ifh_mig_column_matches($columns[$name]??null,$spec))
            {$ok=false;$mismatches[]="$table column $name mismatch";}
        $indexes=mp_snmp_ifh_mig_indexes($pdo,$schema,$table);$wanted=$expectedIndexes[$table];ksort($indexes);ksort($wanted);
        if($indexes!==$wanted){$ok=false;$mismatches[]="$table index set mismatch";}
        $fks=mp_snmp_ifh_mig_fks($pdo,$schema,$table);$wantedFks=$expectedFks[$table];ksort($fks);ksort($wantedFks);
        if($fks!==$wantedFks){$ok=false;$mismatches[]="$table foreign key set mismatch";}
        $checks=mp_snmp_ifh_mig_checks($pdo,$schema,$table);$wantedChecks=[];
        foreach($expectedChecks[$table]as$name=>$clause)$wantedChecks[$name]=mp_snmp_ifh_mig_norm_expression($clause);
        ksort($checks);ksort($wantedChecks);
        if($checks!==$wantedChecks){$ok=false;foreach($wantedChecks as$name=>$clause)
            if(($checks[$name]??null)!==$clause)$mismatches[]="$table check constraint $name mismatch";
            foreach(array_diff_key($checks,$wantedChecks)as$name=>$unused)$mismatches[]="$table unexpected check constraint $name";}
        $exact[$table]=$ok;
    }
    $prefix=true;$seenAbsent=false;foreach($tables as$table){$exists=in_array($table,$present,true);
        if(!$exists)$seenAbsent=true;elseif($seenAbsent||empty($exact[$table]))$prefix=false;}
    $all=count($present)===count($tables)&&!in_array(false,$exact,true);$partial=$prefix&&!$all&&$nonempty===0;
    return['table_exists'=>in_array(MP_SNMP_NRULE_MIG_TABLE,$present,true),'schema_ok'=>$all,
        'row_count'=>$nonempty,'row_count_is_nonempty_table_count'=>true,'column_exists'=>$all,'column_ok'=>$all,
        'partial_create_ok'=>$partial,'present_tables'=>$present,'rows_by_table'=>$rowsByTable,
        'drift'=>!$all&&!$partial,'mismatches'=>array_slice($mismatches,0,40)];
}

function mp_snmp_nrule_mig_arg(array$argv,string$name):?string
{foreach($argv as$index=>$value)if($value===$name&&isset($argv[$index+1]))return(string)$argv[$index+1];return null;}
function mp_snmp_nrule_mig_lock(PDO$pdo):bool
{$st=$pdo->prepare('SELECT GET_LOCK(?,0)');return$st->execute([MP_SNMP_NRULE_MIG_LOCK])&&(int)$st->fetchColumn()===1;}
function mp_snmp_nrule_mig_unlock(PDO$pdo):void
{try{$st=$pdo->prepare('SELECT RELEASE_LOCK(?)');$st->execute([MP_SNMP_NRULE_MIG_LOCK]);}catch(Throwable$e){}}

if(defined('MP_SNMP_NRULE_MIG_APPLIER_PURE_TESTS'))return;
if(PHP_SAPI!=='cli')mp_snmp_nrule_mig_fail('CLI only');
$argv=$_SERVER['argv']??[];$sub=$argv[1]??'';
if($sub==='introspect'){
    $portal=mp_snmp_nrule_mig_arg($argv,'--portal-root');if($portal===null||$portal==='')mp_snmp_nrule_mig_fail('--portal-root is required');
    $db=mp_snmp_ifh_mig_db_config($portal);$pdo=mp_snmp_ifh_mig_connect($db);
    mp_snmp_nrule_mig_emit(['action'=>'introspect']+mp_snmp_nrule_mig_snapshot($pdo,(string)$db['name']));
}
if($sub==='validate-manifest'){
    $path=mp_snmp_nrule_mig_arg($argv,'--manifest');if($path===null||!is_file($path)||is_link($path))mp_snmp_nrule_mig_fail('--manifest is required');
    try{$manifest=json_decode((string)file_get_contents($path),true,32,JSON_THROW_ON_ERROR);}catch(Throwable$e){mp_snmp_nrule_mig_fail('manifest is not valid JSON');}
    $keys=['kind','schemaVersion','migrationId','targetSha','repoPath','fileName','fullSha256','execSha256','mode','sizeBytes'];
    if(!is_array($manifest)||array_keys($manifest)!==$keys)mp_snmp_nrule_mig_fail('manifest key set or order mismatch');
    if($manifest['kind']!=='milepost-migration-package'||$manifest['schemaVersion']!=='1.0.0'
        ||$manifest['migrationId']!==MP_SNMP_NRULE_MIG_ID||$manifest['repoPath']!==MP_SNMP_NRULE_MIG_REPO_PATH
        ||$manifest['fileName']!==basename(MP_SNMP_NRULE_MIG_REPO_PATH)||$manifest['fullSha256']!==MP_SNMP_NRULE_MIG_FULL_SHA256
        ||$manifest['execSha256']!==MP_SNMP_NRULE_MIG_EXEC_SHA256||$manifest['mode']!==MP_SNMP_NRULE_MIG_MODE
        ||!is_int($manifest['sizeBytes'])||$manifest['sizeBytes']<=0||$manifest['sizeBytes']>65536
        ||!is_string($manifest['targetSha'])||preg_match('/^[0-9a-f]{40}$/D',$manifest['targetSha'])!==1)
        mp_snmp_nrule_mig_fail('manifest values mismatch');
    echo$manifest['targetSha'],"\n";exit(0);
}
if($sub==='backup-defaults'){
    $portal=mp_snmp_nrule_mig_arg($argv,'--portal-root');$out=mp_snmp_nrule_mig_arg($argv,'--out');
    if($portal===null||$portal===''||$out===null||$out===''||file_exists($out)||is_link($out))mp_snmp_nrule_mig_fail('backup defaults arguments are invalid');
    $db=mp_snmp_ifh_mig_db_config($portal);$quote=static fn(string$value):string=>'"'.str_replace(['\\','"'],['\\\\','\\"'],$value).'"';
    $passwordKey='pass'.'word=';$lines=['[client]','host='.$quote((string)$db['host'])];if(!empty($db['port']))$lines[]='port='.(int)$db['port'];
    $lines[]='user='.$quote((string)$db['user']);$lines[]=$passwordKey.$quote((string)$db['pass']);$lines[]='[mysqldump]';$lines[]='host='.$quote((string)$db['host']);
    if(!empty($db['port']))$lines[]='port='.(int)$db['port'];$lines[]='user='.$quote((string)$db['user']);$lines[]=$passwordKey.$quote((string)$db['pass']);
    $old=umask(0077);$ok=@file_put_contents($out,implode("\n",$lines)."\n");umask($old);if($ok===false)mp_snmp_nrule_mig_fail('could not write backup options file');@chmod($out,0600);
    echo(string)$db['name'],"\n";exit(0);
}
if($sub==='apply'){
    $portal=mp_snmp_nrule_mig_arg($argv,'--portal-root');$file=mp_snmp_nrule_mig_arg($argv,'--migration-file');
    if($portal===null||$portal===''||$file===null||!is_file($file)||is_link($file))mp_snmp_nrule_mig_fail('apply arguments are invalid');
    $sql=file_get_contents($file);if($sql===false||hash('sha256',$sql)!==MP_SNMP_NRULE_MIG_FULL_SHA256
        ||mp_snmp_nrule_mig_exec_sha($sql)!==MP_SNMP_NRULE_MIG_EXEC_SHA256)mp_snmp_nrule_mig_fail('migration payload checksum mismatch: refused');
    $statements=mp_snmp_nrule_mig_split(mp_snmp_nrule_mig_exec_section(str_replace(["\r\n","\r"],"\n",$sql)));
    if(!mp_snmp_nrule_mig_payload_shape($statements))mp_snmp_nrule_mig_fail('migration payload statement shape mismatch: refused');
    $db=mp_snmp_ifh_mig_db_config($portal);$pdo=mp_snmp_ifh_mig_connect($db);$schema=(string)$db['name'];
    if(!mp_snmp_nrule_mig_lock($pdo))mp_snmp_nrule_mig_fail('migration advisory lock is already held: refused');
    try{
        foreach(['tenants','users','network_devices','network_interfaces']as$required)
            if(!mp_snmp_ifh_mig_table_exists($pdo,$schema,$required))throw new RuntimeException("missing prerequisite $required");
        $pre=mp_snmp_nrule_mig_snapshot($pdo,$schema);if(!empty($pre['drift']))throw new RuntimeException('existing object drift');
        $pdo->exec($statements[0]);$pdo->exec($statements[1]);$present=array_flip($pre['present_tables']);
        foreach(mp_snmp_nrule_mig_tables()as$index=>$table)if(!isset($present[$table]))$pdo->exec($statements[$index+2]);
    }catch(Throwable$e){mp_snmp_nrule_mig_unlock($pdo);
        if(str_starts_with($e->getMessage(),'missing prerequisite '))mp_snmp_nrule_mig_fail($e->getMessage().' - apply the SNMP foundation and interface migrations first');
        if($e->getMessage()==='existing object drift')mp_snmp_nrule_mig_fail('an existing SNMP network-rule object is not in an exact resumable empty prefix');
        mp_snmp_nrule_mig_fail('migration execution failed');}
    $snapshot=mp_snmp_nrule_mig_snapshot($pdo,$schema);mp_snmp_nrule_mig_unlock($pdo);
    mp_snmp_nrule_mig_emit(['action'=>'apply','ok'=>$snapshot['schema_ok']]+$snapshot);
}
mp_snmp_nrule_mig_fail('unknown subcommand');
