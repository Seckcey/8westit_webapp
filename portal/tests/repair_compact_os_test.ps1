$ErrorActionPreference = 'Stop'
if ($PSVersionTable.PSVersion.Major -ne 5 -or $PSVersionTable.PSVersion.Minor -ne 1) { throw 'Use Windows PowerShell 5.1.' }
$errorsFound = 0
function Expect([string]$label, [bool]$ok) {
    if ($ok) { Write-Output "PASS $label" }
    else { Write-Output "FAIL $label"; $script:errorsFound++ }
}
$bodies = @{}
$catalog = node (Join-Path $PSScriptRoot '../../tests/repo/repair_compact_os_catalog.js') | ConvertFrom-Json
if ($LASTEXITCODE -ne 0) { throw 'Catalog body or pin mismatch.' }
foreach ($key in 'diag_compact_os_due','fix_compact_os','undo_compact_os') {
    $scriptBody = $catalog.$key
    Expect "$key has one pinned executable catalog body" (![string]::IsNullOrEmpty($scriptBody))
    $tokens = $null; $parseErrors = $null
    $null = [Management.Automation.Language.Parser]::ParseInput($scriptBody, [ref]$tokens, [ref]$parseErrors)
    Expect "$key parses in Windows PowerShell" ($parseErrors.Count -eq 0)
    if (!$parseErrors.Count) { $bodies[$key] = $scriptBody }
}
if ($errorsFound) { exit 1 }

$fix = $bodies.fix_compact_os
$undo = $bodies.undo_compact_os
$check = $bodies.diag_compact_os_due
$reasons = 'not_os_ntfs','unsupported','already_compact','state_unknown','not_low','too_little_free',
    'unknown_estimate','gain_too_small','cpu_too_weak','server','sql_server','exchange','hyperv_host',
    'bitlocker_busy','upgrade_pending','servicing_busy','outside_hours','user_active','on_battery'
foreach ($reason in $reasons) { Expect "fix can report $reason" ($fix -cmatch "['""]$reason['""]") }
foreach ($case in @(@($fix,'always'), @($undo,'never'))) {
    $body,$mode = $case
    Expect "one literal CompactOS $mode command" ($body -cmatch [regex]::Escape('C:\Windows\System32\compact.exe') -and
        [regex]::Matches($body, '/CompactOS:\w+', 'IgnoreCase').Count -eq 1 -and $body.Contains('/CompactOS:'+$mode))
}
Expect 'check has no process launch' ($check -notmatch 'Start-Process|compact\.exe')
Expect 'a busy compact process is checked' ($fix -match "['""]compact(?:\.exe)?['""]")
Expect 'fix starts the launch clock on its first line' (($fix -split "\n",2)[0] -ceq '$launchClock = [Diagnostics.Stopwatch]::StartNew()')
Expect 'fix observes the 150-second wait' ($fix -match '\b150(?:000)?\b')
foreach ($body in $bodies.Values) {
    Expect 'state reads are culture independent' ($body -notmatch '\.To(?:Lower|Upper)\(\)|\.(?:Caption|Description)\b|/CompactOS:query')
}
if ($errorsFound) { exit 1 }


