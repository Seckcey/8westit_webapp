[CmdletBinding()]
param([Parameter(Mandatory)][string]$Scenario)
$directory = Join-Path $env:RUNNER_TEMP 'milepost-module-evidence'
Write-Host "::group::$Scenario events and verified service log"
try {
    $ledger = Join-Path $directory 'events.jsonl'
    if (Test-Path -LiteralPath $ledger) {
        $events = @(Get-Content -LiteralPath $ledger | Where-Object { $_.TrimEnd().EndsWith('}') } | ForEach-Object { $_ | ConvertFrom-Json })
        foreach ($phase in $events | Group-Object phase) {
            $counts = @($phase.Group | Group-Object kind | ForEach-Object { "$($_.Name)=$($_.Count)" })
            Write-Host "$Scenario phase [$($phase.Name)] events: $($counts -join ', ')"
            $last = $phase.Group | Where-Object kind -eq heartbeat | Select-Object -Last 1
            if ($last) { Write-Host "last heartbeat | at=$($last.at) version=$($last.version) rust_installed=$($last.rust_installed) rust_id=$($last.rust_id) rust_state=[$($last.rust_state)] modules=$(ConvertTo-Json -InputObject $last.modules -Compress)" }
        }
    } else { Write-Host "$Scenario recorded no event ledger." }
    # Only Save-ServiceLog can put agent.log here, after the loopback portal checked these exact bytes.
    $log = Join-Path $directory 'agent.log'
    if (Test-Path -LiteralPath $log) {
        $rust = @(Select-String -LiteralPath $log -Pattern 'rustdesk' | Select-Object -Last 50)
        Write-Host "$Scenario RustDesk service lines (last $($rust.Count))"
        foreach ($hit in $rust) { Write-Host "RustDesk | $($hit.Line)" }
        Get-Content -LiteralPath $log -Tail 120 | ForEach-Object { Write-Host "service | $_" }
    } else { Write-Host "$Scenario has no verified service log." }
} finally { Write-Host '::endgroup::' }
