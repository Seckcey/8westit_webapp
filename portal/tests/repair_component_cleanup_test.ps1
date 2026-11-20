# Both scripts run only with synthetic disk, directory, registry, process and clock readings.
$ErrorActionPreference = 'Stop'
if ($PSVersionTable.PSVersion.Major -ne 5 -or $PSVersionTable.PSVersion.Minor -ne 1) { throw 'Use Windows PowerShell 5.1.' }
$bodies = node (Join-Path $PSScriptRoot '../../tests/repo/repair_component_cleanup_catalog.js') | ConvertFrom-Json
if ($LASTEXITCODE -ne 0 -or !$bodies.fix_component_cleanup_low_disk -or !$bodies.diag_system_drive_cleanup_due) { throw 'Catalog pin mismatch.' }
$clock = [datetime]'2026-10-01T12:00:00'
$cbs = 'SOFTWARE\Microsoft\Windows\CurrentVersion\Component Based Servicing\RebootPending'
$wu = 'SOFTWARE\Microsoft\Windows\CurrentVersion\WindowsUpdate\Auto Update\RebootRequired'
function Get-Date { $clock }
function Get-Item([string]$LiteralPath,[switch]$Force) {
    $parents.Add($LiteralPath)
    if (!$Force -or $LiteralPath -cnotin 'C:\','C:\Windows','C:\Windows\Temp') { throw 'Unexpected location' }
    [pscustomobject]@{PSIsContainer=($mode -ne 'notDirectory');Attributes=$(if ($mode -ceq "link $LiteralPath") {1024} else {16})}
}
function Get-ChildItem([string]$LiteralPath,[switch]$Force,[switch]$File) {
    if ($LiteralPath -cne 'C:\Windows\Temp' -or !$Force -or !$File -or $args.Count) { throw 'Unexpected enumeration' }
    if ($mode -eq 'enumerationError') { throw 'Synthetic denied directory read' }
    # Two old eligible files, plus a file at exactly 24 hours, a younger file, and an old reparse point.
    [pscustomobject]@{LastWriteTime=$clock.AddDays(-2);Attributes=0;Length=$bytes}
    [pscustomobject]@{LastWriteTime=$clock.AddDays(-3);Attributes=0;Length=$(if ($mode -eq 'lengthError') {$null} else {0L})}
    [pscustomobject]@{LastWriteTime=$clock.AddHours(-24);Attributes=0;Length=100GB}
    [pscustomobject]@{LastWriteTime=$clock;Attributes=0;Length=100GB}
    [pscustomobject]@{LastWriteTime=$clock.AddDays(-3);Attributes=1024;Length=100GB}
}
function Get-CimInstance($ClassName,$Filter,$Property,$ErrorAction) {
    if ($ErrorAction -cne 'Stop') { throw 'Expected terminating CIM errors' }
    if ($ClassName -ceq 'Win32_LogicalDisk' -and $Filter -ceq "DeviceID='C:'") {
        if ($mode -eq 'diskError') { throw 'Synthetic denied disk read' }
        return [pscustomobject]@{FreeSpace=$freeInput;Size=$sizeInput}
    }
    if ($ClassName -cne 'Win32_Process' -or $Property -cne 'ProcessId' -or
        $Filter -cne "Name='TiWorker.exe' OR Name='dism.exe' OR Name='DismHost.exe'") { throw 'Unexpected process query' }
    if ($mode -eq 'processError') { throw 'Synthetic denied process read' }
    if ($mode -in 'TiWorker.exe','dism.exe','DismHost.exe') { [pscustomobject]@{ProcessId=12} }
}
function Invoke-CimMethod($Namespace,$ClassName,$MethodName,$Arguments,$ErrorAction) {
    if ($Namespace -cne 'root/default' -or $ClassName -cne 'StdRegProv' -or $MethodName -cne 'EnumKey' -or
        $Arguments.hDefKey -ne [uint32]2147483650 -or $Arguments.sSubKeyName -cnotin $cbs,$wu -or $ErrorAction -cne 'Stop') { throw 'Unexpected registry read' }
    $reads.Add($Arguments.sSubKeyName)
    $code = if ($mode -eq 'registryError') {5} elseif ($pendingKey -ceq $Arguments.sSubKeyName) {0} else {2}
    [pscustomobject]@{ReturnValue=[uint32]$code}
}
function Get-FixtureMutex([string]$Name) {
    if ($Name -cne 'Global\_MSIExecute' -or $mode -eq 'mutexError') { throw 'Synthetic mutex failure' }
    $mode -eq 'mutex'
}
function Start-Process {
    [CmdletBinding()]param([string]$FilePath,[string[]]$ArgumentList,[string]$WindowStyle,[switch]$PassThru)
    $calls.Add(($PSBoundParameters.Keys | Sort-Object) -join ',')
    if ($lines.Count -ne 1 -or $lines[0] -cnotlike 'MP-PRESTATE-V1 *') { throw 'No pre-state at start' }
    if ($FilePath -cne "$env:SystemRoot\System32\dism.exe" -or ($ArgumentList -join '|') -cne '/Online|/Cleanup-Image|/StartComponentCleanup' -or
        $WindowStyle -cne 'Hidden' -or !$PassThru) { throw 'Unexpected process launch' }
    if ($mode -eq 'startError') { throw 'Synthetic denied start' }
    if ($mode -eq 'noProcess') { return }
    $result = [pscustomobject]@{ExitCode=$(if ($mode -eq 'rebootResult') {3010} elseif ($mode -eq 'failed') {5} else {0})}
    $result | Add-Member ScriptMethod WaitForExit {
        param([int]$milliseconds)
        $waits.Add($milliseconds)
        if ($mode -eq 'waitError') { throw 'Synthetic unreadable result' }
        $mode -ne 'running'
    }
    $result
}

$boundary = "[Threading.Mutex]::TryOpenExisting('Global\_MSIExecute', [ref]" + '$mutex)'
$fix = $bodies.fix_component_cleanup_low_disk
if ($fix.IndexOf($boundary) -lt 0 -or $fix.IndexOf($boundary) -ne $fix.LastIndexOf($boundary)) { throw 'Mutex fixture boundary changed' }
$fix = $fix.Replace($boundary,"(Get-FixtureMutex 'Global\_MSIExecute')")
$files = @('check','fix') | ForEach-Object { Join-Path ([IO.Path]::GetTempPath()) ('cleanup-fixture-' + [guid]::NewGuid().ToString('N') + '.ps1') }
$success = 'Component store cleanup finished.'
$low = 'Not applicable: drive C: is not critically low, or clearing temporary files would be enough. Nothing was changed.'
$restart = 'Deferred: Windows has a restart pending. Restart the computer first. Nothing was changed.'
$busy = 'Deferred: Windows is installing or servicing software. Nothing was changed.'
$failure = 'Component store cleanup did not complete.'
$startError = 'Component store cleanup could not be started.'
$running = 'Component store cleanup is still running. The scheduled check confirms the result.'
try {
    [IO.File]::WriteAllText($files[0],$bodies.diag_system_drive_cleanup_due)
    [IO.File]::WriteAllText($files[1],$fix)
    # Free, size, eligible bytes, expected metric. Exercise each predicate independently and at one byte on either side.
    foreach ($case in @(
        @(5GB,100GB,0L,0), @((5GB-1L),100GB,0L,1), @((5GB-1L),100GB,1L,'none'),
        @(4GB,50GB,(1GB-1L),1), @(4GB,50GB,1GB,'none'), @(4GB,50GB,100GB,'none'),
        @(10GB,200GB,0L,0), @((10GB-1L),200GB,0L,1), @((10GB-1L),200GB,1L,'none'),
        @(2GB,4GB,9GB,1), @(90GB,100GB,0L,0),
        @(450359962737048L,9007199254740980L,0L,1), @(450359962737048L,9007199254740980L,1L,'none')
    )) {
        $freeInput,$sizeInput,$bytes,$want = $case
        $mode='normal'; $parents=[Collections.Generic.List[string]]::new(); $reads=[Collections.Generic.List[string]]::new()
        $calls=[Collections.Generic.List[string]]::new(); $lines=@(& $files[0])
        if ($LASTEXITCODE -ne 0 -or $lines.Count -ne 1 -or $lines[0] -cne $(if ($want -eq 'none') {'Drive C: is critically low, but clearing old temporary files would be enough. No reading was reported.'} else {"MP-METRIC: custom_component_cleanup_due=$want"}) -or
            ($parents -join '|') -cne 'C:\|C:\Windows|C:\Windows\Temp' -or $reads.Count -or $calls.Count) { throw "Unexpected metric for $case" }
    }
    foreach ($case in @(
        @('diskError',4GB,100GB,0L), @('normal',$null,100GB,0L), @('normal',4GB,$null,0L), @('normal',-1L,100GB,0L),
        @('normal',101GB,100GB,0L), @('normal',4GB,9007199254740993L,0L), @('normal',4GB,100GB,-1L),
        @('normal',4GB,100GB,9007199254740993L), @('lengthError',4GB,100GB,0L), @('enumerationError',4GB,100GB,0L),
        @('notDirectory',4GB,100GB,0L), @('link C:\',4GB,100GB,0L), @('link C:\Windows',4GB,100GB,0L),
        @('link C:\Windows\Temp',4GB,100GB,0L), @('registryError',4GB,100GB,0L)
    )) {
        $mode,$freeInput,$sizeInput,$bytes = $case
        foreach ($file in $(if ($mode -eq 'registryError') {$files[1]} else {$files})) {
            $lines=[Collections.Generic.List[string]]::new(); $threw=$false
            try { & $file | ForEach-Object { $lines.Add($_) } } catch { $threw=$true }
            if (!$threw -or $lines.Count -or $calls.Count) { throw "Expected inert read failure for $case" }
        }
    }
    # Some refusals apply together to prove precedence. Neither check output nor servicing status can trigger a second start.
    foreach ($case in @(
        @('normal',0L,'',$false,$success,1,0), @('rebootResult',0L,'',$false,$success,1,0),
        @('failed',0L,'',$false,$failure,1,1), @('running',0L,'',$false,$running,1,0),
        @('waitError',0L,'',$false,$failure,1,1), @('startError',0L,'',$false,$startError,1,1), @('noProcess',0L,'',$false,$startError,1,1),
        @('normal',1GB,'',$false,$low,0,1), @('mutex',1GB,$wu,$true,$low,0,1), @('mutex',0L,$cbs,$true,$restart,0,1),
        @('normal',0L,$wu,$false,$restart,0,1), @('mutex',0L,'',$true,$busy,0,1), @('mutexError',0L,'',$true,$busy,0,1),
        @('TiWorker.exe',0L,'',$true,$busy,0,1), @('dism.exe',0L,'',$true,$busy,0,1),
        @('DismHost.exe',0L,'',$true,$busy,0,1), @('processError',0L,'',$true,$busy,0,1)
    )) {
        $mode,$bytes,$pendingKey,$servicing,$message,$starts,$wantedCode = $case
        $freeInput=4GB; $sizeInput=100GB
        $parents=[Collections.Generic.List[string]]::new(); $reads=[Collections.Generic.List[string]]::new()
        $lines=[Collections.Generic.List[string]]::new(); $calls=[Collections.Generic.List[string]]::new(); $waits=[Collections.Generic.List[int]]::new()
        & $files[1] | ForEach-Object { $lines.Add($_) }
        $code=$LASTEXITCODE
        $json=[ordered]@{kind='component_cleanup';free_bytes=$freeInput;size_bytes=$sizeInput;candidate_bytes=$bytes;restart_pending=[bool]$pendingKey;servicing_busy=$servicing} | ConvertTo-Json -Compress
        $expectedWaits = if ($starts -eq 1 -and $mode -notin 'startError','noProcess') {'150000'} else {''}
        if ($code -ne $wantedCode -or $lines.Count -ne 2 -or $lines[0] -cne ('MP-PRESTATE-V1 '+$json) -or $lines[1] -cne $message -or
            ($reads -join '|') -cne "$cbs|$wu" -or $calls.Count -ne $starts -or ($waits -join '|') -cne $expectedWaits -or
            ($starts -and $calls[0] -cne 'ArgumentList,FilePath,PassThru,WindowStyle')) { throw "Unexpected repair result for $mode (exit $code): $lines" }
    }
} finally { foreach ($file in $files) { if ([IO.File]::Exists($file)) { [IO.File]::Delete($file) } } }
'PASS component cleanup catalog fixtures under Windows PowerShell 5.1'
exit 0
