<?php
/** Private volatile IPC payloads. Never put these bytes in SQL, logs or backups. */
declare(strict_types=1);
require_once __DIR__.'/desktop_contract.php';

function desktop_transient_directory(): string
{
    $path=cfg('desktop_companion',[])['volatile_directory']??null;
    if(!is_string($path)||preg_match('~\A/run/8west-westy-[a-zA-Z0-9_-]+\z~D',$path)!==1
        ||realpath($path)!==$path||is_link($path)||!is_dir($path)||!is_writable($path)
        ||(fileperms($path)&0777)!==0700||!function_exists('posix_geteuid')
        ||fileowner($path)!==posix_geteuid())throw new DesktopRefused('transient_unavailable',503);
    // Require the exact dedicated mount and its actual noswap flag. Never remount
    // shared /dev/shm or silently rely on a host currently having no swap usage.
    $mounts=@file_get_contents('/proc/mounts');
    $verified=false;
    foreach(explode("\n",is_string($mounts)?$mounts:'') as $line){
        $fields=explode(' ',$line);
        if(($fields[1]??null)===$path&&($fields[2]??null)==='tmpfs'){
            $options=explode(',',$fields[3]??'');
            $size=0;
            foreach($options as $option){
                if(preg_match('/\Asize=([0-9]+)([kmg]?)\z/D',$option,$match))
                    $size=(int)$match[1]*([''=>1,'k'=>1024,'m'=>1048576,'g'=>1073741824][$match[2]]);
            }
            $verified=count(array_intersect(['rw','nosuid','nodev','noexec','noswap'],$options))===5
                &&$size>=4194304&&$size<=67108864;
        }
    }
    if(!$verified)throw new DesktopRefused('transient_unavailable',503);
    return $path;
}
function desktop_transient_put(array $value): string
{
    $directory=desktop_transient_directory();$id=bin2hex(random_bytes(16));
    $wire=json_encode(['expires'=>time()+30,'value'=>$value],JSON_THROW_ON_ERROR);
    if(strlen($wire)>4000000)throw new DesktopRefused('payload_too_large',400);
    $old=umask(0077);
    try{$file=fopen($directory.'/'.$id,'xb');}finally{umask($old);}
    if($file===false)throw new DesktopRefused('transient_unavailable',503);
    try{if(@fwrite($file,$wire)!==strlen($wire)||!fflush($file))throw new DesktopRefused('transient_unavailable',503);}
    catch(Throwable $error){@unlink($directory.'/'.$id);throw $error;}
    finally{fclose($file);}
    return $id;
}
function desktop_transient_take(string $id): array
{
    if(!desktop_id($id))throw new DesktopRefused('payload_unavailable');
    $path=desktop_transient_directory().'/'.$id;
    if(is_link($path)||!is_file($path)||(fileperms($path)&0777)!==0600)throw new DesktopRefused('payload_unavailable');
    $wire=file_get_contents($path,false,null,0,4000001);
    // Consumption is deliberately irreversible if SQL or HTTP delivery later fails.
    // Uncertainty must lead to a new observation or a stopped task, never replay.
    if(!unlink($path))throw new DesktopRefused('transient_unavailable',503);
    $value=is_string($wire)&&strlen($wire)<=4000000?json_decode($wire,true,32,JSON_THROW_ON_ERROR):null;
    if(!is_array($value)||!is_int($value['expires']??null)||$value['expires']<=time()||!is_array($value['value']??null))
        throw new DesktopRefused('payload_unavailable');
    return $value['value'];
}
/** Read a retained terminal grant without changing its original lifetime or file.
 * Existing one-shot consumers must continue using desktop_transient_take(). */
function desktop_transient_read_envelope(string $id): array
{
    if(!desktop_id($id))throw new DesktopRefused('payload_unavailable');
    $path=desktop_transient_directory().'/'.$id;
    if(is_link($path)||!is_file($path)||(fileperms($path)&0777)!==0600)throw new DesktopRefused('payload_unavailable');
    $wire=file_get_contents($path,false,null,0,4000001);
    $value=is_string($wire)&&strlen($wire)<=4000000?json_decode($wire,true,32,JSON_THROW_ON_ERROR):null;
    if(!is_array($value)||!is_int($value['expires']??null)||$value['expires']<=time()||!is_array($value['value']??null))
        throw new DesktopRefused('payload_unavailable');
    return $value;
}
function desktop_transient_forget(?string $id): void
{
    if($id===null)return;
    if(!desktop_id($id))throw new DesktopRefused('payload_unavailable');
    $path=desktop_transient_directory().'/'.$id;
    if(is_file($path)&&!unlink($path))throw new DesktopRefused('transient_unavailable',503);
}
function desktop_transient_prune(): int
{
    $directory=desktop_transient_directory();$removed=0;
    foreach(new DirectoryIterator($directory) as $item){
        if(!$item->isFile()||$item->isLink()||!desktop_id($item->getFilename()))continue;
        if($item->getMTime()<=time()-30&&unlink($item->getPathname()))$removed++;
    }
    return $removed;
}
