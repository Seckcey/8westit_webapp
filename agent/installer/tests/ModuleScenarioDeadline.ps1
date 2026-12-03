# The supervising PowerShell process stays outside native builds, MSI calls and service waits.
function Set-FixtureStep([string]$Name, [string]$Result = 'finished') {
    $at = [datetime]::UtcNow.ToString('o')
    if ($script:fixtureStep) { Write-Host "$at $Scenario FINISH [$script:fixtureStep] $Result" }
    $script:fixtureStep = $Name
    if ($Name) {
        [IO.File]::AppendAllText((Join-Path $root 'phases.txt'), "$at $Name`r`n")
        Write-Host "$at $Scenario START [$Name]"
    }
}
function Get-FixtureJobStart {
    $ancestor = $PID
    for ($i = 0; $i -lt 12 -and $ancestor; $i++) {
        $process = Get-CimInstance Win32_Process -Filter "ProcessId=$ancestor" -Property Name,CreationDate,ParentProcessId -OperationTimeoutSec 2 -ErrorAction SilentlyContinue
        if (!$process) { break }
        if ($process.Name -ieq 'Runner.Worker.exe') { return $process.CreationDate.ToUniversalTime() }
        $ancestor = $process.ParentProcessId
    }
    Write-Host 'Runner.Worker start unavailable; timing from the product test invocation.'
    [datetime]::UtcNow
}
function Start-FixtureChild([switch]$Cleanup) {
    $argsForChild = @('-NoProfile','-NonInteractive','-ExecutionPolicy','Bypass','-File',('"{0}"' -f $entry),
        '-Scenario',$Scenario,'-ScenarioRun',$runId)
    if ($Cleanup) { $argsForChild += '-RecoverCleanup' }
    elseif ($PredecessorMsi) {
        $media = Resolve-FixtureFile $PredecessorMsi "$Scenario signed predecessor"
        $argsForChild += @('-PredecessorMsi',('"{0}"' -f $media),'-PredecessorSha256',$PredecessorSha256)
        if ($SuccessorMsi) {
            $SuccessorMsi = Resolve-FixtureFile $SuccessorMsi "$Scenario successor MSI"
            $SuccessorCatalog = Resolve-FixtureFile $SuccessorCatalog "$Scenario successor catalog"
            $argsForChild += @('-SuccessorMsi',('"{0}"' -f $SuccessorMsi),'-SuccessorSha256',$SuccessorSha256,
                '-SuccessorCatalog',('"{0}"' -f $SuccessorCatalog),'-SuccessorCatalogSha256',$SuccessorCatalogSha256,
                '-SuccessorThumbprint',$SuccessorThumbprint,'-SuccessorCommit',$SuccessorCommit)
        }
    }
    # Keep the original native handle, including for a child that exits before the first wait.
    $start = [Diagnostics.ProcessStartInfo]::new((Get-Process -Id $PID).Path, ($argsForChild -join ' '))
    $start.UseShellExecute = $false
    $start.CreateNoWindow = $true
    $start.RedirectStandardOutput = $true
    $start.RedirectStandardError = $true
    $child = [Diagnostics.Process]::Start($start)
    # Forward both pipes while the child runs. The deadline must not wait for an
    # installer or build subprocess to close an inherited output handle.
    $copies = @($child.StandardOutput.BaseStream.CopyToAsync([Console]::OpenStandardOutput()),
                $child.StandardError.BaseStream.CopyToAsync([Console]::OpenStandardError()))
    $child | Add-Member -NotePropertyName FixtureOutput -NotePropertyValue $copies
    $child
}
function Close-FixtureChild($Child) {
    try { $null = [Threading.Tasks.Task]::WaitAll([Threading.Tasks.Task[]]$Child.FixtureOutput, 2000) }
    finally { $Child.Dispose() }
}
function Stop-FixtureChild($Child) {
    if (!$Child.HasExited) {
        if ([Diagnostics.Process].GetMethod('Kill', [type[]]@([bool]))) {
            $Child.Kill($true)
        } else {
            # Windows PowerShell has no Kill(entireProcessTree) overload.
            & "$env:SystemRoot/System32/taskkill.exe" /PID $Child.Id /T /F | Out-Host
            if ($LASTEXITCODE -and !$Child.HasExited) {
                Write-Warning "Tree termination returned $LASTEXITCODE. Stopping fixture PID $($Child.Id) through its original handle."
                $Child.Kill()
            }
        }
        if (!$Child.WaitForExit(5000)) { throw "$Scenario fixture process tree $($Child.Id) did not stop." }
    }
}
function Invoke-FixtureWithDeadline([string]$Entry, [guid]$RunId, [datetime]$Deadline) {
    $root = Join-Path $env:RUNNER_TEMP ('milepost-module-' + $RunId.ToString('N'))
    $phaseFile = Join-Path $root 'phases.txt'
    $child = $null
    try {
        $remaining = [int][Math]::Max(0, ($Deadline - [datetime]::UtcNow).TotalMilliseconds)
        Write-Host "$([datetime]::UtcNow.ToString('o')) $Scenario START [product test], deadline $($Deadline.ToString('o'))"
        if ($remaining -gt 0) {
            $child = Start-FixtureChild
            if ($child.WaitForExit($remaining)) {
                if ($child.ExitCode) {
                    Write-Host "$([datetime]::UtcNow.ToString('o')) $Scenario FINISH [product test] exit $($child.ExitCode)"
                    throw "$Scenario fixture process exited $($child.ExitCode); see its phase and failure above."
                }
                $proof = if ($Scenario -eq 'Manual') { 'hosted terminal portion' } else { 'product test' }
                Write-Host "$([datetime]::UtcNow.ToString('o')) $Scenario FINISH [$proof] passed"
                return
            }
        }
        $phase = if ([IO.File]::Exists($phaseFile)) { Get-Content -LiteralPath $phaseFile -Tail 1 } else { 'runner setup or clean-machine preflight' }
        $message = "$Scenario overall deadline $($Deadline.ToString('o')) expired in phase [$phase]."
        Write-Warning "$([datetime]::UtcNow.ToString('o')) $Scenario FINISH [$phase] deadline exceeded. $message"
        try {
            # Freeze the verified snapshot and the redacted ledger while the live portal still owns its bearer.
            if ([IO.File]::Exists((Join-Path $root 'port')) -and [IO.File]::Exists((Join-Path $state 'agent.log'))) {
                $port = [int][IO.File]::ReadAllText((Join-Path $root 'port'))
                Save-ServiceLog -OnDeadline
            }
        } catch { Write-Warning "Deadline service log verification: $($_.Exception.Message)" }
        try {
            $ledger = Join-Path $root 'evidence/events.jsonl'
            if ([IO.File]::Exists($ledger)) { Copy-Item -LiteralPath $ledger -Destination $evidence -Force }
            & "$PSScriptRoot/Show-ModuleScenarioEvidence.ps1" -Scenario $Scenario
        } finally {
            if ($child) { Stop-FixtureChild $child }
            if ([IO.File]::Exists((Join-Path $root 'fixture-owned'))) {
                $cleanup = Start-FixtureChild -Cleanup
                try {
                    if (!$cleanup.WaitForExit(360000)) { Stop-FixtureChild $cleanup; Write-Warning "$Scenario cleanup exceeded its six-minute reserve." }
                    elseif ($cleanup.ExitCode) { Write-Warning "$Scenario cleanup exited $($cleanup.ExitCode)." }
                } finally { Close-FixtureChild $cleanup }
            }
        }
        throw $message
    } finally { if ($child) { Close-FixtureChild $child } }
}
