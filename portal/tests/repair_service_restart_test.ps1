# Only execute bodies that passed the command whitelist. All device reads, waits and mutations are fakes.
$ErrorActionPreference = 'Stop'
if ($PSVersionTable.PSVersion.Major -ne 5 -or $PSVersionTable.PSVersion.Minor -ne 1) { throw 'Use Windows PowerShell 5.1.' }
$services = node (Join-Path $PSScriptRoot '../../tests/repo/repair_service_catalog.js') | ConvertFrom-Json
if ($LASTEXITCODE -ne 0 -or $services.Count -ne 2) { throw 'Could not render both catalog bodies' }
$guard = Join-Path $PSScriptRoot '../../tests/repo/repair_service_restart_guard.ps1'
$controls = @($services | ForEach-Object { @{body=$_.body;name=$_.name;label=$_.label;expected=$true} })
$checked = ConvertTo-Json -InputObject $controls -Compress | powershell.exe -NoProfile -NonInteractive -ExecutionPolicy RemoteSigned -File $guard
if ($LASTEXITCODE -ne 0 -or $checked -cne 'All service controls passed') { throw 'Unreviewed command in service fixture' }

function Record-ServiceCall($verb,$Name) {
    $calls.Add("$verb $Name")
    if ($Name -cne $entry.name) { throw "Unexpected $verb target" }
}
function Get-Service($Name,$ErrorAction) {
    Record-ServiceCall 'get' $Name
    if ($fixture.phase -eq 'before') {
        if ($mode -eq 'missing') { throw 'Synthetic missing service' }
        $reported = if ($mode -eq 'wrongName') { 'Other' } else { $Name }
        return [pscustomobject]@{Name=$reported; Status=$initial; StartType=$startType}
    }
    $fixture.reads++
    $status = switch ($mode) {
        'startWorks' { 'Running' }
        'lastSecond' { if ($fixture.reads -eq 31) { 'Running' } else { 'StartPending' } }
        'unknown' { 'UntrustedStatus' }
        'unreadable' { throw 'Synthetic lost read' }
        default { if ($fixture.phase -eq 'restart' -and $mode -ne 'neither') { 'Running' } else { 'Stopped' } }
    }
    [pscustomobject]@{Name=$Name; Status=$status; StartType=$startType}
}
function Start-Service($Name,$ErrorAction,$WarningAction) {
    Record-ServiceCall 'start' $Name
    $fixture.phase='start'; $fixture.reads=0
    if ($mode -in 'throws','neither') { throw 'Synthetic start error' }
}
function Restart-Service($Name,$ErrorAction,$WarningAction) {
    Record-ServiceCall 'restart' $Name
    $fixture.phase='restart'; $fixture.reads=0
    if ($mode -eq 'neither') { throw 'Synthetic restart error' }
}
function Start-Sleep($Seconds) { $calls.Add("sleep $Seconds") }
function ConvertTo-Json {
    [CmdletBinding()]param([Parameter(ValueFromPipeline=$true)]$InputObject,[switch]$Compress)
    process {
        $calls.Add('json')
        Microsoft.PowerShell.Utility\ConvertTo-Json -InputObject $InputObject -Compress:$Compress
    }
}

$cases = @(
    @('missing','Stopped','Automatic'), @('wrongName','Stopped','Automatic'), @('invalid','Bogus','Automatic'),
    @('manual','Stopped','Manual'), @('disabled','Stopped','Disabled'), @('boot','Stopped','Boot'), @('system','Stopped','System'),
    @('runningManual','Running','Manual'), @('running','Running','Automatic'),
    @('startWorks','Stopped','Automatic'), @('lastSecond','StartPending','Automatic'),
    @('startWorks','StopPending','Automatic'), @('startWorks','Paused','Automatic'),
    @('startWorks','ContinuePending','Automatic'), @('startWorks','PausePending','Automatic'),
    @('throws','Stopped','Automatic'), @('stalls','Stopped','Automatic'), @('neither','Stopped','Automatic'),
    @('unknown','Stopped','Automatic'), @('unreadable','Stopped','Automatic')
)
$file = Join-Path ([IO.Path]::GetTempPath()) ('service-fixture-' + [guid]::NewGuid().ToString('N') + '.ps1')
try {
    foreach ($entry in $services) {
        [IO.File]::WriteAllText($file,$entry.body)
        foreach ($case in $cases) {
            $mode,$initial,$startType = $case
            $name=$entry.name; $label=$entry.label
            $calls=[Collections.Generic.List[string]]::new()
            $fixture=@{phase='before';reads=0}
            $actual=@(& $file)
            $code=$LASTEXITCODE
            $wantCalls=@("get $name")
            $wantLines=@()
            $wantCode=1
            if ($mode -in 'missing','wrongName','invalid') {
                $wantLines += "$label is not installed on this computer or could not be read. Nothing was changed."
            } else {
                $wantCalls += 'json'
                $wantLines += 'MP-PRESTATE-V1 {"name":"' + $name + '","status":"' + $initial + '","start_type":"' + $startType + '"}'
                if ($startType -ne 'Automatic') {
                    $wantLines += "$label is not set to start automatically on this computer. Nothing was changed."
                } elseif ($initial -eq 'Running') {
                    $wantLines += "$label is already running. Nothing was changed."
                    $wantCode=0
                } else {
                    $wantCalls += "start $name","get $name"
                    if ($mode -ne 'startWorks') { $wantCalls += @('sleep 1',"get $name") * 30 }
                    if ($mode -in 'throws','stalls','neither') { $wantCalls += "restart $name","get $name" }
                    if ($mode -eq 'neither') { $wantCalls += @('sleep 1',"get $name") * 30 }
                    $status = if ($mode -eq 'neither') { 'Stopped' } elseif ($mode -in 'unknown','unreadable') { 'unknown' } else { 'Running' }
                    $wantLines += $label + ': ' + $status
                    if ($status -eq 'Running') { $wantCode=0 } else { $wantLines += "$label did not reach Running." }
                }
            }
            if ($code -ne $wantCode -or ($calls -join '|') -cne ($wantCalls -join '|') -or ($actual -join '|') -cne ($wantLines -join '|')) {
                throw "$name/$mode/$initial exit $code, calls [$($calls -join ', ')], output [$($actual -join '|')]"
            }
        }
    }
} finally { if (Test-Path -LiteralPath $file) { Remove-Item -LiteralPath $file } }
"PASS $($services.Count * $cases.Count) complete service scripts under Windows PowerShell 5.1"
exit 0
