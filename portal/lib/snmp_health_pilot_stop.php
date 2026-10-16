<?php
/** Fixed fail-closed stop marker and cross-deploy/controller operation lock for the SNMP pilot. */
declare(strict_types=1);

if(!defined('MP_SNMP_HEALTH_PILOT_STOP_MARKER_PATH'))define('MP_SNMP_HEALTH_PILOT_STOP_MARKER_PATH',
    '/srv/8west/apps/milepost/snmp-health-pilot-stop-requested');
if(!defined('MP_SNMP_HEALTH_PILOT_OPERATION_LOCK_PATH'))define('MP_SNMP_HEALTH_PILOT_OPERATION_LOCK_PATH',
    '/srv/8west/apps/milepost/deploy-state/.snmp-health-pilot-operation.lock');
const MP_SNMP_HEALTH_PILOT_STOP_MARKER_KIND='milepost-snmp-health-pilot-stop-v1';

/**
 * Durably commit a fixed controller namespace change. Callers validate their exact parent contract
 * before this helper; the identity checks here make sure the opened directory is still the same
 * directory after fsync returns.
 */
function snmp_health_pilot_directory_sync(string$directory,?callable$syncer=null):void
{
    if($directory===''||str_contains($directory,"\0")||is_link($directory))
        throw new RuntimeException('namespace sync path refused');
    clearstatcache(true,$directory);$before=@lstat($directory);
    if(!is_array($before)||(($before['mode']??0)&0170000)!==0040000)
        throw new RuntimeException('namespace sync directory refused');
    if($syncer!==null){
        if($syncer($directory)!==true)throw new RuntimeException('namespace sync failed');
    }else{
        if(!function_exists('fsync'))throw new RuntimeException('namespace sync unavailable');
        $handle=@fopen($directory,'r');if($handle===false)throw new RuntimeException('namespace sync unavailable');
        try{if(!fsync($handle))throw new RuntimeException('namespace sync failed');}
        finally{fclose($handle);}
    }
    clearstatcache(true,$directory);$after=@lstat($directory);
    if(is_link($directory)||!is_array($after))throw new RuntimeException('namespace sync verification failed');
    foreach(['dev','ino','uid','gid','mode']as$key)
        if((int)($after[$key]??-1)!==(int)($before[$key]??-2))throw new RuntimeException('namespace sync verification failed');
}

/** @return array{uid:int,gid:int} */
function snmp_health_pilot_stop_parent_identity():array
{
    if(!function_exists('posix_getgrnam'))throw new RuntimeException('runtime group unavailable');
    $group=posix_getgrnam('eightwest-milepost');if(!is_array($group)||!isset($group['gid']))throw new RuntimeException('runtime group unavailable');
    $parent=dirname(MP_SNMP_HEALTH_PILOT_STOP_MARKER_PATH);clearstatcache(true,$parent);$st=@lstat($parent);
    if(is_link($parent)||!is_array($st)||(($st['mode']??0)&0170000)!==0040000||(int)$st['uid']!==0
        ||(int)$st['gid']!==(int)$group['gid']||(($st['mode']??0)&0777)!==0755)
        throw new RuntimeException('stop marker parent refused');
    return['uid'=>0,'gid'=>(int)$group['gid']];
}

/** Any marker object or unsafe/uninspectable parent means STOP. Only proven absence returns false. */
function snmp_health_pilot_stop_marker_present():bool
{
    try{snmp_health_pilot_stop_parent_identity();}catch(Throwable$ignored){return true;}
    $path=MP_SNMP_HEALTH_PILOT_STOP_MARKER_PATH;clearstatcache(true,$path);
    if(is_link($path))return true;
    $st=@lstat($path);if(is_array($st))return true;
    clearstatcache(true,$path);return file_exists($path)||is_link($path);
}

function snmp_health_pilot_stop_request_token_valid(string$token):bool
{
    return preg_match('/^stop-[1-9][0-9]{0,19}-[a-f0-9]{24}$/D',$token)===1;
}

