<?php
/** Local operational health, never identity, consent or task authority. */
declare(strict_types=1);
require_once __DIR__.'/private_runtime_identity.php';

const DESKTOP_CLEANUP_ROOT='/run/8west-desktop-cleanup';

function desktop_cleanup_record_valid(array $r,string $job,int $now,string $boot):bool
{
    $keys=['schema','job','boot_id','started_at','completed_at','exit_code','successful_runs','healthy'];
    if(array_keys($r)!==$keys||$r['schema']!==1||$r['job']!==$job||$r['boot_id']!==$boot
        ||!is_int($r['started_at'])||!is_int($r['completed_at'])||!is_int($r['exit_code'])
        ||!is_int($r['successful_runs'])||!is_bool($r['healthy']))return false;
    return $r['started_at']>0&&$r['completed_at']>=$r['started_at']
        &&$r['completed_at']-$r['started_at']<=45&&$r['completed_at']<=$now
        &&$now-$r['completed_at']<=90&&$r['exit_code']===0
        &&$r['successful_runs']===2&&$r['healthy']===true;
}

/**
 * Isolated receipts sit only under the exact physical, root-owned parent nobody else can write. This is a
 * trusted-root-namespace, serialized-carrier-transition assumption, not a malicious-root ABA proof.
 */
function desktop_cleanup_parent_exact(string $directory):bool
{
    clearstatcache(true,$directory);$st=@lstat($directory);
    return $directory===DESKTOP_CLEANUP_ROOT&&realpath($directory)===$directory&&is_array($st)
        &&($st['mode']&0170000)===0040000&&$st['uid']===0&&($st['mode']&0022)===0;
}

/**
 * Explicit arguments support hermetic filesystem tests; runtime never takes a caller path or owner.
 * $owners maps each job to its selected owner UID. Legacy keeps exact 0700 directories and 0600 receipts.
 * Isolated requires each job's own owner plus exactly one peer entry: the directory 0710 with peer --x
 * only, and status.json 0640 with peer r-- only. A broad mode alone never suffices.
 * @param array<string,int> $owners
 */
function desktop_cleanup_receipts_ready(string $directory,int $now,string $boot,array $owners,bool $isolated=false):bool
{
    if(preg_match('/\A[0-9a-f-]{36}\z/D',$boot)!==1)return false;
    if($isolated&&!desktop_cleanup_parent_exact($directory))return false;
    $same=['dev','ino','mode','uid','gid','nlink'];
    foreach(['milepost'=>'safeharbor','safeharbor'=>'milepost'] as $job=>$other){
        $uid=$owners[$job]??null;$peer=$owners[$other]??null;
        if(!is_int($uid)||!is_int($peer)||($isolated&&$uid===$peer))return false;
        $dir=$directory.'/'.$job;$file=$dir.'/status.json';
        clearstatcache(true,$dir);clearstatcache(true,$file);
        if(is_link($directory)||realpath($directory)!==$directory||is_link($dir)||realpath($dir)!==$dir
            ||!is_dir($dir)||fileowner($dir)!==$uid||(fileperms($dir)&0777)!==($isolated?0710:0700)
            ||is_link($file)||!is_file($file))return false;
        $dirBefore=$isolated?@lstat($dir):null;
        if($isolated&&private_runtime_acl($dir)!==['user::rwx','user:'.$peer.':--x','group::---','mask::--x','other::---'])return false;
        $fd=@fopen($file,'rb');if($fd===false)return false;
        try{
            $stat=fstat($fd);$named=lstat($file);
            if(!$stat||!$named||$stat['ino']!==$named['ino']||$stat['dev']!==$named['dev']
                ||($stat['mode']&0170000)!==0100000||($stat['mode']&0777)!==($isolated?0640:0600)
                ||$stat['uid']!==$uid||$stat['nlink']!==1||$stat['size']>1024)return false;
            if($isolated&&(private_runtime_acl($fd)!==['user::rw-','user:'.$peer.':r--','group::---','mask::r--','other::---']
                ||!private_runtime_identity_same(fstat($fd),$stat,$same)||!private_runtime_identity_same(@lstat($file),$stat,$same)))return false;
            $wire=stream_get_contents($fd,1025);
            if(!is_string($wire)||strlen($wire)>1024
                ||preg_match_all('/"[a-z_]+"\s*:/',$wire)!==8)return false;
            $r=json_decode($wire,true,4,JSON_THROW_ON_ERROR);
            if(!is_array($r)||!desktop_cleanup_record_valid($r,$job,$now,$boot))return false;
        }catch(Throwable){return false;}finally{fclose($fd);}
        if($isolated&&!private_runtime_identity_same(@lstat($dir),$dirBefore,$same))return false;
    }
    return !$isolated||desktop_cleanup_parent_exact($directory);
}

/** Both owners and the mode come only from the protected selector; this runtime must be its selected pair. */
function desktop_cleanup_available():bool
{
    $selection=private_runtime_identity_selection();
    if($selection===null||!private_runtime_identity_effective($selection,'milepost'))return false;
    $boot=@file_get_contents('/proc/sys/kernel/random/boot_id');
    $owners=['milepost'=>$selection['apps']['milepost']['uid'],'safeharbor'=>$selection['apps']['safeharbor']['uid']];
    return is_string($boot)&&desktop_cleanup_receipts_ready(DESKTOP_CLEANUP_ROOT,time(),trim($boot),$owners,$selection['mode']==='isolated');
}
