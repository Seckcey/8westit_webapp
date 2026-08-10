<?php
/**
 * Milepost — Script Library v1.1: the BUILT-IN SCRIPT CATALOG (code-defined, import-on-demand).
 *
 * A curated, versioned catalog of common operational scripts, defined HERE in code (the repository is
 * the source of truth — the future shared/multitenant "global library"), and imported into the database
 * script library only by an explicit admin action on script_catalog.php.
 *
 * HARD BOUNDARIES (mirror Phase 4A containment — see docs/SCRIPT_LIBRARY_V1_CATALOG.md):
 *   • The catalog is READ-ONLY at runtime: nothing here executes a script, enqueues a job, or contacts
 *     an agent. Import creates/updates rows in `scripts` ONLY.
 *   • Import NEVER touches `script_schedules`, `automations`, `jobs`, or any `is_enabled` column, and
 *     never calls a toggle/dispatch function. An imported script is inert library content; running or
 *     scheduling it goes through the existing, separately-gated surfaces.
 *   • Catalog entries are HUMAN-AUTHORED: imports set generated_by_ai=0 and ai_review_status='none'.
 *     `review_required` is still set for medium/high-risk entries (same policy the AI path applies).
 *   • Execution context every body is written for: the agent runs as SYSTEM, non-interactive
 *     (PowerShell via stdin, `-NoProfile -NonInteractive`), with a HARD 5-MINUTE timeout (JobRunner.cs).
 *     Long-running operations (SFC, DISM, AV scans) are launched DETACHED and report "started".
 *
 * The `scripts` table has no category column, so the category lives in the entry (for the import UI)
 * and in the imported name's prefix ("Maintenance — …"), which also groups the library list naturally.
 *
 * All pure helpers below take explicit inputs so they are exhaustively testable without a database;
 * only mp_catalog_import() touches a PDO, and it takes the PDO as a parameter for the same reason.
 *
 * PHASE 7 / T-1. `scripts` is a tenant-scoped table, so mp_catalog_import()'s two statements go
 * through the tenancy seam (tenant_prepare(), lib/tenancy.php). This file still requires NOTHING —
 * a require of tenancy.php would pull bootstrap.php in behind it and end the no-database property
 * above. Its one production caller, public/script_catalog.php, loads lib/auth.php (which requires
 * tenancy.php) long before it calls in here. A future caller that does not gets a loud
 * undefined-function fatal, which is the intended failure — never a silent unscoped write.
 */
declare(strict_types=1);

/** Category keys → display labels, in display order. */
function mp_catalog_categories(): array
{
    return [
        'maintenance' => 'Maintenance & cleanup',
        'diagnostics' => 'Diagnostics & info',
        'remediation' => 'Remediation & repair',
        'security'    => 'Security & compliance',
    ];
}

/**
 * The built-in catalog. Each entry: key (stable identifier), category, name (unique, ≤160, prefixed),
 * language ('powershell'|'cmd'), risk_level ('low'|'medium'|'high' — declared honestly; the 4A.5 safety
 * audit independently re-derives signals from the body and deliberately over-flags), description (≤500),
 * body. PURE — no I/O, no config, no database.
 */
