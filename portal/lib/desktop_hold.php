<?php
/** A held request keeps one PHP worker busy while it waits, and the worker pool is small. So
 * held requests are rationed: one per session and kind, and a fixed number across the whole
 * server. A request that gets no place is simply answered at once, as if it had not asked to wait.
 * The places are advisory file locks in the private volatile directory: no MySQL lock, nothing
 * to clean up, and a worker that dies frees its place. They carry no authority. */
declare(strict_types=1);
require_once __DIR__.'/desktop_transient.php';

/** How many requests may be held at once across the server. 0 turns every hold off. */
function desktop_hold_slots(?array $config=null): int
{
    $slots=($config??cfg('desktop_companion',[]))['hold_slots']??2;
    return is_int($slots)&&$slots>=0&&$slots<=32?$slots:2;
}
/** Lock one marker file without waiting. Null when another request holds it.
 * @return resource|null */
function desktop_hold_lock(string $path)
{
    for($attempt=0;$attempt<3;$attempt++){
        $old=umask(0077);
        try{$file=@fopen($path,'c');}finally{umask($old);}
        if($file===false)return null;
        if(!flock($file,LOCK_EX|LOCK_NB)){fclose($file);return null;}
        // A session marker is removed when its hold ends. If that happened between opening and
        // locking, this lock is on a file that no longer has a name: take the current one.
        clearstatcache(true,$path);$named=@stat($path);$locked=fstat($file);
        if(is_array($named)&&is_array($locked)&&$named['ino']===$locked['ino']&&$named['dev']===$locked['dev'])return $file;
        fclose($file);
    }
    return null;
}
/** A place to hold one request for this session, or null: the session already holds one of
 * this kind, every place is taken, holds are off, or the volatile directory is unavailable. */
function desktop_hold_acquire(string $kind,string $session,?int $slots=null): ?array
{
    if(!in_array($kind,['poll','wait'],true)||!desktop_id($session))return null;
    $slots??=desktop_hold_slots();
    if($slots<1)return null;
    try{$directory=desktop_transient_directory();}catch(Throwable){return null;}
    $own=$directory.'/hold-'.$kind.'-'.$session;
    $mine=desktop_hold_lock($own);
    if($mine===null)return null;
    for($slot=0;$slot<$slots;$slot++){
        $place=desktop_hold_lock($directory.'/hold-slot-'.$slot);
        if($place!==null)return ['own'=>$own,'session'=>$mine,'place'=>$place];
    }
    @unlink($own);fclose($mine);
    return null;
}
function desktop_hold_release(?array $hold): void
{
    if($hold===null)return;
    fclose($hold['place']);
    // Remove the name before the lock, so the next request creates and locks a new file.
    @unlink($hold['own']);fclose($hold['session']);
}