function snmp_health_pilot_stop_marker_payload(string$token):string
{
    if(!snmp_health_pilot_stop_request_token_valid($token))throw new InvalidArgumentException('stop request token refused');
    return json_encode(['kind'=>MP_SNMP_HEALTH_PILOT_STOP_MARKER_KIND,'request'=>$token],
        JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
}

function snmp_health_pilot_stop_marker_payload_token(string$payload):?string
{
    try{$decoded=json_decode($payload,true,8,JSON_THROW_ON_ERROR);}catch(Throwable$ignored){return null;}
    if(!is_array($decoded)||array_is_list($decoded))return null;$keys=array_keys($decoded);sort($keys);
    if($keys!==['kind','request']||($decoded['kind']??null)!==MP_SNMP_HEALTH_PILOT_STOP_MARKER_KIND
        ||!is_string($decoded['request']??null)||!snmp_health_pilot_stop_request_token_valid($decoded['request']))return null;
    $canonical=snmp_health_pilot_stop_marker_payload($decoded['request']);
    return hash_equals($canonical,$payload)?$decoded['request']:null;
}

/** @return array{kind:string,request:string}|null */
function snmp_health_pilot_stop_marker_read():?array
{
    try{$owner=snmp_health_pilot_stop_parent_identity();}catch(Throwable$ignored){return null;}
    $path=MP_SNMP_HEALTH_PILOT_STOP_MARKER_PATH;clearstatcache(true,$path);$before=@lstat($path);
    if(is_link($path)||!is_array($before)||(($before['mode']??0)&0170000)!==0100000
        ||(int)$before['uid']!==$owner['uid']||(int)$before['gid']!==$owner['gid']||(int)($before['nlink']??0)!==1
        ||(($before['mode']??0)&0777)!==0640||(int)$before['size']<32||(int)$before['size']>256)return null;
    $handle=@fopen($path,'rb');if($handle===false)return null;
    try{
        $opened=fstat($handle);$payload=stream_get_contents($handle,257);
        $after=fstat($handle);
        if(!is_array($opened)||!is_array($after)||(int)$opened['dev']!==(int)$before['dev']
            ||(int)$opened['ino']!==(int)$before['ino']||(int)$after['dev']!==(int)$opened['dev']
            ||(int)$after['ino']!==(int)$opened['ino']||(int)$after['size']!==(int)$opened['size']
            ||!is_string($payload))return null;
        clearstatcache(true,$path);$named=@lstat($path);
        if(is_link($path)||!is_array($named)||(int)$named['dev']!==(int)$opened['dev']
            ||(int)$named['ino']!==(int)$opened['ino']||(int)$named['uid']!==(int)$opened['uid']
            ||(int)$named['gid']!==(int)$opened['gid']||((int)$named['mode']&0777)!==((int)$opened['mode']&0777)
            ||(int)($named['nlink']??0)!==1||(int)$named['size']!==(int)$opened['size'])return null;
    }finally{fclose($handle);}
    $token=snmp_health_pilot_stop_marker_payload_token($payload);
    return$token===null?null:['kind'=>MP_SNMP_HEALTH_PILOT_STOP_MARKER_KIND,'request'=>$token];
}

function snmp_health_pilot_stop_marker_valid(?string$requestToken=null):bool
{
    $marker=snmp_health_pilot_stop_marker_read();
    return$marker!==null&&($requestToken===null||hash_equals($requestToken,$marker['request']));
}

/** Atomically create or adopt the one shared marker; an incomplete marker is deliberately retryable. */
function snmp_health_pilot_stop_marker_create():string
{
    if(!function_exists('posix_geteuid')||posix_geteuid()!==0)throw new RuntimeException('root execution required');
    $owner=snmp_health_pilot_stop_parent_identity();$path=MP_SNMP_HEALTH_PILOT_STOP_MARKER_PATH;
    clearstatcache(true,$path);
    if(file_exists($path)||is_link($path)){
        $existing=snmp_health_pilot_stop_marker_read();
        if($existing!==null){snmp_health_pilot_directory_sync(dirname($path));return$existing['request'];}
        throw new RuntimeException('existing stop marker refused');
    }
    $token='stop-'.getmypid().'-'.bin2hex(random_bytes(12));
    $payload=snmp_health_pilot_stop_marker_payload($token);$handle=@fopen($path,'x+b');
    if($handle===false){
        $existing=snmp_health_pilot_stop_marker_read();
        if($existing!==null){snmp_health_pilot_directory_sync(dirname($path));return$existing['request'];}
        throw new RuntimeException('stop marker creation refused');
    }
    try{
        /* Commit the fail-closed directory entry before any later metadata or payload failure. */
        snmp_health_pilot_directory_sync(dirname($path));
        if(!@chown($path,$owner['uid'])||!@chgrp($path,$owner['gid'])||!@chmod($path,0640))
            throw new RuntimeException('stop marker metadata refused');
        if(fwrite($handle,$payload)!==strlen($payload)||!fflush($handle))throw new RuntimeException('stop marker write refused');
        if(!function_exists('fsync')||!fsync($handle))throw new RuntimeException('stop marker sync refused');
    }finally{fclose($handle);}
    snmp_health_pilot_directory_sync(dirname($path));
    clearstatcache(true,$path);if(!snmp_health_pilot_stop_marker_valid($token))throw new RuntimeException('stop marker verification refused');
    return$token;
}

/** Remove only the exact valid marker. Unsafe markers remain fail-closed for manual recovery. */
function snmp_health_pilot_stop_marker_remove(string$requestToken):void
{
    if(!function_exists('posix_geteuid')||posix_geteuid()!==0)throw new RuntimeException('root execution required');
    if(!snmp_health_pilot_stop_request_token_valid($requestToken))throw new RuntimeException('stop marker owner refused');
    $path=MP_SNMP_HEALTH_PILOT_STOP_MARKER_PATH;clearstatcache(true,$path);
    if(!file_exists($path)&&!is_link($path))throw new RuntimeException('stop marker removal refused');
    if(!snmp_health_pilot_stop_marker_valid($requestToken))throw new RuntimeException('stop marker removal refused');
    if(!@unlink($path))throw new RuntimeException('stop marker removal failed');
    snmp_health_pilot_directory_sync(dirname($path));
    clearstatcache(true,$path);if(file_exists($path)||is_link($path))throw new RuntimeException('stop marker removal verification failed');
}

/** @return array{uid:int,gid:int,euid:int} */
function snmp_health_pilot_operation_parent_identity():array
{
    if(!function_exists('posix_getpwnam')||!function_exists('posix_getgrnam')||!function_exists('posix_geteuid'))
        throw new RuntimeException('operation lock identity unavailable');
    $user=posix_getpwnam('mpdeploy');$group=posix_getgrnam('mpdeploy');$euid=posix_geteuid();
    if(!is_array($user)||!isset($user['uid'])||!is_array($group)||!isset($group['gid'])
        ||($euid!==0&&$euid!==(int)$user['uid']))throw new RuntimeException('operation lock identity refused');
    $parent=dirname(MP_SNMP_HEALTH_PILOT_OPERATION_LOCK_PATH);clearstatcache(true,$parent);$st=@lstat($parent);
    if(is_link($parent)||!is_array($st)||(($st['mode']??0)&0170000)!==0040000
        ||(int)$st['uid']!==(int)$user['uid']||(int)$st['gid']!==(int)$group['gid']||(($st['mode']??0)&0777)!==0750)
        throw new RuntimeException('operation lock parent refused');
    return['uid'=>(int)$user['uid'],'gid'=>(int)$group['gid'],'euid'=>$euid];
}

function snmp_health_pilot_operation_token_valid(string$token):bool
{
    return preg_match('/^lock-[1-9][0-9]{0,19}-[a-f0-9]{24}$/D',$token)===1;
}

function snmp_health_pilot_operation_lock_owned(string$token):bool
{
    if(!snmp_health_pilot_operation_token_valid($token))return false;
    try{$identity=snmp_health_pilot_operation_parent_identity();}catch(Throwable$ignored){return false;}
    $path=MP_SNMP_HEALTH_PILOT_OPERATION_LOCK_PATH;$owner=$path.'/owner';
    clearstatcache(true,$path);clearstatcache(true,$owner);$dir=@lstat($path);$file=@lstat($owner);
    if(is_link($path)||is_link($owner)||!is_array($dir)||!is_array($file)
        ||(($dir['mode']??0)&0170000)!==0040000||(($file['mode']??0)&0170000)!==0100000
        ||(int)$dir['uid']!==$identity['euid']||(int)$file['uid']!==$identity['euid']
        ||(($dir['mode']??0)&0777)!==0700||(($file['mode']??0)&0777)!==0600
        ||(int)($file['nlink']??0)!==1||(int)$file['size']!==strlen($token)+1)return false;
    $handle=@fopen($owner,'rb');if($handle===false)return false;
    try{
        $opened=fstat($handle);$payload=stream_get_contents($handle,strlen($token)+2);$after=fstat($handle);
        if(!is_array($opened)||!is_array($after)||(int)$opened['dev']!==(int)$file['dev']
            ||(int)$opened['ino']!==(int)$file['ino']||(int)$after['dev']!==(int)$opened['dev']
            ||(int)$after['ino']!==(int)$opened['ino']||(int)$after['size']!==(int)$opened['size']
            ||!hash_equals($token."\n",is_string($payload)?$payload:''))return false;
        clearstatcache(true,$path);clearstatcache(true,$owner);$namedDir=@lstat($path);$namedFile=@lstat($owner);
        return !is_link($path)&&!is_link($owner)&&is_array($namedDir)&&is_array($namedFile)
            &&(int)$namedDir['dev']===(int)$dir['dev']&&(int)$namedDir['ino']===(int)$dir['ino']
            &&(int)$namedDir['uid']===(int)$dir['uid']&&((int)$namedDir['mode']&0777)===0700
            &&(int)$namedFile['dev']===(int)$opened['dev']&&(int)$namedFile['ino']===(int)$opened['ino']
            &&(int)$namedFile['uid']===(int)$opened['uid']&&((int)$namedFile['mode']&0777)===0600
            &&(int)($namedFile['nlink']??0)===1&&(int)$namedFile['size']===(int)$opened['size'];
    }finally{fclose($handle);}
}

/** Atomically acquire the shared deploy/controller lock; stale or foreign locks are never stolen. */
function snmp_health_pilot_operation_lock_acquire(int$waitMs=15000):string
{
    if($waitMs<0||$waitMs>30000)throw new InvalidArgumentException('operation lock wait refused');
    $identity=snmp_health_pilot_operation_parent_identity();$path=MP_SNMP_HEALTH_PILOT_OPERATION_LOCK_PATH;
    $deadline=hrtime(true)+($waitMs*1000000);
    do{
        if(@mkdir($path,0700,false)){
            $token='lock-'.getmypid().'-'.bin2hex(random_bytes(12));$owner=$path.'/owner';$handle=null;$ready=false;
            try{
                if(!@chmod($path,0700))throw new RuntimeException('operation lock metadata refused');
                clearstatcache(true,$path);$dir=@lstat($path);
                if(is_link($path)||!is_array($dir)||(($dir['mode']??0)&0170000)!==0040000
                    ||(int)$dir['uid']!==$identity['euid']||(($dir['mode']??0)&0777)!==0700)
                    throw new RuntimeException('operation lock verification refused');
                $handle=@fopen($owner,'x+b');if($handle===false)throw new RuntimeException('operation owner unavailable');
                if(!@chmod($owner,0600))throw new RuntimeException('operation owner metadata refused');
                if(fwrite($handle,$token."\n")!==strlen($token)+1||!fflush($handle))throw new RuntimeException('operation owner write refused');
                if(function_exists('fsync')&&!fsync($handle))throw new RuntimeException('operation owner sync refused');
                fclose($handle);$handle=null;
                if(!snmp_health_pilot_operation_lock_owned($token))throw new RuntimeException('operation ownership refused');
                $ready=true;return$token;
            }finally{
                if(is_resource($handle))fclose($handle);
                if(!$ready){
                    clearstatcache(true,$path);$dir=@lstat($path);
                    if(!is_link($path)&&is_array($dir)&&(($dir['mode']??0)&0170000)===0040000
                        &&(int)$dir['uid']===$identity['euid']){
                        if(!is_link($owner))@unlink($owner);@rmdir($path);
                    }
                }
            }
        }
        if(hrtime(true)>=$deadline)break;
        usleep(100000);
    }while(true);
    throw new RuntimeException('operation lock held');
}

function snmp_health_pilot_operation_lock_release(string$token):void
{
    if(!snmp_health_pilot_operation_lock_owned($token))throw new RuntimeException('operation lock ownership refused');
    $path=MP_SNMP_HEALTH_PILOT_OPERATION_LOCK_PATH;$owner=$path.'/owner';
    if(!@unlink($owner)||!@rmdir($path))throw new RuntimeException('operation lock release failed');
    snmp_health_pilot_directory_sync(dirname($path));
    clearstatcache(true,$path);if(file_exists($path)||is_link($path))throw new RuntimeException('operation lock release verification failed');
}