function mp_builtin_script_catalog(): array
{
    return [

        /* ══ Maintenance & cleanup ══════════════════════════════════════════════════════════════ */

        [
            'key' => 'maint_clear_temp', 'category' => 'maintenance',
            'name' => 'Maintenance — Clear temp files',
            'language' => 'powershell', 'risk_level' => 'medium',
            'description' => 'Deletes files older than 24 hours from C:\Windows\Temp and every local user profile\'s Temp folder. Files in use are skipped silently. Reports the space reclaimed.',
            'body' => <<<'PS'
$ErrorActionPreference = 'SilentlyContinue'
$cutoff = (Get-Date).AddHours(-24)
$targets = @("$env:SystemRoot\Temp")
Get-ChildItem 'C:\Users' -Directory | ForEach-Object {
  $t = Join-Path $_.FullName 'AppData\Local\Temp'
  if (Test-Path $t) { $targets += $t }
}
$freed = 0L; $failed = 0
foreach ($dir in $targets) {
  Get-ChildItem $dir -Recurse -Force -File | Where-Object { $_.LastWriteTime -lt $cutoff } | ForEach-Object {
    $len = $_.Length
    Remove-Item $_.FullName -Force
    if ($?) { $freed += $len } else { $failed++ }
  }
}
"Temp cleanup complete."
"Space reclaimed : {0:N1} MB" -f ($freed / 1MB)
"Files skipped (in use/locked): $failed"
exit 0
PS,
        ],
        [
            'key' => 'maint_flush_dns', 'category' => 'maintenance',
            'name' => 'Maintenance — Flush DNS cache',
            'language' => 'powershell', 'risk_level' => 'low',
            'description' => 'Clears the local DNS resolver cache. Safe, instant; fixes stale-record name-resolution issues.',
            'body' => <<<'PS'
Clear-DnsClientCache
if ($?) { "DNS client cache flushed."; exit 0 } else { "Failed to flush DNS cache."; exit 1 }
PS,
        ],
        [
            'key' => 'maint_empty_recycle_bin', 'category' => 'maintenance',
            'name' => 'Maintenance — Empty Recycle Bin (all drives)',
            'language' => 'powershell', 'risk_level' => 'medium',
            'description' => 'Permanently empties the Recycle Bin on every drive for all users. Irreversible for the deleted items.',
            'body' => <<<'PS'
$ErrorActionPreference = 'SilentlyContinue'
$before = (Get-ChildItem 'C:\$Recycle.Bin' -Recurse -Force -File | Measure-Object -Sum Length).Sum
Clear-RecycleBin -Force
"Recycle Bin emptied on all drives."
if ($before) { "Approximate space reclaimed: {0:N1} MB" -f ($before / 1MB) }
exit 0
PS,
        ],
        [
            'key' => 'maint_reset_wu_cache', 'category' => 'maintenance',
            'name' => 'Maintenance — Reset Windows Update cache',
            'language' => 'powershell', 'risk_level' => 'medium',
            'description' => 'Stops the Windows Update services, deletes the SoftwareDistribution download cache, and restarts the services. Fixes many stuck-download / repeated-failure update conditions. Pending downloads restart from scratch.',
            'body' => <<<'PS'
$ErrorActionPreference = 'Stop'
$svcs = 'wuauserv','bits','cryptsvc'
try {
  foreach ($s in $svcs) { Stop-Service $s -Force -ErrorAction SilentlyContinue }
  $cache = "$env:SystemRoot\SoftwareDistribution\Download"
  if (Test-Path $cache) {
    $size = (Get-ChildItem $cache -Recurse -Force -File -ErrorAction SilentlyContinue | Measure-Object -Sum Length).Sum
    Remove-Item "$cache\*" -Recurse -Force -ErrorAction SilentlyContinue
    "Update download cache cleared ({0:N1} MB)." -f ($size / 1MB)
  } else { "Update download cache folder not present." }
} finally {
  foreach ($s in $svcs) { Start-Service $s -ErrorAction SilentlyContinue }
}
$down = $svcs | Where-Object { (Get-Service $_).Status -ne 'Running' }
if ($down) { "WARNING: not running after restart: $($down -join ', ')"; exit 1 }
"Windows Update services restarted."
exit 0
PS,
        ],
        [
            'key' => 'maint_component_cleanup', 'category' => 'maintenance',
            'name' => 'Maintenance — Component store cleanup (WinSxS)',
            'language' => 'powershell', 'risk_level' => 'medium',
            'description' => 'Starts DISM StartComponentCleanup DETACHED (it commonly runs 10–30 minutes, beyond the agent\'s 5-minute job window) to reclaim WinSxS disk space. Reports "started"; results land in the DISM log.',
            'body' => <<<'PS'
$log = "$env:SystemRoot\Temp\milepost-componentcleanup.log"
$p = Start-Process -FilePath dism.exe -ArgumentList '/Online','/Cleanup-Image','/StartComponentCleanup' `
     -WindowStyle Hidden -RedirectStandardOutput $log -PassThru
if ($p) {
  "DISM StartComponentCleanup STARTED (detached, PID $($p.Id))."
  "It typically runs 10-30 minutes. Output: $log (and %WinDir%\Logs\DISM\dism.log)."
  exit 0
}
"Failed to start DISM."; exit 1
PS,
        ],
        [
            'key' => 'maint_clear_browser_caches', 'category' => 'maintenance',
            'name' => 'Maintenance — Clear Edge/Chrome browser caches',
            'language' => 'powershell', 'risk_level' => 'medium',
            'description' => 'Deletes the HTTP cache folders (Cache/Code Cache only — never cookies, history, or passwords) for Edge and Chrome across all local user profiles. Browsers in use may hold locks; locked files are skipped.',
            'body' => <<<'PS'
$ErrorActionPreference = 'SilentlyContinue'
$freed = 0L
$rel = @(
  'AppData\Local\Microsoft\Edge\User Data\*\Cache\Cache_Data',
  'AppData\Local\Microsoft\Edge\User Data\*\Code Cache',
  'AppData\Local\Google\Chrome\User Data\*\Cache\Cache_Data',
  'AppData\Local\Google\Chrome\User Data\*\Code Cache'
)
foreach ($u in (Get-ChildItem 'C:\Users' -Directory)) {
  foreach ($r in $rel) {
    foreach ($dir in (Resolve-Path (Join-Path $u.FullName $r))) {
      $files = Get-ChildItem $dir.Path -Recurse -Force -File
      $freed += ($files | Measure-Object -Sum Length).Sum
      $files | Remove-Item -Force
    }
  }
}
"Browser cache cleanup complete (cookies/history/passwords untouched)."
"Approximate space reclaimed: {0:N1} MB" -f ($freed / 1MB)
exit 0
PS,
        ],
        [
            'key' => 'maint_restart_wu_services', 'category' => 'maintenance',
            'name' => 'Maintenance — Restart Windows Update services',
            'language' => 'powershell', 'risk_level' => 'medium',
            'description' => 'Restarts wuauserv, BITS, and cryptsvc without clearing any cache. A lighter first step than the full cache reset.',
            'body' => <<<'PS'
$fail = @()
foreach ($s in 'wuauserv','bits','cryptsvc') {
  Restart-Service $s -Force -ErrorAction SilentlyContinue
  $st = (Get-Service $s).Status
  "$s : $st"
  if ($st -ne 'Running') { $fail += $s }
}
if ($fail) { "FAILED to reach Running: $($fail -join ', ')"; exit 1 }
"All Windows Update services restarted."
exit 0
PS,
        ],
        [
            'key' => 'maint_time_resync', 'category' => 'maintenance',
            'name' => 'Maintenance — Force time resynchronization',
            'language' => 'powershell', 'risk_level' => 'low',
            'description' => 'Forces a Windows Time service resync (w32tm /resync). Fixes Kerberos/TLS failures caused by clock drift. Starts the time service first if stopped.',
            'body' => <<<'PS'
if ((Get-Service w32time).Status -ne 'Running') { Start-Service w32time; Start-Sleep -Seconds 2 }
$out = w32tm /resync /force 2>&1
$out
w32tm /query /status 2>&1 | Select-String 'Source|Last Successful Sync'
if ($LASTEXITCODE -eq 0) { "Time resync completed."; exit 0 }
"Time resync FAILED (exit $LASTEXITCODE)."; exit 1
PS,
        ],
        [
            'key' => 'maint_gpupdate', 'category' => 'maintenance',
            'name' => 'Maintenance — Force Group Policy update',
            'language' => 'powershell', 'risk_level' => 'low',
            'description' => 'Runs gpupdate /force for the computer (machine policy; user policy needs an interactive session). Domain-joined machines only; harmless elsewhere.',
            'body' => <<<'PS'
$out = gpupdate /target:computer /force 2>&1
$out
if ($LASTEXITCODE -eq 0) { "Machine Group Policy refreshed."; exit 0 }
"gpupdate exited $LASTEXITCODE."; exit 1
PS,
        ],
        [
            'key' => 'maint_clear_print_queue', 'category' => 'maintenance',
            'name' => 'Maintenance — Clear print queue',
            'language' => 'powershell', 'risk_level' => 'medium',
            'description' => 'Stops the Print Spooler, deletes every queued job file, and restarts the spooler. All users\' pending print jobs are discarded.',
            'body' => <<<'PS'
$ErrorActionPreference = 'SilentlyContinue'
Stop-Service Spooler -Force
$q = "$env:SystemRoot\System32\spool\PRINTERS"
$n = (Get-ChildItem $q -File | Measure-Object).Count
Remove-Item "$q\*" -Force
Start-Service Spooler
if ((Get-Service Spooler).Status -eq 'Running') { "Print queue cleared ($n job file(s) removed); spooler running."; exit 0 }
"Spooler FAILED to restart after clearing the queue."; exit 1
PS,
        ],

        /* ══ Diagnostics & info (read-only) ══════════════════════════════════════════════════════ */

        [
            'key' => 'diag_system_health', 'category' => 'diagnostics',
            'name' => 'Diagnostics — System health report',
            'language' => 'powershell', 'risk_level' => 'low',
            'description' => 'Read-only snapshot: OS/build, uptime, CPU load, memory pressure, per-volume free space, and the top 5 processes by CPU and by memory. Changes nothing.',
            'body' => <<<'PS'
$os = Get-CimInstance Win32_OperatingSystem
"=== System ==="
"Host          : $env:COMPUTERNAME"
"OS            : $($os.Caption) (build $($os.BuildNumber))"
"Last boot     : $($os.LastBootUpTime)  (uptime: $((Get-Date) - $os.LastBootUpTime))"
"=== CPU / Memory ==="
"CPU load      : $((Get-CimInstance Win32_Processor | Measure-Object -Average LoadPercentage).Average)%"
"Memory        : {0:N1} GB free of {1:N1} GB ({2:N0}% used)" -f ($os.FreePhysicalMemory/1MB), ($os.TotalVisibleMemorySize/1MB), (100 - 100*$os.FreePhysicalMemory/$os.TotalVisibleMemorySize)
"=== Volumes ==="
Get-Volume | Where-Object DriveLetter | ForEach-Object {
  "{0}: {1,8:N1} GB free of {2,8:N1} GB" -f $_.DriveLetter, ($_.SizeRemaining/1GB), ($_.Size/1GB)
}
"=== Top 5 by CPU ==="
Get-Process | Sort-Object CPU -Descending | Select-Object -First 5 | ForEach-Object { "{0,-30} CPU(s): {1,10:N1}" -f $_.ProcessName, $_.CPU }
"=== Top 5 by memory ==="
Get-Process | Sort-Object WorkingSet64 -Descending | Select-Object -First 5 | ForEach-Object { "{0,-30} {1,8:N0} MB" -f $_.ProcessName, ($_.WorkingSet64/1MB) }
exit 0
PS,
        ],
        [
            'key' => 'diag_disk_space', 'category' => 'diagnostics',
            'name' => 'Diagnostics — Disk space usage report',
            'language' => 'powershell', 'risk_level' => 'low',
            'description' => 'Read-only: per-volume usage plus the 15 largest first-level folders under C:\ (and their sizes), and common space hogs (temp, update cache, recycle bin, shadow storage). Bounded scan; changes nothing. When run on a schedule, any fixed volume over 10 GB with under 10% free prints the MP-ALERT: marker, which opens an alert (and via Phase 8.1 a Safeharbor ticket) until a clean run resolves it.',
            'body' => <<<'PS'
$ErrorActionPreference = 'SilentlyContinue'
"=== Volumes ==="
Get-Volume | Where-Object DriveLetter | ForEach-Object {
  "{0}: {1,8:N1} GB free / {2,8:N1} GB ({3:N0}% free)" -f $_.DriveLetter, ($_.SizeRemaining/1GB), ($_.Size/1GB), (100*$_.SizeRemaining/[math]::Max(1,$_.Size))
}
$low = @(Get-Volume | Where-Object { $_.DriveLetter -and $_.DriveType -eq 'Fixed' -and $_.Size -gt 10GB } | ForEach-Object {
  $pct = 100*$_.SizeRemaining/[math]::Max(1,$_.Size)
  if ($pct -lt 10) { "{0}: {1:N1}% free ({2:N1} GB of {3:N0} GB)" -f $_.DriveLetter, $pct, ($_.SizeRemaining/1GB), ($_.Size/1GB) }
})
if ($low.Count -gt 0) { "LOW DISK SPACE: $($low -join '; ')"; "MP-ALERT: Low disk space — $($low -join '; ')" }
"=== Largest top-level folders on C:\ ==="
Get-ChildItem 'C:\' -Directory -Force | ForEach-Object {
  $sz = (Get-ChildItem $_.FullName -Recurse -Force -File | Measure-Object -Sum Length).Sum
  if (-not $sz) { $sz = 0 }
  [pscustomobject]@{ Folder = $_.FullName; GB = [math]::Round($sz/1GB, 2) }
} | Sort-Object GB -Descending | Select-Object -First 15 | ForEach-Object { "{0,-40} {1,8:N2} GB" -f $_.Folder, $_.GB }
"=== Known space hogs ==="
foreach ($p in "$env:SystemRoot\Temp", "$env:SystemRoot\SoftwareDistribution\Download", 'C:\$Recycle.Bin') {
  $sz = (Get-ChildItem $p -Recurse -Force -File | Measure-Object -Sum Length).Sum
  if (-not $sz) { $sz = 0 }
  "{0,-45} {1,8:N1} MB" -f $p, ($sz/1MB)
}
vssadmin list shadowstorage 2>&1 | Select-String 'Used|Allocated' | ForEach-Object { $_.Line.Trim() }
exit 0
PS,
        ],
        [
            'key' => 'diag_network', 'category' => 'diagnostics',
            'name' => 'Diagnostics — Network connectivity report',
            'language' => 'powershell', 'risk_level' => 'low',
            'description' => 'Read-only: active adapter config (IP, gateway, DNS), gateway/8.8.8.8 ping, and DNS resolution test. No configuration is changed.',
            'body' => <<<'PS'
$ErrorActionPreference = 'SilentlyContinue'
"=== Active adapters ==="
Get-NetIPConfiguration | Where-Object { $_.NetAdapter.Status -eq 'Up' } | ForEach-Object {
  "Adapter : $($_.InterfaceAlias)"
  "  IPv4    : $($_.IPv4Address.IPAddress -join ', ')"
  "  Gateway : $($_.IPv4DefaultGateway.NextHop -join ', ')"
  "  DNS     : $(($_.DNSServer | Where-Object AddressFamily -eq 2).ServerAddresses -join ', ')"
}
"=== Reachability ==="
$gw = (Get-NetRoute -DestinationPrefix '0.0.0.0/0' | Select-Object -First 1).NextHop
foreach ($t in @($gw, '8.8.8.8') | Where-Object { $_ }) {
  $r = Test-Connection $t -Count 2 -Quiet
  "{0,-16} : {1}" -f $t, ($(if ($r) {'REACHABLE'} else {'UNREACHABLE'}))
}
"=== DNS resolution ==="
$d = Resolve-DnsName 'www.microsoft.com' -Type A
if ($d) { "www.microsoft.com resolves ($(($d | Where-Object IPAddress | Select-Object -First 2).IPAddress -join ', '))" }
else    { "DNS resolution FAILED for www.microsoft.com" }
exit 0
PS,
        ],
        [
            'key' => 'diag_pending_reboot', 'category' => 'diagnostics',
            'name' => 'Diagnostics — Pending reboot check',
            'language' => 'powershell', 'risk_level' => 'low',
            'description' => 'Read-only: checks the standard registry indicators (CBS RebootPending, Windows Update RebootRequired, pending file renames, pending computer rename) and reports whether a reboot is pending. Reads only; never reboots. When run on a schedule, a pending reboot prints the MP-ALERT: marker, which opens an alert (and via Phase 8.1 a Safeharbor ticket) until a clean run resolves it.',
            'body' => <<<'PS'
$ErrorActionPreference = 'SilentlyContinue'
$reasons = @()
if (Test-Path 'HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Component Based Servicing\RebootPending') { $reasons += 'Component Based Servicing' }
if (Test-Path 'HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\WindowsUpdate\Auto Update\RebootRequired') { $reasons += 'Windows Update' }
if (Get-ItemProperty 'HKLM:\SYSTEM\CurrentControlSet\Control\Session Manager' -Name PendingFileRenameOperations) { $reasons += 'Pending file renames' }
$an = (Get-ItemProperty 'HKLM:\SYSTEM\CurrentControlSet\Control\ComputerName\ActiveComputerName').ComputerName
$cn = (Get-ItemProperty 'HKLM:\SYSTEM\CurrentControlSet\Control\ComputerName\ComputerName').ComputerName
if ($an -and $cn -and $an -ne $cn) { $reasons += "Computer rename ($an -> $cn)" }
if ($reasons) { "REBOOT PENDING. Reasons: $($reasons -join '; ')"; "MP-ALERT: Reboot pending — $($reasons -join '; ')"; exit 0 }
"No reboot pending."
exit 0
PS,
        ],
        [
            'key' => 'diag_eventlog_errors', 'category' => 'diagnostics',
            'name' => 'Diagnostics — Event log error summary (24h)',
            'language' => 'powershell', 'risk_level' => 'low',
            'description' => 'Read-only: summarizes Error and Critical events from the System and Application logs over the last 24 hours, grouped by source, with the 10 most recent messages. When run on a schedule, any Critical event, or 25+ Error/Critical events in 24h, prints the MP-ALERT: marker, which opens an alert (and via Phase 8.1 a Safeharbor ticket) until a clean run resolves it.',
            'body' => <<<'PS'
$ErrorActionPreference = 'SilentlyContinue'
$since = (Get-Date).AddHours(-24)
$ev = Get-WinEvent -FilterHashtable @{ LogName = 'System','Application'; Level = 1,2; StartTime = $since }
if (-not $ev) { "No Error/Critical events in System/Application in the last 24 hours."; exit 0 }
"Total Error/Critical events (24h): $($ev.Count)"
$crit = @($ev | Where-Object { $_.Level -eq 1 }).Count
if ($crit -ge 1 -or $ev.Count -ge 25) {
  $top = ($ev | Group-Object ProviderName | Sort-Object Count -Descending | Select-Object -First 1).Name
  "SIGNAL THRESHOLD REACHED: $crit Critical / $($ev.Count) Error+Critical in 24h (top source: $top)"
  "MP-ALERT: Event log errors — $crit Critical, $($ev.Count) total in 24h (top source: $top)"
}
"=== By source ==="
$ev | Group-Object ProviderName | Sort-Object Count -Descending | Select-Object -First 10 | ForEach-Object { "{0,5}  {1}" -f $_.Count, $_.Name }
"=== 10 most recent ==="
$ev | Select-Object -First 10 | ForEach-Object {
  $msg = ($_.Message -split "`n")[0]
  "{0:u}  [{1}] {2}: {3}" -f $_.TimeCreated, $_.LevelDisplayName, $_.ProviderName, $msg
}
exit 0
PS,
        ],
        [
            'key' => 'diag_disk_health', 'category' => 'diagnostics',
            'name' => 'Diagnostics — Physical disk health (SMART)',
            'language' => 'powershell', 'risk_level' => 'low',
            'description' => 'Read-only: physical disk health status plus storage reliability counters (wear, read/write errors, temperature) where the hardware exposes them.',
            'body' => <<<'PS'
$ErrorActionPreference = 'SilentlyContinue'
$bad = 0
foreach ($d in Get-PhysicalDisk) {
  "Disk  : $($d.FriendlyName)  ($([math]::Round($d.Size/1GB)) GB, $($d.MediaType))"
  "  Health: $($d.HealthStatus)   Operational: $($d.OperationalStatus)"
  if ($d.HealthStatus -ne 'Healthy') { $bad++ }
  $r = $d | Get-StorageReliabilityCounter
  if ($r) {
    "  Wear: $($r.Wear)%  Temp: $($r.Temperature)C  ReadErrors(total): $($r.ReadErrorsTotal)  WriteErrors(total): $($r.WriteErrorsTotal)  PowerOnHours: $($r.PowerOnHours)"
  }
}
if ($bad) { "WARNING: $bad disk(s) NOT healthy."; exit 1 }
"All physical disks report Healthy."
exit 0
PS,
        ],
        [
            'key' => 'diag_battery_health', 'category' => 'diagnostics',
            'name' => 'Diagnostics — Battery health',
            'language' => 'powershell', 'risk_level' => 'low',
            'description' => 'Read-only: battery presence, charge level, and design-vs-full-charge capacity (wear) from WMI where exposed. Reports "no battery" on desktops.',
            'body' => <<<'PS'
$ErrorActionPreference = 'SilentlyContinue'
$b = Get-CimInstance Win32_Battery
if (-not $b) { "No battery detected (desktop or unsupported hardware)."; exit 0 }
foreach ($x in $b) {
  "Battery         : $($x.Name)"
  "Status          : $($x.BatteryStatus)  Charge: $($x.EstimatedChargeRemaining)%"
}
$full = (Get-CimInstance -Namespace root\wmi -ClassName BatteryFullChargedCapacity).FullChargedCapacity
$dsgn = (Get-CimInstance -Namespace root\wmi -ClassName BatteryStaticData).DesignedCapacity
if ($full -and $dsgn) {
  "Design capacity : $dsgn mWh"
  "Full-charge cap : $full mWh  (health: {0:N0}% of design)" -f (100 * $full / $dsgn)
} else { "Capacity/wear counters not exposed by this hardware." }
exit 0
PS,
        ],
        [
            'key' => 'diag_wu_status', 'category' => 'diagnostics',
            'name' => 'Diagnostics — Windows Update status',
            'language' => 'powershell', 'risk_level' => 'low',
            'description' => 'Read-only: update service state, last successful search/install times, count of pending updates visible to the Windows Update COM agent, and the 5 most recent installed updates.',
            'body' => <<<'PS'
$ErrorActionPreference = 'SilentlyContinue'
"wuauserv service : $((Get-Service wuauserv).Status)"
$k = 'HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\WindowsUpdate\Auto Update\Results'
"Last detect      : $((Get-ItemProperty "$k\Detect").LastSuccessTime)"
"Last install     : $((Get-ItemProperty "$k\Install").LastSuccessTime)"
try {
  $s = (New-Object -ComObject Microsoft.Update.Session).CreateUpdateSearcher()
  $r = $s.Search("IsInstalled=0 and IsHidden=0 and Type='Software'")
  "Pending software updates: $($r.Updates.Count)"
  foreach ($u in ($r.Updates | Select-Object -First 10)) { "  - $($u.Title)" }
} catch { "Pending-update search unavailable: $($_.Exception.Message)" }
"=== 5 most recent installed hotfixes ==="
Get-HotFix | Sort-Object InstalledOn -Descending | Select-Object -First 5 | ForEach-Object { "{0}  {1}  {2:d}" -f $_.HotFixID, $_.Description, $_.InstalledOn }
exit 0
PS,
        ],
        [
            'key' => 'diag_installed_software', 'category' => 'diagnostics',
            'name' => 'Diagnostics — Installed software list',
            'language' => 'powershell', 'risk_level' => 'low',
            'description' => 'Read-only: installed programs (name, version, publisher, install date) from the machine-wide uninstall registry keys, both 64- and 32-bit views, sorted by name.',
            'body' => <<<'PS'
$ErrorActionPreference = 'SilentlyContinue'
$paths = 'HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall\*',
         'HKLM:\SOFTWARE\WOW6432Node\Microsoft\Windows\CurrentVersion\Uninstall\*'
$apps = Get-ItemProperty $paths |
  Where-Object { $_.DisplayName -and -not $_.SystemComponent } |
  Sort-Object DisplayName -Unique
"Installed programs: $($apps.Count)"
foreach ($a in $apps) {
  "{0,-55} {1,-18} {2,-25} {3}" -f ([string]$a.DisplayName).Substring(0, [math]::Min(55, $a.DisplayName.Length)), $a.DisplayVersion, $a.Publisher, $a.InstallDate
}
exit 0
PS,
        ],
        [
            'key' => 'diag_startup_programs', 'category' => 'diagnostics',
            'name' => 'Diagnostics — Startup programs list',
            'language' => 'powershell', 'risk_level' => 'low',
            'description' => 'Read-only: programs launched at logon — machine and per-user Run keys plus Startup folders. Useful for slow-boot triage.',
            'body' => <<<'PS'
$ErrorActionPreference = 'SilentlyContinue'
"=== Machine Run keys ==="
foreach ($k in 'HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Run', 'HKLM:\SOFTWARE\WOW6432Node\Microsoft\Windows\CurrentVersion\Run') {
  $p = Get-ItemProperty $k
  if ($p) { $p.PSObject.Properties | Where-Object { $_.Name -notlike 'PS*' } | ForEach-Object { "  {0,-30} {1}" -f $_.Name, $_.Value } }
}
"=== Per-user Run keys (loaded hives) ==="
foreach ($sid in (Get-ChildItem Registry::HKEY_USERS | Where-Object { $_.Name -match 'S-1-5-21' -and $_.Name -notmatch '_Classes' })) {
  $p = Get-ItemProperty "Registry::$($sid.Name)\SOFTWARE\Microsoft\Windows\CurrentVersion\Run"
  if ($p) { "  [$($sid.PSChildName)]"; $p.PSObject.Properties | Where-Object { $_.Name -notlike 'PS*' } | ForEach-Object { "    {0,-28} {1}" -f $_.Name, $_.Value } }
}
"=== Startup folders ==="
foreach ($d in "$env:ProgramData\Microsoft\Windows\Start Menu\Programs\Startup") {
  Get-ChildItem $d -File | ForEach-Object { "  $($_.FullName)" }
}
Get-ChildItem 'C:\Users\*\AppData\Roaming\Microsoft\Windows\Start Menu\Programs\Startup\*' -File | ForEach-Object { "  $($_.FullName)" }
exit 0
PS,
        ],
        [
            'key' => 'diag_service_health', 'category' => 'diagnostics',
            'name' => 'Diagnostics — Auto-start services not running',
            'language' => 'powershell', 'risk_level' => 'low',
            'description' => 'Read-only: lists Automatic services that are currently stopped (excluding Trigger-Start and delayed-start-idle cases where possible). A quick "what silently died" check.',
            'body' => <<<'PS'
$ErrorActionPreference = 'SilentlyContinue'
$stopped = Get-CimInstance Win32_Service | Where-Object { $_.StartMode -eq 'Auto' -and $_.State -ne 'Running' -and $_.DelayedAutoStart -ne $true }
if (-not $stopped) { "All non-delayed Automatic services are running."; exit 0 }
"Automatic services NOT running: $((@($stopped)).Count)"
foreach ($s in $stopped) { "  {0,-40} {1,-10} (exit code {2})" -f $s.Name, $s.State, $s.ExitCode }
exit 0
PS,
        ],
        [
            'key' => 'diag_boot_history', 'category' => 'diagnostics',
            'name' => 'Diagnostics — Boot & shutdown history',
            'language' => 'powershell', 'risk_level' => 'low',
            'description' => 'Read-only: the last 15 boot/shutdown events (event IDs 6005/6006/6008/41), flagging unexpected shutdowns and kernel-power events. Crash-loop and power-issue triage.',
            'body' => <<<'PS'
$ErrorActionPreference = 'SilentlyContinue'
$ev = Get-WinEvent -FilterHashtable @{ LogName='System'; Id=6005,6006,6008,41 } -MaxEvents 15
if (-not $ev) { "No boot/shutdown events found."; exit 0 }
$label = @{ 6005='BOOT (event log started)'; 6006='CLEAN SHUTDOWN'; 6008='UNEXPECTED SHUTDOWN'; 41='KERNEL-POWER (lost power / crashed)' }
foreach ($e in $ev) { "{0:u}  {1}" -f $e.TimeCreated, $label[[int]$e.Id] }
$bad = @($ev | Where-Object { $_.Id -in 6008, 41 }).Count
if ($bad) { "NOTE: $bad unexpected shutdown/kernel-power event(s) in this window." }
exit 0
PS,
        ],

        /* ══ Remediation & repair ═══════════════════════════════════════════════════════════════ */

        [
            'key' => 'fix_restart_spooler', 'category' => 'remediation',
            'name' => 'Repair — Restart Print Spooler',
            'language' => 'powershell', 'risk_level' => 'medium',
            'description' => 'Restarts the Print Spooler service (jobs in the queue are preserved). The first fix for "can\'t print" tickets. Use "Clear print queue" instead if jobs are stuck.',
            'body' => <<<'PS'
Restart-Service Spooler -Force -ErrorAction SilentlyContinue
Start-Sleep -Seconds 2
$st = (Get-Service Spooler).Status
"Print Spooler: $st"
if ($st -eq 'Running') { exit 0 } else { "Spooler did not reach Running."; exit 1 }
PS,
        ],
        [
            'key' => 'fix_network_reset', 'category' => 'remediation',
            'name' => 'Repair — Network stack reset (release/renew + flush)',
            'language' => 'powershell', 'risk_level' => 'medium',
            'description' => 'Releases and renews DHCP on all adapters, flushes DNS, and re-registers DNS. Brief connectivity blip while the lease renews. (Winsock/IP-stack reset is deliberately excluded — it needs a reboot and is riskier.)',
            'body' => <<<'PS'
$ErrorActionPreference = 'SilentlyContinue'
"Releasing DHCP leases..."; ipconfig /release | Out-Null
Start-Sleep -Seconds 2
"Renewing DHCP leases...";  ipconfig /renew  | Out-Null
Clear-DnsClientCache
Register-DnsClient
Start-Sleep -Seconds 3
$ok = Test-Connection 8.8.8.8 -Count 2 -Quiet
Get-NetIPConfiguration | Where-Object { $_.NetAdapter.Status -eq 'Up' } | ForEach-Object {
  "{0}: {1} (gw {2})" -f $_.InterfaceAlias, ($_.IPv4Address.IPAddress -join ','), ($_.IPv4DefaultGateway.NextHop -join ',')
}
if ($ok) { "Network reset complete; internet REACHABLE."; exit 0 }
"Network reset complete but 8.8.8.8 is UNREACHABLE - investigate further."; exit 1
PS,
        ],
        [
            'key' => 'fix_sfc_scan', 'category' => 'remediation',
            'name' => 'Repair — System File Checker (SFC) scan',
            'language' => 'powershell', 'risk_level' => 'medium',
            'description' => 'Starts "sfc /scannow" DETACHED (it commonly runs 10–30 minutes, beyond the agent\'s 5-minute job window). Reports "started"; check results afterwards in the CBS log or the event log.',
            'body' => <<<'PS'
$log = "$env:SystemRoot\Temp\milepost-sfc.log"
$p = Start-Process -FilePath "$env:SystemRoot\System32\sfc.exe" -ArgumentList '/scannow' `
     -WindowStyle Hidden -RedirectStandardOutput $log -PassThru
if ($p) {
  "SFC /scannow STARTED (detached, PID $($p.Id))."
  "Typical duration 10-30 min. Results: $log and %WinDir%\Logs\CBS\CBS.log."
  exit 0
}
"Failed to start SFC."; exit 1
PS,
        ],
        [
            'key' => 'fix_dism_restorehealth', 'category' => 'remediation',
            'name' => 'Repair — DISM RestoreHealth (component store repair)',
            'language' => 'powershell', 'risk_level' => 'medium',
            'description' => 'Starts "DISM /Online /Cleanup-Image /RestoreHealth" DETACHED (often 15–45 minutes; may download repair source from Windows Update). Run when SFC reports unrepairable corruption; re-run SFC after it completes.',
            'body' => <<<'PS'
$log = "$env:SystemRoot\Temp\milepost-dism-restorehealth.log"
$p = Start-Process -FilePath dism.exe -ArgumentList '/Online','/Cleanup-Image','/RestoreHealth' `
     -WindowStyle Hidden -RedirectStandardOutput $log -PassThru
if ($p) {
  "DISM RestoreHealth STARTED (detached, PID $($p.Id))."
  "Typical duration 15-45 min. Output: $log and %WinDir%\Logs\DISM\dism.log."
  exit 0
}
"Failed to start DISM."; exit 1
PS,
        ],
        [
            'key' => 'fix_restart_wmi', 'category' => 'remediation',
            'name' => 'Repair — Restart WMI service',
            'language' => 'powershell', 'risk_level' => 'high',
            'description' => 'Restarts Windows Management Instrumentation (winmgmt) and the dependent services it takes down with it. Fixes broken monitoring/inventory on the device. HIGH impact: brief disruption to everything that queries WMI (including this agent\'s own inventory).',
            'body' => <<<'PS'
$ErrorActionPreference = 'SilentlyContinue'
$deps = (Get-Service winmgmt).DependentServices | Where-Object Status -eq 'Running'
"Dependent services that will restart: $(($deps.Name -join ', ') -replace '^$','(none)')"
Restart-Service winmgmt -Force
Start-Sleep -Seconds 3
foreach ($d in $deps) { Start-Service $d.Name }
Start-Sleep -Seconds 2
$st = (Get-Service winmgmt).Status
"winmgmt: $st"
foreach ($d in $deps) { "  {0,-30} {1}" -f $d.Name, (Get-Service $d.Name).Status }
if ($st -eq 'Running') { "WMI restarted."; exit 0 } else { "WMI did NOT reach Running."; exit 1 }
PS,
        ],
        [
            'key' => 'fix_reset_bits', 'category' => 'remediation',
            'name' => 'Repair — Clear stuck BITS transfer jobs',
            'language' => 'powershell', 'risk_level' => 'medium',
            'description' => 'Cancels every queued/errored BITS transfer job (they re-create on demand) and restarts the BITS service. Fixes stuck Windows Update / Defender-signature downloads.',
            'body' => <<<'PS'
$ErrorActionPreference = 'SilentlyContinue'
$jobs = Get-BitsTransfer -AllUsers
"BITS jobs found: $((@($jobs)).Count)"
$jobs | ForEach-Object { "  [{0}] {1}" -f $_.JobState, $_.DisplayName; $_ | Remove-BitsTransfer }
Restart-Service bits -Force
Start-Sleep -Seconds 2
$st = (Get-Service bits).Status
"BITS service: $st"
if ($st -eq 'Running') { "BITS queue cleared and service restarted."; exit 0 }
"BITS did not reach Running."; exit 1
PS,
        ],
        [
            'key' => 'fix_reset_search_index', 'category' => 'remediation',
            'name' => 'Repair — Rebuild Windows Search index',
            'language' => 'powershell', 'risk_level' => 'medium',
            'description' => 'Stops Windows Search, flags the index for a full rebuild, and restarts the service. Search results are degraded while the index rebuilds in the background (can take hours on large drives).',
            'body' => <<<'PS'
$ErrorActionPreference = 'SilentlyContinue'
Stop-Service WSearch -Force
Set-ItemProperty 'HKLM:\SOFTWARE\Microsoft\Windows Search' -Name SetupCompletedSuccessfully -Value 0
Start-Service WSearch
Start-Sleep -Seconds 2
$st = (Get-Service WSearch).Status
"Windows Search: $st (index rebuild flagged; it rebuilds in the background)"
if ($st -eq 'Running') { exit 0 } else { "WSearch did not reach Running."; exit 1 }
PS,
        ],
        [
            'key' => 'fix_rebuild_icon_cache', 'category' => 'remediation',
            'name' => 'Repair — Rebuild icon & thumbnail cache',
            'language' => 'powershell', 'risk_level' => 'medium',
            'description' => 'Deletes the per-user icon/thumbnail cache databases and restarts Explorer for logged-on users (their desktop briefly flashes). Fixes blank/wrong icons. Caches rebuild automatically.',
            'body' => <<<'PS'
$ErrorActionPreference = 'SilentlyContinue'
$n = 0
foreach ($u in (Get-ChildItem 'C:\Users' -Directory)) {
  $d = Join-Path $u.FullName 'AppData\Local\Microsoft\Windows\Explorer'
  if (Test-Path $d) {
    $f = Get-ChildItem $d -Filter '*cache*.db' -Force
    $n += (@($f)).Count
    $f | Remove-Item -Force
  }
}
"Cache database files removed: $n"
$exp = Get-Process explorer
if ($exp) { $exp | Stop-Process -Force; "Explorer restarted for logged-on user(s) - it relaunches automatically." }
else      { "No Explorer session running (no interactive user)." }
exit 0
PS,
        ],
        [
            'key' => 'fix_clear_teams_cache', 'category' => 'remediation',
            'name' => 'Repair — Clear Microsoft Teams cache',
            'language' => 'powershell', 'risk_level' => 'medium',
            'description' => 'Deletes the Teams (classic and new) local cache folders for every user profile. Fixes sign-in loops, stale avatars, and "couldn\'t load" errors. Users must sign in to Teams again; Teams should be closed for full effect.',
            'body' => <<<'PS'
$ErrorActionPreference = 'SilentlyContinue'
Get-Process ms-teams, Teams | Stop-Process -Force
$freed = 0L
$rel = 'AppData\Roaming\Microsoft\Teams',
       'AppData\Local\Packages\MSTeams_8wekyb3d8bbwe\LocalCache'
foreach ($u in (Get-ChildItem 'C:\Users' -Directory)) {
  foreach ($r in $rel) {
    $d = Join-Path $u.FullName $r
    if (Test-Path $d) {
      $freed += (Get-ChildItem $d -Recurse -Force -File | Measure-Object -Sum Length).Sum
      Remove-Item $d -Recurse -Force
    }
  }
}
"Teams caches cleared. Approximate space reclaimed: {0:N1} MB" -f ($freed / 1MB)
"Users will need to sign in to Teams again."
exit 0
PS,
        ],
        [
            'key' => 'fix_restart_deferred', 'category' => 'remediation',
            'name' => 'Repair — Restart computer (60-second warning)',
            'language' => 'powershell', 'risk_level' => 'high',
            'description' => 'Schedules a restart in 60 seconds with an on-screen warning to any logged-on user. HIGH impact: unsaved work is lost when the restart fires. (The device page\'s Restart action is the normal path; this variant adds the visible countdown.)',
            'body' => <<<'PS'
shutdown.exe /r /t 60 /c "Your IT provider (8 West IT) is restarting this computer in 60 seconds for maintenance. Please save your work now."
if ($LASTEXITCODE -eq 0) { "Restart scheduled in 60 seconds with user warning."; exit 0 }
"Failed to schedule restart (exit $LASTEXITCODE). A restart may already be pending; 'shutdown /a' aborts it."
exit 1
PS,
        ],

        /* ══ Security & compliance ══════════════════════════════════════════════════════════════ */

        [
            'key' => 'sec_defender_status', 'category' => 'security',
            'name' => 'Security — Microsoft Defender status',
            'language' => 'powershell', 'risk_level' => 'low',
            'description' => 'Read-only: Defender engine/signature versions and ages, real-time protection state, tamper protection, and last scan times. Flags stale signatures (>3 days) and disabled real-time protection.',
            'body' => <<<'PS'
$ErrorActionPreference = 'SilentlyContinue'
$s = Get-MpComputerStatus
if (-not $s) { "Microsoft Defender status is unavailable (third-party AV registered, or the Defender service is disabled)."; exit 1 }
"Engine version      : $($s.AMEngineVersion)"
"Signatures          : $($s.AntivirusSignatureVersion) (updated $($s.AntivirusSignatureLastUpdated), age $($s.AntivirusSignatureAge)d)"
"Real-time protection: $($s.RealTimeProtectionEnabled)"
"Tamper protection   : $($s.IsTamperProtected)"
"Last quick scan     : $($s.QuickScanEndTime)"
"Last full scan      : $($s.FullScanEndTime)"
$bad = @()
if (-not $s.RealTimeProtectionEnabled) { $bad += 'real-time protection is OFF' }
if ($s.AntivirusSignatureAge -gt 3)    { $bad += "signatures are $($s.AntivirusSignatureAge) days old" }
if ($bad) { "ATTENTION: $($bad -join '; ')"; exit 1 }
"Defender posture looks healthy."
exit 0
PS,
        ],
        [
            'key' => 'sec_defender_quick_scan', 'category' => 'security',
            'name' => 'Security — Start Defender quick scan',
            'language' => 'powershell', 'risk_level' => 'medium',
            'description' => 'Starts a Microsoft Defender QUICK scan DETACHED (scans can exceed the agent\'s 5-minute job window). Reports "started"; results appear in Defender status / the event log. Some CPU impact while scanning.',
            'body' => <<<'PS'
$p = Start-Process -FilePath powershell.exe `
     -ArgumentList '-NoProfile','-NonInteractive','-Command','Start-MpScan -ScanType QuickScan' `
     -WindowStyle Hidden -PassThru
if ($p) {
  "Defender quick scan STARTED (detached, PID $($p.Id))."
  "Check 'Security - Microsoft Defender status' afterwards for the scan end time."
  exit 0
}
"Failed to start the Defender scan."; exit 1
PS,
        ],
        [
            'key' => 'sec_defender_update_sigs', 'category' => 'security',
            'name' => 'Security — Update Defender signatures',
            'language' => 'powershell', 'risk_level' => 'low',
            'description' => 'Forces a Microsoft Defender security-intelligence (signature) update now and reports the before/after version.',
            'body' => <<<'PS'
$ErrorActionPreference = 'SilentlyContinue'
$before = (Get-MpComputerStatus).AntivirusSignatureVersion
"Signature version before: $before"
Update-MpSignature
$after = (Get-MpComputerStatus).AntivirusSignatureVersion
"Signature version after : $after"
if ($after) { exit 0 } else { "Signature update did not complete."; exit 1 }
PS,
        ],
        [
            'key' => 'sec_firewall_status', 'category' => 'security',
            'name' => 'Security — Windows Firewall status',
            'language' => 'powershell', 'risk_level' => 'low',
            'description' => 'Read-only: per-profile (Domain/Private/Public) firewall enablement and default inbound/outbound actions. Flags any disabled profile. Changes nothing.',
            'body' => <<<'PS'
$ErrorActionPreference = 'SilentlyContinue'
$off = @()
foreach ($p in Get-NetFirewallProfile) {
  "{0,-8} Enabled: {1,-5}  DefaultIn: {2,-6}  DefaultOut: {3}" -f $p.Name, $p.Enabled, $p.DefaultInboundAction, $p.DefaultOutboundAction
  if (-not $p.Enabled) { $off += $p.Name }
}
if ($off) { "ATTENTION: firewall DISABLED on profile(s): $($off -join ', ')"; exit 1 }
"Firewall enabled on all profiles."
exit 0
PS,
        ],
        [
            'key' => 'sec_bitlocker_status', 'category' => 'security',
            'name' => 'Security — BitLocker status',
            'language' => 'powershell', 'risk_level' => 'low',
            'description' => 'Read-only: per-volume BitLocker protection state, encryption method and percentage, and key-protector types (never key material). Flags an unprotected OS volume.',
            'body' => <<<'PS'
$ErrorActionPreference = 'SilentlyContinue'
$vols = Get-BitLockerVolume
if (-not $vols) { "BitLocker information unavailable (feature absent or access denied)."; exit 1 }
$osUnprotected = $false
foreach ($v in $vols) {
  $prot = ($v.KeyProtector | ForEach-Object { $_.KeyProtectorType }) -join ', '
  "{0} [{1,-12}] {2,-12} {3,3}%  method: {4}  protectors: {5}" -f $v.MountPoint, $v.VolumeType, $v.ProtectionStatus, $v.EncryptionPercentage, $v.EncryptionMethod, ($prot -replace '^$','(none)')
  if ($v.VolumeType -eq 'OperatingSystem' -and $v.ProtectionStatus -ne 'On') { $osUnprotected = $true }
}
if ($osUnprotected) { "ATTENTION: the OS volume is NOT BitLocker-protected."; exit 1 }
exit 0
PS,
        ],
        [
            'key' => 'sec_local_admins', 'category' => 'security',
            'name' => 'Security — Local Administrators audit',
            'language' => 'powershell', 'risk_level' => 'low',
            'description' => 'Read-only: members of the local Administrators group (name, type, source) and whether the built-in Administrator account is enabled. Changes nothing.',
            'body' => <<<'PS'
$ErrorActionPreference = 'SilentlyContinue'
"=== Local Administrators group ==="
$m = Get-LocalGroupMember -Group 'Administrators'
if ($m) { $m | ForEach-Object { "  {0,-45} {1,-8} ({2})" -f $_.Name, $_.ObjectClass, $_.PrincipalSource } }
else    { "  (unable to enumerate members)" }
"=== Built-in Administrator account ==="
$a = Get-LocalUser | Where-Object { $_.SID -like 'S-1-5-*-500' }
if ($a) { "  $($a.Name): Enabled=$($a.Enabled)  LastLogon=$($a.LastLogon)" }
exit 0
PS,
        ],
        [
            'key' => 'sec_stale_accounts', 'category' => 'security',
            'name' => 'Security — Stale local accounts report',
            'language' => 'powershell', 'risk_level' => 'low',
            'description' => 'Read-only: enabled local user accounts that have never logged on or have not logged on in 90+ days, plus password-age information. Reports only — disables nothing.',
            'body' => <<<'PS'
$ErrorActionPreference = 'SilentlyContinue'
$cut = (Get-Date).AddDays(-90)
$stale = @()
foreach ($u in (Get-LocalUser | Where-Object Enabled)) {
  $ll = $u.LastLogon
  $flag = (-not $ll) -or ($ll -lt $cut)
  "{0,-25} LastLogon: {1,-22} PasswordLastSet: {2,-22} {3}" -f $u.Name, ($(if ($ll) { $ll.ToString('u') } else { 'never' })), ($(if ($u.PasswordLastSet) { $u.PasswordLastSet.ToString('u') } else { 'n/a' })), ($(if ($flag) { '<= STALE' } else { '' }))
  if ($flag) { $stale += $u.Name }
}
if ($stale) { ""; "Stale enabled account(s) (90d+): $($stale -join ', ')" } else { ""; "No stale enabled local accounts." }
exit 0
PS,
        ],
        [
            'key' => 'sec_usb_autorun_posture', 'category' => 'security',
            'name' => 'Security — USB storage & AutoRun posture',
            'language' => 'powershell', 'risk_level' => 'low',
            'description' => 'Read-only: whether USB mass storage is enabled, current AutoRun/AutoPlay policy, and recently seen USB storage devices from the registry. Reads only; changes no policy.',
            'body' => <<<'PS'
$ErrorActionPreference = 'SilentlyContinue'
$usbstor = (Get-ItemProperty 'HKLM:\SYSTEM\CurrentControlSet\Services\USBSTOR' -Name Start).Start
"USB mass-storage driver : $(if ($usbstor -eq 4) { 'DISABLED by policy' } elseif ($usbstor -eq 3) { 'enabled (on demand)' } else { "start=$usbstor" })"
$nda = (Get-ItemProperty 'HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Policies\Explorer' -Name NoDriveTypeAutoRun).NoDriveTypeAutoRun
"AutoRun policy          : $(if ($nda -eq 255) { 'AutoRun disabled on ALL drive types (255)' } elseif ($null -ne $nda) { "NoDriveTypeAutoRun=$nda" } else { 'no explicit policy (Windows default: disabled for removable)' })"
"=== USB storage devices previously connected ==="
$seen = Get-ChildItem 'HKLM:\SYSTEM\CurrentControlSet\Enum\USBSTOR' | Select-Object -First 15
if ($seen) { foreach ($d in $seen) { "  $($d.PSChildName)" } } else { "  (none recorded)" }
exit 0
PS,
        ],
    ];
}

