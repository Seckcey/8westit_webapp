<?php
/**
 * Owner-only controller for exact-device SNMPv3 health polling.
 *
 * This is never scheduled as recurring work. Invoke the deployed copy with sudo at
 * /srv/8west/apps/milepost/current/cron/snmp_health_pilot.php. Start creates a persistent hard
 * deadline plus a transient systemd cleanup timer; the request path enforces the deadline even
 * after a reboot. Start-monitoring instead records an explicit ongoing, revocable admission.
 * No credential value, ciphertext, packet, command, SQL or path is caller supplied.
 */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../lib/snmp_health_pilot_stop.php';

const MP_SNMP_HEALTH_PILOT_USAGE='usage: sudo php /srv/8west/apps/milepost/current/cron/snmp_health_pilot.php'
    .' audit|start|audit-monitoring|start-monitoring|stop --tenant-id=N --client-id=N --agent-id=N'
    .' --target=PROFILE_ID:COLLECTOR_ID:DEVICE_ID:PRIVATE_IP [--target=...]'
    .' [start only: --duration-hours=24|48|72 --confirm=START_BOUNDED_SNMPV3_HEALTH_PILOT]'
    .' [start-monitoring only: --confirm=START_ONGOING_SNMPV3_HEALTH_MONITORING]'
    .' | enable-interfaces|disable-interfaces|enable-lldp|disable-lldp|enable-alerts|disable-alerts|enable-rules|disable-rules (same scope arguments)'
    .' --confirm=ENABLE_SNMP_INTERFACES_FOR_ADMITTED_DEVICES|DISABLE_SNMP_INTERFACES_FOR_ADMITTED_DEVICES'
    .'|ENABLE_SNMP_LLDP_FOR_ADMITTED_DEVICES|DISABLE_SNMP_LLDP_FOR_ADMITTED_DEVICES'
    .'|ENABLE_SNMP_ALERTS_FOR_ADMITTED_DEVICES|DISABLE_SNMP_ALERTS_FOR_ADMITTED_DEVICES'
    .'|ENABLE_SNMP_RULES_FOR_ADMITTED_DEVICES|DISABLE_SNMP_RULES_FOR_ADMITTED_DEVICES'
    .' | enable-discovery (retired: refused; use enable-scanning, then Network > Device scan in Milepost)'
    .' | disable-discovery (same scope arguments) [--discovery-profile=ID ...] --confirm=DISABLE_SNMP_DISCOVERY_BESIDE_ADMITTED_HEALTH'
    .' | enable-scanning (same scope arguments) --confirm=ENABLE_SNMP_SCANNING_ALL_CLIENTS | --check'
    .' | disable-scanning (same scope arguments) --confirm=DISABLE_SNMP_SCANNING_ALL_CLIENTS'
    .' | move-collector --tenant-id=N --client-id=N --from-agent-id=N --to-agent-id=N'
    .' --target=PROFILE_ID:COLLECTOR_ID:DEVICE_ID:PRIVATE_IP [--target=...] [--source-retired]'
    .' [--confirm=MOVE_SNMP_COLLECTORS_TO_REPLACEMENT_AGENT (otherwise dry run)]';
const MP_SNMP_DISCOVERY_MODES=['enable-discovery','disable-discovery'];
/* The server-wide scanning switch beside admitted health; what is scanned is each client's consent. */
const MP_SNMP_SCANNING_MODES=['enable-scanning','disable-scanning'];
/* Reviewed steps that switch one extra read-only operation on or off beside ongoing health
   monitoring. start-monitoring stays strict: every extra is off at that transition. */
const MP_SNMP_HEALTH_EXTRA_MODES=[
    'enable-interfaces'=>['switch'=>'interfaces_enabled','enable'=>true,
        'confirm'=>'ENABLE_SNMP_INTERFACES_FOR_ADMITTED_DEVICES','audit'=>'snmp_interfaces_enabled'],
    'disable-interfaces'=>['switch'=>'interfaces_enabled','enable'=>false,
        'confirm'=>'DISABLE_SNMP_INTERFACES_FOR_ADMITTED_DEVICES','audit'=>'snmp_interfaces_disabled'],
    'enable-lldp'=>['switch'=>'lldp_topology_enabled','enable'=>true,
        'confirm'=>'ENABLE_SNMP_LLDP_FOR_ADMITTED_DEVICES','audit'=>'snmp_lldp_enabled'],
    'disable-lldp'=>['switch'=>'lldp_topology_enabled','enable'=>false,
        'confirm'=>'DISABLE_SNMP_LLDP_FOR_ADMITTED_DEVICES','audit'=>'snmp_lldp_disabled'],
    'enable-alerts'=>['switch'=>'alerts_enabled','enable'=>true,
        'confirm'=>'ENABLE_SNMP_ALERTS_FOR_ADMITTED_DEVICES','audit'=>'snmp_alerts_enabled'],
    'disable-alerts'=>['switch'=>'alerts_enabled','enable'=>false,
        'confirm'=>'DISABLE_SNMP_ALERTS_FOR_ADMITTED_DEVICES','audit'=>'snmp_alerts_disabled'],
    'enable-rules'=>['switch'=>'rules_enabled','enable'=>true,
        'confirm'=>'ENABLE_SNMP_RULES_FOR_ADMITTED_DEVICES','audit'=>'snmp_rules_enabled'],
    'disable-rules'=>['switch'=>'rules_enabled','enable'=>false,
        'confirm'=>'DISABLE_SNMP_RULES_FOR_ADMITTED_DEVICES','audit'=>'snmp_rules_disabled'],
];
const MP_SNMP_HEALTH_PILOT_APP_ROOT='/srv/8west/apps/milepost/current';
const MP_SNMP_HEALTH_PILOT_CONFIG='/srv/8west/apps/milepost/current/config/config.php';
const MP_SNMP_HEALTH_PILOT_APPLIER='/srv/8west/apps/milepost/deploy/apply_snmp_health_monitoring_migration.php';
const MP_SNMP_HEALTH_PILOT_STATE_PARENT='/srv/8west/apps/milepost';
const MP_SNMP_HEALTH_PILOT_RECEIPT_DIR='/srv/8west/apps/milepost/deploy-state/snmp-health-pilot-receipts';
const MP_SNMP_HEALTH_PILOT_TIMER='milepost-snmp-health-pilot-autostop.timer';
const MP_SNMP_HEALTH_PILOT_SERVICE='milepost-snmp-health-pilot-autostop.service';
if(!defined('MP_SNMP_HEALTH_PILOT_CONFIG_OWNER'))define('MP_SNMP_HEALTH_PILOT_CONFIG_OWNER','mpdeploy');
if(!defined('MP_SNMP_HEALTH_PILOT_CONFIG_GROUP'))define('MP_SNMP_HEALTH_PILOT_CONFIG_GROUP','eightwest-milepost');
if(!defined('MP_SNMP_HEALTH_PILOT_CONFIG_MODE'))define('MP_SNMP_HEALTH_PILOT_CONFIG_MODE',0640);
if(!defined('MP_SNMP_HEALTH_PILOT_CONFIG_DIR_MODE'))define('MP_SNMP_HEALTH_PILOT_CONFIG_DIR_MODE',0750);

/** @return array{mode:string,spec:array<string,mixed>,automatic:bool}|null */
function snmp_health_pilot_cli_parse(array$argv):?array
{
    $mode=(string)($argv[1]??'');
    $extra=MP_SNMP_HEALTH_EXTRA_MODES[$mode]??null;$scan=in_array($mode,MP_SNMP_DISCOVERY_MODES,true);
    $scanning=in_array($mode,MP_SNMP_SCANNING_MODES,true);
    $move=$mode==='move-collector';
    if(!in_array($mode,['audit','start','audit-monitoring','start-monitoring','stop'],true)&&$extra===null&&!$scan&&!$scanning&&!$move)return null;
    $single=[];$targets=[];$automatic=false;$check=false;$profiles=[];$ranges=[];$sourceRetired=false;
    foreach(array_slice($argv,2)as$arg){
        if($arg==='--source-retired'){
            if(!$move||$sourceRetired)return null;$sourceRetired=true;continue;
        }
        if($arg==='--automatic'){
            if($automatic||$mode!=='stop')return null;$automatic=true;continue;
        }
        if($arg==='--check'){
            if($check||!in_array($mode,['enable-discovery','enable-scanning'],true))return null;$check=true;continue;
        }
        if(!is_string($arg)||preg_match('/^--([a-z-]+)=(.*)$/D',$arg,$m)!==1)return null;
        $key=$m[1];$value=$m[2];
        if($key==='target'){
            if(preg_match('/^(\d+):(\d+):(\d+):([0-9.]+)$/D',$value,$t)!==1)return null;
            $targets[]=['profile_id'=>$t[1],'collector_id'=>$t[2],'device_id'=>$t[3],'ip'=>$t[4]];continue;
        }
        if($scan&&$key==='discovery-profile'){
            if(preg_match('/^[1-9]\d{0,9}$/D',$value)!==1||isset($profiles[$value]))return null;$profiles[$value]=(int)$value;continue;
        }
        if($scan&&$key==='range'){
            if($mode!=='enable-discovery'||preg_match('/^\d{1,3}(\.\d{1,3}){3}\/\d{1,2}$/D',$value)!==1||count($ranges)>=16)return null;
            $ranges[]=$value;continue;
        }
        $allowed=$move?['tenant-id','client-id','from-agent-id','to-agent-id','confirm']
            :['tenant-id','client-id','agent-id','duration-hours','confirm'];if($mode==='enable-discovery')$allowed[]='approver-user-id';
        if(!in_array($key,$allowed,true)||isset($single[$key]))return null;
        $single[$key]=$value;
    }
    if($move){
        foreach(['tenant-id','client-id','from-agent-id','to-agent-id']as$key)
            if(filter_var($single[$key]??null,FILTER_VALIDATE_INT)===false||(int)$single[$key]<=0)return null;
        if((int)$single['from-agent-id']===(int)$single['to-agent-id']||$targets===[]
            ||(isset($single['confirm'])&&$single['confirm']!=='MOVE_SNMP_COLLECTORS_TO_REPLACEMENT_AGENT'))return null;
        return['mode'=>$mode,'spec'=>['tenant_id'=>$single['tenant-id'],'client_id'=>$single['client-id'],
            'agent_id'=>$single['from-agent-id'],'targets'=>$targets],'automatic'=>false,
            'move'=>['to_agent_id'=>(int)$single['to-agent-id'],'source_retired'=>$sourceRetired,'apply'=>isset($single['confirm'])]];
    }
    foreach(['tenant-id','client-id','agent-id']as$key)if(!isset($single[$key]))return null;
    if($mode==='start'){
        if(($single['confirm']??'')!=='START_BOUNDED_SNMPV3_HEALTH_PILOT'||!isset($single['duration-hours'])||$automatic)return null;
    }elseif($mode==='start-monitoring'){
        if(($single['confirm']??'')!=='START_ONGOING_SNMPV3_HEALTH_MONITORING'||isset($single['duration-hours']))return null;
    }elseif($extra!==null){
        if(($single['confirm']??'')!==$extra['confirm']||isset($single['duration-hours'])||$targets===[])return null;
    }elseif($mode==='enable-discovery'){
        /* --check is the dry run: it takes no confirmation. A real run takes exactly the typed one. */
        if(isset($single['duration-hours'])||$targets===[]||count($profiles)!==1||$ranges===[]
            ||preg_match('/^[1-9]\d{0,9}$/D',(string)($single['approver-user-id']??''))!==1)return null;
        if($check?isset($single['confirm']):($single['confirm']??'')!=='ENABLE_SNMP_DISCOVERY_BESIDE_ADMITTED_HEALTH')return null;
    }elseif($mode==='disable-discovery'){
        if(($single['confirm']??'')!=='DISABLE_SNMP_DISCOVERY_BESIDE_ADMITTED_HEALTH'||isset($single['duration-hours'])||$targets===[])return null;
    }elseif($mode==='enable-scanning'){
        if(isset($single['duration-hours'])||$targets===[])return null;
        if($check?isset($single['confirm']):($single['confirm']??'')!=='ENABLE_SNMP_SCANNING_ALL_CLIENTS')return null;
    }elseif($mode==='disable-scanning'){
        if(($single['confirm']??'')!=='DISABLE_SNMP_SCANNING_ALL_CLIENTS'||isset($single['duration-hours'])||$targets===[])return null;
    }elseif(isset($single['duration-hours'])||isset($single['confirm']))return null;
    $spec=['tenant_id'=>$single['tenant-id'],'client_id'=>$single['client-id'],'agent_id'=>$single['agent-id'],
        'duration_hours'=>$single['duration-hours']??null,'targets'=>$targets];
    $out=['mode'=>$mode,'spec'=>$spec,'automatic'=>$automatic];
    if($scan)$out['discovery']=['profile_ids'=>array_values($profiles),'ranges'=>$ranges,'check'=>$check,
        'approver_user_id'=>isset($single['approver-user-id'])?(int)$single['approver-user-id']:null];
    if($scanning)$out['scanning']=['check'=>$check];
    return$out;
}

