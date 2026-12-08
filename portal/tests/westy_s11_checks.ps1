# Exercise the parameterless catalog bodies using only synthetic computer data.
param([string]$RestartSignalFixturePath)
$ErrorActionPreference = 'Stop'
$source = [IO.File]::ReadAllText((Resolve-Path (Join-Path $PSScriptRoot '../lib/westy_workflow_policy.php')))
function Get-CheckBody([string] $name) {
    $match = [regex]::Match($source, "(?ms)^\s*'$name' => <<<'PS'\r?\n(.*?)\r?\nPS,")
    if (!$match.Success) { throw "Missing reviewed check $name" }
    [scriptblock]::Create($match.Groups[1].Value)
}
function Confirm-Case([bool] $ok, [string] $message) {
    if (!$ok) { throw $message }
}
$events = Get-CheckBody 'event_log_errors'
$updater = Get-CheckBody 'agent_update'
$script:readLogs = @()
$script:since = Get-Date
function Get-WinEvent($FilterHashtable, $MaxEvents) {
    $script:readLogs += $FilterHashtable.LogName
    Confirm-Case ($MaxEvents -eq 256 -and ($FilterHashtable.Level -join ',') -ceq '1,2') 'Event query bounds'
    Confirm-Case ([Math]::Abs(($FilterHashtable.StartTime - $script:since.AddDays(-1)).TotalSeconds) -lt 30) 'Event time window'
    for ($i=0; $i -lt 42; $i++) {
        [pscustomobject]@{ LogName=$FilterHashtable.LogName; ProviderName=('P' * 80); Id=1+$i%21
            TimeCreated=$script:since.AddSeconds(-$i); Message=("abc" + [char]10 + ([string][char]0x4E00)*400) }
    }
}
$lines = @(& $events)
Confirm-Case (($script:readLogs -join ',') -ceq 'System,Application') 'Both Windows event logs'
Confirm-Case ($lines.Count -eq 32 -and $lines[21] -like 'Newest events*') 'Top twenty groups and newest ten'
Confirm-Case (@($lines | Where-Object { $_ -match '[\r\n]' }).Count -eq 0) 'Event message single lines'
Confirm-Case (($lines[1] -split ' \| ')[2].Length -eq 64 -and ($lines[22] -split ' \| ')[4].Length -eq 300) 'Event provider and message bounds'
Confirm-Case ([Text.Encoding]::UTF8.GetByteCount(($lines -join [Environment]::NewLine)) -lt 18000) 'Event byte budget'
function Get-WinEvent($FilterHashtable, $MaxEvents) { throw 'Synthetic unreadable log' }
Confirm-Case (@(& $events | Where-Object { $_ -like 'Could not read*' }).Count -eq 2) 'Unreadable logs are identified'

function Get-Service($Name) {
    Confirm-Case ($Name -ceq 'EightWestAgent') 'Agent service name'
    [pscustomobject]@{Status='Running'; StartType='Automatic'}
}
function Get-ScheduledTask($TaskPath,$TaskName) {
    Confirm-Case ($TaskPath -eq '\' -and $TaskName -ceq 'EightWestAgentUpdate') 'Updater task identity'
    [pscustomobject]@{State='Ready'}
}
function Get-CimInstance($ClassName,$Filter) {
    Confirm-Case ($ClassName -eq 'Win32_LogicalDisk' -and $Filter -ceq "DeviceID='Z:'") 'System drive lookup'
    [pscustomobject]@{FreeSpace=40GB}
}
function Test-Path($LiteralPath) { return $LiteralPath -like '*RebootPending' }
function Get-Content($LiteralPath,$Encoding,$Tail) {
    Confirm-Case ($LiteralPath -like '*8WestIT\Agent\agent.log' -and $Encoding -eq 'UTF8' -and $Tail -eq 30) 'Agent log path and tail bounds'
    foreach($i in 1..30) { ("entry" + [char]9 + ([string][char]0x4E00)*500) }
}
# A nonexistent synthetic install path exercises the version failure without opening a host binary.
$previous = @($env:ProgramW6432,$env:ProgramData,$env:SystemDrive)
try {
    $env:ProgramW6432='S11-synthetic-absent'; $env:ProgramData='S11-synthetic-absent'; $env:SystemDrive='Z:'
    $status = @(& $updater)
    Confirm-Case ($status.Count -eq 36 -and $status[0] -like '*Running*Automatic*' -and $status[1] -like '*version unavailable*') 'Service and missing binary'
    Confirm-Case ($status[2] -like '*Ready*' -and $status[3] -like '*40*GB' -and $status[4] -like '*True') 'Task, disk and reboot facts'
    foreach($line in $status[6..35]) {
        Confirm-Case ($line.Length -le 300 -and [Text.Encoding]::UTF8.GetByteCount($line) -le 400 -and $line -notmatch '\t') 'Bounded log line'
    }
    Confirm-Case ([Text.Encoding]::UTF8.GetByteCount(($status -join [Environment]::NewLine)) -lt 14000) 'Updater byte budget'
} finally {
    $env:ProgramW6432=$previous[0]; $env:ProgramData=$previous[1]; $env:SystemDrive=$previous[2]
}
$restartFixture = Join-Path $PSScriptRoot 'repair_restart_signal_test.ps1'
if ($RestartSignalFixturePath) {
    $records = @(& $restartFixture -EmitChecks)
    Confirm-Case ($records.Count -eq 6) 'Expected six restart-signal records'
    foreach ($record in $records) {
        Confirm-Case ($record -is [string] -and $record -notmatch '[\r\n]') 'Expected a single restart-signal text record'
    }
    $ascii = [Text.Encoding]::GetEncoding('us-ascii', [Text.EncoderFallback]::ExceptionFallback, [Text.DecoderFallback]::ExceptionFallback)
    [IO.File]::WriteAllBytes($RestartSignalFixturePath, $ascii.GetBytes(($records -join "`n") + "`n"))
} else {
    & $restartFixture
}
'Reviewed event, updater and restart signal checks passed with synthetic Windows data.'
$restart = Get-CheckBody 'pending_restart'
$services = Get-CheckBody 'stopped_auto_services'
function Get-ItemProperty($LiteralPath,$Name) { return $null }
$pending = @(& $restart)
Confirm-Case ($pending -like '*Component Based Servicing*' -and -not ($pending -match 'MP-ALERT')) 'CBS reboot indicator without an alert marker'
function Test-Path($LiteralPath) { return $false }
Confirm-Case ((& $restart) -eq 'No reboot pending.') 'Clear reboot indicators'
function Get-CimInstance($ClassName) {
    Confirm-Case ($ClassName -ceq 'Win32_Service') 'Service class'
    foreach($row in @(@('StoppedAuto','Auto','Stopped',$false),@('RunningAuto','Auto','Running',$false),
                     @('Delayed','Auto','Stopped',$true),@('Manual','Manual','Stopped',$false))) {
        [pscustomobject]@{Name=$row[0];StartMode=$row[1];State=$row[2];DelayedAutoStart=$row[3];ExitCode=0}
    }
}
$found = @(& $services)
Confirm-Case ($found.Count -eq 2 -and $found[0] -match '1$' -and $found[1] -match 'StoppedAuto') 'Only the stopped non-delayed automatic service is listed'
'Reviewed restart and service checks passed with synthetic Windows data.'