/* ── Pure helpers (no I/O) ───────────────────────────────────────────────────────────────────────── */

/**
 * Validate the whole catalog. Returns a list of human-readable problems; [] means valid. Enforced by the
 * hermetic test AND at page load (fail loudly rather than import a malformed entry).
 */
function mp_catalog_validate(array $catalog): array
{
    $problems = [];
    $keys = []; $names = [];
    $cats = array_keys(mp_catalog_categories());
    foreach ($catalog as $i => $e) {
        $where = "entry #$i (" . (string)($e['key'] ?? '?') . ')';
        foreach (['key', 'category', 'name', 'language', 'risk_level', 'description', 'body'] as $f) {
            if (!isset($e[$f]) || !is_string($e[$f]) || trim($e[$f]) === '') $problems[] = "$where: missing/empty '$f'";
        }
        if ($problems) continue;   // field-level problems make the rest unreliable for this entry
        if (!preg_match('/^[a-z0-9_]{3,64}$/', $e['key']))            $problems[] = "$where: key must be lowercase [a-z0-9_], 3-64 chars";
        if (!in_array($e['category'], $cats, true))                   $problems[] = "$where: unknown category '{$e['category']}'";
        if (!in_array($e['language'], ['powershell', 'cmd'], true))   $problems[] = "$where: language must be powershell|cmd";
        if (!in_array($e['risk_level'], ['low', 'medium', 'high'], true)) $problems[] = "$where: risk_level must be low|medium|high";
        // Character-count limits mirror the scripts table columns. mb_strlen when available (CI +
        // production have mbstring); byte-length strlen otherwise — strictly more conservative.
        $len = static fn(string $s): int => function_exists('mb_strlen') ? mb_strlen($s) : strlen($s);
        if ($len($e['name']) > 160)                                   $problems[] = "$where: name exceeds 160 chars";
        if ($len($e['description']) > 500)                            $problems[] = "$where: description exceeds 500 chars";
        if (isset($keys[$e['key']]))                                  $problems[] = "$where: duplicate key";
        if (isset($names[$e['name']]))                                $problems[] = "$where: duplicate name";
        $keys[$e['key']] = true; $names[$e['name']] = true;
    }
    return $problems;
}

