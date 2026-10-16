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
const PRIVATE_RUNTIME_ACL_DIRECTORIES=['/','/etc','/etc/8west','/etc/8west/php','/run/8west-desktop-cleanup',
    '/run/8west-desktop-cleanup/milepost','/run/8west-desktop-cleanup/safeharbor'];
/** Physical directory identity; directory size and times are not stable facts. A read leaf adds them. */
const PRIVATE_RUNTIME_DIRECTORY_STAT=['dev','ino','mode','uid','gid','nlink'];
const PRIVATE_RUNTIME_LEAF_STAT=['dev','ino','mode','uid','gid','nlink','size','mtime','ctime'];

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

/** The base-only ACL rows getfacl prints for a mode: no named, mask or default entry. */
function private_runtime_acl_base(int $mode):array
{
    $perms=static fn(int $bits):string=>(($bits&4)?'r':'-').(($bits&2)?'w':'-').(($bits&1)?'x':'-');
    return ['user::'.$perms(($mode>>6)&7),'group::'.$perms(($mode>>3)&7),'other::'.$perms($mode&7)];
}

/**
 * Root's /etc/8west policy: exact base rows, every selected app UID exactly --x, and any further root-installed
 * numeric named-USER read/traverse grant (r--, --x or r-x). Never a write, named group, default or other row.
 * @param list<string>|null $acl getfacl rows; named users are ascending and unique by kernel ACL order
 * @param list<int> $selected
 */
function private_runtime_identity_top_acl(?array $acl,array $selected):bool
{
    if($acl===null||count($acl)<5||$acl[0]!=='user::rwx'||array_slice($acl,-3)!==['group::r-x','mask::r-x','other::---'])return false;
    $named=[];$last=0;
    foreach(array_slice($acl,1,-3) as $row){
        if(preg_match('/\Auser:([1-9][0-9]{0,9}):(r--|--x|r-x)\z/D',$row,$m)!==1||(int)$m[1]<=$last)return false;
        $last=(int)$m[1];$named[$last]=$m[2];
    }
    foreach($selected as $uid)if(($named[$uid]??null)!=='--x')return false;
    return true;
}

/**
 * Validate the record bytes only: no account, file or other live lookup. Legacy is exactly www-data/www-data/33/33
 * for both apps; isolated is the fixed account names with planned non-root, non-33 pairs, distinct between the
 * apps. Both modes must match. Takes no path and selects no owner by itself. An isolated result is planned data
 * until private_runtime_identity_accounts() proves the actual accounts.
 * @return array{mode:string,apps:array<string,array{mode:string,user:string,group:string,uid:int,gid:int}>}|null
 */
function private_runtime_identity_record(string $wire):?array
{
    if($wire===''||strlen($wire)>4096)return null;
    try{$r=json_decode($wire,true,4,JSON_THROW_ON_ERROR);}catch(Throwable){return null;}
    // Count every property token, escaped names included, consuming value strings too, so a duplicate key cannot
    // disappear through json_decode's last-wins decode. The closed shape has exactly 14 properties.
    if(preg_match_all('/"(?:[^"\\\\]|\\\\.)*"(\s*:)?/s',$wire,$tokens,PREG_SET_ORDER)===false)return null;
    $properties=0;foreach($tokens as $token)if(isset($token[1])&&trim($token[1])===':')$properties++;
    if($properties!==14)return null;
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
            if($e['user']!==$account||$e['group']!==$account||$e['uid']<=0||$e['gid']<=0||$e['uid']===33||$e['gid']===33)return null;
        }else return null;
        $apps[$app]=$e;
    }
    if($mode==='isolated'&&($apps['milepost']['uid']===$apps['safeharbor']['uid']
        ||$apps['milepost']['gid']===$apps['safeharbor']['gid']))return null;
    return['mode'=>$mode,'apps'=>$apps];
}

/**
 * Actual account proof for an already-parsed record: each isolated app's fixed account must resolve to exactly
 * its recorded primary UID/GID, and its group to that GID. Legacy needs no lookup. NSS never selects a mode or an
 * owner and supplies no fallback; an absent account refuses.
 */