/** @return array{exit:int,stdout:string,stderr:string} */
function snmp_health_pilot_process(array$command):array
{
    if($command===[]||count($command)>96)throw new RuntimeException('fixed process refused');
    $pipes=[];$process=proc_open($command,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,null,['bypass_shell'=>true]);
    if(!is_resource($process))throw new RuntimeException('fixed process unavailable');
    fclose($pipes[0]);$stdout=stream_get_contents($pipes[1],262145);$stderr=stream_get_contents($pipes[2],262145);
    fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($process);
    return['exit'=>$exit,'stdout'=>is_string($stdout)&&strlen($stdout)<=262144?$stdout:'',
        'stderr'=>is_string($stderr)&&strlen($stderr)<=262144?$stderr:''];
}

function snmp_health_pilot_emit(array$receipt,int$exit):void
{
    echo json_encode($receipt,JSON_UNESCAPED_SLASHES),PHP_EOL;exit($exit);
}

/** @return array{uid:int,gid:int} reviewed production config identity */
function snmp_health_pilot_config_identity():array
{
    if(!function_exists('posix_getpwnam')||!function_exists('posix_getgrnam'))
        throw new RuntimeException('config identity unavailable');
    $user=posix_getpwnam((string)MP_SNMP_HEALTH_PILOT_CONFIG_OWNER);
    $group=posix_getgrnam((string)MP_SNMP_HEALTH_PILOT_CONFIG_GROUP);
    if(!is_array($user)||!isset($user['uid'])||!is_array($group)||!isset($group['gid']))
        throw new RuntimeException('config identity unavailable');
    return['uid'=>(int)$user['uid'],'gid'=>(int)$group['gid']];
}

function snmp_health_pilot_stat_same($left,$right,array$keys):bool
{
    if(!is_array($left)||!is_array($right))return false;
    foreach($keys as$key)if(!array_key_exists($key,$left)||!array_key_exists($key,$right)
        ||(int)$left[$key]!==(int)$right[$key])return false;
    return true;
}

function snmp_health_pilot_owned_regular_exact($stat,int$uid,int$gid,int$mode,int$size):bool
{
    return is_array($stat)&&(($stat['mode']??0)&0170000)===0100000
        &&(int)($stat['uid']??-1)===$uid&&(int)($stat['gid']??-1)===$gid
        &&((int)($stat['mode']??0)&0777)===$mode&&(int)($stat['nlink']??0)===1
        &&(int)($stat['size']??-1)===$size;
}

function snmp_health_pilot_config_directory_exact($stat,array$identity):bool
{
    return is_array($stat)&&(($stat['mode']??0)&0170000)===0040000
        &&(int)($stat['uid']??-1)===$identity['uid']&&(int)($stat['gid']??-1)===$identity['gid']
        &&((int)($stat['mode']??0)&0777)===(int)MP_SNMP_HEALTH_PILOT_CONFIG_DIR_MODE;
}

function snmp_health_pilot_config_file_exact($stat,array$identity):bool
{
    $size=(int)($stat['size']??-1);
    return $size>=2&&$size<=2*1024*1024&&snmp_health_pilot_owned_regular_exact(
        $stat,$identity['uid'],$identity['gid'],(int)MP_SNMP_HEALTH_PILOT_CONFIG_MODE,$size
    );
}

function snmp_health_pilot_state_parent():int
{
    if(!function_exists('posix_getgrnam')||!function_exists('posix_geteuid')||posix_geteuid()!==0)
        throw new RuntimeException('root execution required');
    $group=posix_getgrnam('eightwest-milepost');if(!is_array($group)||!isset($group['gid']))throw new RuntimeException('runtime group unavailable');
    $gid=(int)$group['gid'];
    clearstatcache(true,MP_SNMP_HEALTH_PILOT_STATE_PARENT);$st=@lstat(MP_SNMP_HEALTH_PILOT_STATE_PARENT);
    if(is_link(MP_SNMP_HEALTH_PILOT_STATE_PARENT)||!is_array($st)||(($st['mode']??0)&0170000)!==0040000
        ||(int)$st['uid']!==0||(int)$st['gid']!==$gid||(($st['mode']??0)&0777)!==0755)
        throw new RuntimeException('state parent refused');
    return$gid;
}

function snmp_health_pilot_receipt_dir():void
{
    if(!is_dir(MP_SNMP_HEALTH_PILOT_RECEIPT_DIR)){
        if(!@mkdir(MP_SNMP_HEALTH_PILOT_RECEIPT_DIR,0700,false))throw new RuntimeException('receipt directory unavailable');
        @chown(MP_SNMP_HEALTH_PILOT_RECEIPT_DIR,0);@chgrp(MP_SNMP_HEALTH_PILOT_RECEIPT_DIR,0);@chmod(MP_SNMP_HEALTH_PILOT_RECEIPT_DIR,0700);
    }
    $receipts=@lstat(MP_SNMP_HEALTH_PILOT_RECEIPT_DIR);
    if(is_link(MP_SNMP_HEALTH_PILOT_RECEIPT_DIR)||!is_array($receipts)||(($receipts['mode']??0)&0170000)!==0040000
        ||(int)$receipts['uid']!==0||(int)$receipts['gid']!==0||(($receipts['mode']??0)&0777)!==0700)
        throw new RuntimeException('receipt directory refused');
}

