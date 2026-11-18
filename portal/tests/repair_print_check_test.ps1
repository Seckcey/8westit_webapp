# Run the reviewed catalog check with a synthetic CIM provider and clock. No printer is accessed.
$ErrorActionPreference = 'Stop'
$source = [IO.File]::ReadAllText((Join-Path $PSScriptRoot '../lib/script_catalog.php'))
$wire = [regex]::Match($source,"(?s)'key' => 'diag_print_jobs_stuck'.*?'body' => <<<'PS'\r?\n(.*?)\r?\nPS,")
if (-not $wire.Success) { throw 'Missing scheduled print check' }
$check = [scriptblock]::Create($wire.Groups[1].Value)
$now = [datetime]::SpecifyKind([datetime]'2026-11-18T12:00:00',[DateTimeKind]::Utc)
function Get-Date { $now }
function Get-CimInstance([string]$ClassName,[string[]]$Property) {
    if ($ClassName -cne 'Win32_PrintJob' -or ($Property -join ',') -cne 'TimeSubmitted,StatusMask' -or
        $ErrorActionPreference -ne 'Stop' -or $ProgressPreference -ne 'SilentlyContinue') { throw 'Unexpected CIM request' }
    $script:reads++
    $fixture
    if ($mode -eq 'unreadable') { throw 'Synthetic provider failure mid-read' }
}
function Job($mask,$submitted) { [pscustomobject]@{StatusMask=$mask; TimeSubmitted=$submitted; JobStatus='irrelevant'} }
$old = $now.AddMinutes(-15).AddSeconds(-1)
$mixed = @((Job 2 $old), (Job 4 $old), (Job 6 $old), (Job 2 $null), (Job 4 $now.AddMinutes(-15)),
    (Job 2 $now), (Job 0 $old), (Job 8 $old), (Job 16 $old))
foreach ($bit in 1,32,64,1024) { $mixed += (Job (6 -bor $bit) $old) }
foreach ($mode in 'empty','mixed','limit','unreadable','missingMask') {
    $script:reads=0
    $fixture = switch ($mode) {
        'empty' { @() }
        'mixed' { $mixed }
        'limit' { @(Job 2 $old) * 10005 }
        'unreadable' { Job 4 $old }
        'missingMask' { Job $null $old }
    }
    $lines = [Collections.Generic.List[object]]::new()
    $failed = $false
    try { & $check | ForEach-Object { $lines.Add($_) } } catch { $failed = $true }
    if ($script:reads -ne 1) { throw "Expected one read ($mode)" }
    if ($mode -in 'unreadable','missingMask') {
        if (!$failed -or $lines.Count) { throw "Unreadable state produced evidence ($mode)" }
    } else {
        $expected = @{empty=0; mixed=3; limit=9999}[$mode]
        if ($failed -or $lines.Count -ne 1 -or $lines[0] -cne "MP-METRIC: custom_print_jobs_stuck=$expected") {
            throw "Unexpected output ($mode)"
        }
    }
}
'PASS scheduled print check fixtures'
