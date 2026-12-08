param([switch]$EmitChecks)
$ErrorActionPreference = 'Stop'
$catalog = [IO.File]::ReadAllText((Join-Path $PSScriptRoot '../lib/script_catalog.php')) -replace '\r\n', [char]10
$prefix = [regex]::Match($catalog, "(?s)\x24restartReadings = <<<'PS'\n(.*?)\nPS;")
$entry = [regex]::Match($catalog, "(?s)'key' => 'diag_restart_signal_state'.*?'body' => str_replace\(`"\\r\\n`",`"\\n`",`"try \{\\n`" \. \x24restartReadings \. `"\\n`" \. <<<'PS'\n(.*?)\nPS\),")
if (!$entry.Success -or !$prefix.Success) { throw 'Restart check not found' }
$body = "try {`n" + $prefix.Groups[1].Value + "`n" + $entry.Groups[1].Value
$hash = [Security.Cryptography.SHA256]::Create()
try { $digest = [BitConverter]::ToString($hash.ComputeHash([Text.Encoding]::UTF8.GetBytes($body))).Replace('-','').ToLowerInvariant() }
finally { $hash.Dispose() }
$pins = [IO.File]::ReadAllText((Join-Path $PSScriptRoot '../lib/script_catalog_pins.php'))
if (!$pins.Contains("'diag_restart_signal_state' => '$digest'")) { throw 'Check pin changed' }
$tokens=$null; $errors=$null
$ast=[Management.Automation.Language.Parser]::ParseInput($body,[ref]$tokens,[ref]$errors)
if ($errors.Count) { throw $errors[0] }
$commands=$ast.FindAll({param($a) $a -is [Management.Automation.Language.CommandAst]},$true)
foreach ($command in $commands) {
    if ($command.GetCommandName() -notin 'Invoke-CimMethod','Get-CimInstance','ConvertTo-Json') { throw "Unexpected command $command" }
}
function Invoke-CimMethod($Namespace,$ClassName,$MethodName,$Arguments) {
    if ($Namespace -ne 'root/default' -or $ClassName -ne 'StdRegProv' -or $Arguments.hDefKey -ne [uint32]2147483650) { throw 'Unexpected registry target' }
    switch ($MethodName) {
        'EnumKey' {
            $present=($case -eq 'cbs' -and $Arguments.sSubKeyName.EndsWith('RebootPending')) -or
                ($case -eq 'wu' -and $Arguments.sSubKeyName.EndsWith('RebootRequired'))
            return @{ReturnValue=[uint32]$(if ($present) {0} else {2})}
        }
        'GetMultiStringValue' {
            if ($case -eq 'unreadable') { return @{ReturnValue=[uint32]5} }
            if ($case -eq 'files') { return @{ReturnValue=[uint32]0; sValue=[string[]]@('old','')} }
            return @{ReturnValue=[uint32]2}
        }
        'GetStringValue' {
            $name=if ($case -eq 'rename' -and $Arguments.sSubKeyName.EndsWith('\ActiveComputerName')) {'OLD'} else {'HOST'}
            return @{ReturnValue=[uint32]0; sValue=$name}
        }
        default { throw 'Unexpected registry operation' }
    }
}
function Get-CimInstance($ClassName,$Property) {
    if ($ClassName -ne 'Win32_OperatingSystem') { throw 'Unexpected WMI class' }
    if ($Property -eq 'LastBootUpTime') { return @{LastBootUpTime=[datetime]::UtcNow.AddDays(-10)} }
    if ($Property -eq 'ProductType') { return @{ProductType=[uint32]1} }
    throw 'Unexpected WMI property'
}
# A script file scopes exit to the fixture and exposes the actual exit status.
$path=Join-Path $PSScriptRoot ('restart-signal-'+[guid]::NewGuid()+'.ps1')
try {
    [IO.File]::WriteAllText($path,$body)
    foreach ($case in 'clear','cbs','wu','files','rename','unreadable') {
        $line=@(& $path)
        if ($line.Count -ne 1) { throw "Output line count for $case" }
        if ($case -eq 'unreadable') {
            if ($LASTEXITCODE -ne 1 -or $line[0] -cne 'The Windows restart indicators could not be read.') { throw 'Unbounded failure' }
        } else {
            if ($LASTEXITCODE -ne 0 -or !$line[0].StartsWith('MP-CHECK-V1 ')) { throw "Unreadable $case" }
            $state=ConvertFrom-Json $line[0].Substring(12)
            if (($state.psobject.Properties.Name -join ',') -cne 'workstation,cbs_pending,wu_pending,file_renames,rename_pending,uptime_days' -or
                !$state.workstation -or $state.uptime_days -ne 10 -or $state.cbs_pending -ne ($case -eq 'cbs') -or
                $state.wu_pending -ne ($case -eq 'wu') -or $state.file_renames -ne ($case -eq 'files') -or
                $state.rename_pending -ne ($case -eq 'rename')) { throw "Unexpected typed state for $case" }
        }
        if ($EmitChecks) { $line[0] }
    }
} finally {
    if ([IO.File]::Exists($path)) { Remove-Item -LiteralPath $path }
}
exit 0
