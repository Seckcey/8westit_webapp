[CmdletBinding()]
param([Parameter(Mandatory)][string]$CatalogPath,[Parameter(Mandatory)][string]$MsiPath)
$ErrorActionPreference = 'Stop'
$root = (Resolve-Path "$PSScriptRoot/..").Path
$json = Get-Content -Raw -LiteralPath $CatalogPath
$baseline = $json | ConvertFrom-Json
$argsForInterlock = @{MsiPath=$MsiPath; ExpectedCommit=$baseline.source_commit; ExpectedVersion=$baseline.versions.agent
    AgentExe="$root/EightWestAgent/bin/Release/net48/EightWestAgent.exe"; CompanionExe="$root/WestyDesktop/bin/Release/net48/WestyDesktop.exe"
    InventoryHash=$baseline.features.source_inventory_sha256}
foreach ($case in 'correct','schema','module','payload','size','seal','features') {
    $catalog = $json | ConvertFrom-Json
    # This fixture tests the media contract without production signing. The workflow verifies real clean Git state separately.
    $catalog.source_clean = $true
    $arguments = $argsForInterlock.Clone()
    switch ($case) {
        'schema' { $catalog.schema = 'milepost.windows-packages.v1'; $reason = 'catalog schema' }
        'features' { $catalog.features.included = @('agent,companion,remote'); $reason = 'core executable or source inventory hashes' }
        'module' { $catalog.modules[1].bytes++; $reason = 'computer_use pin' }
        'payload' { $catalog.packages.core.payloads = @('unexpected.cab'); $reason = 'core payloads' }
        'size' { $catalog.packages.core.bytes = 30000000; $reason = 'core size' }
        'seal' {
            $other = if ($catalog.source_commit -ceq ('a'*40)) { 'b'*40 } else { 'a'*40 }
            $catalog.source_commit = $other; $arguments.ExpectedCommit = $other
            $reason = 'source seal differs'
        }
    }
    try { & "$PSScriptRoot/Test-CorePackageCatalog.ps1" -Catalog $catalog @arguments }
    catch {
        if ($case -ceq 'correct' -or $_.Exception.Message -notmatch $reason) { throw "A13 $case failed unexpectedly: $($_.Exception.Message)" }
        Write-Host "A13 $case refused: $($_.Exception.Message)"
        continue
    }
    if ($case -cne 'correct') { throw "A13 $case was accepted." }
    Write-Host 'A13 accepted the real, matching core MSI and catalog.'
}