function private_runtime_identity_accounts(array $selection):bool
{
    if($selection['mode']==='legacy')return true;
    if(!function_exists('posix_getpwnam')||!function_exists('posix_getgrnam'))return false;
    foreach(PRIVATE_RUNTIME_IDENTITY_ACCOUNTS as $app=>$account){
        $e=$selection['apps'][$app];$user=posix_getpwnam($account);$group=posix_getgrnam($account);
        if(!is_array($user)||!is_array($group)||($user['uid']??null)!==$e['uid']||($user['gid']??null)!==$e['gid']
            ||($group['gid']??null)!==$e['gid'])return false;
    }
    return true;
}

/**
 * Read the fixed record through one verified descriptor. The fixed chain /, /etc, /etc/8west, /etc/8west/php is
 * physical, root-owned and not group/other writable. / and /etc are base-only (no named, mask or default entry).
 * /etc/8west is root:root 0750 under root's policy (private_runtime_identity_top_acl); php/ is root:root 0755
 * base-only; the leaf is root:root 0644 base-only, nlink 1, 1..4096 bytes, and unchanged across the read on both
 * its descriptor and its name. Directories compare physical identity only. A trusted-root-namespace,
 * serialized-transition assumption, not a malicious-root ABA or directory-descriptor proof.
 */
function private_runtime_identity_selection():?array
{
    if(PHP_OS_FAMILY!=='Linux')return null;
    $path=PRIVATE_RUNTIME_IDENTITY_RECORD;$php=dirname($path);$top=dirname($php);$chain=['/','/etc',$top,$php];
    $directory=PRIVATE_RUNTIME_DIRECTORY_STAT;$leaf=PRIVATE_RUNTIME_LEAF_STAT;
    clearstatcache(true);$before=[];foreach([...$chain,$path] as $p)$before[$p]=@lstat($p);
    foreach($chain as $dir){
        $st=$before[$dir];
        if(!is_array($st)||($st['mode']&0170000)!==0040000||$st['uid']!==0||($st['mode']&0022)!==0||realpath($dir)!==$dir)return null;
    }
    foreach([$top=>0750,$php=>0755] as $dir=>$mode)if(($before[$dir]['mode']&07777)!==$mode||$before[$dir]['gid']!==0)return null;
    if(!is_array($before[$path])||($before[$path]['mode']&0170000)!==0100000||realpath($path)!==$path)return null;
    $fd=@fopen($path,'rb');if($fd===false)return null;
    try{
        $stat=fstat($fd);
        if(!private_runtime_identity_same($stat,$before[$path],$leaf)||($stat['mode']&07777)!==0644
            ||$stat['uid']!==0||$stat['gid']!==0||$stat['nlink']!==1||$stat['size']<1||$stat['size']>4096
            ||private_runtime_acl($fd)!==['user::rw-','group::r--','other::r--'])return null;
        $wire=stream_get_contents($fd,4097);clearstatcache(true);
        if(!is_string($wire)||strlen($wire)!==$stat['size']||!private_runtime_identity_same(fstat($fd),$stat,$leaf)
            ||!private_runtime_identity_same(@lstat($path),$stat,$leaf))return null;
    }finally{fclose($fd);}
    $selection=private_runtime_identity_record($wire);
    if($selection===null||!private_runtime_identity_accounts($selection))return null;
    foreach(['/','/etc',$php] as $dir)if(private_runtime_acl($dir)!==private_runtime_acl_base($before[$dir]['mode']))return null;
    if(!private_runtime_identity_top_acl(private_runtime_acl($top),[$selection['apps']['milepost']['uid'],$selection['apps']['safeharbor']['uid']]))return null;
    clearstatcache(true);
    foreach($chain as $dir)if(!private_runtime_identity_same(@lstat($dir),$before[$dir],$directory))return null;
    if(!private_runtime_identity_same(@lstat($path),$before[$path],$leaf))return null;
    return $selection;
}

/** The runtime's own effective UID and effective GID must equal its selected pair exactly. */
function private_runtime_identity_effective(array $selection,string $app):bool
{
    $e=$selection['apps'][$app]??null;
    return is_array($e)&&function_exists('posix_geteuid')&&function_exists('posix_getegid')
        &&posix_geteuid()===$e['uid']&&posix_getegid()===$e['gid'];
}