# Load only the catalog's read-only function definitions. No assessment or repair entry point runs here.
function Test-CompactTempReader {
    $tokens=$null; $parseErrors=$null
    $tree=[Management.Automation.Language.Parser]::ParseInput($check,[ref]$tokens,[ref]$parseErrors)
    foreach ($name in 'Add-TempReader','Test-Skip','Test-Profile','Get-Roots','Open-Root','Read-Children','Measure-Unit','Get-RemainingTempBytes') {
        $definition=@($tree.EndBlock.Statements | Where-Object {
            $_ -is [Management.Automation.Language.FunctionDefinitionAst] -and $_.Name -ceq $name
        })
        if ($definition.Count -ne 1) { throw "Missing or duplicate reader function $name." }
        . ([scriptblock]::Create($definition[0].Extent.Text))
    }
    $clock=[Diagnostics.Stopwatch]::StartNew()
    try {
        $bytes=Get-RemainingTempBytes
        Expect 'unmodified native temp reader returns a nonnegative integer within 40 seconds' (
            $bytes -is [long] -and $bytes -ge 0 -and $clock.Elapsed.TotalSeconds -le 40)
    } catch { Expect "unmodified native temp reader failed ($($_.FullyQualifiedErrorId)): $($_.Exception.Message)" $false }

    . (Join-Path $PSScriptRoot 'fixtures/temp_fixture_times.ps1')
    $fixture=[IO.Directory]::CreateDirectory((Join-Path ([IO.Path]::GetTempPath()) ('mp-compact-reader-'+[guid]::NewGuid().ToString('N'))))
    $aged=Join-Path $fixture.FullName 'aged.tmp'
    $young=Join-Path $fixture.FullName 'young.tmp'
    try {
        [IO.File]::WriteAllBytes($aged,[byte[]]::new(173))
        [IO.File]::WriteAllBytes($young,[byte[]]::new(29))
        $old=[datetime]::UtcNow.AddDays(-10).ToFileTimeUtc()
        [TempFixtureTimes]::Set($aged,$old,$old)
        & {
            # Supply only the fixture root. Opening, enumerating and measuring use the real reader.
            function Get-Roots { [pscustomobject]@{Path=$fixture.FullName;Profile=$null} }
            Expect 'native temp reader counts exactly the 173 aged bytes' ((Get-RemainingTempBytes) -ceq 173L)
        }
    } catch { Expect "aged temp fixture failed: $($_.Exception.Message)" $false }
    finally {
        [IO.File]::Delete($aged); [IO.File]::Delete($young); $fixture.Delete()
    }
}
Test-CompactTempReader
$readerFailures=$errorsFound