/**
 * Canonical fingerprint of an entry's MATERIAL fields (name, language, body — the fields that change what
 * would run). Line endings are normalized so a CRLF checkout doesn't read as drift. Same construction style
 * as the Phase 4A.4 fingerprints: versioned prefix + newline-joined fields, SHA-256 hex.
 */
function mp_catalog_fingerprint(array $entry): string
{
    $norm = static fn(string $s): string => str_replace("\r\n", "\n", $s);
    return hash('sha256', "mp-catalog-v1\n" . $norm((string)($entry['name'] ?? '')) . "\n"
        . (string)($entry['language'] ?? '') . "\n" . $norm((string)($entry['body'] ?? '')));
}

/**
 * PURE import status of one entry against the existing library row with the same name (null = none).
 *   'not_imported' — no library row with this name.
 *   'up_to_date'   — a row exists and its material fields match the catalog.
 *   'differs'      — a row exists but drifted (catalog updated since import, or the row was hand-edited).
 *                    Importing OVERWRITES the row with the catalog version (the UI says so).
 *   'conflict_ai'  — a row with this name exists but is AI-generated. Import REFUSES to overwrite it:
 *                    an AI-authored script must never be silently replaced (or its review status masked)
 *                    by a catalog import. Rename one of the two first.
 */
