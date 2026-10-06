<?php
/** Closed reviewed recipes. Neither customer text nor model output becomes a command. */
declare(strict_types=1);

function mp_co_recipe(string $recipe, ?array $preview=null): array
{
    if(in_array($recipe,['temp_preview','temp_cleanup'],true)){
        $script=file_get_contents(__DIR__.'/../resources/customer_system_temp.ps1');
        if(!is_string($script))throw new RuntimeException('Reviewed temporary-file recipe unavailable');
        $script=str_replace(["\r\n","\r"],"\n",$script);
        $script=str_replace(['__MODE__','__CUTOFF__','__MANIFEST__'],[$recipe==='temp_preview'?'preview':'cleanup',$preview['cutoff']??'',$preview['manifest_sha256']??''],$script);
        return ['title'=>$recipe==='temp_preview'?'Preview Windows temporary files':'Review Windows temporary-file cleanup',
            'impact'=>'Only ordinary files directly in C:\\Windows\\Temp, unchanged for at least 7 days. Skips user profiles, subfolders, links, hard links, active/locked files and files over 16 MB. At most 200 files and 256 MB, with a 25-second work budget. Cleanup permanently deletes only files in the exact unchanged preview set; no automatic rollback. A later health check verifies computer reporting, not resolution of every disk issue.',
            'script'=>$script];
    }
    $probe = <<<'PS'
$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
try {
  $os = Get-CimInstance -ClassName Win32_OperatingSystem
  $systemDrive = [string]$os.SystemDrive
  if ($systemDrive -notmatch '^[A-Za-z]:$') { throw 'System drive unavailable' }
  $disk = Get-CimInstance -ClassName Win32_LogicalDisk -Filter "DeviceID='$systemDrive'"
  $spooler = Get-Service -Name Spooler -ErrorAction SilentlyContinue
  $serviceState = 'missing'
  if ($null -ne $spooler) { $serviceState = $spooler.Status.ToString().ToLowerInvariant() }
  $memory = [math]::Round(100 * (1 - ($os.FreePhysicalMemory / $os.TotalVisibleMemorySize)), 1)
  $diskFree = [math]::Round(100 * $disk.FreeSpace / $disk.Size, 1)
  [ordered]@{version=2; observed_at=[DateTime]::UtcNow.ToString('yyyy-MM-ddTHH:mm:ssZ'); memory_used_percent=$memory; memory_total_bytes=[long]$os.TotalVisibleMemorySize * 1024; memory_available_bytes=[long]$os.FreePhysicalMemory * 1024; system_disk_free_percent=$diskFree; spooler=$serviceState} | ConvertTo-Json -Compress
  exit 0
} catch { 'Health checks could not complete.'; exit 1 }
PS;
    if ($recipe === 'health' || $recipe === 'spooler_verify' || $recipe === 'temp_verify') {
        return ['title'=>$recipe === 'spooler_verify' ? 'Print service verification' : 'Computer health check',
            'impact'=>'Reads memory, system-disk space and the print service. It does not change settings or read your files.',
            'script'=>$probe];
    }
    if ($recipe === 'spooler_restart') {
        require_once __DIR__.'/script_catalog.php';
        foreach (mp_builtin_script_catalog() as $entry) {
            if ($entry['key'] === 'fix_restart_spooler') return ['title'=>'Restart the Windows print service',
                'impact'=>'Printing pauses while the service restarts. Pending print jobs are preserved. There is no automatic rollback. Two later health checks verify the service; you still need to confirm that printing works.',
                'script'=>$entry['body']];
        }
    }
    throw new InvalidArgumentException('Unreviewed customer recipe');
}

function mp_co_temp_result(array $job,int $now,string $kind): ?array
{
    if(($job['status']??'')!=='done'||(string)($job['exit_code']??'')!=='0'||!is_string($job['output']??null)||strlen($job['output'])>2048)return null;
    try{$r=json_decode(trim($job['output']),true,4,JSON_THROW_ON_ERROR);}catch(JsonException){return null;}
    $keys=$kind==='temp_preview'?['version','kind','observed_at','cutoff','manifest_sha256','eligible_files','eligible_bytes','bounded']:['version','kind','observed_at','manifest_sha256','deleted_files','deleted_bytes','skipped_files'];
    if(!is_array($r)||!suite_revocation_exact_keys($r,$keys)||$r['version']!==1||$r['kind']!==$kind||!is_string($r['manifest_sha256'])||!preg_match('/^[a-f0-9]{64}$/D',$r['manifest_sha256']))return null;
    $observed=is_string($r['observed_at'])&&preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D',$r['observed_at'])?strtotime($r['observed_at']):false;$picked=strtotime((string)($job['picked_at']??'').' UTC');
    if($observed===false||$picked===false||$observed<$now-300||$observed>$now+30||$observed<$picked-30)return null;
    foreach(($kind==='temp_preview'?['eligible_files'=>200,'eligible_bytes'=>268435456]:['deleted_files'=>200,'deleted_bytes'=>268435456,'skipped_files'=>5200]) as $key=>$max)if(!is_int($r[$key])||$r[$key]<0||$r[$key]>$max)return null;
    if($kind==='temp_preview'){
        if(!is_string($r['cutoff'])||!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D',$r['cutoff'])||!is_bool($r['bounded']))return null;
        $cutoff=strtotime($r['cutoff']);if($cutoff===false||$cutoff>$now-7*86400+30||$cutoff<$now-8*86400)return null;
    }
    return $r;
}

/** Agent output is untrusted data. Project only a complete, fresh, bounded numeric result. */
function mp_co_probe_result(array $job, int $now): ?array
{
    if (($job['status'] ?? '') !== 'done' || (string)($job['exit_code'] ?? '') !== '0'
        || !is_string($job['output'] ?? null) || strlen($job['output']) > 2048) return null;
    try { $r=json_decode(trim($job['output']),true,4,JSON_THROW_ON_ERROR); } catch (JsonException) { return null; }
    $keys=['version','observed_at','memory_used_percent','system_disk_free_percent','spooler'];
    if(($r['version']??null)===2)$keys=array_merge($keys,['memory_total_bytes','memory_available_bytes']);
    if (!is_array($r) || !suite_revocation_exact_keys($r,$keys)
        || !in_array($r['version'],[1,2],true) || !is_string($r['observed_at'])
        || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$/D',$r['observed_at'])
        || !in_array($r['spooler'],['running','stopped','startpending','stoppending','paused','pausepending','continuepending','missing'],true)) return null;
    $observed=strtotime($r['observed_at']); $picked=strtotime((string)($job['picked_at'] ?? '').' UTC');
    if ($observed===false || $picked===false || $observed < $now-300 || $observed > $now+30 || $observed < $picked-30) return null;
    foreach (['memory_used_percent','system_disk_free_percent'] as $key) {
        if ((!is_int($r[$key]) && !is_float($r[$key])) || !is_finite((float)$r[$key]) || $r[$key]<0 || $r[$key]>100) return null;
    }
    if($r['version']===2&&(!is_int($r['memory_total_bytes'])||!is_int($r['memory_available_bytes'])
        ||$r['memory_total_bytes']<=0||$r['memory_total_bytes']>1125899906842624
        ||$r['memory_available_bytes']<0||$r['memory_available_bytes']>$r['memory_total_bytes']))return null;
    return $r;
}
