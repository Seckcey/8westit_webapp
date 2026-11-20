# Every OS read and the native executable are replaced before either catalog script can execute.
$ErrorActionPreference = 'Stop'
if ($PSVersionTable.PSVersion.Major -ne 5 -or $PSVersionTable.PSVersion.Minor -ne 1) { throw 'Use Windows PowerShell 5.1.' }
$bodies = node (Join-Path $PSScriptRoot '../../tests/repo/repair_restart_catalog.js') | ConvertFrom-Json
if ($LASTEXITCODE -ne 0 -or !$bodies.fix_restart_overdue -or !$bodies.diag_restart_overdue) { throw 'Catalog pin mismatch.' }

$cbsPath = 'SOFTWARE\Microsoft\Windows\CurrentVersion\Component Based Servicing\RebootPending'
$wuPath = 'SOFTWARE\Microsoft\Windows\CurrentVersion\WindowsUpdate\Auto Update\RebootRequired'
$expectedArguments = @('/r','/t','300','/d','p:2:17','/c','Your IT provider is restarting this computer in 5 minutes to finish updates. Please save your work now.')
function Add-Type($TypeDefinition,$ErrorAction) {} # The reviewed C# interop is syntax checked separately.
function Get-FixtureSessions {
    if ($mode -eq 'sessionError') { throw 'Synthetic session read failure' }
    [pscustomobject]@{Id=0;State=4}
    [pscustomobject]@{Id=65536;State=6}
    $state = switch ($mode) {
        'disconnected' {4}
        'transition' {2}
        'unsupportedState' {91}
        'signIn' {1}
        default {0}
    }
    [pscustomobject]@{Id=3;State=$state}
    if ($mode -eq 'switch') { [pscustomobject]@{Id=8;State=0} }
}
function Invoke-CimMethod($Namespace,$ClassName,$MethodName,$Arguments,$InputObject,$ErrorAction) {
    if ($MethodName -ceq 'GetOwnerSid' -and $InputObject.ProcessId -eq 55) {
        if ($mode -eq 'ownerError') { throw 'Synthetic denied process owner' }
        return [pscustomobject]@{ReturnValue=0;Sid=$(if ($mode -eq 'foreignOwner') {'S-1-5-99'} else {'S-1-5-18'})}
    }
    if ($Namespace -cne 'root/default' -or $ClassName -cne 'StdRegProv' -or $MethodName -cne 'EnumKey' -or
        $Arguments.hDefKey -ne [uint32]2147483650 -or $Arguments.sSubKeyName -cnotin $cbsPath,$wuPath) { throw 'Unexpected registry query' }
    $reads.Add($Arguments.sSubKeyName)
    if ($mode -eq 'registryError' -and $Arguments.sSubKeyName -ceq $wuPath) { throw 'Synthetic registry failure' }
    $present = if ($Arguments.sSubKeyName -ceq $cbsPath) {$cbs} else {$wu}
    if ($mode -eq 'missingCode' -and $Arguments.sSubKeyName -ceq $wuPath) { return [pscustomobject]@{} }
    $code = if ($mode -eq 'registryDenied') {5} elseif ($present) {0} elseif ($Arguments.sSubKeyName -ceq $cbsPath) {3} else {2}
    [pscustomobject]@{ReturnValue=[uint32]$code}
}
function Get-CimInstance($ClassName,$Property,$Filter,$ErrorAction) {
    if ($ClassName -ceq 'Win32_OperatingSystem' -and $Property -ceq 'LastBootUpTime') {
        if ($mode -eq 'bootError') { throw 'Synthetic unreadable boot time' }
        $bootTime = if ($mode -eq 'bootNull') {$null} else {[datetime]::UtcNow.AddDays(-$ageDays)}
        return [pscustomobject]@{LastBootUpTime=$bootTime}
    }
    if ($ClassName -cne 'Win32_Process') { throw 'Unexpected CIM class' }
    if ($Filter -ceq "Name='TiWorker.exe'") {
        if ($mode -eq 'workerError') { throw 'Synthetic unreadable process list' }
        if ($mode -eq 'worker') { [pscustomobject]@{ProcessId=19} }
        return
    }
    if ($Filter -cne "Name='LogonUI.exe'") { throw 'Unexpected process query' }
    if ($mode -eq 'screenError') { throw 'Synthetic screen access denied' }
    if ($mode -notin 'active','activeAndMsi','disconnected','transition','unsupportedState') {
        $path = if ($mode -eq 'foreignImage') {'C:\fixture\LogonUI.exe'} else {"$env:SystemRoot\System32\LogonUI.exe"}
        [pscustomobject]@{ProcessId=55;SessionId=$(if ($mode -eq 'differentSession') {8} else {3});ExecutablePath=$path}
    }
}
function Get-FixtureMutex([string]$Name) {
    if ($Name -cne 'Global\_MSIExecute') { throw 'Unexpected mutex' }
    if ($mode -eq 'mutexError') { throw 'Synthetic mutex access denied' }
    $mode -eq 'mutex' -or $mode -eq 'activeAndMsi'
}
function Invoke-FixtureShutdown {
    $calls.Add(($args -join '|'))
    if ($mode -eq 'shutdownThrow') { throw 'Synthetic missing executable' }
    $global:LASTEXITCODE = if ($mode -eq 'shutdownFailure') {5} else {0}
}
function Replace-Literal([string]$Source,[string]$Find,[string]$With) {
    if ($Source.IndexOf($Find) -lt 0 -or $Source.IndexOf($Find) -ne $Source.LastIndexOf($Find)) { throw 'Fixture boundary changed' }
    $Source.Replace($Find,$With)
}
$fix = Replace-Literal $bodies.fix_restart_overdue '[MilepostRestartSessions]::Read()' '@(Get-FixtureSessions)'
$fix = Replace-Literal $fix "[Threading.Mutex]::TryOpenExisting('Global\_MSIExecute', [ref]`$mutex)" "(Get-FixtureMutex 'Global\_MSIExecute')"
$fix = Replace-Literal $fix '& "$env:SystemRoot\System32\shutdown.exe"' 'Invoke-FixtureShutdown'
$success = 'Restart scheduled in 5 minutes.'
$userBusy = 'Deferred: someone is using this computer. Nothing was changed.'
$installing = 'Deferred: Windows is installing software. Nothing was changed.'
$noFlag = 'Not applicable: no restart is pending. Nothing was changed.'
$failure = 'Windows could not schedule the restart.'
$files = @('check','fix') | ForEach-Object { Join-Path ([IO.Path]::GetTempPath()) ('restart-fixture-' + [guid]::NewGuid().ToString('N') + '.ps1') }
try {
    [IO.File]::WriteAllText($files[0],$bodies.diag_restart_overdue)
    [IO.File]::WriteAllText($files[1],$fix)
    # Cbs, WU, fractional days since boot, expected metric. A null result requires an exception and no output.
    foreach ($case in @(
        @('normal',$false,$false,9,0), @('normal',$true,$false,9,9), @('normal',$false,$true,14.2,14),
        @('normal',$true,$false,0.3,1), @('normal',$false,$true,0.3,1), @('normal',$false,$false,0.3,0),
        @('normal',$true,$true,7.9,7), @('normal',$true,$true,11000,9999),
        @('registryDenied',$true,$false,14,$null), @('registryError',$true,$false,14,$null), @('missingCode',$false,$true,14,$null),
        @('bootError',$false,$false,14,$null), @('bootNull',$true,$false,14,$null), @('future',$false,$true,-2,$null)
    )) {
        $mode,$cbs,$wu,$ageDays,$wanted = $case
        foreach ($file in $(if ($null -eq $wanted) {$files} else {$files[0]})) {
            $calls=[Collections.Generic.List[string]]::new(); $reads=[Collections.Generic.List[string]]::new()
            $lines=[Collections.Generic.List[string]]::new(); $threw=$false
            try { & $file | ForEach-Object { $lines.Add($_) } } catch { $threw=$true }
            if ($null -eq $wanted) {
                if (!$threw -or $lines.Count -or $calls.Count) { throw "Expected inert failure for $mode" }
            } elseif ($threw -or $lines.Count -ne 1 -or $lines[0] -cne "MP-METRIC: custom_restart_overdue_days=$wanted" -or
                ($reads -join '|') -cne "$cbsPath|$wuPath" -or $calls.Count) { throw "Unexpected metric for $mode" }
        }
    }
    # Cbs, WU, reported active count (-1 = unknown), installer busy, fixed outcome, shutdown calls.
    foreach ($case in @(
        @('locked',$true,$false,0,$false,$success,1), @('signIn',$false,$true,0,$false,$success,1),
        @('disconnected',$true,$true,0,$false,$success,1), @('active',$true,$false,1,$false,$userBusy,0),
        @('switch',$true,$true,1,$false,$userBusy,0), @('differentSession',$true,$false,1,$false,$userBusy,0),
        @('foreignImage',$true,$false,1,$false,$userBusy,0), @('foreignOwner',$true,$false,1,$false,$userBusy,0),
        @('sessionError',$false,$true,-1,$false,$userBusy,0), @('transition',$true,$false,-1,$false,$userBusy,0),
        @('unsupportedState',$true,$true,-1,$false,$userBusy,0), @('screenError',$true,$false,-1,$false,$userBusy,0),
        @('ownerError',$true,$false,-1,$false,$userBusy,0), @('mutex',$true,$true,0,$true,$installing,0),
        @('worker',$true,$false,0,$true,$installing,0), @('workerError',$true,$true,0,$true,$installing,0),
        @('mutexError',$true,$false,0,$true,$installing,0), @('activeAndMsi',$false,$true,1,$true,$userBusy,0),
        @('activeAndMsi',$false,$false,1,$true,$noFlag,0), @('locked',$false,$false,0,$false,$noFlag,0),
        @('shutdownFailure',$true,$false,0,$false,$failure,1), @('shutdownThrow',$true,$true,0,$false,$failure,1)
    )) {
        $mode,$cbs,$wu,$count,$busy,$line,$callCount = $case
        $ageDays=if ($mode -eq 'signIn') {0.3} else {15.3}
        $calls=[Collections.Generic.List[string]]::new(); $reads=[Collections.Generic.List[string]]::new()
        $lines=@(& $files[1]); $code=$LASTEXITCODE
        $expectedCode=if ($line -ceq $success) {0} else {1}
        $json=[ordered]@{kind='restart_pending';cbs_pending=$cbs;wu_pending=$wu;uptime_days=[int][Math]::Floor($ageDays);active_sessions=$count;installer_busy=$busy} | ConvertTo-Json -Compress
        if ($code -ne $expectedCode -or $lines.Count -ne 2 -or $lines[0] -cne ('MP-PRESTATE-V1 ' + $json) -or $lines[1] -cne $line -or
            ($reads -join '|') -cne "$cbsPath|$wuPath" -or $calls.Count -ne $callCount -or
            ($callCount -eq 1 -and $calls[0] -cne ($expectedArguments -join '|'))) { throw "Unexpected restart result for $mode/$cbs/$wu (exit $code): $lines" }
    }
} finally { foreach ($file in $files) { if ([IO.File]::Exists($file)) { [IO.File]::Delete($file) } } }
'PASS restart catalog fixtures under Windows PowerShell 5.1'
exit 0