function mp_catalog_entry_status(array $entry, ?array $row): string
{
    if ($row === null) return 'not_imported';
    if (!empty($row['generated_by_ai'])) return 'conflict_ai';
    $rowFp = mp_catalog_fingerprint([
        'name' => (string)($row['name'] ?? ''), 'language' => (string)($row['language'] ?? ''),
        'body' => (string)($row['body'] ?? ''),
    ]);
    return $rowFp === mp_catalog_fingerprint($entry) ? 'up_to_date' : 'differs';
}

/**
 * PURE import plan for the selected keys. $existingByName: name => row (needs id, name, language, body,
 * generated_by_ai). Returns ['create'=>[entries], 'update'=>[[entry,row_id]], 'skip'=>[[key,reason]]] —
 * unknown keys and AI-name conflicts are skipped with a reason, up-to-date entries skip as 'up_to_date'.
 */
function mp_catalog_import_plan(array $catalog, array $selectedKeys, array $existingByName): array
{
    $byKey = [];
    foreach ($catalog as $e) $byKey[(string)$e['key']] = $e;
    $plan = ['create' => [], 'update' => [], 'skip' => []];
    foreach (array_values(array_unique(array_map('strval', $selectedKeys))) as $k) {
        if (!isset($byKey[$k])) { $plan['skip'][] = [$k, 'unknown_key']; continue; }
        $e = $byKey[$k];
        $row = $existingByName[(string)$e['name']] ?? null;
        switch (mp_catalog_entry_status($e, $row)) {
            case 'not_imported': $plan['create'][] = $e; break;
            case 'differs':      $plan['update'][] = [$e, (int)$row['id']]; break;
            case 'up_to_date':   $plan['skip'][]   = [$k, 'up_to_date']; break;
            case 'conflict_ai':  $plan['skip'][]   = [$k, 'conflict_ai']; break;
        }
    }
    return $plan;
}