# Stub inventory and native boundaries. The production classifiers, estimate arithmetic,
# window checks, fixed output, ordering and command dispatch run unchanged.
function Throw-FixtureCimError([Microsoft.Management.Infrastructure.NativeErrorCode]$code) {
    # The public exception constructor does not take the provider's native status.
    $exception=[Microsoft.Management.Infrastructure.CimException]::new('Synthetic CIM provider error.')
    $exception.GetType().GetProperty('NativeErrorCode').SetValue($exception,$code)
    throw $exception
}
function Get-CimInstance($ClassName,$Filter,$Namespace,$Property,$OperationTimeoutSec,$ErrorAction) {
    if ($f.fail -eq $ClassName) { throw 'Simulated CIM read failure.' }
    switch ($ClassName) {
        Win32_LogicalDisk { [pscustomobject]@{DeviceID='C:'; FileSystem=$f.fs; DriveType=$f.type; FreeSpace=$f.free; Size=$f.size} }
        Win32_OperatingSystem { [pscustomobject]@{ProductType=$f.product; Version=$f.version; BuildNumber=$f.build; WindowsDirectory=$f.windows; SystemDrive=$f.osDrive} }
        UWF_Filter {
            if ($f.uwfError) { Throw-FixtureCimError $f.uwfError }
            [pscustomobject]@{CurrentEnabled=[bool]$f.uwf}
        }
        Win32_Processor { [pscustomobject]@{NumberOfLogicalProcessors=$f.logical; MaxClockSpeed=$f.mhz} }
        Win32_EncryptableVolume {
            if ($Filter -cne "DriveLetter='C:'") { throw 'Unscoped BitLocker query.' }
            if (!$f.noVolume) { [pscustomobject]@{DriveLetter='C:'} }
        }
        Win32_Process {
            $reads.Add('process')
            if ($Filter -eq "Name='LogonUI.exe'") {
                if ($f.screen) { [pscustomobject]@{SessionId=3;ProcessId=67;ExecutablePath=$f.screen} }
            } elseif ($f.process -and $Filter.Contains("Name='$($f.process)'")) { [pscustomobject]@{Name=$f.process} }
        }
        Win32_SystemEnclosure { [pscustomobject]@{ChassisTypes=$f.types} }
        Win32_Battery {
            $reads.Add('battery')
            if ($f.battery) { [pscustomobject]@{BatteryStatus=$f.battery; EstimatedChargeRemaining=$f.charge} }
        }
        Win32_UserProfile { $reads.Add('temp') }
        default { throw "Unexpected CIM class $ClassName" }
    }
}
function Get-CimClass($Namespace,$ClassName,$OperationTimeoutSec,$ErrorAction) {
    if ($ClassName -ne 'Win32_EncryptableVolume' -or $f.fail -eq 'class') { throw 'Simulated class reading failure.' }
    if ($f.blError) { Throw-FixtureCimError $f.blError }
    [pscustomobject]@{CimClassName=$ClassName}
}
function Invoke-CimMethod($Namespace,$ClassName,$MethodName,$Arguments,$InputObject,$OperationTimeoutSec,$ErrorAction) {
    switch ($MethodName) {
        EnumKey {
            if ($f.fail -eq 'registry') { throw 'Simulated registry failure.' }
            $rc = 2
            if ($f.reg -and $Arguments.sSubKeyName -like ('*'+$f.reg)) { $rc = 0 }
            [pscustomobject]@{ReturnValue=$rc}
        }
        GetConversionStatus {
            if ($f.fail -eq 'conversion') { throw 'Simulated conversion query failure.' }
            [pscustomobject]@{ReturnValue=$f.blResult; ConversionStatus=$f.conversion}
        }
        GetOwnerSid { [pscustomobject]@{ReturnValue=0; Sid=$f.sid} }
        default { throw "Unexpected CIM method $MethodName" }
    }
}
function Get-Service($ErrorAction) {
    if ($f.fail -eq 'service') { throw 'Simulated service enumeration failure.' }
    foreach ($name in $f.services) { [pscustomobject]@{Name=$name; Status='Stopped'} }
}
function Test-Path($LiteralPath,$ErrorAction) {
    if ($LiteralPath -cne 'C:\$WINDOWS.~BT' -or $f.fail -eq 'upgrade') { throw 'Simulated upgrade path error.' }
    $f.upgrade
}
function Get-Date { $reads.Add('hour'); [datetime]::new(2026,11,21,$f.hour,0,0) }
function Read-FixtureBacking($path) {
    $reads.Add($path)
    if (!$path.EndsWith('\attrib.exe')) {
        if ($f.backing -eq 'all') { return 0,1,2 }
        return 342,0,0
    }
    switch ($f.backing) {
        'missing' { throw 'File not found.' }
        'unopenable' { throw 'Access denied.' }
        'error' { return 5,0,0 }
        'wim' { return 0,1,1 }
        'unknown-version' { return 0,2,2 }
        'mixed' { return 0,1,2 }
        'all' { return 0,1,2 }
        default { return 342,0,0 }
    }
}
function Get-FixtureSessions {
    $reads.Add('sessions')
    if ($f.fail -eq 'sessions') { throw 'Simulated WTS failure.' }
    [pscustomobject]@{Id=0; State=0}
    if ($null -ne $f.session) { [pscustomobject]@{Id=3; State=$f.session} }
}
function Read-FixturePower([ref]$reading) {
    if ($f.fail -eq 'power') { return $false }
    $status=[MilepostCompactPower+Status]::new()
    $status.AC=$f.ac; $status.Flag=$f.flag; $status.Percent=$f.percent
    $reading.Value=$status
    $true
}
function Get-FixtureEntries($directory) {
    $reads.Add('estimate')
    if ($f.fail -eq 'listing') { throw 'Simulated access denied.' }
    if ($directory.Name -ne 'System32') { return }
    $entry = [pscustomobject]@{Length=$f.bytes; Extension='.dll'; Attributes=0}
    if ($f.overEntries) {
        $entry.Length=0
        return ,(@($entry) * 200001)
    }
    $entry
    [pscustomobject]@{Length=9999999999;Extension='.txt';Attributes=0}
    if ($f.overflow) { [pscustomobject]@{Length=9007199254740992L;Extension='.sys';Attributes=0} }
}
function Get-FixtureCursor {
    $cursor=[pscustomobject]@{Used=$false; Current=[pscustomobject]@{Skip=$false}}
    $cursor | Add-Member ScriptMethod MoveNext { if ($this.Used -or !$f.tempBytes) { return $false }; $this.Used=$true; $true }
    $cursor | Add-Member ScriptMethod Dispose {}
    $cursor
}
function Get-FixtureUnit {
    $unit=[pscustomobject]@{Files=1;Bytes=$f.tempBytes}
    $unit | Add-Member ScriptMethod Dispose {}
    $unit
}
function Start-Process($FilePath,$ArgumentList,$WindowStyle,[switch]$PassThru) {
    $starts.Add("$FilePath $ArgumentList $WindowStyle $PassThru")
    $startLines.Add($lines.Count)
    if ($f.fail -eq 'launch') { throw 'Simulated launch failure.' }
    $proc=[pscustomobject]@{ExitCode=$f.exitCode}
    $proc | Add-Member ScriptMethod WaitForExit { param($timeout); $waits.Add($timeout); !$f.stillRunning }
    $proc
}
function Convert-FixtureScript([string]$key,[string]$body) {
    $tokens=[ordered]@{
        '$env:SystemDrive'='$f.sysDrive'
        '$env:SystemRoot'='$($f.sysRoot)'
        '[Environment]::Is64BitProcess'='$f.host64'
        '$directory.Attributes'='$f.rootAttributes'
        '$directory.EnumerateFileSystemInfos()'='(Get-FixtureEntries $directory)'
        '$timer.Elapsed.TotalSeconds'='$f.elapsed'
    }
    if ($key -ne 'undo_compact_os') {
        $tokens['[MilepostCompactFile]::Read($path)']='(Read-FixtureBacking $path)'
        $tokens['$dir = Open-Root $root $chain']='$dir = $root'
        $tokens['$cursor = Read-Children $dir']='$cursor = Get-FixtureCursor'
        $tokens['$unit = Measure-Unit $dir $entry']='$unit = Get-FixtureUnit'
    }
    if ($key -eq 'fix_compact_os') {
        $tokens['[MilepostRestartSessions]::Read()']='(Get-FixtureSessions)'
        $tokens['[MilepostCompactPower]::GetSystemPowerStatus([ref]$power)']='(Read-FixturePower ([ref]$power))'
        $tokens['[Threading.Mutex]::TryOpenExisting(''Global\_MSIExecute'', [ref]$mutex)']='$f.mutex'
        $tokens['$launchClock.Elapsed.TotalSeconds']='$f.launchElapsed'
    }
    foreach ($token in $tokens.Keys) {
        if (!$body.Contains($token)) { throw "Missing fixture token in $key ($token)" }
        $body=$body.Replace($token,$tokens[$token])
    }
    return $body
}
$defaults = @{fs='NTFS';type=3;free=2GB;size=100GB;product=1;version='10.0.22631';build=22631;windows='C:\Windows';
    osDrive='C:';sysDrive='C:';sysRoot='C:\Windows';host64=$true;logical=4;mhz=2400;launchElapsed=0;conversion=1;blResult=0;
    hour=22;ac=1;flag=128;percent=255;types=@(3);sid='S-1-5-18';bytes=8GB;rootAttributes=16;elapsed=0;exitCode=0}
