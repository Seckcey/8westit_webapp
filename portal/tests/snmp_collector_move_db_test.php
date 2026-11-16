<?php
/**
 * Throwaway MySQL proof of stopped collector moves, refusals, atomicity and credential reuse.
 * Run as root with the eightwest-milepost group: the real Stop gate checks directory ownership.
 */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$host=(string)(getenv('MILEPOST_TEST_DB_HOST')?:'');$port=(int)(getenv('MILEPOST_TEST_DB_PORT')?:3306);
$user=(string)(getenv('MILEPOST_TEST_DB_USER')?:'');$pass=(string)(getenv('MILEPOST_TEST_DB_PASS')?:'');
$base=(string)(getenv('MILEPOST_TEST_DB_NAME')?:'');$allow=(string)(getenv('MILEPOST_TEST_DB_ALLOW_DROP')?:'');
if($host===''||$user===''||$base===''||$allow!=='YES'||preg_match('/^[a-zA-Z0-9_]*test[a-zA-Z0-9_]*$/i',$base)!==1){
    fwrite(STDERR,"SNMP move DB test requires the explicit throwaway test DB environment\n");exit(2);
}
if(!function_exists('posix_geteuid')||!function_exists('posix_getgrnam')||posix_geteuid()!==0
    ||!is_array($runtimeGroup=posix_getgrnam('eightwest-milepost'))){
    fwrite(STDERR,"SNMP move DB test must run as root with the eightwest-milepost group present\n");exit(2);
}
$gid=(int)$runtimeGroup['gid'];
$schema=$base.'_snmp_move';if(preg_match('/^[a-zA-Z0-9_]+$/',$schema)!==1||strlen($schema)>64)exit(2);$quoted='`'.$schema.'`';
$server="mysql:host=$host;port=$port;charset=utf8mb4";$passed=0;$failed=0;
function snmp_move_t(string$name,bool$ok):void{global$passed,$failed;if($ok){$passed++;echo"ok $name\n";}else{$failed++;echo"FAIL $name\n";}}
function snmp_move_throws(callable$fn):bool{try{$fn();}catch(Throwable$e){return true;}return false;}
$tmpParent=realpath(sys_get_temp_dir());$prefix='mp-snmp-move-db-';if($tmpParent===false)exit(2);
$root=$tmpParent.DIRECTORY_SEPARATOR.$prefix.bin2hex(random_bytes(8));
$stateDir=$root.'/state';
$cleanup=static function(string$dir)use($tmpParent,$prefix):void{
    if($dir===''||is_link($dir))return;$real=realpath($dir);if($real===false)return;
    $rn=str_replace('\\','/',$real);$pn=str_replace('\\','/',$tmpParent);
    if(strpos($rn,$pn.'/')!==0||strncmp(basename($rn),$prefix,strlen($prefix))!==0)return;
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($real,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($it as$item){$item->isDir()?@rmdir($item->getPathname()):@unlink($item->getPathname());}@rmdir($real);
};
register_shutdown_function(static function()use($cleanup,$root):void{$cleanup($root);});
try{
    $options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        PDO::ATTR_CASE=>PDO::CASE_LOWER,PDO::ATTR_EMULATE_PREPARES=>false];
    $admin=new PDO($server,$user,$pass,$options);$admin->exec("DROP DATABASE IF EXISTS $quoted");
    $admin->exec("CREATE DATABASE $quoted CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
    $pdo=new PDO($server.';dbname='.$schema,$user,$pass,$options);$pdo->exec("SET time_zone='+00:00'");
    $pdo->exec("CREATE TABLE tenants(id INT UNSIGNED PRIMARY KEY,status ENUM('active','suspended','closed') NOT NULL DEFAULT 'active') ENGINE=InnoDB");
    $pdo->exec('CREATE TABLE users(id INT UNSIGNED PRIMARY KEY,tenant_id INT UNSIGNED NOT NULL) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE clients(id INT UNSIGNED PRIMARY KEY,tenant_id INT UNSIGNED NOT NULL) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE sites(id INT UNSIGNED PRIMARY KEY,client_id INT UNSIGNED NOT NULL) ENGINE=InnoDB');
    $pdo->exec("CREATE TABLE agents(id INT UNSIGNED PRIMARY KEY,tenant_id INT UNSIGNED NOT NULL,client_id INT UNSIGNED,
        site_id INT UNSIGNED,is_archived TINYINT NOT NULL DEFAULT 0,isolated TINYINT NOT NULL DEFAULT 0,
        os_name VARCHAR(128) NOT NULL DEFAULT '',agent_version VARCHAR(32) NOT NULL DEFAULT '',last_seen_at DATETIME,
        capabilities_json TEXT,local_ip VARCHAR(45) NOT NULL DEFAULT '') ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE audit_log(id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,tenant_id INT UNSIGNED,
        user_id INT UNSIGNED,agent_id INT UNSIGNED,action VARCHAR(64) NOT NULL,detail VARCHAR(512) NOT NULL,
        ip VARCHAR(45) NOT NULL,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB");
    require_once __DIR__.'/sql_file.php';
    foreach(['2026-08-13_phase7_3_snmp_foundation.sql','2026-08-13_phase7_3_snmp_client_secrets.sql',
        '2026-08-14_phase7_3_snmp_health_monitoring.sql','2026-08-14_phase7_3_snmp_interfaces.sql',
        '2026-08-15_phase7_3_snmp_lldp_topology.sql']as$file)mp_test_execute_sql_file($pdo,mp_test_migration($file));
    if(!mkdir($root.'/portal/lib',0700,true)||!mkdir($root.'/portal/config',0700,true)||!mkdir($stateDir,0755))
        throw new RuntimeException('fixture unavailable');
    if(!chown($stateDir,0)||!chgrp($stateDir,$gid)||!chmod($stateDir,0755))
        throw new RuntimeException('fixture Stop parent unavailable');
    foreach(['bootstrap.php','snmp_foundation.php','tenancy.php','capabilities.php','snmp_collector_contract.php',
        'snmp_polling.php','snmp_network_alerts.php','snmp_health_monitoring.php','snmp_health_pilot_stop.php',
        'snmp_health_pilot.php','snmp_health_assignment.php','snmp_discovery_consent.php','snmp_collector_move.php']as$file)
        copy(dirname(__DIR__).'/lib/'.$file,$root.'/portal/lib/'.$file);
    $master=str_repeat('M',32);$settings=['discovery_enabled'=>false,'polling_enabled'=>false,'allow_v2c'=>false,
        'collector_stale_after_sec'=>180,'credential_master_key_b64'=>base64_encode($master)];
    file_put_contents($root.'/portal/config/config.php',"<?php\nreturn ".var_export(['db'=>['host'=>$host,'port'=>$port,
        'name'=>$schema,'user'=>$user,'pass'=>$pass,'charset'=>'utf8mb4'],'network_snmp'=>$settings],true).";\n");
    define('MP_SNMP_HEALTH_PILOT_STATE_PATH',$stateDir.'/window.json');
    define('MP_SNMP_HEALTH_PILOT_STOP_MARKER_PATH',$stateDir.'/stop');
    require_once $root.'/portal/lib/snmp_collector_move.php';require_once $root.'/portal/lib/snmp_health_assignment.php';
    snmp_move_t('fixture has the real Stop parent ownership and no Stop request',
        snmp_health_pilot_stop_parent_identity()===['uid'=>0,'gid'=>$gid]&&!snmp_health_pilot_stop_marker_present());
    $clock=(new DateTimeImmutable('now',new DateTimeZone('UTC')))->modify('+5 seconds');$seen=snmp_collector_db_time($clock);
    $pdo->exec("INSERT INTO tenants(id)VALUES(1),(2)");$pdo->exec('INSERT INTO clients VALUES(1,1),(2,1),(3,2)');
    $pdo->exec('INSERT INTO sites VALUES(1,1),(2,2),(3,3),(4,1)');
    $agent=$pdo->prepare("INSERT INTO agents(id,tenant_id,client_id,site_id,os_name,agent_version,last_seen_at,capabilities_json)
        VALUES(?,?,?,?, 'Microsoft Windows Server 2022','1.26.24',?,'[\"snmp_collector\"]')");
    foreach([[10,1,1,1,'2000-01-01 00:00:00'],[28,1,1,1,$seen],[29,1,1,1,$seen],[20,1,2,2,$seen],[30,2,3,3,$seen]]as$a)$agent->execute($a);
    $authValue=implode('-',['fixture','move','auth']);$privacyValue=implode('-',['fixture','move','privacy']);
    $secret=json_encode(['auth_secret'=>$authValue,'privacy_secret'=>$privacyValue],JSON_THROW_ON_ERROR);
    $cred=$pdo->prepare("INSERT INTO network_credentials(id,tenant_id,client_id,label,protocol_version,security_level,
        username,auth_protocol,privacy_protocol,secret_enc,is_active)VALUES(?,?,?,'fixture','v3','auth_priv','fixture_ro','sha256','aes128',?,1)");
    foreach([[1,1,1],[2,1,2],[3,2,3]]as$c)$cred->execute([...$c,snmp_secret_encrypt($secret,$master,$c[1],$c[2],'v3')]);
    $profile=$pdo->prepare("INSERT INTO network_scan_profiles(id,tenant_id,client_id,site_id,credential_id,name,cidrs_json,
        protocol_policy,max_hosts,is_enabled,lease_generation)VALUES(?,?,?,?,?,?,?,'v3_only',1,0,7)");
    foreach([[1,1,1,1,1,'old','["192.168.0.200/32"]'],[2,1,1,1,1,'switch-a','["192.168.0.145/32"]'],
        [3,1,1,1,1,'switch-b','["192.168.0.51/32"]'],[4,1,2,2,2,'other-client','["10.0.0.1/32"]'],
        [5,2,3,3,3,'other-tenant','["10.1.0.1/32"]']]as$p)$profile->execute($p);
    $pdo->exec("INSERT INTO network_collectors(id,tenant_id,profile_id,agent_id,collector_role,is_enabled,assigned_at,last_success_at)VALUES
        (1,1,1,10,'primary',0,'2000-01-01','2000-01-02'),(3,1,2,10,'primary',0,'2000-01-01','2000-01-02'),
        (4,1,3,10,'primary',0,'2000-01-01','2000-01-02'),(5,1,4,20,'primary',0,'2000-01-01',NULL),
        (6,2,5,30,'primary',0,'2000-01-01',NULL)");
    $pdo->exec("INSERT INTO network_devices(id,tenant_id,client_id,site_id,discovery_profile_id,durable_key,identity_source,device_status)VALUES
        (1,1,1,1,2,REPEAT('a',64),'provisional_ip','reachable'),(2,1,1,1,3,REPEAT('b',64),'provisional_ip','reachable')");
    $pdo->exec("INSERT INTO network_device_addresses(tenant_id,device_id,ip_address,prefix_length,is_primary)VALUES
        (1,1,'192.168.0.145',32,1),(1,2,'192.168.0.51',32,1)");
    $pdo->exec("INSERT INTO network_scan_runs(tenant_id,profile_id,collector_agent_id,run_status)VALUES
        (1,1,10,'queued'),(1,4,20,'running'),(2,5,30,'queued'),(1,2,10,'completed')");
    $pdo->exec("INSERT INTO network_poll_runs(tenant_id,profile_id,collector_agent_id,lease_generation,run_status,
        targets_attempted,targets_reachable,scheduled_at,started_at,finished_at)
        VALUES(1,2,10,7,'completed',1,1,'2000-01-01','2000-01-01','2000-01-01')");
    foreach(['network_interface_runs','network_lldp_runs']as$table)$pdo->exec("INSERT INTO $table
        (tenant_id,profile_id,device_id,collector_agent_id,lease_generation,run_status,scheduled_at,started_at,finished_at)
        VALUES(1,2,1,10,6,'cancelled','2000-01-01','2000-01-01','2000-01-01')");
    $spec=['tenant_id'=>1,'client_id'=>1,'agent_id'=>10,'targets'=>[
        ['profile_id'=>2,'collector_id'=>3,'device_id'=>1,'ip'=>'192.168.0.145'],
        ['profile_id'=>3,'collector_id'=>4,'device_id'=>2,'ip'=>'192.168.0.51']]];
    $permitted=static fn():bool=>!snmp_health_pilot_stop_marker_present();
    $move=static fn(bool$apply=false,bool$retired=false,array$s=[])=>snmp_health_pilot_move_collectors(
        $pdo,$s?:$spec,28,$retired,$apply,$clock,$settings,$permitted);
    $snapshot=static function()use($pdo):array{
        $out=[];foreach(['agents','network_credentials','network_scan_profiles','network_collectors','network_devices',
            'network_device_addresses','network_scan_runs','network_poll_runs','network_interface_runs','network_lldp_runs',
            'network_credential_tests','audit_log']as$table)$out[$table]=$pdo->query("SELECT * FROM $table ORDER BY id")->fetchAll();return$out;
    };
    $before=$snapshot();$dry=$move();
    if(!$dry['ok'])fwrite(STDERR,'SNMP move dry-run refusals: '.json_encode($dry['failures'],JSON_THROW_ON_ERROR)."\n");
    snmp_move_t('dry run validates exact scope and does not change any row, including unrelated active work',
        $dry['ok']&&$dry['dry_run']&&!$dry['changed']&&$dry['would_move']===[3,4]&&$snapshot()===$before);
    $refusal=static function(string$name,string$reason)use($move,$snapshot):void{
        $before=$snapshot();$result=$move(true);
        snmp_move_t($name,!$result['ok']&&in_array($reason,$result['failures'],true)&&$snapshot()===$before);
    };
    if(!chmod($stateDir,0700))throw new RuntimeException('fixture Stop parent change failed');
    $refusal('unsafe Stop parent refuses even when the marker is absent','stop_requested');
    if(!chmod($stateDir,0755))throw new RuntimeException('fixture Stop parent restore failed');
    $before=$snapshot();$restored=$move();
    snmp_move_t('restoring the Stop parent reopens dry run without changing rows',
        $restored['ok']&&$restored['would_move']===[3,4]&&$snapshot()===$before);
    foreach(['{"status":"active"}','malformed']as$state){
        file_put_contents(MP_SNMP_HEALTH_PILOT_STATE_PATH,$state);
        $refusal('any admission state refuses the move','monitoring_state_present_finish_stop_first');
        unlink(MP_SNMP_HEALTH_PILOT_STATE_PATH);
    }
    file_put_contents(MP_SNMP_HEALTH_PILOT_STOP_MARKER_PATH,'stop');
    $refusal('Stop in progress refuses the move','stop_requested');unlink(MP_SNMP_HEALTH_PILOT_STOP_MARKER_PATH);
    foreach([
        ["UPDATE network_collectors SET is_enabled=1 WHERE id=3","UPDATE network_collectors SET is_enabled=0 WHERE id=3",'profile_2:collector_enabled'],
        ["UPDATE network_scan_profiles SET is_enabled=1 WHERE id=2","UPDATE network_scan_profiles SET is_enabled=0 WHERE id=2",'profile_2:profile_enabled'],
        ["UPDATE agents SET is_archived=1 WHERE id=28","UPDATE agents SET is_archived=0 WHERE id=28",'target_agent_archived'],
        ["UPDATE agents SET isolated=1 WHERE id=28","UPDATE agents SET isolated=0 WHERE id=28",'target_agent_isolated'],
        ["UPDATE agents SET os_name='Linux' WHERE id=28","UPDATE agents SET os_name='Microsoft Windows Server 2022' WHERE id=28",'target_requires_windows_1_26_24_and_snmp_collector'],
        ["UPDATE agents SET agent_version='1.26.23' WHERE id=28","UPDATE agents SET agent_version='1.26.24' WHERE id=28",'target_requires_windows_1_26_24_and_snmp_collector'],
        ["UPDATE agents SET capabilities_json='[]' WHERE id=28","UPDATE agents SET capabilities_json='[\"snmp_collector\"]' WHERE id=28",'target_requires_windows_1_26_24_and_snmp_collector'],
        ["UPDATE agents SET last_seen_at=NULL WHERE id=28","UPDATE agents SET last_seen_at='$seen' WHERE id=28",'target_agent_not_recently_seen'],
        ["UPDATE agents SET last_seen_at='2000-01-01' WHERE id=28","UPDATE agents SET last_seen_at='$seen' WHERE id=28",'target_agent_not_recently_seen'],
        ["UPDATE agents SET last_seen_at='$seen' WHERE id=10","UPDATE agents SET last_seen_at='2000-01-01' WHERE id=10",'source_recently_seen_use_source_retired'],
        ["UPDATE agents SET site_id=4 WHERE id=28","UPDATE agents SET site_id=1 WHERE id=28",'profile_2:site_mismatch'],
        ["UPDATE agents SET site_id=4 WHERE id=10","UPDATE agents SET site_id=1 WHERE id=10",'profile_2:site_mismatch'],
        ["UPDATE agents SET client_id=2 WHERE id=28","UPDATE agents SET client_id=1 WHERE id=28",'target_agent_not_in_tenant_client'],
        ["UPDATE agents SET tenant_id=2 WHERE id=28","UPDATE agents SET tenant_id=1 WHERE id=28",'target_agent_not_in_tenant_client'],
        ["UPDATE agents SET client_id=2 WHERE id=10","UPDATE agents SET client_id=1 WHERE id=10",'source_agent_not_in_tenant_client'],
        ["UPDATE agents SET tenant_id=2 WHERE id=10","UPDATE agents SET tenant_id=1 WHERE id=10",'source_agent_not_in_tenant_client'],
        ["UPDATE tenants SET status='suspended' WHERE id=1","UPDATE tenants SET status='active' WHERE id=1",'tenant_not_active'],
        ["UPDATE network_credentials SET is_active=0 WHERE id=1","UPDATE network_credentials SET is_active=1 WHERE id=1",'profile_2:active_v3_auth_priv_credential_required'],
        ["UPDATE network_collectors SET agent_id=29 WHERE id=3","UPDATE network_collectors SET agent_id=10 WHERE id=3",'profile_2:collector_agent_mismatch'],
    ]as[$change,$undo,$reason]){
        $pdo->exec($change);$refusal($reason,$reason);$pdo->exec($undo);
    }
    $pdo->exec('UPDATE network_scan_profiles SET site_id=4 WHERE id=3');
    $pdo->exec('UPDATE network_devices SET site_id=4 WHERE id=2');
    $refusal('different profile sites refuse the entire move','profile_sites_must_match');
    $pdo->exec('UPDATE agents SET site_id=NULL WHERE id=28');
    $refusal('different profile sites cannot infer a missing replacement site','profile_sites_must_match');
    $pdo->exec('UPDATE network_scan_profiles SET site_id=NULL WHERE id=3');
    $pdo->exec('UPDATE network_devices SET site_id=NULL WHERE id=2');
    $refusal('one null profile site cannot infer a replacement site','profile_sites_must_match');
    $pdo->exec('UPDATE agents SET site_id=1 WHERE id=28');
    $refusal('mixed null and non-null profile sites refuse even an assigned replacement','profile_sites_must_match');
    $pdo->exec('UPDATE network_scan_profiles SET site_id=NULL WHERE id=2');
    $pdo->exec('UPDATE network_devices SET site_id=NULL WHERE id=1');
    $before=$snapshot();$unscoped=$move();
    snmp_move_t('site-less profiles accept equal assigned agent sites without inventing a site',
        $unscoped['ok']&&$unscoped['site_assignment']===null&&$snapshot()===$before);
    $pdo->exec('UPDATE agents SET site_id=4 WHERE id=28');
    $refusal('site-less profiles refuse different assigned agent sites','profile_2:site_mismatch');
    $pdo->exec('UPDATE agents SET site_id=NULL WHERE id=28');
    $refusal('site-less profiles refuse a null replacement site when the source has a site','profile_2:site_mismatch');
    $pdo->exec('UPDATE agents SET site_id=NULL WHERE id=10');
    $before=$snapshot();$unscoped=$move();
    snmp_move_t('site-less profiles accept both agent sites null without assigning or writing',
        $unscoped['ok']&&$unscoped['site_assignment']===null&&$snapshot()===$before);
    $pdo->exec('UPDATE agents SET site_id=1 WHERE id=28');
    $refusal('site-less profiles refuse a null source site when the replacement has a site','profile_2:site_mismatch');
    $pdo->exec('UPDATE agents SET site_id=1 WHERE id=10');
    $pdo->exec('UPDATE network_scan_profiles SET site_id=1 WHERE id IN (2,3)');
    $pdo->exec('UPDATE network_devices SET site_id=1 WHERE id IN (1,2)');
    $pdo->exec('UPDATE sites SET client_id=2 WHERE id=1');
    $pdo->exec('UPDATE agents SET site_id=NULL WHERE id=28');
    $refusal('a unanimous site owned by another client cannot be assigned','profile_2:site_not_in_client');
    $pdo->exec('UPDATE sites SET client_id=1 WHERE id=1');
    $pdo->exec('UPDATE agents SET site_id=1 WHERE id=28');
    $pdo->exec("UPDATE network_scan_profiles SET lease_owner_agent_id=10,lease_token_hash=REPEAT('a',64),
        lease_acquired_at='2000-01-01',lease_renewed_at='2000-01-01',lease_expires_at='2000-01-02' WHERE id=2");
    $refusal('even an expired held lease refuses','profile_2:lease_not_clear');
    $pdo->exec('UPDATE network_scan_profiles SET lease_owner_agent_id=NULL,lease_token_hash=NULL,lease_acquired_at=NULL,
        lease_renewed_at=NULL,lease_expires_at=NULL WHERE id=2');
    foreach(['queued','running']as$status){
        $pdo->exec("INSERT INTO network_credential_tests(tenant_id,client_id,credential_id,profile_id,agent_id,target_cidr,request_status)
            VALUES(1,1,1,2,10,'192.168.0.145/32','$status')");
        $refusal($status.' credential test refuses','network_credential_tests:unfinished_work');$pdo->exec('DELETE FROM network_credential_tests');
        foreach(['network_scan_runs','network_poll_runs']as$table){
            $extra=$table==='network_poll_runs'?',lease_generation,scheduled_at,started_at':'';
            $values=$table==='network_poll_runs'?',8,NOW(),'.($status==='running'?'NOW()':'NULL'):'';
            $pdo->exec("INSERT INTO $table(tenant_id,profile_id,collector_agent_id,run_status$extra)VALUES(1,2,10,'$status'$values)");
            $id=(int)$pdo->lastInsertId();$refusal($status.' '.$table.' refuses',$table.':unfinished_work');$pdo->exec("DELETE FROM $table WHERE id=$id");
        }
    }
    foreach(['network_interface_runs','network_lldp_runs']as$table){
        $pdo->exec("INSERT INTO $table(tenant_id,profile_id,device_id,collector_agent_id,lease_generation,run_status,scheduled_at,started_at)
            VALUES(1,2,1,10,8,'running',NOW(),NOW())");$id=(int)$pdo->lastInsertId();
        $refusal('running '.$table.' refuses',$table.':unfinished_work');$pdo->exec("DELETE FROM $table WHERE id=$id");
    }
    $pdo->exec("INSERT INTO network_collectors(id,tenant_id,profile_id,agent_id,is_enabled)VALUES(7,1,2,28,0)");
    $refusal('replacement duplicate assignment refuses without merging rows','profile_2:replacement_already_has_collector');
    $pdo->exec('DELETE FROM network_collectors WHERE id=7');
    $wrong=$spec;$wrong['targets'][1]['collector_id']=1;$before=$snapshot();$bad=$move(true,false,$wrong);
    snmp_move_t('a bad second target prevents a partial move',!$bad['ok']&&$snapshot()===$before);
    foreach(['tenant_id'=>2,'client_id'=>2]as$key=>$value){
        $wrong=$spec;$wrong[$key]=$value;$bad=$move(true,false,$wrong);
        snmp_move_t('foreign '.$key.' refuses every target',!$bad['ok']&&$snapshot()===$before);
    }
    $checks=0;
    snmp_move_t('loss of operation permission just before commit rolls back rows and audit',snmp_move_throws(
        static function()use($pdo,$spec,$clock,$settings,&$checks):void{
            snmp_health_pilot_move_collectors($pdo,$spec,28,false,true,$clock,$settings,
                static function()use(&$checks):bool{return++$checks<3;});
        })&&$snapshot()===$before);
    $pdo->exec("CREATE TRIGGER reject_move_audit BEFORE INSERT ON audit_log FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture'");
    snmp_move_t('audit failure rolls back both collector changes',snmp_move_throws(static fn()=>$move(true))&&$snapshot()===$before);
    $pdo->exec('DROP TRIGGER reject_move_audit');
    $pdo->exec('UPDATE agents SET site_id=NULL WHERE id=28');$siteBefore=$snapshot();$siteDry=$move();
    snmp_move_t('dry run reports the unanimous client site for an unassigned replacement without writing',
        $siteDry['ok']&&$siteDry['dry_run']&&!$siteDry['changed']&&$siteDry['would_move']===[3,4]
        &&$siteDry['site_assignment']===['agent_id'=>28,'site_id'=>1,'status'=>'would_assign']&&$snapshot()===$siteBefore);
    $checks=0;
    snmp_move_t('lost operation permission rolls back the site, both moves and both audits',snmp_move_throws(
        static function()use($pdo,$spec,$clock,$settings,&$checks):void{
            snmp_health_pilot_move_collectors($pdo,$spec,28,false,true,$clock,$settings,
                static function()use(&$checks):bool{return++$checks<3;});
        })&&$snapshot()===$siteBefore);
    $pdo->exec("CREATE TRIGGER reject_move_audit BEFORE INSERT ON audit_log FOR EACH ROW BEGIN
        IF NEW.action='snmp_collectors_moved' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture'; END IF; END");
    snmp_move_t('move audit failure rolls back the site, site audit and both collector updates',
        snmp_move_throws(static fn()=>$move(true))&&$snapshot()===$siteBefore);
    $pdo->exec('DROP TRIGGER reject_move_audit');
    $pdo->exec("CREATE TRIGGER reject_site_audit BEFORE INSERT ON audit_log FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture'");
    snmp_move_t('site audit failure rolls back the site and refuses the move',
        snmp_move_throws(static fn()=>$move(true))&&$snapshot()===$siteBefore);
    $pdo->exec('DROP TRIGGER reject_site_audit');
    $siteApplied=$move(true);$siteAfter=$snapshot();
    snmp_move_t('apply assigns the missing replacement site and moves both collectors',
        $siteApplied['ok']&&$siteApplied['changed']&&$siteApplied['collectors_moved']===2
        &&$siteApplied['site_assignment']===['agent_id'=>28,'site_id'=>1,'status'=>'assigned']);
    $expectedAgents=$siteBefore['agents'];
    foreach($expectedAgents as&$row)if((int)$row['id']===28)$row['site_id']=1;unset($row);
    snmp_move_t('only the replacement agent site changes',$siteAfter['agents']==$expectedAgents);
    foreach($siteBefore as$table=>$rows){
        if(in_array($table,['agents','network_collectors','audit_log'],true))continue;
        snmp_move_t($table.' unchanged by site assignment and move',$siteAfter[$table]===$rows);
    }
    $siteAudit=$siteAfter['audit_log'];
    snmp_move_t('site assignment and move are audited together with tenant, agent and site',count($siteAudit)===2
        &&(int)$siteAudit[0]['tenant_id']===1&&(int)$siteAudit[0]['agent_id']===28
        &&$siteAudit[0]['action']==='snmp_collector_site_assigned'&&$siteAudit[0]['detail']==='client#1 agent#28 site#1'
        &&$siteAudit[1]['action']==='snmp_collectors_moved');
    $siteAgain=$move(true);$siteAgainDry=$move();
    snmp_move_t('assigned-site apply and dry-run retries do not rewrite site, collectors or audit',
        $siteAgain['ok']&&$siteAgain['status']==='already_moved'&&$siteAgain['site_assignment']===null
        &&$siteAgainDry['status']==='already_moved'&&$snapshot()===$siteAfter);
    $pdo->exec('UPDATE agents SET site_id=NULL WHERE id=28');$siteOnlyBefore=$snapshot();$siteOnlyDry=$move();
    snmp_move_t('already moved collectors still report a needed site assignment without a dry-run write',
        $siteOnlyDry['ok']&&$siteOnlyDry['status']==='ready'&&$siteOnlyDry['would_move']===[]
        &&$siteOnlyDry['site_assignment']===['agent_id'=>28,'site_id'=>1,'status'=>'would_assign']&&$snapshot()===$siteOnlyBefore);
    $siteOnly=$move(true);$siteOnlyAfter=$snapshot();
    snmp_move_t('a site-only repair preserves already moved collectors and writes only the site audit',
        $siteOnly['ok']&&$siteOnly['changed']&&$siteOnly['status']==='site_assigned'&&$siteOnly['collectors_moved']===0
        &&$siteOnlyAfter['network_collectors']===$siteOnlyBefore['network_collectors']
        &&count($siteOnlyAfter['audit_log'])===3&&$siteOnlyAfter['audit_log'][2]['action']==='snmp_collector_site_assigned');
    // Restore only the synthetic move/audit for the remaining source-retirement cases.
    $pdo->exec("UPDATE network_collectors SET agent_id=10,assigned_at='2000-01-01',last_success_at='2000-01-02' WHERE id IN (3,4)");
    $pdo->exec('DELETE FROM audit_log');
    $offline=$move(true);$offlineAfter=$snapshot();$offlineAgain=$move(true);
    snmp_move_t('offline source applies without an override and repeats without changes',
        $offline['ok']&&$offline['collectors_moved']===2&&!$offline['source_retired']
        &&$offlineAgain['ok']&&$offlineAgain['status']==='already_moved'&&$snapshot()===$offlineAfter);
    // Restore just the synthetic assignment/audit to exercise the separate live-source override.
    $pdo->exec("UPDATE network_collectors SET agent_id=10,assigned_at='2000-01-01',last_success_at='2000-01-02' WHERE id IN (3,4)");
    $pdo->exec('DELETE FROM audit_log');
    $pdo->exec("UPDATE agents SET last_seen_at='$seen' WHERE id=10");$before=$snapshot();$applied=$move(true,true);$after=$snapshot();
    snmp_move_t('explicit source-retired permits a live source and applies both moves',
        $applied['ok']&&$applied['changed']&&$applied['collectors_moved']===2&&$applied['source_retired']);
    foreach($before as$table=>$rows){
        if($table==='network_collectors'||$table==='audit_log')continue;
        snmp_move_t($table.' unchanged by move',$after[$table]===$rows);
    }
    foreach($before['network_collectors']as$i=>$row){
        if(in_array((int)$row['id'],[3,4],true)){
            $row['agent_id']=28;$row['assigned_at']=$seen;$row['last_success_at']=null;
        }
        snmp_move_t('collector '.$row['id'].' has only its intended changes',$after['network_collectors'][$i]==$row);
    }
    $audit=$after['audit_log'];
    snmp_move_t('audit contains both agents, both exact targets and the override',count($audit)===1
        &&(int)$audit[0]['tenant_id']===1&&(int)$audit[0]['agent_id']===28&&$audit[0]['action']==='snmp_collectors_moved'
        &&$audit[0]['detail']==='client#1 from_agent#10 to_agent#28 source_retired=1 targets=2:3:1:192.168.0.145;3:4:2:192.168.0.51;');
    $again=$move(true,true);$againDry=$move(false,true);
    snmp_move_t('apply and dry-run retries report already moved without rewriting audit or assignment time',
        $again['ok']&&$again['status']==='already_moved'&&$again['already_moved']===[3,4]&&!$again['changed']
        &&$againDry['status']==='already_moved'&&$snapshot()===$after);
    $receipt=json_encode([$dry,$siteDry,$siteApplied,$applied,$again],JSON_THROW_ON_ERROR);
    snmp_move_t('receipts contain no credential material',!str_contains($receipt,'fixture-move')
        &&!str_contains($receipt,'secret_enc')&&!str_contains($receipt,'credential_master'));
    // Only test setup quiets the unrelated jobs; the move above left them byte-for-byte intact.
    $pdo->exec("UPDATE network_scan_runs SET run_status='completed' WHERE run_status IN ('queued','running')");
    $newSpec=array_replace($spec,['agent_id'=>28]);
    $pre=snmp_health_pilot_db_preflight($pdo,$newSpec,$clock,$settings);
    snmp_move_t('new-agent audit succeeds with an empty local_ip',$pre['ok']);
    snmp_health_pilot_db_start($pdo,$newSpec,$clock,$settings,$pre['contract_targets'],true);
    $state=['kind'=>MP_SNMP_HEALTH_MONITORING_KIND,'status'=>'active','tenant_id'=>1,'client_id'=>1,'agent_id'=>28,
        'duration_hours'=>null,'started_at'=>$clock->modify('-1 minute')->format('Y-m-d\TH:i:s\Z'),
        'expires_at'=>null,'admission_id'=>str_repeat('b',32),'targets'=>$pre['contract_targets']];
    $polling=array_replace($settings,['polling_enabled'=>true]);$claim=snmp_health_claim($pdo,28,$clock,$polling,$state);
    $lease=$claim['lease']??[];$bearer=str_repeat('B',64);
    $material=snmp_health_materialize_assignment($pdo,28,$bearer,$lease,$polling,$state);
    $opened=snmp_polling_envelope_open($material['credential'],$bearer,(int)$lease['profile_id'],(int)$lease['generation']);
    snmp_move_t('new collector receives the unchanged stored credential through the existing lease path',
        $claim['status']==='assigned'&&(int)$lease['generation']>7&&is_string($opened)
        &&json_decode($opened,true)['auth_secret']===$authValue
        &&json_decode($opened,true)['privacy_secret']===$privacyValue
        &&$pdo->query('SELECT secret_enc FROM network_credentials WHERE id=1')->fetchColumn()===$before['network_credentials'][0]['secret_enc']);
    snmp_move_t('old bearer cannot open the replacement envelope and old computer gets no work',
        snmp_polling_envelope_open($material['credential'],str_repeat('A',64),(int)$lease['profile_id'],(int)$lease['generation'])===null
        &&snmp_health_claim($pdo,10,$clock,$polling,$state)['status']==='no_assignment');
    $admin->exec("DROP DATABASE IF EXISTS $quoted");$cleanup($root);
    echo"ALL $passed CHECKS PASSED; FAIL=$failed\n";exit($failed===0?0:1);
}catch(Throwable$e){
    // Identify the throw site without logging exception messages, SQL, config or credential bytes.
    fwrite(STDERR,"SNMP move DB test failed (".get_class($e)." at ".basename($e->getFile()).':'.$e->getLine().")\n");
    try{if(isset($pdo)&&$pdo->inTransaction())$pdo->rollBack();if(isset($admin))$admin->exec("DROP DATABASE IF EXISTS $quoted");}catch(Throwable$ignored){}
    exit(1);
}
