<?php
/** Closed reviewed recipes. Neither customer text nor model output becomes a command. */
declare(strict_types=1);

function mp_co_recipe(string $recipe): array
{
    $probe = <<<'PS'
$ErrorActionPreference = 'Stop'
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
  [ordered]@{version=1; observed_at=[DateTime]::UtcNow.ToString('yyyy-MM-ddTHH:mm:ssZ'); memory_used_percent=$memory; system_disk_free_percent=$diskFree; spooler=$serviceState} | ConvertTo-Json -Compress
  exit 0
} catch { 'Health checks could not complete.'; exit 1 }
PS;
    if ($recipe === 'health' || $recipe === 'spooler_verify') {
        return ['title'=>$recipe === 'health' ? 'Computer health check' : 'Print service verification',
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

/** Agent output is untrusted data. Project only a complete, fresh, bounded numeric result. */
function mp_co_probe_result(array $job, int $now): ?array
{
    if (($job['status'] ?? '') !== 'done' || (string)($job['exit_code'] ?? '') !== '0'
        || !is_string($job['output'] ?? null) || strlen($job['output']) > 2048) return null;
    try { $r=json_decode(trim($job['output']),true,4,JSON_THROW_ON_ERROR); } catch (JsonException) { return null; }
    if (!is_array($r) || !suite_revocation_exact_keys($r,['version','observed_at','memory_used_percent','system_disk_free_percent','spooler'])
        || $r['version'] !== 1 || !is_string($r['observed_at'])
        || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$/D',$r['observed_at'])
        || !in_array($r['spooler'],['running','stopped','startpending','stoppending','paused','pausepending','continuepending','missing'],true)) return null;
    $observed=strtotime($r['observed_at']); $picked=strtotime((string)($job['picked_at'] ?? '').' UTC');
    if ($observed===false || $picked===false || $observed < $now-300 || $observed > $now+30 || $observed < $picked-30) return null;
    foreach (['memory_used_percent','system_disk_free_percent'] as $key) {
        if ((!is_int($r[$key]) && !is_float($r[$key])) || !is_finite((float)$r[$key]) || $r[$key]<0 || $r[$key]>100) return null;
    }
    return $r;
}