$cases = [Collections.Generic.List[object]]::new()
function Case([string]$group,[string]$label,[hashtable]$fields,[string]$reason,[int]$metric) {
    $cases.Add(@{Group=$group;Label=$label;Fields=$fields;Reason=$reason;Metric=$metric})
}
Case 'S-W10' 'both-OS list' @{version='10.0.19045';build=19045} act 2
Case 'S-W10' 'older build' @{version='10.0.10239';build=10239} unsupported 1
Case 'S-W10' '32-bit host' @{host64=$false} unsupported 1
Case 'S-W10' 'other Windows root' @{sysRoot='D:\Windows'} unsupported 1
Case 'S-W10' 'write filter active' @{uwf=$true} unsupported 1
foreach ($kind in 'missing','unopenable','error','wim','unknown-version','mixed') {
    Case 'State read' $kind @{backing=$kind} state_unknown 1
}
foreach ($row in @(@{sysDrive='D:'},@{osDrive='D:'},@{type=2},@{fs='ReFS'},@{fs='FAT32'},@{fs='exFAT'},
    @{fail='Win32_LogicalDisk'},@{free=101GB},@{free=-1})) {
    Case 'Drive and file system' ($row.Values -join ',') $row not_os_ntfs 1
}
Case 'Drive and file system' 'not low' @{free=50GB} not_low 1
Case 'Drive and file system' 'remaining temp resolves low disk' @{tempBytes=5GB} not_low 1
Case 'Drive and file system' 'less than 1 GiB free' @{free=(1GB-1)} too_little_free 1
Case 'Drive and file system' 'one GiB free' @{free=1GB} act 2
foreach ($row in @(@{logical=1},@{logical=2},@{mhz=1499})) { Case 'CPU' ($row.Values -join ',') $row cpu_too_weak 1 }
foreach ($service in 'MSSQLSERVER','MSSQL$SQLEXPRESS','SQLAgent$X','SQLSERVERAGENT') {
    Case 'S-SQL' "stopped $service" @{services=@($service)} sql_server 1
}
Case 'S-SQL' 'instance registry without service' @{reg='Instance Names\SQL'} sql_server 1
Case 'S-SQL' 'service enumeration fails' @{fail='service'} sql_server 1
Case 'S-SQL' 'registry query fails' @{fail='registry'} sql_server 1
Case 'S-EXCH' 'Exchange service' @{services=@('MSExchangeIS')} exchange 1
Case 'S-EXCH' 'server before Exchange' @{product=3;services=@('MSExchangeIS')} server 1
Case 'S-HV' 'vmms stopped' @{services=@('vmms')} hyperv_host 1
Case 'S-HV' 'vmcompute alone' @{services=@('vmcompute')} act 2
foreach ($status in 0..5) {
    if ($status -le 1) { Case 'S-BL' "status $status" @{conversion=$status} act 2 }
    else { Case 'S-BL' "status $status" @{conversion=$status} bitlocker_busy 1 }
}
foreach ($row in @(@{fail='class'},@{fail='conversion'},@{blResult=1},@{noVolume=$true},@{fail='Win32_EncryptableVolume'})) {
    Case 'S-BL' ($row.Values -join ',') $row bitlocker_busy 1
}
foreach ($code in 'InvalidClass','InvalidNamespace') {
    Case 'S-BL' "optional BitLocker provider $code" @{blError=$code} act 2
    Case 'S-W10' "optional UWF provider $code" @{uwfError=$code} act 2
}
Case 'S-BL' 'provider access denied' @{blError='AccessDenied'} bitlocker_busy 1
Case 'S-W10' 'UWF provider access denied' @{uwfError='AccessDenied'} unsupported 1
Case 'S-UPG' 'upgrade directory' @{upgrade=$true} upgrade_pending 1
Case 'S-UPG' 'unreadable upgrade directory' @{fail='upgrade'} upgrade_pending 1
foreach ($reg in 'RebootPending','RebootRequired') { Case 'S-UPG' $reg @{reg=$reg} servicing_busy 2 }
foreach ($name in 'TiWorker.exe','dism.exe','DismHost.exe','msiexec.exe','compact.exe') {
    Case 'S-DISM' $name @{process=$name} servicing_busy 2
}
Case 'S-DISM' 'MSI mutex' @{mutex=$true} servicing_busy 2
Case 'S-DISM' 'process read fails' @{fail='Win32_Process'} servicing_busy 2
Case 'S-COMPACT' 'all CompactOS-backed' @{backing='all'} already_compact 0
Case 'S-COMPACT' 'already compact and plenty of space' @{backing='all';free=50GB} already_compact 0
Case 'S-COMPACT' 'partly compact' @{backing='mixed'} state_unknown 1
foreach ($type in 8,9,10,14,30,31,32) { Case 'S-BATT' "portable chassis $type, no battery" @{types=@(3,$type)} on_battery 2 }
Case 'S-BATT' 'unknown chassis zero, no battery' @{types=@(0)} on_battery 2
Case 'S-BATT' 'desktop no battery' @{} act 2
Case 'S-BATT' 'battery read fails' @{fail='Win32_Battery'} on_battery 2
Case 'S-BATT' 'discharging' @{battery=1;ac=1;flag=1;percent=91;charge=91} on_battery 2
Case 'S-BATT' 'off mains' @{battery=2;ac=0;flag=1;percent=91;charge=91} on_battery 2
Case 'S-BATT' '49 percent' @{battery=2;flag=1;percent=49;charge=49} on_battery 2
Case 'S-BATT' '50 percent' @{battery=2;flag=1;percent=50;charge=50} act 2
Case 'S-BATT' 'charged' @{battery=3;flag=1;percent=100;charge=100} act 2
Case 'S-BATT' 'native power read fails' @{fail='power'} on_battery 2
Case 'S-BATT' 'unknown AC' @{ac=255} on_battery 2
foreach ($hour in 3,20) { Case 'Hours' "$hour open" @{hour=$hour} act 2 }
foreach ($hour in 4,19) { Case 'Hours' "$hour closed" @{hour=$hour} outside_hours 2 }
foreach ($row in @(@{session=0},@{session=1},@{session=3},@{fail='sessions'},
    @{session=0;screen='C:\Windows\System32\LogonUI.exe';sid='S-1-5-21-10'},@{session=0;screen='C:\Other\LogonUI.exe'})) {
    Case 'Session activity' ($row.Values -join ',') $row user_active 2
}
foreach ($row in @(@{session=4},@{session=6},@{session=0;screen='C:\Windows\System32\LogonUI.exe'})) {
    Case 'Session activity' ($row.Values -join ',') $row act 2
}
foreach ($row in @(@{overEntries=$true},@{elapsed=60},@{fail='listing'},@{overflow=$true},@{rootAttributes=1040})) {
    Case 'Estimate bounds' ($row.Keys -join ',') $row unknown_estimate 1
}
Case 'Worth thresholds' 'one byte short' @{bytes=3579139410L} gain_too_small 1
Case 'Worth thresholds' 'one GiB below 0.5 percent' @{bytes=3579139414L;size=(200GB+1)} gain_too_small 1
Case 'Worth thresholds' 'equals both thresholds' @{bytes=3579139414L;size=200GB} act 2
Case 'Launch budget' '120 seconds' @{launchElapsed=120} act 2
Case 'Launch budget' '121 seconds' @{launchElapsed=121} unknown_estimate 2
Case 'S-CULT' 'mixed Windows and NTFS casing' @{sysRoot='C:\WINDOWS';fs='ntfs'} act 2
Case 'Process result' 'still running' @{stillRunning=$true} act 2
Case 'Process result' 'nonzero' @{exitCode=3} act 2
Case 'Process result' 'launch failure' @{fail='launch'} act 2

