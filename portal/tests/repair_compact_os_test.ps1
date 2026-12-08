$ErrorActionPreference = 'Stop'
$source = [IO.File]::ReadAllText((Join-Path $PSScriptRoot '../lib/script_catalog.php'))
$errorsFound = 0
function Expect([string]$label, [bool]$ok) {
    if ($ok) { Write-Output "PASS $label" }
    else { Write-Output "FAIL $label"; $script:errorsFound++ }
}
$bodies = @{}
foreach ($key in 'diag_compact_os_due','fix_compact_os','undo_compact_os') {
    # Stop at the next entry, so an absent body cannot borrow another recipe's nowdoc.
    $pattern = "(?s)'key'\s*=>\s*'$key'(?:(?!'key'\s*=>).)*?'body'\s*=>\s*<<<'PS'\r?\n(?<body>.*?)\r?\nPS,"
    $entries = [regex]::Matches($source, $pattern)
    Expect "$key has one executable catalog body" ($entries.Count -eq 1)
    if ($entries.Count -ne 1) { continue }
    $scriptBody = $entries[0].Groups['body'].Value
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
Expect 'fix observes the 150-second wait' ($fix -match '\b150(?:000)?\b')
foreach ($body in $bodies.Values) {
    Expect 'state reads are culture independent' ($body -notmatch '\.To(?:Lower|Upper)\(\)|\.(?:Caption|Description)\b|/CompactOS:query')
}
if ($errorsFound) { exit 1 }

# Exercise the early branches with raw OS/service/disk records. No real service or disk inventory is read.
$listings = [Collections.Generic.List[string]]::new()
$starts = [Collections.Generic.List[string]]::new()
function Get-CimInstance($ClassName,$Filter,$Namespace,$Property,$ErrorAction) {
    switch ($ClassName) {
        'Win32_LogicalDisk' { return [pscustomobject]@{DeviceID='C:';FileSystem='NTFS';DriveType=3;FreeSpace=$free;Size=100GB} }
        'Win32_OperatingSystem' { return [pscustomobject]@{ProductType=$product;Version='10.0.22631';BuildNumber='22631';WindowsDirectory='C:\Windows';SystemDrive='C:'} }
        'Win32_Processor' { return [pscustomobject]@{NumberOfLogicalProcessors=4;NumberOfCores=4;MaxClockSpeed=2400} }
        'Win32_ComputerSystem' { return [pscustomobject]@{NumberOfLogicalProcessors=4;PCSystemType=1} }
        'Win32_SystemEnclosure' { return [pscustomobject]@{ChassisTypes=@(3)} }
        'Win32_Service' { if ($service) { return [pscustomobject]@{Name=$service;State='Stopped'} }; return }
        'Win32_Battery' { return }
        'Win32_Process' { return }
        default { throw "Unexpected raw reading $ClassName" }
    }
}
function Get-Service($Name,$ErrorAction) {
    if ($service -and (!$Name -or $service -like $Name)) { [pscustomobject]@{Name=$service;Status='Stopped'} }
}
function Get-ChildItem($Path,$LiteralPath,$Filter,$ErrorAction,[switch]$File,[switch]$Recurse,[switch]$Force) {
    $listings.Add("$Path$LiteralPath")
}
function Start-Process($FilePath,$ArgumentList,$WindowStyle,[switch]$PassThru) {
    $starts.Add("$FilePath $ArgumentList")
    throw 'Unexpected process request on an early refusal'
}
function Invoke-Fixture([string]$text) {
    $listings.Clear(); $starts.Clear()
    $scriptFile = Join-Path ([IO.Path]::GetTempPath()) ('mp-compact-test-'+[guid]::NewGuid().ToString('N')+'.ps1')
    try {
        [IO.File]::WriteAllText($scriptFile, $text)
        $lines = @(& $scriptFile)
        return @{Lines=$lines; Exit=$LASTEXITCODE}
    } finally { Remove-Item -LiteralPath $scriptFile -Force }
}
$free = 50GB; $product = 1; $service = $null
$healthy = Invoke-Fixture $check
Expect 'not-low check returns before a directory listing' ($healthy.Exit -eq 0 -and $listings.Count -eq 0 -and $starts.Count -eq 0 -and
    ($healthy.Lines -match '^MP-METRIC: custom_compact_os_due=1$').Count -eq 1)
$free = 2GB
$culture = [Threading.Thread]::CurrentThread.CurrentCulture
$uiCulture = [Threading.Thread]::CurrentThread.CurrentUICulture
try {
    foreach ($sample in @(@(3,'MSExchangeIS','server'), @(1,'MSExchangeIS','exchange'), @(1,'vmms','hyperv_host'),
        @(1,'MSSQLSERVER','sql_server'), @(1,'MSSQL$SQLEXPRESS','sql_server'), @(1,'SQLAgent$X','sql_server'), @(1,'SQLSERVERAGENT','sql_server'))) {
        $product,$service,$reason = $sample
        $english = $null
        foreach ($locale in 'en-US','de-DE','tr-TR','ja-JP') {
            [Threading.Thread]::CurrentThread.CurrentCulture = [Globalization.CultureInfo]::GetCultureInfo($locale)
            [Threading.Thread]::CurrentThread.CurrentUICulture = [Globalization.CultureInfo]::GetCultureInfo($locale)
            $result = Invoke-Fixture $fix
            $prestate = $null
            if ($result.Lines.Count -gt 0 -and $result.Lines[0] -like 'MP-PRESTATE-V1 *') {
                $prestate = $result.Lines[0].Substring(15) | ConvertFrom-Json
            }
            Expect "$service/$locale refuses $reason with prestate first, one sentence, no launch" ($result.Exit -eq 1 -and
                $null -ne $prestate -and $prestate.reason -ceq $reason -and $prestate.decision -ceq 'none' -and
                $result.Lines.Count -eq 2 -and $result.Lines[1] -match '\.$' -and $starts.Count -eq 0)
            $output = [string]::Join([Environment]::NewLine, $result.Lines)
            if ($locale -eq 'en-US') { $english = $output }
            else { Expect "$service/$locale matches en-US byte for byte" ($english -ceq $output) }
        }
    }
} finally {
    [Threading.Thread]::CurrentThread.CurrentCulture = $culture
    [Threading.Thread]::CurrentThread.CurrentUICulture = $uiCulture
}
if ($errorsFound) { exit 1 }
exit 0