function snmp_health_pilot_fixed_json_write(string$path,array$value,int$mode,int$uid,int$gid,
    bool$durableNamespace=true):void
{
    if($path!==MP_SNMP_HEALTH_PILOT_STATE_PATH&&dirname($path)!==MP_SNMP_HEALTH_PILOT_RECEIPT_DIR)
        throw new RuntimeException('fixed state path refused');
    if(is_link($path))throw new RuntimeException('state symlink refused');
    $json=json_encode($value,JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
    if(strlen($json)>8192)throw new RuntimeException('state payload refused');
    $tmp=dirname($path).'/.'.basename($path).'.'.getmypid().'.'.bin2hex(random_bytes(6));
    $handle=@fopen($tmp,'x+b');if($handle===false)throw new RuntimeException('state staging unavailable');$published=false;
    try{
        if(!@chown($tmp,$uid)||!@chgrp($tmp,$gid)||!@chmod($tmp,0600))throw new RuntimeException('state staging metadata failed');
        if(fwrite($handle,$json)!==strlen($json)||!fflush($handle))throw new RuntimeException('state staging failed');
        if(!function_exists('fsync')||!fsync($handle))throw new RuntimeException('state staging sync failed');
        $opened=fstat($handle);
        if(!snmp_health_pilot_owned_regular_exact($opened,$uid,$gid,0600,strlen($json)))
            throw new RuntimeException('state staging verification failed');
        $stageDev=(int)$opened['dev'];$stageIno=(int)$opened['ino'];
        fclose($handle);$handle=null;
        if(!@chmod($tmp,$mode))throw new RuntimeException('state publish metadata failed');
        clearstatcache(true,$tmp);$staged=@lstat($tmp);
        if(!snmp_health_pilot_owned_regular_exact($staged,$uid,$gid,$mode,strlen($json))
            ||(int)$staged['dev']!==$stageDev||(int)$staged['ino']!==$stageIno
            ||!hash_equals(hash('sha256',$json),(string)@hash_file('sha256',$tmp)))
            throw new RuntimeException('state publish staging refused');
        if(is_link($path)||!@rename($tmp,$path))throw new RuntimeException('state publish failed');$published=true;
        if(!$durableNamespace)return;
        snmp_health_pilot_directory_sync(dirname($path));
    }finally{
        if(is_resource($handle))fclose($handle);
        if(!$published)@unlink($tmp);
    }
    clearstatcache(true,$path);$st=@lstat($path);
    if(is_link($path)||!snmp_health_pilot_owned_regular_exact($st,$uid,$gid,$mode,strlen($json)))
        throw new RuntimeException('state verification failed');
}

function snmp_health_pilot_state_remove():void
{
    $path=MP_SNMP_HEALTH_PILOT_STATE_PATH;
    if(!file_exists($path)&&!is_link($path)){
        snmp_health_pilot_directory_sync(dirname($path));
        clearstatcache(true,$path);if(!file_exists($path)&&!is_link($path))return;
    }
    if(is_link($path)||!function_exists('posix_getgrnam'))throw new RuntimeException('state removal refused');
    $group=posix_getgrnam('eightwest-milepost');$st=@lstat($path);
    if(!is_array($group)||!isset($group['gid'])||!is_array($st)||(($st['mode']??0)&0170000)!==0100000
        ||(int)$st['uid']!==0||(int)$st['gid']!==(int)$group['gid']||(($st['mode']??0)&0777)!==0640)
        throw new RuntimeException('state removal refused');
    if(!@unlink($path))throw new RuntimeException('state removal failed');
    snmp_health_pilot_directory_sync(dirname($path));
    clearstatcache(true,$path);if(file_exists($path)||is_link($path))throw new RuntimeException('state removal verification failed');
}

/** Revoke runtime admission independently of config while retaining exact scope for a Stop retry. */
function snmp_health_monitoring_retire(array $state,int $gid,string $operationToken,string $stopRequestToken):void
{
    if($state['kind']!==MP_SNMP_HEALTH_MONITORING_KIND||!snmp_health_pilot_operation_lock_owned($operationToken)
        ||!snmp_health_pilot_stop_marker_valid($stopRequestToken)
        ||snmp_health_pilot_window_load(null,true,$operationToken,true)!==$state)
        throw new RuntimeException('monitoring Stop ownership refused');
    $state['status']='stopping';
    snmp_health_pilot_fixed_json_write(MP_SNMP_HEALTH_PILOT_STATE_PATH,$state,0640,0,$gid);
    if(snmp_health_pilot_window_load(null,true,$operationToken,true)!==$state)
        throw new RuntimeException('monitoring retirement verification refused');
}

function snmp_health_pilot_receipt(array$receipt):void
{
    $name=gmdate('Ymd\THis\Z').'-'.getmypid().'-'.bin2hex(random_bytes(4)).'.json';
    /* Visibility is the receipt commit point. There is deliberately no fallible operation after
       the final rename, so an ok receipt can never be followed by controller compensation. */
    snmp_health_pilot_fixed_json_write(MP_SNMP_HEALTH_PILOT_RECEIPT_DIR.'/'.$name,$receipt,0600,0,0,false);
}

/** @return array<string,int|string> exact mpdeploy:eightwest-milepost 0640 config snapshot under its 0750 directory */
function snmp_health_pilot_config_snapshot():array
{
    $path=MP_SNMP_HEALTH_PILOT_CONFIG;$parent=dirname($path);$identity=snmp_health_pilot_config_identity();
    if(is_link($parent)||is_link($path))throw new RuntimeException('config symlink refused');
    clearstatcache(true,$parent);clearstatcache(true,$path);$dirBefore=@lstat($parent);$before=@lstat($path);
    if(!snmp_health_pilot_config_directory_exact($dirBefore,$identity)
        ||!snmp_health_pilot_config_file_exact($before,$identity))throw new RuntimeException('config metadata refused');
    $handle=@fopen($path,'rb');if($handle===false)throw new RuntimeException('config unavailable');
    try{
        $opened=fstat($handle);
        if(!snmp_health_pilot_config_file_exact($opened,$identity)
            ||!snmp_health_pilot_stat_same($before,$opened,['dev','ino','uid','gid','mode','nlink','size','mtime','ctime']))
            throw new RuntimeException('config identity changed');
        $source=stream_get_contents($handle,2*1024*1024+1);
        $acl=snmp_health_pilot_config_acl($path);$openedAfter=fstat($handle);
        if(!is_string($source)||strlen($source)!==(int)$opened['size']
            ||!snmp_health_pilot_stat_same($opened,$openedAfter,['dev','ino','uid','gid','mode','nlink','size','mtime','ctime']))
            throw new RuntimeException('config changed while reading');
        clearstatcache(true,$parent);clearstatcache(true,$path);$dirAfter=@lstat($parent);$named=@lstat($path);
        if(is_link($parent)||is_link($path)||!snmp_health_pilot_config_directory_exact($dirAfter,$identity)
            ||!snmp_health_pilot_stat_same($dirBefore,$dirAfter,['dev','ino','uid','gid','mode'])
            ||!snmp_health_pilot_stat_same($openedAfter,$named,['dev','ino','uid','gid','mode','nlink','size','mtime','ctime']))
            throw new RuntimeException('config path changed while reading');
    }finally{fclose($handle);}
    return['dir_dev'=>(int)$dirAfter['dev'],'dir_ino'=>(int)$dirAfter['ino'],'dir_uid'=>(int)$dirAfter['uid'],
        'dir_gid'=>(int)$dirAfter['gid'],'dir_mode'=>((int)$dirAfter['mode'])&0777,
        'dev'=>(int)$named['dev'],'ino'=>(int)$named['ino'],'uid'=>(int)$named['uid'],'gid'=>(int)$named['gid'],
        'mode'=>((int)$named['mode'])&0777,'nlink'=>(int)$named['nlink'],'size'=>(int)$named['size'],
        'mtime'=>(int)$named['mtime'],'ctime'=>(int)$named['ctime'],'sha256'=>hash('sha256',$source),'source'=>$source,'acl'=>$acl];
}

/** Canonical numeric ACL, without a path or secret config content. */
function snmp_health_pilot_config_acl(string$path):string
{
    $result=snmp_health_pilot_process(['/usr/bin/getfacl','--omit-header','--no-effective','--numeric','--absolute-names','--',$path]);
    if($result['exit']!==0||trim($result['stdout'])==='')throw new RuntimeException('config ACL unavailable');
    return trim($result['stdout']);
}

function snmp_health_pilot_config_snapshot_matches(array$expected,array$current):bool
{
    foreach(['dir_dev','dir_ino','dir_uid','dir_gid','dir_mode','dev','ino','uid','gid','mode','nlink','size','mtime','ctime']as$key)
        if(($expected[$key]??null)!==($current[$key]??null))return false;
    return($expected['acl']??null)===($current['acl']??null)
        &&is_string($expected['sha256']??null)&&is_string($current['sha256']??null)
        &&hash_equals($expected['sha256'],$current['sha256']);
}

/** Evaluate only after parsing selected the overlay. Emit a digest, never config values/secrets. */
function snmp_health_pilot_config_extra_digest(string$path,string$switch):array
{
    if(!isset(MP_SNMP_HEALTH_OPT_INS[$switch]))throw new RuntimeException('config switch refused');
    $script=<<<'PHP'
try {
    ob_start(); $config=require $argv[1]; $output=ob_get_clean();
    if($output!==''||!is_array($config)||!is_array($config['network_snmp']??null))exit(1);
    $value=$config['network_snmp'][$argv[2]]??false;
    if(!is_bool($value))exit(1);
    unset($config['network_snmp'][$argv[2]]);
    echo json_encode(['value'=>$value,'rest'=>hash('sha256',serialize($config))],JSON_THROW_ON_ERROR);
} catch(Throwable $e) { while(ob_get_level()>0)ob_end_clean(); exit(1); }
PHP;
    $result=snmp_health_pilot_process(['/usr/bin/php','-d','display_errors=0','-d','log_errors=0','-r',$script,$path,$switch]);
    $digest=json_decode($result['stdout'],true);
    if($result['exit']!==0||!is_array($digest)||!is_bool($digest['value']??null)
        ||!is_string($digest['rest']??null)||preg_match('/^[a-f0-9]{64}$/D',$digest['rest'])!==1)
        throw new RuntimeException('evaluated config unavailable');
    return$digest;
}

/** Prove the effective switch off in the same protected file before dropping its opt-in. */
function snmp_health_pilot_config_extra_off(string$switch):bool
{
    $before=snmp_health_pilot_config_snapshot();
    $digest=snmp_health_pilot_config_extra_digest(MP_SNMP_HEALTH_PILOT_CONFIG,$switch);
    return$digest['value']===false
        &&snmp_health_pilot_config_snapshot_matches($before,snmp_health_pilot_config_snapshot());
}

/** Private, durable original bytes retained before publishing an extra-switch change. */
function snmp_health_pilot_config_backup(array$snapshot):string
{
    snmp_health_pilot_receipt_dir();
    $stamp=(new DateTimeImmutable('now',new DateTimeZone('UTC')))->format('Ymd\THis.u\Z');
    $path=MP_SNMP_HEALTH_PILOT_RECEIPT_DIR.'/config-extra-'.$stamp.'-'.bin2hex(random_bytes(8)).'.bak';
    $handle=@fopen($path,'x+b');if($handle===false)throw new RuntimeException('config backup unavailable');
    $complete=false;
    try{
        if(!@chown($path,0)||!@chgrp($path,0)||!@chmod($path,0600)
            ||fwrite($handle,$snapshot['source'])!==strlen($snapshot['source'])||!fflush($handle)
            ||!function_exists('fsync')||!fsync($handle))throw new RuntimeException('config backup failed');
        if(!snmp_health_pilot_owned_regular_exact(fstat($handle),0,0,0600,strlen($snapshot['source']))
            ||!hash_equals($snapshot['sha256'],(string)hash_file('sha256',$path)))
            throw new RuntimeException('config backup verification refused');
        snmp_health_pilot_directory_sync(dirname($path));$complete=true;
    }finally{fclose($handle);if(!$complete)@unlink($path);}
    return$path;
}

/** After a verified publish, retain its backup and the four newest other regular config backups. */
function snmp_health_pilot_config_backup_prune(string$latest):void
{
    snmp_health_pilot_receipt_dir();$backups=[];
    $paths=glob(MP_SNMP_HEALTH_PILOT_RECEIPT_DIR.'/config-extra-*.bak',GLOB_NOSORT);
    if($paths===false)throw new RuntimeException('config backup inventory unavailable');
    foreach($paths as$path){
        if($path===$latest)continue;
        clearstatcache(true,$path);$stat=@lstat($path);
        if(!is_array($stat)||($stat['mode']&0170000)!==0100000)continue;
        $stamp=false;
        if(preg_match('/^config-extra-(\d{8}T\d{6}\.\d{6}Z)-/',basename($path),$match)===1){
            $stamp=DateTimeImmutable::createFromFormat('!Ymd\THis.u\Z',$match[1],new DateTimeZone('UTC'));
            if($stamp!==false&&$stamp->format('Ymd\THis.u\Z')!==$match[1])$stamp=false;
        }
        $backups[]=['path'=>$path,'seconds'=>$stamp===false?(int)$stat['mtime']:$stamp->getTimestamp(),
            'micros'=>$stamp===false?0:(int)$stamp->format('u')];
    }
    usort($backups,static fn(array$a,array$b):int=>($b['seconds']<=>$a['seconds'])
        ?:($b['micros']<=>$a['micros'])?:strcmp($b['path'],$a['path']));
    foreach(array_slice($backups,4)as$backup)
        if(!@unlink($backup['path']))throw new RuntimeException('config backup pruning failed');
    if(count($backups)>4)snmp_health_pilot_directory_sync(MP_SNMP_HEALTH_PILOT_RECEIPT_DIR);
}

/** Atomically changes only the literal polling boolean after a content+inode CAS. */
function snmp_health_pilot_config_write(bool$expected,bool$desired,string$operationToken,bool$killOnly=false,
    ?array$expectedSnapshot=null):void
{
    if($operationToken===''||!snmp_health_pilot_operation_lock_owned($operationToken))
        throw new RuntimeException('config operation lock refused');
    $path=MP_SNMP_HEALTH_PILOT_CONFIG;$snapshot=snmp_health_pilot_config_snapshot();$source=$snapshot['source'];
    if($expectedSnapshot!==null&&!snmp_health_pilot_config_snapshot_matches($expectedSnapshot,$snapshot))
        throw new RuntimeException('config changed after activation preflight');
    $updated=$killOnly&&$expected===true&&$desired===false
        ?snmp_health_pilot_config_kill_polling($source):snmp_health_pilot_config_transition($source,$expected,$desired);
    if($updated===null)throw new RuntimeException('config gate refused');
    if($updated===$source)return;
    snmp_health_pilot_config_publish($snapshot,$updated,$operationToken);
}

/** Atomically changes only the discovery_enabled literal after the same content+inode CAS. */
function snmp_health_pilot_config_write_discovery(bool$expected,bool$desired,string$operationToken,?array$expectedSnapshot=null):void
{
    if($operationToken===''||!snmp_health_pilot_operation_lock_owned($operationToken))
        throw new RuntimeException('config operation lock refused');
    $snapshot=snmp_health_pilot_config_snapshot();$source=$snapshot['source'];
    if($expectedSnapshot!==null&&!snmp_health_pilot_config_snapshot_matches($expectedSnapshot,$snapshot))
        throw new RuntimeException('config changed after preflight');
    $updated=snmp_health_pilot_config_discovery_transition($source,$expected,$desired);
    if($updated===null)throw new RuntimeException('config gate refused');
    if($updated===$source)return;
    snmp_health_pilot_config_publish($snapshot,$updated,$operationToken);
}

/** Atomically changes only one extra-operation switch literal after the same content+inode CAS. */
function snmp_health_pilot_config_write_extra(string$switch,bool$expected,bool$desired,string$operationToken,
    ?array$expectedSnapshot=null):void
{
    if($operationToken===''||!snmp_health_pilot_operation_lock_owned($operationToken))
        throw new RuntimeException('config operation lock refused');
    $snapshot=snmp_health_pilot_config_snapshot();$source=$snapshot['source'];
    if($expectedSnapshot!==null&&!snmp_health_pilot_config_snapshot_matches($expectedSnapshot,$snapshot))
        throw new RuntimeException('config changed after preflight');
    $updated=snmp_health_pilot_config_extra_transition($source,$switch,$expected,$desired);
    if($updated===null)throw new RuntimeException('config gate refused');
    if($updated===$source)return;
    $before=snmp_health_pilot_config_extra_digest(MP_SNMP_HEALTH_PILOT_CONFIG,$switch);
    if($before['value']!==$expected)throw new RuntimeException('evaluated config switch changed');
    $backup=snmp_health_pilot_config_backup($snapshot);$published=false;
    try{
        snmp_health_pilot_config_publish($snapshot,$updated,$operationToken,
            ['switch'=>$switch,'value'=>$desired,'rest'=>$before['rest']],$published);
    }finally{
        if(!$published){
            if(!@unlink($backup))throw new RuntimeException('config backup cleanup failed');
            snmp_health_pilot_directory_sync(MP_SNMP_HEALTH_PILOT_RECEIPT_DIR);
        }
    }
    snmp_health_pilot_config_backup_prune($backup);
}

/** Lint, stage with the snapshot's exact identity, re-check the CAS under the lock, rename and verify. */
function snmp_health_pilot_config_publish(array$snapshot,string$updated,string$operationToken,?array$evaluation=null,
    ?bool&$published=null):void
{
    $published=false;
    $path=MP_SNMP_HEALTH_PILOT_CONFIG;
    $tmp=dirname($path).'/.config.php.snmp-health-pilot.'.getmypid().'.'.bin2hex(random_bytes(6));
    $handle=@fopen($tmp,'x+b');if($handle===false)throw new RuntimeException('config staging unavailable');
    try{
        if(!@chown($tmp,$snapshot['uid'])||!@chgrp($tmp,$snapshot['gid'])||!@chmod($tmp,0600))
            throw new RuntimeException('config metadata refused');
        if(fwrite($handle,$updated)!==strlen($updated)||!fflush($handle))throw new RuntimeException('config staging failed');
        if(!function_exists('fsync')||!fsync($handle))throw new RuntimeException('config staging sync failed');
        $opened=fstat($handle);
        if(!snmp_health_pilot_owned_regular_exact($opened,$snapshot['uid'],$snapshot['gid'],0600,strlen($updated)))
            throw new RuntimeException('config staging verification refused');
        $stageDev=(int)$opened['dev'];$stageIno=(int)$opened['ino'];fclose($handle);$handle=null;
        $lint=snmp_health_pilot_process(['/usr/bin/php','-l',$tmp]);if($lint['exit']!==0)throw new RuntimeException('config lint refused');
        if($evaluation!==null){
            $stagedEvaluation=snmp_health_pilot_config_extra_digest($tmp,$evaluation['switch']);
            if($stagedEvaluation!==['value'=>$evaluation['value'],'rest'=>$evaluation['rest']])
                throw new RuntimeException('evaluated config change refused');
        }
        if(!@chown($tmp,$snapshot['uid'])||!@chgrp($tmp,$snapshot['gid'])||!@chmod($tmp,$snapshot['mode']))
            throw new RuntimeException('config publish metadata refused');
        $acl=snmp_health_pilot_process(['/usr/bin/setfacl','--no-mask','--set='.str_replace("\n",',',$snapshot['acl']),'--',$tmp]);
        if($acl['exit']!==0||snmp_health_pilot_config_acl($tmp)!==$snapshot['acl'])
            throw new RuntimeException('config publish ACL refused');
        clearstatcache(true,$tmp);$staged=@lstat($tmp);
        if(!snmp_health_pilot_owned_regular_exact($staged,$snapshot['uid'],$snapshot['gid'],$snapshot['mode'],strlen($updated))
            ||(int)$staged['dev']!==$stageDev||(int)$staged['ino']!==$stageIno
            ||!hash_equals(hash('sha256',$updated),(string)@hash_file('sha256',$tmp)))
            throw new RuntimeException('config publish staging refused');
        if(!snmp_health_pilot_operation_lock_owned($operationToken))
            throw new RuntimeException('config operation lock refused');
        $current=snmp_health_pilot_config_snapshot();
        if(!snmp_health_pilot_config_snapshot_matches($snapshot,$current))throw new RuntimeException('config changed concurrently');
        if(!@rename($tmp,$path))throw new RuntimeException('config publish refused');$published=true;
        snmp_health_pilot_directory_sync(dirname($path));
    }finally{
        if(is_resource($handle))fclose($handle);
        if(!$published)@unlink($tmp);
    }
    $after=snmp_health_pilot_config_snapshot();
    if($after['dir_dev']!==$snapshot['dir_dev']||$after['dir_ino']!==$snapshot['dir_ino']
        ||$after['dir_uid']!==$snapshot['dir_uid']||$after['dir_gid']!==$snapshot['dir_gid']
        ||$after['dir_mode']!==$snapshot['dir_mode']||$after['uid']!==$snapshot['uid']
        ||$after['gid']!==$snapshot['gid']||$after['mode']!==$snapshot['mode']
        ||$after['source']!==$updated||$after['acl']!==$snapshot['acl'])throw new RuntimeException('config verification refused');
    if($evaluation!==null&&snmp_health_pilot_config_extra_digest($path,$evaluation['switch'])
        !==['value'=>$evaluation['value'],'rest'=>$evaluation['rest']])throw new RuntimeException('evaluated config verification refused');
}

function snmp_health_pilot_schema_check():bool
{
    $result=snmp_health_pilot_process(['/usr/bin/php',MP_SNMP_HEALTH_PILOT_APPLIER,'introspect','--portal-root',MP_SNMP_HEALTH_PILOT_APP_ROOT]);
    return snmp_health_pilot_schema_introspection_ok($result);
}

/** systemd's structured ExecStart must contain exactly the canonical fixed argv and no extra arg. */
function snmp_health_pilot_execstart_exact(string$show,array$args):bool
{
    if($args===[]||preg_match('/(?:^|\s)argv\[\]=([^;\r\n]*)\s*;/m',$show,$match)!==1)return false;
    return hash_equals(implode(' ',$args),trim($match[1]));
}

function snmp_health_pilot_timer_arm(array$spec):string
{
    $command=snmp_health_pilot_autostop_command($spec);$arm=snmp_health_pilot_process($command);if($arm['exit']!==0)throw new RuntimeException('auto-stop arm refused');
    $show=snmp_health_pilot_process(['/usr/bin/systemctl','show',MP_SNMP_HEALTH_PILOT_TIMER,'--property=LoadState','--property=ActiveState','--property=Triggers','--no-pager']);
    if($show['exit']!==0||preg_match('/^LoadState=loaded$/m',$show['stdout'])!==1
        ||preg_match('/^ActiveState=active$/m',$show['stdout'])!==1
        ||preg_match('/^Triggers=milepost-snmp-health-pilot-autostop\.service$/m',$show['stdout'])!==1)
        throw new RuntimeException('auto-stop verification refused');
    $service=snmp_health_pilot_process(['/usr/bin/systemctl','show',MP_SNMP_HEALTH_PILOT_SERVICE,
        '--property=LoadState','--property=Transient','--property=Type','--property=ExecStart','--no-pager']);
    $phpIndex=array_search('/usr/bin/php',$command,true);$serviceArgs=$phpIndex===false?[]:array_slice($command,$phpIndex);
    if($service['exit']!==0||preg_match('/^LoadState=loaded$/m',$service['stdout'])!==1
        ||preg_match('/^Transient=yes$/m',$service['stdout'])!==1||preg_match('/^Type=oneshot$/m',$service['stdout'])!==1
        ||!snmp_health_pilot_execstart_exact($service['stdout'],$serviceArgs))
        throw new RuntimeException('auto-stop service verification refused');
    return hash('sha256',implode("\0",$serviceArgs));
}

/** @return array{load:string,active:string} */
function snmp_health_pilot_unit_state(callable$runner,string$unit):array
{
    if(!in_array($unit,[MP_SNMP_HEALTH_PILOT_TIMER,MP_SNMP_HEALTH_PILOT_SERVICE],true))throw new RuntimeException('unit inspection refused');
    $result=$runner(['/usr/bin/systemctl','show',$unit,'--property=LoadState','--property=ActiveState','--no-pager']);
    if(!is_array($result)||($result['exit']??1)!==0||!is_string($result['stdout']??null)
        ||preg_match('/^LoadState=([^\r\n]+)$/m',$result['stdout'],$load)!==1
        ||preg_match('/^ActiveState=([^\r\n]+)$/m',$result['stdout'],$active)!==1)
        throw new RuntimeException('unit inspection failed');
    return['load'=>$load[1],'active'=>$active[1]];
}

function snmp_health_pilot_unit_inactive(array$state):bool
{
    return($state['load']??'')==='not-found'||($state['active']??'')==='inactive';
}

/** An old finite timer or service must never inherit authority over an ongoing admission. */
function snmp_health_monitoring_autostop_absent(?callable $runner=null):bool
{
    $run=$runner??static fn(array $command):array=>snmp_health_pilot_process($command);
    foreach([MP_SNMP_HEALTH_PILOT_TIMER,MP_SNMP_HEALTH_PILOT_SERVICE]as$unit){
        $state=snmp_health_pilot_unit_state($run,$unit);
        if($state!==['load'=>'not-found','active'=>'inactive'])return false;
    }
    return true;
}

function snmp_health_pilot_timer_disarm(bool$automatic=false,?callable$runner=null):void
{
    $run=$runner??static fn(array$command):array=>snmp_health_pilot_process($command);
    $timer=snmp_health_pilot_unit_state($run,MP_SNMP_HEALTH_PILOT_TIMER);
    if(!snmp_health_pilot_unit_inactive($timer)){
        $stopped=$run(['/usr/bin/systemctl','stop',MP_SNMP_HEALTH_PILOT_TIMER]);
        if(!is_array($stopped)||($stopped['exit']??1)!==0)throw new RuntimeException('auto-stop timer stop failed');
    }
    $timer=snmp_health_pilot_unit_state($run,MP_SNMP_HEALTH_PILOT_TIMER);
    if(!snmp_health_pilot_unit_inactive($timer))throw new RuntimeException('auto-stop timer remains active');
    if(!$automatic){
        $service=snmp_health_pilot_unit_state($run,MP_SNMP_HEALTH_PILOT_SERVICE);
        if(!snmp_health_pilot_unit_inactive($service)){
            $stopped=$run(['/usr/bin/systemctl','stop',MP_SNMP_HEALTH_PILOT_SERVICE]);
            if(!is_array($stopped)||($stopped['exit']??1)!==0)throw new RuntimeException('auto-stop service stop failed');
        }
        $service=snmp_health_pilot_unit_state($run,MP_SNMP_HEALTH_PILOT_SERVICE);
        if(!snmp_health_pilot_unit_inactive($service))throw new RuntimeException('auto-stop service remains active');
        $loaded=[];if($timer['load']!=='not-found')$loaded[]=MP_SNMP_HEALTH_PILOT_TIMER;
        if($service['load']!=='not-found')$loaded[]=MP_SNMP_HEALTH_PILOT_SERVICE;
        if($loaded!==[]){
            $reset=$run(array_merge(['/usr/bin/systemctl','reset-failed'],$loaded));
            if(!is_array($reset)||($reset['exit']??1)!==0)throw new RuntimeException('auto-stop reset failed');
        }
    }
}

/**
 * Execute the two independent runtime kill paths in their mandatory order. A failure in the fixed
 * config path must never prevent removal of the persistent hard window (and vice versa).
 * @return array{polling_off:bool,active_window_removed:bool,failures:list<string>}
 */
function snmp_health_pilot_stop_kill_paths(callable$configKill,callable$windowRemove):array
{
    $result=['polling_off'=>false,'active_window_removed'=>false,'failures'=>[]];
    try{$result['polling_off']=$configKill()===true;}catch(Throwable$ignored){}
    if(!$result['polling_off'])$result['failures'][]='polling_gate';
    try{$result['active_window_removed']=$windowRemove()===true;}catch(Throwable$ignored){}
    if(!$result['active_window_removed'])$result['failures'][]='active_window';
    return$result;
}

function snmp_health_pilot_stop_config_kill(bool&$otherGatesKnown,bool&$otherGatesOff,string$operationToken):bool
{
    if($operationToken===''||!snmp_health_pilot_operation_lock_owned($operationToken))
        throw new RuntimeException('stop config operation lock refused');
    $writeFailed=false;$source=@file_get_contents(MP_SNMP_HEALTH_PILOT_CONFIG);
    $literals=is_string($source)?snmp_health_pilot_config_literals($source):null;
    if($literals===null)throw new RuntimeException('stop config refused');
    $otherGatesKnown=true;$otherGatesOff=$literals['discovery_enabled']['value']===false
        &&$literals['allow_v2c']['value']===false;
    if($literals['polling_enabled']['value']===true){
        try{snmp_health_pilot_config_write(true,false,$operationToken,true);}catch(Throwable$ignored){$writeFailed=true;}
    }
    /* Scanning beside health ends with its admission: Stop closes the discovery literal too. */
    if($literals['discovery_enabled']['value']===true){
        try{snmp_health_pilot_config_write_discovery(true,false,$operationToken);}catch(Throwable$ignored){$writeFailed=true;}
    }
    try{$afterSnapshot=snmp_health_pilot_config_snapshot();}
    catch(Throwable$ignored){
        if($writeFailed)throw new RuntimeException('stop config publish refused');
        throw new RuntimeException('stop config verification refused');
    }
    $after=snmp_health_pilot_config_literals($afterSnapshot['source']);
    if($after!==null){
        $otherGatesKnown=true;$otherGatesOff=$after['discovery_enabled']['value']===false
            &&$after['allow_v2c']['value']===false;
        if(!$writeFailed&&$after['polling_enabled']['value']===false){
            /* A retry must make any earlier observed rename durable before it may clear STOP. */
            snmp_health_pilot_directory_sync(dirname(MP_SNMP_HEALTH_PILOT_CONFIG));
            $confirmed=snmp_health_pilot_config_snapshot();
            if(!snmp_health_pilot_config_snapshot_matches($afterSnapshot,$confirmed)
                ||!snmp_health_pilot_operation_lock_owned($operationToken))
                throw new RuntimeException('stop config verification refused');
            return true;
        }
    }
    if($writeFailed)throw new RuntimeException('stop config publish refused');
    return false;
}

/** Publish a successful start only after the shared lock has been verifiably released. */
function snmp_health_pilot_start_finalize(string&$operationToken,array$receipt,?callable$release=null,
    ?callable$writeReceipt=null):void
{
    if($operationToken==='')throw new RuntimeException('operation lock ownership refused');
    $release??=static fn(string$token)=>snmp_health_pilot_operation_lock_release($token);
    $writeReceipt??=static fn(array$value)=>snmp_health_pilot_receipt($value);
    $release($operationToken);
    $operationToken='';
    /* The receipt writer has no fallible operation after its final rename. */
    $writeReceipt($receipt);
}

function snmp_health_pilot_start_gate(bool$operationLockOwned,bool$stopMarkerPresent):bool
{
    return$operationLockOwned&&!$stopMarkerPresent;
}

function snmp_health_pilot_start_permitted(string$operationToken):bool
{
    return snmp_health_pilot_start_gate(snmp_health_pilot_operation_lock_owned($operationToken),
        snmp_health_pilot_stop_marker_present());
}

/** Shared extra-operation controller, exercised with real DB/config/admission I/O by CI.
 * The deployed wrapper supplies only fixed-path, operation-lock-checked callbacks.
 */
function snmp_health_extra_apply(PDO$pdo,array$spec,array$extraMode,array$raw,array$io,?array&$receipt=null):array
{
    $switch=$extraMode['switch'];$receipt=array_replace($receipt??[],['switch'=>$switch,'ok'=>false]);
    $lockedConfigSnapshot=$io['snapshot']();$configSource=$lockedConfigSnapshot['source'];$literals=snmp_health_pilot_config_literals($configSource);
    $admission=$io['load']();
    $auditDetail=static fn(array$ids):string=>'tenant#'.$spec['tenant_id'].' client#'.$spec['client_id']
        .' agent#'.$spec['agent_id'].' devices='.implode(',',$ids)
        .($admission!==null&&isset($admission['admission_id'])?' admission='.$admission['admission_id']:'');
    if($extraMode['enable']){
        $scopeIds=snmp_health_extra_scope_device_ids($admission,$spec);
        $alreadyOn=$admission!==null&&snmp_health_admission_opt_in($admission,$switch)!==[];
        $newSource=snmp_health_pilot_config_extra_transition($configSource,$switch,false,true);
        $editable=$newSource!==null&&($raw[$switch]??false)===false;
        foreach(['discovery_enabled','polling_enabled','allow_v2c']as$gate)
            if($literals===null||($raw[$gate]??null)!==$literals[$gate]['value'])$editable=false;
        $healthyNow=$admission!==null&&snmp_health_pilot_runtime_preflight($raw,true,true,$admission)['ok'];
        $schemaReady=snmp_health_extra_schema_ready($pdo,$switch);
        $interfacesReady=$switch!=='rules_enabled'||($scopeIds!==null&&($raw['interfaces_enabled']??null)===true
            &&array_diff($scopeIds,snmp_health_admission_opt_in($admission,'interfaces_enabled'))===[]);
        $newAdmission=$scopeIds===null?null:snmp_health_admission_with_opt_in($admission,$switch,$scopeIds);
        $newLiterals=$newSource===null?null:snmp_health_pilot_config_literals($newSource);
        $newRaw=$raw;if($newLiterals!==null)foreach(['discovery_enabled','polling_enabled','allow_v2c',$switch]as$gate)
            $newRaw[$gate]=$newLiterals[$gate]['value'];
        $after=$newAdmission===null||$newLiterals===null?null
            :snmp_health_pilot_runtime_preflight($newRaw,true,true,$newAdmission);
        // Activation still requires valid notification opt-ins; runtime warnings only protect health.
        if($after!==null)$after['ok']=$after['ok']&&$after['alerts_ok']&&$after['rules_ok'];
        $receipt['checks']=['admission_scope'=>$scopeIds!==null,'not_already_on'=>!$alreadyOn,
            'config_editable'=>$editable&&$newSource!==null,'health_admitted_now'=>$healthyNow,
            'schema_ready'=>$schemaReady,'interfaces_ready'=>$interfacesReady,'runtime_after'=>$after];
        if($scopeIds===null||$alreadyOn||!$editable||$newSource===null||!$healthyNow||!$schemaReady
            ||!$interfacesReady||$newAdmission===null||$after===null||!$after['ok']){
            $receipt['reason']='extra_enable_preflight';throw new RuntimeException('extra enable preflight refused');
        }
        if(!$io['permitted']()){$receipt['reason']='stop_requested';throw new RuntimeException('stop requested');}
        $admissionChanged=false;$extraConfigChanged=false;
        try{
            $publish=function()use($io,$switch,$admission,$scopeIds,$spec,$extraMode,$auditDetail,
                $lockedConfigSnapshot,$newSource,$pdo,&$newAdmission,&$admissionChanged,&$extraConfigChanged):void{
                if(isset(MP_SNMP_HEALTH_OPT_IN_STARTS[$switch])){
                    $newAdmission=snmp_health_admission_with_opt_in($admission,$switch,$scopeIds);
                    if($newAdmission===null)throw new RuntimeException('notification admission refused');
                }
                /* Opt-in first: with the switch still off it changes nothing that runs. */
                $admissionChanged=true;$io['state']($newAdmission);
                if($io['load']()!==$newAdmission)
                    throw new RuntimeException('extra admission verification refused');
                if(!$io['permitted']())throw new RuntimeException('stop requested');
                $extraConfigChanged=true;
                $io['config']($switch,false,true,$lockedConfigSnapshot);
                $fresh=$io['snapshot']();
                if($fresh['source']!==$newSource||$io['load']()!==$newAdmission)
                    throw new RuntimeException('extra activation verification refused');
                mp_audit_write($pdo,$spec['tenant_id'],null,null,$extraMode['audit'],$auditDetail($scopeIds),'');
            };
            if(isset(MP_SNMP_HEALTH_OPT_IN_STARTS[$switch]))snmp_network_notification_quiesce($pdo,$spec,$switch,$publish);
            else $publish();
        }catch(Throwable$e){
            /* Never remove the opt-in until the effective switch is proven off. A failed inverse
               keeps its admission (and health) intact, with an explicit recovery receipt. */
            $off=false;$restored=!$admissionChanged;
            if($extraConfigChanged){
                try{$io['config']($switch,true,false,null);}catch(Throwable$ignored){}
            }
            try{$off=$io['off']($switch);}catch(Throwable$ignored){}
            if($admissionChanged&&$off){
                try{$io['state']($admission);$restored=$io['load']()===$admission;}catch(Throwable$ignored){}
            }
            $receipt['checks']['compensation_config_off']=$off;
            $receipt['checks']['compensation_admission_restored']=$restored;
            $receipt['reason']=$off&&$restored?'extra_enable_failed_compensated':'extra_enable_recovery_required';
            throw$e;
        }
        $receipt['ok']=true;$receipt['device_ids']=$scopeIds;$receipt['admission_id']=$newAdmission['admission_id'];
    }else{
        /* Off is always allowed and is gate-first: the switch closes for every device before
           any run is cancelled or the opt-in is removed. */
        $scopeOk=$admission===null||snmp_health_extra_scope_device_ids($admission,$spec,true)!==null;
        $rulesOff=$switch!=='interfaces_enabled'||($admission['rules_device_ids']??[])===[];
        $present=$literals!==null&&isset($literals[$switch]);
        $editable=$literals!==null&&($present||($raw[$switch]??false)===false);
        $receipt['checks']=['admission_scope'=>$scopeOk,'rules_disabled'=>$rulesOff,'config_editable'=>$editable];
        if(!$scopeOk){$receipt['reason']='admission_scope';throw new RuntimeException('extra disable scope refused');}
        if(!$rulesOff){$receipt['reason']='rules_disabled';throw new RuntimeException('disable rules before interfaces');}
        if(!$editable){$receipt['reason']='config_editable';throw new RuntimeException('extra config not editable');}
        $wasOn=$present&&$literals[$switch]['value']===true;
        if($present)$io['config']($switch,$wasOn,false,$lockedConfigSnapshot);
        $configOff=$io['off']($switch);$receipt['checks']['config_off']=$configOff;
        if(!$configOff){$receipt['reason']='config_off';throw new RuntimeException('extra config off verification refused');}
        $removed=[];
        $remove=function()use($admission,$switch,$io,&$removed):void{
            if($admission!==null&&($removed=snmp_health_admission_opt_in($admission,$switch))!==[]){
                $newAdmission=snmp_health_admission_with_opt_in($admission,$switch,[]);
                if($newAdmission===null)throw new RuntimeException('extra admission refused');
                $io['state']($newAdmission);
                if($io['load']()!==$newAdmission)
                    throw new RuntimeException('extra admission verification refused');
            }
        };
        if(isset(MP_SNMP_HEALTH_OPT_IN_STARTS[$switch]))$database=snmp_network_notification_quiesce($pdo,$spec,$switch,$remove);
        else{$database=snmp_health_extra_db_disable($pdo,$spec,$switch);$remove();}
        mp_audit_write($pdo,$spec['tenant_id'],null,null,$extraMode['audit'],$auditDetail($removed),'');
        $receipt['checks']+=['config_was_on'=>$wasOn,'opt_in_removed'=>$removed!==[]];
        $receipt['ok']=true;$receipt['stopped']=$database;$receipt['device_ids']=$removed;
    }
    return$receipt;
}

if(defined('MP_SNMP_HEALTH_PILOT_CLI_PURE_TESTS'))return;
$parsed=snmp_health_pilot_cli_parse(is_array($_SERVER['argv']??null)?$_SERVER['argv']:[]);
if($parsed===null){fwrite(STDERR,MP_SNMP_HEALTH_PILOT_USAGE.PHP_EOL);exit(2);}
$receipt=['kind'=>'milepost-snmp-health-pilot-v1','mode'=>$parsed['mode'],'ok'=>false];
$ongoing=in_array($parsed['mode'],['audit-monitoring','start-monitoring'],true);
$audit=in_array($parsed['mode'],['audit','audit-monitoring'],true)
    ||($parsed['mode']==='move-collector'&&!$parsed['move']['apply']);
$start=in_array($parsed['mode'],['start','start-monitoring'],true);
$lock=false;$operationToken='';$stateCreationStarted=false;$timerAttempted=false;$dbAttempted=false;$configAttempted=false;
$earlyStopRequestToken='';
if($parsed['mode']==='stop'){
    /* STOP must become visible before loading any application config or opening the database. */
    try{$earlyStopRequestToken=snmp_health_pilot_stop_marker_create();}catch(Throwable$ignored){}
}
try{
    define('MP_BOOTSTRAP_THROW_ON_MISSING_CONFIG',true);
    if(!is_file(MP_SNMP_HEALTH_PILOT_CONFIG)||!is_readable(MP_SNMP_HEALTH_PILOT_CONFIG))throw new RuntimeException('bootstrap unavailable');
    $bootstrapConfigSnapshot=snmp_health_pilot_config_snapshot();
    require_once __DIR__.'/../lib/snmp_health_pilot.php';
    require_once __DIR__.'/../lib/snmp_client_secrets.php';
    require_once __DIR__.'/../lib/snmp_discovery_controller.php';
    $bootstrapConfigConfirmed=snmp_health_pilot_config_snapshot();
    if(!snmp_health_pilot_config_snapshot_matches($bootstrapConfigSnapshot,$bootstrapConfigConfirmed))
        throw new RuntimeException('bootstrap config changed');
    $spec=snmp_health_pilot_spec_sanitize($parsed['spec'],$parsed['mode']==='start');if($spec===null)throw new InvalidArgumentException('invalid invocation');
    $receipt['scope']=['tenant_id'=>$spec['tenant_id'],'client_id'=>$spec['client_id'],'agent_id'=>$spec['agent_id'],'targets'=>$spec['targets']];
    if($parsed['mode']==='move-collector'){
        unset($receipt['scope']['agent_id']);
        $receipt['scope']['from_agent_id']=$spec['agent_id'];$receipt['scope']['to_agent_id']=$parsed['move']['to_agent_id'];
        $receipt['dry_run']=!$parsed['move']['apply'];$receipt['changed']=false;
    }
    if($spec['duration_hours']!==null)$receipt['scope']['duration_hours']=$spec['duration_hours'];
    /* Emergency stop is gate-first and independently fail-closed across config, state, DB and timer. */
    if($parsed['mode']==='stop'){
        $existing=null;$otherGatesKnown=false;$otherGatesOff=false;$failures=[];$stopRequestToken=$earlyStopRequestToken;
        $immediatePollingOff=false;$kills=['polling_off'=>false,'active_window_removed'=>false,'failures'=>[]];
        if($stopRequestToken===''){
            try{$stopRequestToken=snmp_health_pilot_stop_marker_create();}
            catch(Throwable$ignored){$failures[]='stop_marker';}
        }
        try{$operationToken=snmp_health_pilot_operation_lock_acquire(30000);}
        catch(Throwable$ignored){$failures[]='operation_lock';}
        if($operationToken!==''){
            try{$immediatePollingOff=snmp_health_pilot_stop_config_kill($otherGatesKnown,$otherGatesOff,$operationToken);}
            catch(Throwable$ignored){}
        }
        $receiptReady=false;
        try{snmp_health_pilot_receipt_dir();$receiptReady=true;}catch(Throwable$ignored){$failures[]='receipt_storage';}
        $stopped=null;$databaseStopped=false;$credentialTestsCancelled=0;$credentialTestTenantsVisited=0;
        $timerDisarmed=false;$schemaOk=false;$scopeOk=true;$stateScopeMatched=false;$retiredAdmission=false;
        $markerOwned=$operationToken!==''&&$stopRequestToken!==''&&snmp_health_pilot_stop_marker_valid($stopRequestToken);
        if($operationToken!==''&&!$markerOwned)$failures[]='stop_marker_ownership';
        if($markerOwned){
            $kills=snmp_health_pilot_stop_kill_paths(
                static function()use(&$otherGatesKnown,&$otherGatesOff,$operationToken):bool{
                    return snmp_health_pilot_stop_config_kill($otherGatesKnown,$otherGatesOff,$operationToken);
                },
                static function()use(&$existing,&$retiredAdmission,$operationToken,$stopRequestToken):bool{
                    if(!snmp_health_pilot_operation_lock_owned($operationToken)
                        ||!snmp_health_pilot_stop_marker_valid($stopRequestToken))throw new RuntimeException('operation ownership lost');
                    $gid=snmp_health_pilot_state_parent();$existing=snmp_health_pilot_window_load(null,true,$operationToken,true);
                    if(($existing['kind']??null)===MP_SNMP_HEALTH_MONITORING_KIND){
                        snmp_health_monitoring_retire($existing,$gid,$operationToken,$stopRequestToken);
                        $retiredAdmission=true;return true;
                    }
                    $removeFailed=false;
                    try{
                        snmp_health_pilot_state_remove();
                    }catch(Throwable$ignored){$removeFailed=true;}
                    clearstatcache(true,MP_SNMP_HEALTH_PILOT_STATE_PATH);
                    if($removeFailed)throw new RuntimeException('state removal failed');
                    if(!file_exists(MP_SNMP_HEALTH_PILOT_STATE_PATH)&&!is_link(MP_SNMP_HEALTH_PILOT_STATE_PATH))return true;
                    return false;
                }
            );
            $failures=array_merge($failures,$kills['failures']);
            $stopSpec=$spec;$stopSpec['duration_hours']=null;
            if($existing!==null){
                $identityTargets=snmp_health_pilot_contract_targets_identity($existing['targets']);
                $expectedSpec=snmp_health_pilot_spec_sanitize(['tenant_id'=>$existing['tenant_id'],'client_id'=>$existing['client_id'],
                    'agent_id'=>$existing['agent_id'],'targets'=>$identityTargets],false);
                $stateScopeMatched=$expectedSpec===$stopSpec;
                if(!$stateScopeMatched){$scopeOk=false;$failures[]='scope';}
            }
            try{$schemaOk=snmp_health_pilot_schema_check();}catch(Throwable$ignored){}
            if(!$schemaOk)$failures[]='schema';
            if($scopeOk&&$schemaOk&&snmp_health_pilot_stop_marker_valid($stopRequestToken)){
                try{
                    $pdo=db();
                    if(!snmp_health_pilot_lock($pdo)){$failures[]='database_lock';}
                    else{
                        $lock=true;
                        try{
                            /* The whole database part of Stop, in the library so tests run this exact path:
                               health work, opted-in scan rows, every tenant's credential tests, then
                               every client's scans. $stopped keeps what was done even on a failure. */
                            snmp_health_pilot_stop_database($pdo,$spec,$existing,$stateScopeMatched,$stopRequestToken,$operationToken,$stopped);
                            $databaseStopped=true;
                        }
                        catch(Throwable$ignored){$failures[]='database_cleanup';}
                    }
                }catch(Throwable$ignored){$failures[]='database_cleanup';}
                if($lock&&isset($pdo)){snmp_health_pilot_unlock($pdo);$lock=false;}
            }elseif($scopeOk&&$schemaOk)$failures[]='stop_marker_ownership';
            if($scopeOk&&$databaseStopped&&snmp_health_pilot_stop_marker_valid($stopRequestToken)){
                try{snmp_health_pilot_timer_disarm($parsed['automatic']);$timerDisarmed=true;}
                catch(Throwable$ignored){$failures[]='auto_stop_cleanup';}
            }elseif($scopeOk&&$databaseStopped)$failures[]='stop_marker_ownership';
        }
        if($otherGatesKnown&&!$otherGatesOff)$failures[]='other_gate_drift';
        if($retiredAdmission&&$failures===[]){
            try{
                if(!snmp_health_pilot_operation_lock_owned($operationToken)
                    ||!snmp_health_pilot_stop_marker_valid($stopRequestToken))throw new RuntimeException('operation ownership lost');
                snmp_health_pilot_state_remove();
            }catch(Throwable$ignored){$failures[]='retired_admission_cleanup';}
        }
        $failures=array_values(array_unique($failures));
        $markerCleared=false;
        if($failures===[]&&snmp_health_pilot_operation_lock_owned($operationToken)
            &&snmp_health_pilot_stop_marker_valid($stopRequestToken)){
            try{snmp_health_pilot_stop_marker_remove($stopRequestToken);$markerCleared=true;}
            catch(Throwable$ignored){
                $failures[]='stop_marker_clear';
                /* Unlink may have succeeded before a directory-fsync failure. Restore fail-closed. */
                try{$stopRequestToken=snmp_health_pilot_stop_marker_create();}catch(Throwable$ignoredAgain){}
            }
        }elseif($failures===[])$failures[]='stop_marker_ownership';
        $operationReleased=false;
        if($operationToken!==''){
            try{snmp_health_pilot_operation_lock_release($operationToken);$operationToken='';$operationReleased=true;}
            catch(Throwable$ignored){
                $failures[]='operation_lock_release';
                if($markerCleared){try{$stopRequestToken=snmp_health_pilot_stop_marker_create();$markerCleared=false;}catch(Throwable$ignoredAgain){}}
            }
        }
        $failures=array_values(array_unique($failures));
        $receipt['automatic']=$parsed['automatic'];
        if(is_array($stopped))$receipt['stopped']=$stopped;
        $receipt['checks']=['stop_requested'=>snmp_health_pilot_stop_marker_present(),'immediate_polling_off'=>$immediatePollingOff,
            'operation_lock_released'=>$operationReleased,'polling_off'=>$kills['polling_off'],
            'active_window_removed'=>$kills['active_window_removed'],'stop_marker_cleared'=>$markerCleared,
            'discovery_and_v2c_off'=>$otherGatesKnown&&$otherGatesOff,'schema_exact'=>$schemaOk,
            'database_stopped'=>$databaseStopped,'auto_stop_disarmed'=>$timerDisarmed];
        $receipt['ok']=$failures===[]&&$markerCleared&&$operationReleased;
        if($failures!==[]){$receipt['error']='stop_incomplete';$receipt['failures']=$failures;}
        if($receiptReady){
            try{snmp_health_pilot_receipt($receipt);}
            catch(Throwable$ignored){
                $receipt['ok']=false;$receipt['error']='stop_incomplete';
                $receipt['failures']=array_values(array_unique(array_merge($failures,['receipt_write'])));
            }
        }
        snmp_health_pilot_emit($receipt,$receipt['ok']?0:1);
    }
    $operationToken=snmp_health_pilot_operation_lock_acquire(0);
    if(!snmp_health_pilot_start_permitted($operationToken))throw new RuntimeException('stop requested');
    $lockedConfigSnapshot=snmp_health_pilot_config_snapshot();
    if(!snmp_health_pilot_config_snapshot_matches($bootstrapConfigConfirmed,$lockedConfigSnapshot))
        throw new RuntimeException('config changed before operation lock');
    $gid=snmp_health_pilot_state_parent();if(!$audit)snmp_health_pilot_receipt_dir();
    if(!snmp_health_pilot_schema_check())throw new RuntimeException('schema refused');
    $pdo=db();if(!snmp_health_pilot_lock($pdo))throw new RuntimeException('pilot lock held');$lock=true;
    $config=is_array($CONFIG??null)?$CONFIG:[];$raw=is_array($config['network_snmp']??null)?$config['network_snmp']:[];
    if($parsed['mode']==='move-collector'){
        require_once __DIR__.'/../lib/snmp_collector_move.php';
        $move=$parsed['move'];
        $receipt=array_merge($receipt,snmp_health_pilot_move_collectors($pdo,$spec,$move['to_agent_id'],
            $move['source_retired'],$move['apply'],null,$raw,
            static fn():bool=>snmp_health_pilot_start_permitted($operationToken)));
        snmp_health_pilot_unlock($pdo);$lock=false;
        if($audit||!$receipt['ok']){
            snmp_health_pilot_operation_lock_release($operationToken);$operationToken='';
        }else snmp_health_pilot_start_finalize($operationToken,$receipt);
        snmp_health_pilot_emit($receipt,$receipt['ok']?0:1);
    }
    $configSource=$lockedConfigSnapshot['source'];$configOn=snmp_health_pilot_config_transition($configSource,false,true);
    $configTransitionReady=is_string($configOn)&&snmp_health_pilot_config_transition($configOn,true,false)===$configSource;
    $extraMode=MP_SNMP_HEALTH_EXTRA_MODES[$parsed['mode']]??null;
    if($extraMode!==null){
        /* One extra read-only operation is switched on or off beside ongoing health monitoring.
           Health is never paused: the admission keeps its health core and only gains or loses a
           per-device opt-in, and the config change touches only the one extra switch literal. */
        $io=['snapshot'=>static fn():array=>snmp_health_pilot_config_snapshot(),
            'off'=>static fn(string$switch):bool=>snmp_health_pilot_config_extra_off($switch),
            'load'=>static fn():?array=>snmp_health_pilot_window_load(null,false,$operationToken),
            'state'=>static fn(array$state)=>snmp_health_pilot_fixed_json_write(MP_SNMP_HEALTH_PILOT_STATE_PATH,$state,0640,0,$gid),
            'config'=>static fn(string$switch,bool$expected,bool$desired,?array$snapshot)=>
                snmp_health_pilot_config_write_extra($switch,$expected,$desired,$operationToken,$snapshot),
            'permitted'=>static fn():bool=>snmp_health_pilot_start_permitted($operationToken)];
        snmp_health_extra_apply($pdo,$spec,$extraMode,$raw,$io,$receipt);
        snmp_health_pilot_unlock($pdo);$lock=false;
        snmp_health_pilot_start_finalize($operationToken,$receipt);
        snmp_health_pilot_emit($receipt,0);
    }
    if(in_array($parsed['mode'],MP_SNMP_DISCOVERY_MODES,true)){
        /* Network scanning beside ongoing health. Health is never paused: the admission keeps its
           health core and only gains or loses the discovery opt-in. */
        $admission=snmp_health_pilot_window_load(null,false,$operationToken);
        $io=['permitted'=>static fn():bool=>snmp_health_pilot_start_permitted($operationToken),
            'write_admission'=>static function(array$state)use($gid,$operationToken):void{
                snmp_health_pilot_fixed_json_write(MP_SNMP_HEALTH_PILOT_STATE_PATH,$state,0640,0,$gid);
                if(snmp_health_pilot_window_load(null,false,$operationToken)!==$state)throw new RuntimeException('discovery admission verification refused');
            },
            'write_config'=>static function(bool$from,bool$to,bool$cas)use($operationToken,$lockedConfigSnapshot):void{
                /* The step's own write compares against the snapshot taken under the lock, like the
                   port-listing and link-mapping steps; undoing a failed step does not. */
                snmp_health_pilot_config_write_discovery($from,$to,$operationToken,$cas?$lockedConfigSnapshot:null);
            },
            'read_config'=>static fn():string=>snmp_health_pilot_config_snapshot()['source'],
            'read_admission'=>static fn():?array=>snmp_health_pilot_window_load(null,false,$operationToken)];
        $scan=$parsed['discovery'];
        if($parsed['mode']==='enable-discovery'){
            /* Retired: with scans consent-scoped per client, turning the literal on here would start
               every consented client's scans under a confirm word that names only one. */
            $receipt['ok']=false;$receipt['changed']=false;$receipt['error']='enable_discovery_retired';
            $receipt['use_instead']='enable-scanning (the server switch), then each client in Milepost: Network > Device scan';
            snmp_health_pilot_unlock($pdo);$lock=false;
            snmp_health_pilot_operation_lock_release($operationToken);$operationToken='';
            snmp_health_pilot_emit($receipt,1);
        }
        try{
            $result=$parsed['mode']==='enable-discovery'
                ?snmp_discovery_enable($pdo,$spec,$admission,$raw,$lockedConfigSnapshot['source'],$scan['profile_ids'][0],
                    (int)$scan['approver_user_id'],$scan['ranges'],$io,$scan['check'])
                :snmp_discovery_disable($pdo,$spec,$admission,$lockedConfigSnapshot['source'],$scan['profile_ids'],$io);
        }catch(SnmpDiscoveryStepFailed$e){$receipt['compensation']=$e->compensation;throw$e;}
        $receipt=array_merge($receipt,$result);
        if(!$receipt['ok']&&!$scan['check'])throw new RuntimeException('discovery enable refused');
        snmp_health_pilot_unlock($pdo);$lock=false;
        if($scan['check']){snmp_health_pilot_operation_lock_release($operationToken);$operationToken='';snmp_health_pilot_emit($receipt,$receipt['ok']?0:1);}
        snmp_health_pilot_start_finalize($operationToken,$receipt);
        snmp_health_pilot_emit($receipt,0);
    }
    if(in_array($parsed['mode'],MP_SNMP_SCANNING_MODES,true)){
        /* The server-wide scanning switch. Only the `discovery_enabled` literal changes (and, when
           turning off, every consent-governed scan is quieted). The admission is never written. */
        $admission=snmp_health_pilot_window_load(null,false,$operationToken);
        $io=['permitted'=>static fn():bool=>snmp_health_pilot_start_permitted($operationToken),
            'write_config'=>static function(bool$from,bool$to,bool$cas)use($operationToken,$lockedConfigSnapshot):void{
                snmp_health_pilot_config_write_discovery($from,$to,$operationToken,$cas?$lockedConfigSnapshot:null);
            },
            'read_config'=>static fn():string=>snmp_health_pilot_config_snapshot()['source'],
            'read_admission'=>static fn():?array=>snmp_health_pilot_window_load(null,false,$operationToken)];
        $scanning=$parsed['scanning'];
        try{
            $result=$parsed['mode']==='enable-scanning'
                ?snmp_scanning_enable($pdo,$spec,$admission,$raw,$lockedConfigSnapshot['source'],$io,$scanning['check'])
                :snmp_scanning_disable($pdo,$spec,$lockedConfigSnapshot['source'],$io);
        }catch(SnmpDiscoveryStepFailed$e){$receipt['compensation']=$e->compensation;throw$e;}
        $receipt=array_merge($receipt,$result);
        if(!$receipt['ok']&&!$scanning['check'])throw new RuntimeException('scanning enable refused');
        snmp_health_pilot_unlock($pdo);$lock=false;
        if($scanning['check']){snmp_health_pilot_operation_lock_release($operationToken);$operationToken='';snmp_health_pilot_emit($receipt,$receipt['ok']?0:1);}
        snmp_health_pilot_start_finalize($operationToken,$receipt);
        snmp_health_pilot_emit($receipt,0);
    }
    if($audit){
        $runtime=snmp_health_pilot_runtime_preflight($raw,false,$ongoing);$database=snmp_health_pilot_db_preflight($pdo,$spec);
        $statePresent=snmp_health_pilot_state_exists();
        $autostopAbsent=!$ongoing||snmp_health_monitoring_autostop_absent();
        $receipt['checks']=['schema_exact'=>true,'config_transition_ready'=>$configTransitionReady,
            'runtime'=>$runtime,'database'=>$database,'state_present'=>$statePresent,
            'active_window_present'=>snmp_health_pilot_window_load(null,true)!==null,'stop_requested'=>false];
        if($ongoing)$receipt['checks']['legacy_autostop_absent']=$autostopAbsent;
        /* Informational only: it never changes ok. It names any switch that is making the effective
           gate refuse recurring polling for the admission that is live right now. */
        $gateWindow=snmp_health_pilot_window_load();$gateStop=snmp_health_pilot_stop_marker_present();
        $receipt['monitoring_gate']=snmp_health_monitoring_gate_status($raw,$gateWindow,$gateStop,
            !$gateStop&&$gateWindow===null?snmp_health_pilot_refused_state_peek():null);
        fwrite(STDERR,$receipt['monitoring_gate']['line'].PHP_EOL);
        if($ongoing)$receipt['discovery']=snmp_discovery_audit($pdo,$gateWindow,$raw);
        $receipt['ok']=$configTransitionReady&&$runtime['ok']&&$database['ok']&&!$statePresent&&$autostopAbsent
            &&snmp_health_pilot_start_permitted($operationToken);
        snmp_health_pilot_unlock($pdo);$lock=false;snmp_health_pilot_operation_lock_release($operationToken);$operationToken='';
        snmp_health_pilot_emit($receipt,$receipt['ok']?0:1);
    }
    if($start){
        $runtime=snmp_health_pilot_runtime_preflight($raw,false,$ongoing);if(!$configTransitionReady||!$runtime['ok']
            ||!snmp_health_pilot_start_permitted($operationToken))throw new RuntimeException('runtime preflight refused');
        if(snmp_health_pilot_state_exists())throw new RuntimeException('pilot already has state');
        $database=snmp_health_pilot_db_preflight($pdo,$spec);if(!$database['ok'])throw new RuntimeException('database preflight refused');
        $receipt['checks']=['schema_exact'=>true,'config_transition_ready'=>true,'runtime'=>$runtime,'database'=>$database];
        if($ongoing){
            $receipt['checks']['legacy_autostop_absent']=snmp_health_monitoring_autostop_absent();
            if(!$receipt['checks']['legacy_autostop_absent'])throw new RuntimeException('legacy auto-stop exists');
        }
        $started=new DateTimeImmutable('now',new DateTimeZone('UTC'));
        $expires=$ongoing?null:$started->modify('+'.$spec['duration_hours'].' hours');
        $state=['kind'=>$ongoing?MP_SNMP_HEALTH_MONITORING_KIND:MP_SNMP_HEALTH_PILOT_KIND,
            'status'=>'active','tenant_id'=>$spec['tenant_id'],'client_id'=>$spec['client_id'],
            'agent_id'=>$spec['agent_id'],'duration_hours'=>$spec['duration_hours'],'started_at'=>$started->format('Y-m-d\TH:i:s\Z'),
            'expires_at'=>$expires?->format('Y-m-d\TH:i:s\Z'),'targets'=>$database['contract_targets']];
        if($ongoing)$state['admission_id']=bin2hex(random_bytes(16));
        if(!snmp_health_pilot_start_permitted($operationToken))throw new RuntimeException('stop requested');
        $stateCreationStarted=true;snmp_health_pilot_fixed_json_write(MP_SNMP_HEALTH_PILOT_STATE_PATH,$state,0640,0,$gid);
        if(snmp_health_pilot_window_load($started,false)!==$state)throw new RuntimeException('admission verification refused');
        if(!$ongoing){$timerAttempted=true;$timerHash=snmp_health_pilot_timer_arm($spec);}
        if(!snmp_health_pilot_start_permitted($operationToken))throw new RuntimeException('stop requested');
        $dbAttempted=true;$dbResult=snmp_health_pilot_db_start($pdo,$spec,$started,$raw,$database['contract_targets'],$ongoing);
        if(!snmp_health_pilot_start_permitted($operationToken))throw new RuntimeException('stop requested');
        $configAttempted=true;snmp_health_pilot_config_write(false,true,$operationToken,false,$lockedConfigSnapshot);
        $freshSnapshot=snmp_health_pilot_config_snapshot();$freshLiterals=snmp_health_pilot_config_literals($freshSnapshot['source']);
        if($freshLiterals===null||$freshSnapshot['source']!==$configOn)throw new RuntimeException('activation config verification refused');
        $freshRaw=$raw;foreach(['discovery_enabled','polling_enabled','allow_v2c']as$gate)
            $freshRaw[$gate]=$freshLiterals[$gate]['value'];
        if(!snmp_health_pilot_runtime_preflight($freshRaw,true,$ongoing)['ok']||snmp_health_pilot_window_load(null,false)!==$state
            ||($ongoing&&!snmp_health_monitoring_autostop_absent()))
            throw new RuntimeException('activation verification refused');
        if(!snmp_health_pilot_start_permitted($operationToken))throw new RuntimeException('stop requested');
        $receipt['ok']=true;$receipt['started_at']=$state['started_at'];$receipt['expires_at']=$state['expires_at'];
        if($ongoing)$receipt['admission_id']=$state['admission_id'];
        else $receipt['auto_stop_command_sha256']=$timerHash;
        $receipt['activated']=$dbResult;
        snmp_health_pilot_unlock($pdo);$lock=false;
        snmp_health_pilot_start_finalize($operationToken,$receipt);
        snmp_health_pilot_emit($receipt,0);
    }
}catch(InvalidArgumentException$e){$receipt['ok']=false;$receipt['error']='invalid_invocation';}
catch(Throwable$e){
    $receipt['ok']=false;$receipt['error']='pilot_refused';
    if($start){
        /* Once persistent state creation has begun, retain the independent runtime kill marker
         * before any best-effort compensation. A new start then requires a verified stop. */
        $compensationMarkerToken='';$compensationOwned=false;
        $compensationAllowed=true;
        if($ongoing&&$stateCreationStarted&&!snmp_health_pilot_operation_lock_owned($operationToken)){
            /* A receipt failure after lock release must not stop a replacement admission. */
            $compensationAllowed=false;
            try{
                $operationToken=snmp_health_pilot_operation_lock_acquire(30000);
                $pending=snmp_health_pilot_window_load(null,true,$operationToken,true);
                $compensationAllowed=($pending['admission_id']??null)===$state['admission_id'];
            }catch(Throwable$ignored){}
            $receipt['checks']['compensation_same_admission']=$compensationAllowed;
        }
        if($stateCreationStarted){
            try{
                if($compensationAllowed)$compensationMarkerToken=snmp_health_pilot_stop_marker_create();
                $receipt['checks']['stop_marker_retained']=$compensationMarkerToken!=='';
            }
            catch(Throwable$ignored){$receipt['checks']['stop_marker_retained']=false;}
            if(($compensationMarkerToken!==''||$configAttempted)
                &&!snmp_health_pilot_operation_lock_owned($operationToken)){
                try{$operationToken=snmp_health_pilot_operation_lock_acquire(30000);}catch(Throwable$ignored){}
            }
            $compensationOwned=$compensationMarkerToken!==''
                &&snmp_health_pilot_operation_lock_owned($operationToken)
                &&snmp_health_pilot_stop_marker_valid($compensationMarkerToken);
            $receipt['checks']['compensation_operation_lock']=$compensationOwned;
        }
        if($configAttempted){
            $ignoredKnown=false;$ignoredOff=false;
            try{if($compensationAllowed)snmp_health_pilot_stop_config_kill($ignoredKnown,$ignoredOff,$operationToken);}catch(Throwable$ignored){}
        }
        if($compensationOwned&&!$lock&&isset($pdo)){
            try{$lock=snmp_health_pilot_lock($pdo);}catch(Throwable$ignored){$lock=false;}
        }
        if($stateCreationStarted)$receipt['checks']['compensation_database_lock']=!$dbAttempted||$lock;
        try{if($compensationOwned&&$lock&&$dbAttempted&&isset($pdo,$spec))snmp_health_pilot_db_stop($pdo,$spec,$ongoing);}catch(Throwable$ignored){}
        try{if($compensationOwned&&$timerAttempted)snmp_health_pilot_timer_disarm(false);}catch(Throwable$ignored){}
        try{
            if($compensationOwned&&$stateCreationStarted){
                $pending=snmp_health_pilot_window_load(null,true,$operationToken,true);
                if($ongoing&&$pending!==null&&$dbAttempted)
                    snmp_health_monitoring_retire($pending,$gid,$operationToken,$compensationMarkerToken);
                else snmp_health_pilot_state_remove();
            }
        }catch(Throwable$ignored){}
    }
}
if($lock&&isset($pdo))snmp_health_pilot_unlock($pdo);
if($operationToken!==''){
    try{snmp_health_pilot_operation_lock_release($operationToken);$operationToken='';}
    catch(Throwable$ignored){try{snmp_health_pilot_stop_marker_create();}catch(Throwable$ignoredAgain){}}
}
try{if(!$audit&&function_exists('snmp_health_pilot_receipt'))snmp_health_pilot_receipt($receipt);}catch(Throwable$ignored){}
snmp_health_pilot_emit($receipt,1);