/* ── The one DB function ─────────────────────────────────────────────────────────────────────────── */

/**
 * Execute an import plan against the `scripts` table. Takes the PDO explicitly so the hermetic test can
 * run it against a throwaway in-memory database. Writes ONLY to `scripts`; never touches
 * script_schedules / automations / jobs, and there is no is_enabled anywhere near this path.
 *
 * Create: a plain human-authored library row — generated_by_ai=0, ai_review_status='none',
 * review_required=1 only for medium/high risk (matching the standing review policy), created_by=$uid.
 * Update: overwrites the material + descriptive fields and risk, bumps version, and RE-ASSERTS the
 * human-authored provenance (the plan already refused AI-named rows, so this can only touch a
 * previously-imported or hand-authored row of the same name).
 *
 * Returns ['ok'=>bool, 'created'=>int, 'updated'=>int, 'skipped'=>array, 'error'=>?string]. Any SQL
 * failure aborts with a GENERIC error — never a driver message.
 *
 * $tenantId stamps created rows (R2): an imported catalog script becomes the importing tenant's own
 * private library row — the same copy-on-import rule the community library will use. Passed in by the
 * caller (which computes tenant_require()) so this file keeps its no-require, no-database property.
 */
function mp_catalog_import(PDO $pdo, array $plan, int $uid, int $tenantId): array
{
    $created = 0; $updated = 0;
    try {
        $ins = tenant_prepare($pdo, "INSERT INTO scripts (tenant_id, name, description, language, platform, body, risk_level, generated_by_ai, ai_review_status, review_required, created_by) VALUES (?,?,?,?,?,?,?,0,'none',?,?)");
        $upd = tenant_prepare($pdo, "UPDATE scripts SET description=?, language=?, platform=?, body=?, risk_level=?, generated_by_ai=0, ai_review_status='none', review_required=?, version=version+1 WHERE id=? AND tenant_id=?");
        foreach ($plan['create'] ?? [] as $e) {
            $reviewReq = in_array($e['risk_level'], ['medium', 'high'], true) ? 1 : 0;
            $ins->execute([$tenantId, $e['name'], $e['description'], $e['language'], $e['language'], $e['body'], $e['risk_level'], $reviewReq, $uid]);
            $created++;
        }
        foreach ($plan['update'] ?? [] as [$e, $rowId]) {
            $reviewReq = in_array($e['risk_level'], ['medium', 'high'], true) ? 1 : 0;
            $upd->execute([$e['description'], $e['language'], $e['language'], $e['body'], $e['risk_level'], $reviewReq, (int)$rowId, $tenantId]);
            $updated++;
        }
        return ['ok' => true, 'created' => $created, 'updated' => $updated, 'skipped' => $plan['skip'] ?? [], 'error' => null];
    } catch (TenantScopeMissing|TenantNotScoped $e) {
        // NEVER swallowed. A tenancy refusal is not an import failure: reported as "Import failed."
        // it tells the operator the DATABASE rejected the write, when nothing was ever asked of the
        // database — and the honest 42S22 branch below would then point them at a production
        // migration they do not need. Let it escape: fail closed, loudly, where it can be seen.
        throw $e;
    } catch (Throwable $e) {
        // Server-side detail goes to the private PHP log ONLY (bounded; never surfaced to the UI).
        $code = $e instanceof PDOException ? (string)$e->getCode() : '';
        error_log('[milepost] script catalog import failed (SQLSTATE ' . $code . '): '
            . substr((string)$e->getMessage(), 0, 300));
        // Typed, honest UI messages for the two diagnosable classes — never a driver message.
        // 42S22/42S02 = unknown column / table: the live scripts table predates the 2026-07-04
        // script-metadata migration (platform/risk_level/generated_by_ai/ai_review_status/
        // review_required), which the import INSERT requires. The read path tolerates that schema
        // (everything shows "Not imported"), so this is the first write that trips over it.
        $error = 'Import failed.';
        if ($code === '42S22' || $code === '42S02') {
            $error = 'Import failed: the script library database schema is missing the script-metadata '
                . 'columns added by the 2026-07-04 migration (platform, risk_level, and the AI-review '
                . 'fields). That migration must be applied to the production database through the '
                . 'protected, approval-gated mechanism before catalog import can work — importing is '
                . 'refused rather than degraded, so no script is ever saved without its risk metadata.';
        } elseif ($code === '23000') {
            $error = 'Import failed: a library script with one of these names already exists in a way '
                . 'that conflicts with the import. Rename the existing script, then retry.';
        }
        return ['ok' => false, 'created' => $created, 'updated' => $updated, 'skipped' => $plan['skip'] ?? [], 'error' => $error];
    }
}


