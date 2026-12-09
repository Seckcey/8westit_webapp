# Run the pinned catalog body against synthetic registry values.
$ErrorActionPreference = 'Stop'
$catalog = [IO.File]::ReadAllText((Join-Path $PSScriptRoot '../lib/script_catalog.php')) -replace '\r\n?', [char]10
$entry = [regex]::Match($catalog, "(?s)'key' => 'diag_pending_reboot'.*?'body' => <<<'PS'\n(.*?)\nPS,")
if (!$entry.Success) { throw 'Pending reboot check not found' }
$body = $entry.Groups[1].Value
$hash = [Security.Cryptography.SHA256]::Create()
try {
    $digest = [BitConverter]::ToString($hash.ComputeHash([Text.Encoding]::UTF8.GetBytes($body))).Replace('-', '').ToLowerInvariant()
} finally { $hash.Dispose() }
$pins = [IO.File]::ReadAllText((Join-Path $PSScriptRoot '../lib/script_catalog_pins.php'))
if (!$pins.Contains("'diag_pending_reboot' => '$digest'")) { throw "Pending reboot check pin mismatch: $digest" }

$tokens = $null
$errors = $null
$ast = [Management.Automation.Language.Parser]::ParseInput($body, [ref]$tokens, [ref]$errors)
if ($errors.Count) { throw $errors[0] }
$commands = $ast.FindAll({ param($node) $node -is [Management.Automation.Language.CommandAst] }, $true)
foreach ($command in $commands) {
    if ($command.GetCommandName() -notin 'Test-Path', 'Get-ItemProperty') { throw "Unexpected command: $command" }
}

function Test-Path($Path) {
    if ($ErrorActionPreference -ne 'SilentlyContinue') { throw 'Registry errors must stay quiet' }
    switch ($Path) {
        'HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Component Based Servicing\RebootPending' { return [bool]$case.Cbs }
        'HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\WindowsUpdate\Auto Update\RebootRequired' { return [bool]$case.Update }
        default { throw "Unexpected registry path: $Path" }
    }
}
function Get-ItemProperty($Path, $Name) {
    switch ($Path) {
        'HKLM:\SYSTEM\CurrentControlSet\Control\Session Manager' {
            if ($Name -ne 'PendingFileRenameOperations') { throw "Unexpected registry value: $Name" }
            if ($case.ContainsKey('Files')) { return [pscustomobject]@{ PendingFileRenameOperations = $case.Files } }
            return $null
        }
        'HKLM:\SYSTEM\CurrentControlSet\Control\ComputerName\ActiveComputerName' { return @{ ComputerName = 'OLD' } }
        'HKLM:\SYSTEM\CurrentControlSet\Control\ComputerName\ComputerName' {
            if ($case.Rename) { return @{ ComputerName = 'NEW' } }
            return @{ ComputerName = 'OLD' }
        }
        default { throw "Unexpected registry path: $Path" }
    }
}

$renames = [string[]]@('old-file', 'new-file')
$cases = @(
    @{ Label = 'nothing pending'; Message = 'No reboot pending.' }
    @{ Label = 'file renames only'; Files = $renames; Message = 'Pending file renames were found. They do not require a restart on their own.' }
    @{ Label = 'empty file rename list'; Files = @(); Message = 'No reboot pending.' }
    @{ Label = 'CBS only'; Cbs = $true; Reasons = 'Component Based Servicing' }
    @{ Label = 'Windows Update only'; Update = $true; Reasons = 'Windows Update' }
    @{ Label = 'computer rename only'; Rename = $true; Reasons = 'Computer rename (OLD -> NEW)' }
    @{ Label = 'Windows Update and file renames'; Update = $true; Files = $renames; Reasons = 'Windows Update' }
    @{ Label = 'CBS, Windows Update and computer rename'; Cbs = $true; Update = $true; Rename = $true
       Reasons = 'Component Based Servicing; Windows Update; Computer rename (OLD -> NEW)' }
)

# Running a script file exposes its exit code. The BOM preserves the em dash on PowerShell 5.1.
$fixture = Join-Path $PSScriptRoot ('pending-reboot-' + [guid]::NewGuid() + '.ps1')
try {
    [IO.File]::WriteAllText($fixture, $body, [Text.Encoding]::UTF8)
    foreach ($case in $cases) {
        $global:LASTEXITCODE = -1
        $lines = @(& $fixture)
        if ($LASTEXITCODE -ne 0) { throw "$($case.Label) exited with $LASTEXITCODE" }
        if ($case.Reasons) {
            $expected = "MP-ALERT: Reboot pending $([char]0x2014) $($case.Reasons)"
            $actual = @($lines -cmatch '^\s*MP-ALERT:')
        } else {
            $expected = $case.Message
            $actual = $lines
        }
        if ($actual.Count -ne 1 -or $actual[0] -cne $expected) {
            throw "$($case.Label) expected '$expected', got '$($lines -join ' | ')'"
        }
        "PASS $($case.Label)"
    }
} finally {
    if ([IO.File]::Exists($fixture)) { Remove-Item -LiteralPath $fixture }
}
exit 0
