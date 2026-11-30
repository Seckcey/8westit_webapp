param([switch]$EmitChecks)
# Exercise the exact pinned check on Windows PowerShell without touching the host log or services.
$ErrorActionPreference = 'Stop'
$body = (& node (Join-Path $PSScriptRoot '../../tests/repo/eventlog_check.test.js') --body) -join "`n"
if ($LASTEXITCODE -ne 0 -or !$body) { throw 'Event-log catalog unavailable.' }
$names = 'Spooler','Audiosrv','WSearch'
$prefix = 'Private '+[char]0x00e9
$now = [datetime]'2026-11-30T10:00:00'
function Get-Date { $now }
function Get-CimInstance($ClassName,$Property,$OperationTimeoutSec) {
    if ($ClassName -cne 'Win32_OperatingSystem' -or $Property -cne 'ProductType') { throw 'Wrong OS query' }
    [pscustomobject]@{ProductType=$(if ($mode -eq 'server') {3} else {1})}
}
function Get-Service {
    [CmdletBinding()]param($Name)
    if ($Name -cnotin $names) { throw 'Wrong service' }
    if ($mode -eq 'serviceFailure') { throw 'Private service detail' }
    if ($mode -eq 'missing' -and $Name -ceq 'Spooler') {
        $PSCmdlet.ThrowTerminatingError([Management.Automation.ErrorRecord]::new(
            [Exception]::new('Private missing service'), 'NoServiceFoundForGivenName',
            [Management.Automation.ErrorCategory]::ObjectNotFound, $null))
    }
    $displayName=if ($mode -eq 'duplicateDisplay' -and $Name -ceq 'Audiosrv') {"$prefix Spooler"} else {"$prefix $Name"}
    [pscustomobject]@{Name=$Name;DisplayName=$displayName;Status='Running';StartType='Manual'}
}
function Get-WinEvent {
    [CmdletBinding()]param($FilterHashtable,$MaxEvents)
    if ($MaxEvents -ne 501 -or $FilterHashtable.LogName -cne 'System' -or
        ($FilterHashtable.Level -join ',') -ne '1,2' -or $FilterHashtable.StartTime -ne $now.AddMinutes(-60) -or
        $FilterHashtable.EndTime -ne $now) { throw 'Wrong event query' }
    if ($mode -eq 'empty') {
        $PSCmdlet.ThrowTerminatingError([Management.Automation.ErrorRecord]::new(
            [Exception]::new('Private empty log'), 'NoMatchingEventsFound',
            [Management.Automation.ErrorCategory]::ObjectNotFound, $null))
    }
    if ($mode -eq 'readFailure') { throw 'Private log detail' }
    $events
}
function New-Record($id,$name,$provider='Service Control Manager') {
    [pscustomobject]@{Id=$id;ProviderName=$provider;Message='Private event text and path'
        Properties=@([pscustomobject]@{Value=$name},[pscustomobject]@{Value="$prefix Spooler"})}
}
$fixture = Join-Path $PSScriptRoot ('.eventlog-'+[guid]::NewGuid()+'.ps1')
try {
    [IO.File]::WriteAllText($fixture,$body)
    foreach ($mode in 'empty','listed','mixed','mismatch','missing','limit','over','readFailure','serviceFailure','duplicateDisplay','server') {
        $events = @(New-Record 7000 "$prefix Spooler"; New-Record 7001 "$prefix Audiosrv"
            New-Record 7031 "$prefix WSearch"; New-Record 7034 "$prefix Spooler")
        $counts = @(2,1,1)
        switch ($mode) {
            empty { $events=@(); $counts=@(0,0,0) }
            mixed { $events+=New-Record 7000 "$prefix Spooler" 'Disk'; $events+=New-Record 7002 "$prefix WSearch" }
            mismatch { $events+=New-Record 7000 "$prefix spooler"; $events+=New-Record 7001 "Private e$([char]0x301) Audiosrv" }
            missing { $counts=@(0,1,1) }
            limit { $events=@($events[0])*500; $counts=@(500,0,0) }
            over { $events=@($events[0])*501 }
        }
        $out=@(& $fixture 2>&1)
        $exit=$LASTEXITCODE
        if ($mode -in 'over','readFailure','serviceFailure','duplicateDisplay') {
            if ($exit -ne 1 -or $out.Count -ne 1 -or
                ![string]::Equals($out[0], 'The System event log or service state could not be checked.', [StringComparison]::Ordinal)) { throw "$mode failure output" }
            if ($EmitChecks) { $out[0] }
            continue
        }
        $want=[ordered]@{log='System';window_minutes=60;errors=$events.Count;listed=($counts[0]+$counts[1]+$counts[2]);workstation=($mode -ne 'server')}
        for ($i=0;$i -lt 3;$i++) {
            $n=$names[$i]; $missing=$mode -eq 'missing' -and $i -eq 0
            $want[$n+'_events']=$counts[$i]
            $want[$n+'_status']=if ($missing) {'Missing'} else {'Running'}
            $want[$n+'_start_type']=if ($missing) {'Missing'} else {'Manual'}
        }
        $expected='MP-CHECK-V1 '+($want | ConvertTo-Json -Compress)
        if ($exit -ne 0 -or $out.Count -ne 1 -or ![string]::Equals($out[0], $expected, [StringComparison]::Ordinal)) { throw "$mode closed output" }
        if ($EmitChecks) { $out[0] }
    }
} finally { if (Test-Path -LiteralPath $fixture) { Remove-Item -LiteralPath $fixture } }
if (!$EmitChecks) { 'Event-log check fixtures passed.' }