$reads=[Collections.Generic.List[string]]::new()
$starts=[Collections.Generic.List[string]]::new()
$waits=[Collections.Generic.List[int]]::new()
$lines=[Collections.Generic.List[string]]::new()
$startLines=[Collections.Generic.List[int]]::new()
$files=@{}
function Run-Fixture($key) {
    $reads.Clear(); $starts.Clear(); $waits.Clear(); $lines.Clear(); $startLines.Clear()
    & $files[$key] | ForEach-Object { $lines.Add([string]$_) }
    return @{Lines=$lines.ToArray();Exit=$LASTEXITCODE;Starts=$starts.ToArray();Waits=$waits.ToArray();AtLaunch=($startLines -join ',');Reads=$reads.ToArray()}
}
$sentences=@{}
$sentenceSource=[IO.File]::ReadAllText((Join-Path $PSScriptRoot '../lib/repair_recipes.php'))
foreach ($match in [regex]::Matches($sentenceSource,"(?m)^    '([a-z_]+)'=>'([^']+)',\r?$")) { $sentences[$match.Groups[1].Value]=$match.Groups[2].Value }
$culture=[Threading.Thread]::CurrentThread.CurrentCulture
$uiCulture=[Threading.Thread]::CurrentThread.CurrentUICulture
$comparisons=0
try {
    foreach ($key in $bodies.Keys) {
        $files[$key]=Join-Path ([IO.Path]::GetTempPath()) ('mp-compact-fixture-'+[guid]::NewGuid().ToString('N')+'.ps1')
        [IO.File]::WriteAllText($files[$key],(Convert-FixtureScript $key $bodies[$key]))
    }
    $seen=@{}
    foreach ($case in $cases) {
        $english=$null
        foreach ($locale in 'en-US','de-DE','tr-TR','ja-JP') {
            [Threading.Thread]::CurrentThread.CurrentCulture=[Globalization.CultureInfo]::GetCultureInfo($locale)
            [Threading.Thread]::CurrentThread.CurrentUICulture=[Globalization.CultureInfo]::GetCultureInfo($locale)
            $f=$defaults.Clone()
            foreach ($k in $case.Fields.Keys) { $f[$k]=$case.Fields[$k] }
            $result=Run-Fixture 'fix_compact_os'
            $diag=Run-Fixture 'diag_compact_os_due'
            $facts=$null
            if ($result.Lines.Count -and $result.Lines[0].StartsWith('MP-PRESTATE-V1 ')) { $facts=$result.Lines[0].Substring(15) | ConvertFrom-Json }
            $reason=$case.Reason
            $ok=$result.Lines.Count -eq 2 -and $facts.reason -ceq $reason -and $facts.kind -ceq 'compact_os'
            if ($reason -eq 'act') {
                $ok=$ok -and $facts.decision -ceq 'act' -and $result.AtLaunch -eq 1 -and $result.Starts.Count -eq 1 -and
                    $result.Starts[0] -ceq 'C:\Windows\System32\compact.exe /CompactOS:always Hidden True' -and
                    ($f.fail -eq 'launch' -or ($result.Waits -join ',') -eq '150000') -and $result.Exit -eq [int]($f.exitCode -ne 0 -or $f.fail -eq 'launch')
                if ($f.stillRunning) { $ok=$ok -and $result.Lines[1] -like '*still running*' }
            } else {
                $seen[$reason]=$true
                $ok=$ok -and $facts.decision -ceq 'none' -and $result.Exit -eq 1 -and !$result.Starts.Count -and $result.Lines[1] -ceq $sentences[$reason]
            }
            $ok=$ok -and $diag.Exit -eq 0 -and !$diag.Starts.Count -and $diag.Lines.Count -eq 1 -and
                $diag.Lines[0] -ceq "MP-METRIC: custom_compact_os_due=$($case.Metric)" -and !($diag.Reads -match '^(battery|hour|process|sessions)$')
            if ($reason -in 'not_os_ntfs','unsupported','server','sql_server','exchange','hyperv_host','bitlocker_busy','upgrade_pending','already_compact','state_unknown','cpu_too_weak','too_little_free' -or $case.Label -eq 'not low') {
                $ok=$ok -and !($diag.Reads -match '^(estimate|temp)$')
            }
            if ($reason -eq 'state_unknown') {
                $expectedState=if ($f.backing -eq 'mixed') { 'mixed' } else { 'unknown' }
                $ok=$ok -and $facts.state -ceq $expectedState
            }
            if ($case.Label -eq 'both-OS list') {
                $expectedList='notepad.exe,where.exe,findstr.exe,sort.exe,whoami.exe,attrib.exe'
                $actualList=(($diag.Reads -like 'C:\Windows\System32\*') | ForEach-Object { [IO.Path]::GetFileName($_) }) -join ','
                $ok=$ok -and $actualList -ceq $expectedList
            }
            # Undo recomputes its own estimate, independent of any fix prestate.
            $f=$defaults.Clone()
            $f.free=if ($case.Metric -eq 2) { [long][Math]::Floor(([decimal]$f.bytes*3)/10)+2GB } else { 2GB }
            $f.process=$case.Fields.process
            if ($case.Fields.fail -eq 'Win32_Process') { $f.fail='Win32_Process' }
            $undoBusy=$f.process -in 'compact.exe','TiWorker.exe','dism.exe','DismHost.exe' -or $f.fail -eq 'Win32_Process'
            $undoResult=Run-Fixture 'undo_compact_os'
            if ($case.Metric -eq 2 -and $undoBusy) {
                $ok=$ok -and $undoResult.Exit -eq 1 -and !$undoResult.Starts.Count -and $undoResult.Lines.Count -eq 1 -and
                    $undoResult.Lines[0] -ceq 'Undo cannot start while compression or Windows servicing is running or its status could not be checked.'
            } elseif ($case.Metric -eq 2) {
                $ok=$ok -and $undoResult.Exit -eq 0 -and $undoResult.Starts.Count -eq 1 -and
                    $undoResult.Starts[0] -ceq 'C:\Windows\System32\compact.exe /CompactOS:never Hidden True' -and ($undoResult.Waits -join ',') -eq '150000'
            } else { $ok=$ok -and $undoResult.Exit -eq 1 -and !$undoResult.Starts.Count }
            $output=(@($result.Exit)+$result.Lines+$result.Starts+@($diag.Exit)+$diag.Lines+@($undoResult.Exit)+$undoResult.Lines+$undoResult.Starts) -join [char]10
            if ($locale -eq 'en-US') { $english=$output }
            else { $ok=$ok -and $english -ceq $output; $comparisons++ }
            if (!$ok) { Expect "$($case.Group) $($case.Label) $locale wanted $reason/$($case.Metric), start line $($result.AtLaunch), wait $($result.Waits), undo $($undoResult.Exit), got $output" $false }
        }
    }
    foreach ($group in ($cases.Group | Select-Object -Unique)) { if ($errorsFound -eq $readerFailures) { Write-Output "PASS $group raw readings" } }
    Expect 'all nineteen refusal reasons executed' ($seen.Count -eq 19)
    Expect "S-CULT $comparisons comparisons of fix, check and undo against en-US" ($comparisons -eq $cases.Count*3 -and $errorsFound -eq $readerFailures)
} finally {
    [Threading.Thread]::CurrentThread.CurrentCulture=$culture
    [Threading.Thread]::CurrentThread.CurrentUICulture=$uiCulture
    foreach ($file in $files.Values) { if ([IO.File]::Exists($file)) { [IO.File]::Delete($file) } }
}
if ($errorsFound) { exit 1 }
exit 0
