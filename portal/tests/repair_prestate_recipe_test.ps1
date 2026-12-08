# Run the exact catalog prefixes. Every device read in these prefixes has a local fixture.
$ErrorActionPreference = 'Stop'
if ($PSVersionTable.PSVersion.Major -ne 5 -or $PSVersionTable.PSVersion.Minor -ne 1) {
    throw 'Run this test with Windows PowerShell 5.1.'
}
$source = [IO.File]::ReadAllText((Join-Path $PSScriptRoot '../lib/script_catalog.php'))
Add-Type -AssemblyName System.ServiceProcess
$marker = 'MP-PRESTATE-V1 '
$mode = 'normal'
function Assert-QuietModuleLoad {
    if ($ProgressPreference -ne 'SilentlyContinue') { throw 'First-use progress could precede the marker' }
    Write-Progress -Activity 'Synthetic first module load' -Completed
}
function Get-Service($Name, $ErrorAction) {
    Assert-QuietModuleLoad
    if ($Name -cne $expectedService -or $mode -eq 'fail') { throw 'Service fixture unavailable' }
    [pscustomobject]@{Name=$Name; Status=[System.ServiceProcess.ServiceControllerStatus]::Stopped
        StartType=[System.ServiceProcess.ServiceStartMode]::Automatic}
}
function Get-Date { Assert-QuietModuleLoad; [datetime]'2026-11-17T12:00:00Z' }
function Get-Item($LiteralPath, [switch]$Force) {
    if (-not $Force -or $LiteralPath -cnotin 'C:\','C:\Windows','C:\Windows\Temp') { throw 'Unexpected ancestor' }
    $attr = [IO.FileAttributes]::Directory
    if ($mode -eq 'linked' -and $LiteralPath -ceq 'C:\Windows') { $attr = $attr -bor [IO.FileAttributes]::ReparsePoint }
    [pscustomobject]@{PSIsContainer=$true; Attributes=$attr}
}
function Get-CimInstance($ClassName, $Filter, $ErrorAction) {
    if ($ClassName -cne 'Win32_LogicalDisk' -or $Filter -cne "DeviceID='C:'" -or $mode -eq 'fail') { throw 'Disk fixture unavailable' }
    if ($mode -eq 'incomplete') { return [pscustomobject]@{Size=17179869184L} }
    [pscustomobject]@{FreeSpace=4294967296L; Size=17179869184L}
}
function Get-ChildItem($LiteralPath, [switch]$Force, [switch]$File) {
    if ($LiteralPath -ceq "$env:SystemRoot\System32\spool\PRINTERS") {
        Assert-QuietModuleLoad
        if (-not $File -or -not $Force -or $mode -eq 'unreadable') { throw 'Queue listing unavailable' }
        if ($mode -ne 'empty') { 'one.spl'; 'two.shd' }
        return
    }
    if ($LiteralPath -cne 'C:\Windows\Temp' -or -not $Force -or -not $File) { throw 'Unexpected candidate listing' }
    if ($mode -eq 'empty') { return }
    $old = (Get-Date).AddDays(-2)
    if ($mode -eq 'lengthMissing') { return [pscustomobject]@{LastWriteTime=$old; Attributes=[IO.FileAttributes]::Normal} }
    [pscustomobject]@{LastWriteTime=$old; Attributes=[IO.FileAttributes]::Normal; Length=4294967297L}
    [pscustomobject]@{LastWriteTime=$old; Attributes=[IO.FileAttributes]::Normal; Length=7}
    [pscustomobject]@{LastWriteTime=(Get-Date).AddHours(-24); Attributes=[IO.FileAttributes]::Normal; Length=3}
    [pscustomobject]@{LastWriteTime=$old; Attributes=[IO.FileAttributes]::ReparsePoint; Length=15}
}
function Get-MpComputerStatus {
    Assert-QuietModuleLoad
    if ($mode -eq 'fail') { throw 'Defender fixture unavailable' }
    if ($mode -eq 'incomplete') { return [pscustomobject]@{AntivirusEnabled=$true; AMServiceEnabled=$true; AntivirusSignatureVersion='1.2.3'; AMEngineVersion='4.5.6'} }
    [pscustomobject]@{AntivirusEnabled=$mode -ne 'inactive'; AMServiceEnabled=$true
        AntivirusSignatureVersion='1.2.3'; AMEngineVersion='4.5.6'
        # Defender reports the largest UInt32 when its signatures have never updated. The fix must still run then.
        AntivirusSignatureAge=$(if ($mode -eq 'neverUpdated') { [uint32]::MaxValue } else { [uint32]2 })}
}

$expected = [ordered]@{
    maint_clear_print_queue = [ordered]@{name='Spooler'; status='Stopped'; job_files=2}
    fix_restart_spooler = [ordered]@{name='Spooler'; status='Stopped'; start_type='Automatic'}
    maint_clear_temp = [ordered]@{free_bytes=4294967296L; size_bytes=17179869184L; candidate_files=2; candidate_bytes=4294967304L}
    sec_defender_update_sigs = [ordered]@{signature_version='1.2.3'; engine_version='4.5.6'; signature_age_days=2}
}
# The exact bytes each script prints. portal/tests/repair_prestate_test.php pins the same literals: the
# server accepts a line only when it matches its own spelling of the values byte for byte.
$printed = @{
    'maint_clear_print_queue/normal' = 'MP-PRESTATE-V1 {"name":"Spooler","status":"Stopped","job_files":2}'
    'maint_clear_print_queue/empty' = 'MP-PRESTATE-V1 {"name":"Spooler","status":"Stopped","job_files":0}'
    'fix_restart_spooler/normal' = 'MP-PRESTATE-V1 {"name":"Spooler","status":"Stopped","start_type":"Automatic"}'
    'maint_clear_temp/normal' = 'MP-PRESTATE-V1 {"free_bytes":4294967296,"size_bytes":17179869184,"candidate_files":2,"candidate_bytes":4294967304}'
    'maint_clear_temp/empty' = 'MP-PRESTATE-V1 {"free_bytes":4294967296,"size_bytes":17179869184,"candidate_files":0,"candidate_bytes":0}'
    'sec_defender_update_sigs/normal' = 'MP-PRESTATE-V1 {"signature_version":"1.2.3","engine_version":"4.5.6","signature_age_days":2}'
    'sec_defender_update_sigs/neverUpdated' = 'MP-PRESTATE-V1 {"signature_version":"1.2.3","engine_version":"4.5.6","signature_age_days":4294967295}'
}
$emits = @('normal','empty','neverUpdated')
$services = node (Join-Path $PSScriptRoot '../../tests/repo/repair_service_catalog.js') | ConvertFrom-Json
if ($LASTEXITCODE -ne 0 -or $services.Count -ne 2) { throw 'Could not render both catalog bodies' }
$byKey = @{}
foreach ($entry in $services) {
    $byKey[$entry.key] = $entry
    $expected[$entry.key] = [ordered]@{name=$entry.name; status='Stopped'; start_type='Automatic'}
    $printed[($entry.key + '/normal')] = 'MP-PRESTATE-V1 {"name":"' + $entry.name + '","status":"Stopped","start_type":"Automatic"}'
}
foreach ($key in $expected.Keys) {
    $expectedService = 'Spooler'
    if ($byKey.ContainsKey($key)) {
        $body = $byKey[$key].body
        $expectedService = $byKey[$key].name
    } elseif ($key -eq 'maint_clear_temp') {
        # Preserve the outgoing contract and its negative controls. The current native recipe
        # runs below with fully redirected NTFS roots and the same exact 64-bit wire values.
        $body = [IO.File]::ReadAllText((Join-Path $PSScriptRoot 'fixtures/maint_clear_temp_pre_disk.ps1')).Replace([string][char]13,'')
        $hash = [Security.Cryptography.SHA256]::Create()
        try { $hex = [BitConverter]::ToString($hash.ComputeHash([Text.Encoding]::UTF8.GetBytes($body))).Replace('-','').ToLowerInvariant() }
        finally { $hash.Dispose() }
        if ($hex -cne '0476e4d4d39b82d8da31a511476cc0e30e46d121638d2dbaae15089b86f9066f') { throw 'Outgoing prestate fixture changed' }
    } else {
        $pattern = "(?s)'key' => '$key'.*?'body' => <<<'PS'\r?\n(?<body>.*?)\r?\nPS,"
        $matchesForKey = [regex]::Matches($source,$pattern)
        if ($matchesForKey.Count -ne 1) { throw "Missing or ambiguous catalog entry for $key" }
        $body = $matchesForKey[0].Groups['body'].Value
    }
    $prefix = [regex]::Match($body,"(?ms)\A.*?^'MP-PRESTATE-V1 [^\r\n]+").Value
    if (-not $prefix) { throw "Missing marker in $key" }
    $block = [scriptblock]::Create($prefix)
    $modes = @('normal','fail')
    # Their missing-read branches exit the script; the whole-body test checks that exact output and exit.
    if ($byKey.ContainsKey($key)) { $modes = @('normal') }
    if ($key -eq 'maint_clear_print_queue') { $modes += 'empty','unreadable' }
    if ($key -eq 'maint_clear_temp') { $modes += 'empty','linked','incomplete','lengthMissing' }
    if ($key -eq 'sec_defender_update_sigs') { $modes += 'inactive','incomplete','neverUpdated' }
    foreach ($mode in $modes) {
        $lines = [Collections.Generic.List[object]]::new()
        $threw = $false
        try { & $block | ForEach-Object { $lines.Add($_) } } catch {
            if ($mode -in $emits) { throw }
            $threw = $true
        }
        if ($mode -notin $emits) {
            if (-not $threw -or $lines.Count -ne 0) { throw "$key should stop before the marker ($mode)" }
            continue
        }
        if ($threw -or $lines.Count -ne 1 -or $lines[0] -isnot [string] -or -not $lines[0].StartsWith($marker)) {
            throw "$key must emit the marker as its first and only pre-state line ($mode)"
        }
        if ($lines[0] -cne $printed["$key/$mode"]) { throw "$key printed a line the server would not accept ($mode): $($lines[0])" }
        $actual = $lines[0].Substring($marker.Length) | ConvertFrom-Json
        $fields = $expected[$key]
        if (($actual.PSObject.Properties.Name -join ',') -cne ($fields.Keys -join ',')) { throw "$key field names or order changed" }
        foreach ($field in $fields.Keys) {
            $wanted = $fields[$field]
            if ($mode -eq 'empty' -and $field -in 'candidate_files','candidate_bytes','job_files') { $wanted = 0 }
            if ($mode -eq 'neverUpdated' -and $field -eq 'signature_age_days') { $wanted = 4294967295 }
            $value = $actual.$field
            if ($wanted -is [string]) {
                if ($value -isnot [string] -or $value -cne $wanted) { throw "$key string field $field" }
            } elseif (($value -isnot [int] -and $value -isnot [long]) -or $value -ne $wanted) { throw "$key integer field $field" }
        }
    }
}
& powershell.exe -NoProfile -NonInteractive -ExecutionPolicy RemoteSigned -File (Join-Path $PSScriptRoot 'system_temp_recipe_test.ps1') -PrestateOnly
if ($LASTEXITCODE -ne 0) { throw 'Current temp prestate contract failed' }
& (Join-Path $PSScriptRoot 'repair_data_drive_test.ps1') -PrefixOnly
'PASS service, print, Defender, temp and data-drive pre-state prefixes under Windows PowerShell 5.1'
