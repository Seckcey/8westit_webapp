<?php
/**
 * Fixed, non-secret runtime identity selector and fixed ACL reads. Selection comes only from the protected
 * record, never from account, pool, key or file existence; an absent, malformed or mixed record refuses.
 * ID's carrier installs and reverts the record and its php/ ancestor; this file only consumes them.
 */
declare(strict_types=1);

const PRIVATE_RUNTIME_IDENTITY_RECORD='/etc/8west/php/runtime-identities.json';
const PRIVATE_RUNTIME_IDENTITY_SCHEMA='8west-selected-runtime-identities-v1';
const PRIVATE_RUNTIME_IDENTITY_ACCOUNTS=['milepost'=>'eightwest-milepost','safeharbor'=>'eightwest-safeharbor'];
/** Directory ACLs are read by these literal paths only: a traversal-only peer cannot open them for reading. */
const PRIVATE_RUNTIME_ACL_DIRECTORIES=['/etc/8west','/etc/8west/php',
    '/run/8west-desktop-cleanup/milepost','/run/8west-desktop-cleanup/safeharbor'];

/**
 * Run only the fixed literal /usr/bin/getfacl -ncp, without a shell or caller input, bounded in output and
 * time, and require exit 0. An open stream is bound as descriptor 3, so the ACL is that same inode's; a
 * directory is only one of the fixed literal paths above (no directory-descriptor binding).
 * @param resource|string $target
 * @return list<string>|null ACL entry lines in getfacl order, or null for any failure
 */
function private_runtime_acl($target):?array
{
    if(PHP_OS_FAMILY!=='Linux'||!function_exists('proc_open'))return null;
    $spec=[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['file','/dev/null','w']];
    if(is_resource($target)){$spec[3]=$target;$path='/proc/self/fd/3';}
    elseif(is_string($target)&&in_array($target,PRIVATE_RUNTIME_ACL_DIRECTORIES,true))$path=$target;
    else return null;
    $pipes=[];$process=@proc_open(['/usr/bin/getfacl','-ncp','--',$path],$spec,$pipes,null,null,['bypass_shell'=>true]);
    if(!is_resource($process))return null;
    $out='';$exit=null;$deadline=hrtime(true)+2000000000;
    try{
        stream_set_blocking($pipes[1],false);
        while(!feof($pipes[1])){
            $left=$deadline-hrtime(true);$read=[$pipes[1]];$write=$except=null;
            if($left<=0||@stream_select($read,$write,$except,0,(int)min(200000,intdiv($left,1000)))===false)return null;
            $chunk=fread($pipes[1],4097);if(is_string($chunk))$out.=$chunk;
            if(strlen($out)>4096)return null;
        }
        while(hrtime(true)<$deadline){
            $status=proc_get_status($process);
            if(!$status['running']){$exit=$status['exitcode'];break;}
            usleep(10000);
        }
    }finally{
        fclose($pipes[1]);
        if($exit===null)@proc_terminate($process,9);
        proc_close($process);
    }
    return $exit===0?explode("\n",rtrim($out,"\n")):null;
}

function private_runtime_identity_same($left,$right,array $keys):bool
{
    if(!is_array($left)||!is_array($right))return false;
    foreach($keys as $key)if(!isset($left[$key],$right[$key])||(int)$left[$key]!==(int)$right[$key])return false;
    return true;
}

function private_runtime_identity_keys($value,array $expected):bool
{
    if(!is_array($value))return false;
    $actual=array_keys($value);sort($actual);sort($expected);
    return $actual===$expected;
}

/**
 * Validate the record bytes. Legacy is exactly www-data/www-data/33/33 for both apps even when the dedicated
 * accounts exist; isolated is the fixed account names with their actual resolved non-root, non-33 primary
 * pairs, distinct between the apps. Both modes must match. Takes no path and selects no owner by itself.
 * @return array{mode:string,apps:array<string,array{mode:string,user:string,group:string,uid:int,gid:int}>}|null
 */