/**
 * PURE: the RECOMMENDED schedule for a catalog entry — the pre-fill for the guided schedule form
 * (UX sweep 2026-07-29: "how often needs to be preloaded with the recommended settings"). Only ever a
 * recommendation: it never saves, schedules, or enables anything by itself. Remediation entries get NO
 * hint on purpose — a repair runs when it is needed (event-driven), not on a timer.
 */
function mp_catalog_schedule_hint(string $category, string $key): ?array
{
    $specific = [
        'diag_pending_reboot'     => ['recurrence' => 'interval', 'interval_min' => 60],
        'sec_defender_quick_scan' => ['recurrence' => 'daily', 'at' => '03:30'],
    ];
    if (isset($specific[$key])) return $specific[$key];
    switch ($category) {
        case 'maintenance': return ['recurrence' => 'weekly', 'dow' => 0, 'at' => '03:00'];   // Sunday 03:00 UTC
        case 'diagnostics': return ['recurrence' => 'daily', 'at' => '12:00'];                // morning digest
        case 'security':    return ['recurrence' => 'weekly', 'dow' => 1, 'at' => '12:00'];   // Monday midday UTC
        default:            return null;                                                       // remediation: when needed
    }
}

/** PURE: the hint for a LIBRARY script, matched by its exact name against the catalog, or null. */
function mp_catalog_schedule_hint_for(string $scriptName): ?array
{
    foreach (mp_builtin_script_catalog() as $e) {
        if ((string)$e['name'] === $scriptName) return mp_catalog_schedule_hint((string)$e['category'], (string)$e['key']);
    }
    return null;
}


/** PURE: true when a library script name matches a REMEDIATION catalog entry — repairs get the
    alert-hook recommendation (a repair runs when something breaks); everything else gets the timer. */
function mp_catalog_automation_recommended_for(string $scriptName): bool
{
    foreach (mp_builtin_script_catalog() as $e) {
        if ((string)$e['name'] === $scriptName) return (string)$e['category'] === 'remediation';
    }
    return false;
}
