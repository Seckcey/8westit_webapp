# Core MSI metadata is written to an unsigned database before the installer signature.
function Get-MpCoreModules {
    foreach ($definition in @(@('execution','EndpointRuntime'), @('computer_use','CuaRuntime'))) {
        $pin = Get-Content -Raw -LiteralPath (Join-Path $PSScriptRoot "../$($definition[1])/runtime.json") | ConvertFrom-Json
        [ordered]@{ name=$definition[0]; version=$pin.release; bytes=[long]$pin.size; sha256=$pin.sha256 }
    }
}

function Test-MpCoreIncludedFeatures($Value) {
    $expected = @('agent','companion','remote')
    if ($Value -isnot [array] -or $Value.Count -ne $expected.Count) { return $false }
    for ($i = 0; $i -lt $expected.Count; $i++) {
        if ($Value[$i] -isnot [string] -or $Value[$i] -cne $expected[$i]) { return $false }
    }
    return $true
}

function Assert-MpSharpSnmpPublisher([string]$Path) {
    $sig = Get-AuthenticodeSignature -LiteralPath $Path
    if ($sig.Status -ne 'Valid' -or $null -eq $sig.TimeStamperCertificate -or
        $sig.SignerCertificate.Subject -cne 'CN=Yang Li, O=Yang Li, L=Toronto, S=Ontario, C=CA') {
        throw "SharpSnmpLib.dll requires the valid timestamped Yang Li signature (status $($sig.Status))."
    }
}

function Get-MpPackageSourceHash([string]$RepoRoot) {
  $sourceInventory = @(& git -C $repoRoot ls-files agent portal/lib portal/public portal/resources | ForEach-Object {
    $path = Join-Path $repoRoot $_
    if (Test-Path -LiteralPath $path -PathType Leaf) { $_ + ' ' + (Get-FileHash -LiteralPath $path -Algorithm SHA256).Hash.ToLowerInvariant() }
  }) -join "`n"
  $hasher = [Security.Cryptography.SHA256]::Create()
  try { return ([BitConverter]::ToString($hasher.ComputeHash([Text.Encoding]::UTF8.GetBytes($sourceInventory)))).Replace('-','').ToLowerInvariant() } finally { $hasher.Dispose() }
}

function Set-MpCoreSeal {
    param([string]$MsiPath, [string]$AgentExe, [string]$CompanionExe,
          [string]$SourceCommit, [string]$InventoryHash)
    if ($null -ne (Get-AuthenticodeSignature -LiteralPath $MsiPath).SignerCertificate) { throw 'Refusing to mutate an already signed MSI.' }
    $repo = (Resolve-Path (Join-Path $PSScriptRoot '../..')).Path
    if (!$SourceCommit) { $SourceCommit = (& git -C $repo rev-parse HEAD).Trim() }
    if (!$InventoryHash) { $InventoryHash = Get-MpPackageSourceHash $repo }
    if ($SourceCommit -cnotmatch '\A[a-f0-9]{40}\z' -or $InventoryHash -cnotmatch '\A[a-f0-9]{64}\z') { throw 'Invalid core source identity.' }
    $agent = ((Get-Item -LiteralPath $AgentExe).VersionInfo.ProductVersion -split '\+')[0]
    $companion = ((Get-Item -LiteralPath $CompanionExe).VersionInfo.ProductVersion -split '\+')[0]
    $versions = [ordered]@{ agent=$agent; msi="$agent.0"; companion=$companion }
    $features = [ordered]@{ included=@('agent','companion','remote')
        agent_exe_sha256=(Get-FileHash -LiteralPath $AgentExe).Hash.ToLowerInvariant()
        companion_exe_sha256=(Get-FileHash -LiteralPath $CompanionExe).Hash.ToLowerInvariant()
        source_inventory_sha256=$InventoryHash }
    $modules = @(Get-MpCoreModules)
    $properties = [ordered]@{
        MP_PACKAGE_PAYLOADS = '[]'
        MP_PACKAGE_SOURCE = $SourceCommit
        MP_PACKAGE_FEATURES = (ConvertTo-Json -InputObject $features -Compress -Depth 5)
        MP_PACKAGE_VERSIONS = (ConvertTo-Json -InputObject $versions -Compress)
        MP_PACKAGE_MODULES = (ConvertTo-Json -InputObject $modules -Compress -Depth 4)
    }
  $installer = New-Object -ComObject WindowsInstaller.Installer
  $db = $null
  try {
    $db = $installer.OpenDatabase((Resolve-Path -LiteralPath $MsiPath).Path, 1)
    foreach ($key in $properties.Keys) {
      $view = $null; $record = $null
      try {
        $view = $db.OpenView('INSERT INTO `Property` (`Property`, `Value`) VALUES (?, ?)')
        $record = $installer.CreateRecord(2)
        $record.StringData(1) = $key; $record.StringData(2) = $properties[$key]
        $null = $view.Execute($record)
      } finally {
        if ($view) { $null = $view.Close() }
        foreach ($item in @($record,$view)) { if ($item) { [void][Runtime.InteropServices.Marshal]::FinalReleaseComObject($item) } }
      }
    }
    $null = $db.Commit()
  } finally {
    foreach ($item in @($db,$installer)) { if ($item) { [void][Runtime.InteropServices.Marshal]::FinalReleaseComObject($item) } }
  }
    [ordered]@{ versions=$versions; features=$features; modules=$modules }
}