function private_runtime_identity_record(string $wire):?array
{
    if($wire===''||strlen($wire)>4096||preg_match_all('/"[a-z_]+"\s*:/',$wire)!==14)return null;
    try{$r=json_decode($wire,true,4,JSON_THROW_ON_ERROR);}catch(Throwable){return null;}
    if(!private_runtime_identity_keys($r,['schema','apps'])||$r['schema']!==PRIVATE_RUNTIME_IDENTITY_SCHEMA
        ||!private_runtime_identity_keys($r['apps'],array_keys(PRIVATE_RUNTIME_IDENTITY_ACCOUNTS)))return null;
    $mode=null;$apps=[];
    foreach(PRIVATE_RUNTIME_IDENTITY_ACCOUNTS as $app=>$account){
        $e=$r['apps'][$app];
        if(!private_runtime_identity_keys($e,['mode','user','group','uid','gid'])||!is_string($e['mode'])
            ||!is_int($e['uid'])||!is_int($e['gid'])||($mode!==null&&$e['mode']!==$mode))return null;
        $mode=$e['mode'];
        if($mode==='legacy'){
            if($e['user']!=='www-data'||$e['group']!=='www-data'||$e['uid']!==33||$e['gid']!==33)return null;
        }elseif($mode==='isolated'){
            if($e['user']!==$account||$e['group']!==$account||$e['uid']<=0||$e['gid']<=0||$e['uid']===33||$e['gid']===33
                ||!function_exists('posix_getpwnam')||!function_exists('posix_getgrnam'))return null;
            $user=posix_getpwnam($account);$group=posix_getgrnam($account);
            if(!is_array($user)||!is_array($group)||($user['uid']??null)!==$e['uid']||($user['gid']??null)!==$e['gid']
                ||($group['gid']??null)!==$e['gid'])return null;
        }else return null;
        $apps[$app]=$e;
    }
    if($mode==='isolated'&&($apps['milepost']['uid']===$apps['safeharbor']['uid']
        ||$apps['milepost']['gid']===$apps['safeharbor']['gid']))return null;
    return['mode'=>$mode,'apps'=>$apps];
}

/**
 * Read the fixed record through one verified descriptor. /etc/8west stays root:root 0750 with exactly one
 * added named --x traversal entry per selected app UID (one entry when both are legacy 33) and no default
 * ACL; php/ is root:root 0755 base-only; the leaf is root:root 0644 base-only, nlink 1, 1..4096 bytes.
 */
function private_runtime_identity_selection():?array
{
    if(PHP_OS_FAMILY!=='Linux')return null;
    $path=PRIVATE_RUNTIME_IDENTITY_RECORD;$php=dirname($path);$top=dirname($php);
    $directory=['dev','ino','mode','uid','gid'];$leaf=[...$directory,'nlink','size','mtime','ctime'];
    clearstatcache(true);$before=[$top=>@lstat($top),$php=>@lstat($php),$path=>@lstat($path)];
    foreach([$top=>0750,$php=>0755] as $dir=>$mode){
        $st=$before[$dir];
        if(!is_array($st)||($st['mode']&0170000)!==0040000||($st['mode']&07777)!==$mode||$st['uid']!==0||$st['gid']!==0)return null;
    }
    if(!is_array($before[$path])||($before[$path]['mode']&0170000)!==0100000||realpath($path)!==$path)return null;
    $fd=@fopen($path,'rb');if($fd===false)return null;
    try{
        $stat=fstat($fd);
        if(!private_runtime_identity_same($stat,$before[$path],$leaf)||($stat['mode']&07777)!==0644
            ||$stat['uid']!==0||$stat['gid']!==0||$stat['nlink']!==1||$stat['size']<1||$stat['size']>4096
            ||private_runtime_acl($fd)!==['user::rw-','group::r--','other::r--'])return null;
        $wire=stream_get_contents($fd,4097);
        if(!is_string($wire)||strlen($wire)!==$stat['size']||!private_runtime_identity_same(fstat($fd),$stat,$leaf))return null;
    }finally{fclose($fd);}
    $selection=private_runtime_identity_record($wire);
    if($selection===null)return null;
    $named=array_values(array_unique([$selection['apps']['milepost']['uid'],$selection['apps']['safeharbor']['uid']]));sort($named);
    $traversal=['user::rwx'];foreach($named as $uid)$traversal[]='user:'.$uid.':--x';
    array_push($traversal,'group::r-x','mask::r-x','other::---');
    if(private_runtime_acl($top)!==$traversal||private_runtime_acl($php)!==['user::rwx','group::r-x','other::r-x'])return null;
    clearstatcache(true);
    if(!private_runtime_identity_same(@lstat($top),$before[$top],$directory)||!private_runtime_identity_same(@lstat($php),$before[$php],$directory)
        ||!private_runtime_identity_same(@lstat($path),$before[$path],$leaf))return null;
    return $selection;
}

/** The runtime's own effective UID and effective GID must equal its selected pair exactly. */
function private_runtime_identity_effective(array $selection,string $app):bool
{
    $e=$selection['apps'][$app]??null;
    return is_array($e)&&function_exists('posix_geteuid')&&function_exists('posix_getegid')
        &&posix_geteuid()===$e['uid']&&posix_getegid()===$e['gid'];
}
