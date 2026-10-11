<#
  build-templates.ps1 - builds the installer TEMPLATES the portal serves.

  DEFAULT (dogfood, unchanged): unsigned templates carrying a 64-char ENROLLKEY placeholder that
  download.php byte-patches per client. Run once per agent version, upload the two unversioned .msi files
  to public_html/8westit/webapp/portal/installers/.

    agent-template-full.msi   (Codex execution runtime and RustDesk bundled)
    agent-template-lite.msi   (Codex execution runtime bundled; RustDesk downloaded on first run)

  Phase 1C adds OPTIONAL Authenticode signing for readiness/validation:

    -Variant     Lite | Full | Both       (default Both)
    -SigningMode None | Test | Production  (default None)

  IMMUTABLE-MSI RULE. A signed MSI must never be mutated. download.php byte-patches the ENROLLKEY
  placeholder into the served template - which would invalidate any Authenticode signature. Therefore:
    * SigningMode None       - current dogfood behaviour, unchanged.
    * SigningMode Test       - signs with an in-store certificate (e.g. ephemeral) to validate the
                               pipeline. These signed templates are NOT for the byte-patched portal path.
    * SigningMode Production - real signing (approved signing sprint, 2026-07-19, Mary + Frankie).
                               Fail-closed: receipts are mandatory (-ReceiptDir), timestamping is
                               mandatory, and the output is for the Phase 1D IMMUTABLE delivery path
                               ONLY (`msiexec ENROLLKEY=<key>`; `installer_delivery.mode='immutable'`).
                               A production-signed template must NEVER be served through the byte-patched
                               legacy path - download.php's placeholder patch would break the signature.
                               Flipping the delivery mode is a separate, founder-gated release, and the
                               wider-rollout gate stays CLOSED regardless of signing.

  Signing order when enabled: build agent -> sign EightWestAgent.exe -> WiX package -> placeholder sanity
  -> sign MSI -> verify -> versioned copies FROM the signed MSI. No byte change occurs after MSI signing.
#>
[CmdletBinding()]
param(
  [string]$Configuration = "Release",
  [ValidateSet('Lite', 'Full', 'Both')] [string]$Variant = 'Both',
  # Embedded remains the compatibility bridge for installed single-MSI updaters.
  # Archive each completed layout before building the other; never overwrite a signed receipt.
  [ValidateSet('Embedded', 'Modular', 'Both')] [string]$PackageLayout = 'Embedded',
  [ValidateSet('None', 'Test', 'Production')] [string]$SigningMode = 'None',
  [ValidateSet('CertificateStore', 'ArtifactSigning')] [string]$Provider = 'CertificateStore',
  [string]$CertificateThumbprint,
  [string]$TimestampUrl,
  [string]$ArtifactSigningMetadataPath,
  # ArtifactSigning Production: the Azure Artifact Signing SignTool dlib (no credential - OIDC is ambient).
  [string]$TrustedSigningDlibPath,
  # Production: directory receiving one signing receipt per artifact (mandatory in Production).
  [string]$ReceiptDir,
  [string]$BuildCommitSha = ''
)

$ErrorActionPreference = "Stop"
if (Test-Path "$env:USERPROFILE\.dotnet\tools") { $env:Path += ";$env:USERPROFILE\.dotnet\tools" }
$root    = Split-Path -Parent $MyInvocation.MyCommand.Path
$proj    = Join-Path $root "EightWestAgent\EightWestAgent.csproj"
$wxs     = Join-Path $root "installer\Product.wxs"
$binDir  = Join-Path $root "EightWestAgent\bin\$Configuration\net48"
$instDir = Join-Path $root "installer"
$outDir  = Join-Path $root "dist\templates"
$signer  = Join-Path $root "signing\Invoke-MilepostAuthenticode.ps1"
$validator = Join-Path $root "Test-MilepostMsi.ps1"
$rustDeskValidator = Join-Path $root "Test-RustDeskInstaller.ps1"
$httpsDownloader = Join-Path $root "Invoke-MilepostHttpsDownload.ps1"
$rdUrl   = "https://github.com/rustdesk/rustdesk/releases/download/1.4.8/rustdesk-1.4.8-x86_64.exe"
# SHA-256 of the exact file above (must match RustDeskManager.DefaultInstallerSha256).
$rdSha   = "F0053229FA2A2459C8B86F326C3E7423018A72F010F9758DC21BE171B112D1B2"
. $httpsDownloader
$null = Assert-MilepostHttpsDownloadUri -Url $rdUrl

# 64-char placeholder - MUST stay identical to PLACEHOLDER in portal/public/download.php.
$placeholder = "8WESTIT-ENROLLKEY-PLACEHOLDER-" + ("0" * (64 - "8WESTIT-ENROLLKEY-PLACEHOLDER-".Length))
if ($placeholder.Length -ne 64) { throw "Placeholder must be 64 chars (is $($placeholder.Length))." }

# -- Production signing (approved signing sprint, 2026-07-19): allowed, fail-closed, IMMUTABLE-DELIVERY
#    ONLY. A production-signed template must NEVER be served through the byte-patched legacy path
#    (portal/public/download.php mutates the ENROLLKEY placeholder, which would break the signature).
#    Signed templates ship only via the Phase 1D immutable delivery ('msiexec ENROLLKEY=<64-hex-key>');
#    flipping installer_delivery.mode is a separate, founder-gated release. The wider-rollout gate stays
#    CLOSED regardless of signing. Receipts are mandatory so every Production run leaves evidence.
if ($SigningMode -eq 'Production') {
  if ([string]::IsNullOrWhiteSpace($ReceiptDir)) { throw "SigningMode Production requires -ReceiptDir (signing receipts are mandatory)." }
  New-Item -ItemType Directory -Force -Path $ReceiptDir | Out-Null
  Write-Host "==> PRODUCTION signing build. Output templates are for the IMMUTABLE delivery path only -" -ForegroundColor Yellow
  Write-Host "    never for the byte-patched legacy path. The wider-rollout gate stays CLOSED." -ForegroundColor Yellow
}

$signing = $SigningMode -ne 'None'
$variants = switch ($Variant) { 'Lite' { @('lite') } 'Full' { @('full') } 'Both' { @('lite', 'full') } }
$layouts = switch ($PackageLayout) { 'Embedded' { @('embedded') } 'Modular' { @('modular') } 'Both' { @('embedded', 'modular') } }
$needRustDesk = $variants -contains 'full'

# Metadata is sealed before signing, so neither a catalog nor an external cabinet can silently
# substitute different module bytes. The normal signer and its classification remain unchanged.
function Set-MpPackageMetadata([string]$MsiPath, [string]$Layout, [string]$VariantName, $Features, $Versions) {
  if ($null -ne (Get-AuthenticodeSignature -LiteralPath $MsiPath).SignerCertificate) { throw 'Refusing to mutate an already signed MSI.' }
  $payloads = @()
  if ($Layout -eq 'modular') {
    $names = @('execution'); if ($VariantName -eq 'full') { $names += 'remote' }
    foreach ($name in $names) {
      $filename = 'milepost-' + $name + '.cab'
      $path = Join-Path (Split-Path -Parent $MsiPath) $filename
      $file = Get-Item -LiteralPath $path
      if ($file.PSIsContainer -or ($file.Attributes -band [IO.FileAttributes]::ReparsePoint)) { throw 'Invalid package cabinet.' }
      $payloads += [ordered]@{ module=$name; filename=$filename; bytes=[long]$file.Length
        sha256=(Get-FileHash -LiteralPath $path -Algorithm SHA256).Hash.ToLowerInvariant() }
    }
  }
  $properties = [ordered]@{
    MP_PACKAGE_PAYLOADS = (ConvertTo-Json -InputObject @($payloads) -Depth 5 -Compress)
    MP_PACKAGE_SOURCE = $packageSource
    MP_PACKAGE_FEATURES = ($Features | ConvertTo-Json -Depth 5 -Compress)
    MP_PACKAGE_VERSIONS = ($Versions | ConvertTo-Json -Depth 5 -Compress)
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
  if ($Layout -eq 'modular' -and (Get-Item -LiteralPath $MsiPath).Length -ge 25000000) { throw 'Modular starter must be smaller than 25,000,000 bytes.' }
  return ,@($payloads)
}

foreach ($cmd in @("dotnet", "wix")) {
  if (-not (Get-Command $cmd -ErrorAction SilentlyContinue)) {
    throw "'$cmd' not found. Run setup-build-tools first (wix: dotnet tool install --global wix --version 5.0.2)."
  }
}
if ($signing -and $Provider -eq 'CertificateStore' -and [string]::IsNullOrWhiteSpace($CertificateThumbprint)) {
  throw "SigningMode $SigningMode with CertificateStore requires -CertificateThumbprint."
}
if ($signing -and $Provider -eq 'ArtifactSigning' -and [string]::IsNullOrWhiteSpace($ArtifactSigningMetadataPath)) {
  throw "SigningMode $SigningMode with ArtifactSigning requires -ArtifactSigningMetadataPath."
}

# One place builds the signer's argument set, so every call site passes the same fail-closed surface.
# ($sargs, not $args: $args is a PowerShell automatic variable and must not be assigned.)
function Invoke-MilepostSigner([string]$ArtifactPath, [string]$ReceiptName) {
  $sargs = @{ Mode = $SigningMode; Provider = $Provider; Artifact = $ArtifactPath }
  if ($CertificateThumbprint)       { $sargs.CertificateThumbprint = $CertificateThumbprint }
  if ($TimestampUrl)                { $sargs.TimestampUrl = $TimestampUrl }
  if ($ArtifactSigningMetadataPath) { $sargs.ArtifactSigningMetadataPath = $ArtifactSigningMetadataPath }
  if ($TrustedSigningDlibPath)      { $sargs.TrustedSigningDlibPath = $TrustedSigningDlibPath }
  if ($BuildCommitSha)              { $sargs.BuildCommitSha = $BuildCommitSha }
  if ($ReceiptDir)                  { $sargs.ReceiptPath = (Join-Path $ReceiptDir $ReceiptName) }
  & $signer @sargs
  if ($LASTEXITCODE -ne 0) { throw "Signing $ArtifactPath failed." }
}

# A receipt identifies the exact source and the native binaries, not provider behavior or customer
# acceptance. Dirty development builds produce measurements only; runtime rejects their catalog.
$repoRoot = Split-Path -Parent $root
$actualHead = (& git -C $repoRoot rev-parse HEAD).Trim()
$packageSource = if ($BuildCommitSha) { $BuildCommitSha } else { $actualHead }
if ($packageSource -cnotmatch '^[a-f0-9]{40}$' -or $packageSource -cne $actualHead) { throw 'Package source must be this exact checkout HEAD.' }
$sourceClean = @(& git -C $repoRoot status --porcelain --untracked-files=normal).Count -eq 0
if ($signing -and -not $sourceClean) { throw 'Signed customer packages require a clean reviewed source checkout.' }
function Get-MpPackageSourceHash {
  $sourceInventory = @(& git -C $repoRoot ls-files agent portal/lib portal/public portal/resources | ForEach-Object {
    $path = Join-Path $repoRoot $_
    if (Test-Path -LiteralPath $path -PathType Leaf) { $_ + ' ' + (Get-FileHash -LiteralPath $path -Algorithm SHA256).Hash.ToLowerInvariant() }
  }) -join "`n"
  $hasher = [Security.Cryptography.SHA256]::Create()
  try { return ([BitConverter]::ToString($hasher.ComputeHash([Text.Encoding]::UTF8.GetBytes($sourceInventory)))).Replace('-','').ToLowerInvariant() } finally { $hasher.Dispose() }
}
$inventoryHash = Get-MpPackageSourceHash

Write-Host "==> Building agent ($Configuration)" -ForegroundColor Cyan
dotnet build $proj -c $Configuration --nologo
if ($LASTEXITCODE -ne 0) { throw 'Agent build failed.' }
$westyBin = Join-Path $root "WestyDesktop\bin\$Configuration\net48"
dotnet build (Join-Path $root 'WestyDesktop\WestyDesktop.csproj') -c $Configuration --nologo
if ($LASTEXITCODE -ne 0) { throw 'Westy desktop build failed.' }
$runtimeExe = & (Join-Path $root 'EndpointRuntime/Fetch-Runtime.ps1')
$runtimeBin = Split-Path -Parent $runtimeExe
$cuaExe = & (Join-Path $root 'CuaRuntime/Fetch-Runtime.ps1')
$cuaBin = Split-Path -Parent $cuaExe
$agentExe = Join-Path $binDir "EightWestAgent.exe"
if (-not (Test-Path $agentExe)) { throw "Agent build output missing." }

# MSI package version = the REAL agent version (4-part). Load-bearing since 2026-08-01: without
# it every build shipped Version=1.8.0.0 with a fresh ProductCode, so MajorUpgrade never matched
# and Add/Remove Programs stacked a new "Milepost Agent" entry on every auto-update. With the
# version stamped, the next update sweeps every stale entry in one major-upgrade pass.
$ver = (Get-Item $agentExe).VersionInfo.ProductVersion
$ver = (($ver -split '\+')[0]).Trim()
$msiVer = $ver
if (($msiVer -split '\.').Count -eq 3) { $msiVer += '.0' }
if ($msiVer -notmatch '^\d+\.\d+\.\d+\.\d+$') { throw "Agent version '$ver' cannot be stamped into the MSI (need numeric x.y.z[.w])." }

New-Item -ItemType Directory -Force -Path $outDir | Out-Null

# -- STEP: sign the first-party executable BEFORE packaging (so the MSI packages the signed exe). --
if ($signing) {
  Write-Host "==> [$SigningMode] Signing EightWestAgent.exe before packaging" -ForegroundColor Cyan
  Invoke-MilepostSigner -ArtifactPath $agentExe -ReceiptName 'receipt-agent-exe.json'
  Invoke-MilepostSigner -ArtifactPath (Join-Path $westyBin 'WestyDesktop.exe') -ReceiptName 'receipt-westy-exe.json'
}

# -- RustDesk bundle - ONLY for full/both. A Lite-only build must NOT download RustDesk. --
if ($needRustDesk) {
  $rdLocal = Join-Path $instDir "rustdesk-setup.exe"
  $rdUrlVer = ([regex]::Match($rdUrl, '/download/([0-9][0-9.]*)/')).Groups[1].Value
  if ((Test-Path $rdLocal) -and $rdUrlVer -ne "") {
    $haveVer = (Get-Item $rdLocal).VersionInfo.ProductVersion
    if ($haveVer -ne $rdUrlVer) {
      Write-Host "==> Cached RustDesk is $haveVer but URL pins $rdUrlVer - re-downloading" -ForegroundColor Yellow
      Remove-Item $rdLocal -Force
    }
  }
  if (-not (Test-Path $rdLocal)) {
    Write-Host "==> Downloading RustDesk client to bundle (~24 MB)" -ForegroundColor Cyan
    $null = Invoke-MilepostHttpsDownload -Url $rdUrl -OutFile $rdLocal
  }
  # HARD integrity + publisher gate: require the exact pinned upstream bytes AND PURSLANE's trusted
  # Authenticode signature. RustDesk keeps that signature and is NEVER re-signed by 8 West IT.
  try {
    $rdValidation = & $rustDeskValidator -Path $rdLocal -ExpectedSha256 $rdSha
  } catch {
    Remove-Item $rdLocal -Force
    throw "rustdesk-setup.exe failed pinned hash/vendor-signature validation; file deleted; NOT bundling. $($_.Exception.Message)"
  }
  Write-Host ("==> Bundling RustDesk {0}  SHA-256 {1} (verified, vendor-signed, not re-signed)" -f `
    (Get-Item $rdLocal).VersionInfo.ProductVersion, $rdValidation.Sha256) -ForegroundColor Gray
} else {
  Write-Host "==> Lite-only build: RustDesk is NOT downloaded or bundled." -ForegroundColor Gray
}

$runtimeReceipt = Get-Content -LiteralPath (Join-Path $root 'EndpointRuntime/runtime.json') -Raw | ConvertFrom-Json
$features = [ordered]@{ included=@('agent','westy','execution')
  agent_exe_sha256=(Get-FileHash -LiteralPath $agentExe -Algorithm SHA256).Hash.ToLowerInvariant()
  companion_exe_sha256=(Get-FileHash -LiteralPath (Join-Path $westyBin 'WestyDesktop.exe') -Algorithm SHA256).Hash.ToLowerInvariant()
  executor_sha256=$runtimeReceipt.sha256; source_inventory_sha256=$inventoryHash }
$catalog = [ordered]@{ schema='milepost.windows-packages.v1'; source_commit=$packageSource; source_clean=$sourceClean
  versions=[ordered]@{ agent=$ver; msi=$msiVer; companion=(((Get-Item (Join-Path $westyBin 'WestyDesktop.exe')).VersionInfo.ProductVersion -split '\+')[0]); executor=$runtimeReceipt.release }
  features=$features; packages=[ordered]@{} }
$packageRoot = Join-Path $root ('dist/packages/' + $packageSource)

# -- WiX package each requested layout and variant. The canonical signing paths are used once per
# layout; signed copies and receipts are retained separately before the next layout is built. --
foreach ($layout in $layouts) {
$catalog.packages[$layout] = [ordered]@{}
$builtMsis = @()
$payloadRecords = @{}
foreach ($v in $variants) {
  $msi = Join-Path $outDir "agent-template-$v.msi"
  Write-Host "==> Building $v template" -ForegroundColor Cyan
  $layoutArgs = @()
  if ($layout -eq 'modular') { $layoutArgs = @('-d', 'ModularPackage=1') }
  if ($v -eq 'full') {
    wix build -arch x64 $wxs -ext WixToolset.Util.wixext -d BundleRustDesk=1 "-d" "EnrollDefault=$placeholder" "-d" "AgentVersion=$msiVer" "-d" "WestyBin=$westyBin" "-d" "RuntimeBin=$runtimeBin" "-d" "CuaBin=$cuaBin" @layoutArgs -b "$binDir" -b "$instDir" -o $msi
  } else {
    wix build -arch x64 $wxs -ext WixToolset.Util.wixext "-d" "EnrollDefault=$placeholder" "-d" "AgentVersion=$msiVer" "-d" "WestyBin=$westyBin" "-d" "RuntimeBin=$runtimeBin" "-d" "CuaBin=$cuaBin" @layoutArgs -b "$binDir" -b "$instDir" -o $msi
  }
  if ($LASTEXITCODE -ne 0) { throw "wix build ($v template) failed (exit $LASTEXITCODE)." }
  $payloadRecords[$v] = Set-MpPackageMetadata -MsiPath $msi -Layout $layout -VariantName $v -Features $features -Versions $catalog.versions
  & $validator -MsiPath $msi -ExpectedVersion $msiVer
  if ($LASTEXITCODE -ne 0) { throw "MSI validation ($v template) failed." }
  $builtMsis += $msi
}

# -- Placeholder sanity BEFORE any MSI signing (an unsigned dogfood template must stay patchable; a
#    signed template is confirmed intact just before signing). --
foreach ($m in $builtMsis) {
  $bytes = [System.IO.File]::ReadAllText($m, [System.Text.Encoding]::GetEncoding(28591)) # latin1, byte-safe
  if ($bytes.IndexOf($placeholder) -lt 0) { throw "Placeholder not found in $m - patching would fail." }
  Write-Host ("    {0}  {1} MB  (placeholder OK)" -f (Split-Path $m -Leaf), [math]::Round((Get-Item $m).Length/1MB,1)) -ForegroundColor Green
}

# -- STEP: sign each MSI AFTER packaging, then verify. No byte change occurs after this point. --
if ($signing) {
  foreach ($m in $builtMsis) {
    $leaf = Split-Path $m -Leaf
    Write-Host "==> [$SigningMode] Signing MSI $leaf after packaging" -ForegroundColor Cyan
    $receiptPrefix = if ($PackageLayout -eq 'Both') { 'receipt-' + $layout + '-' } else { 'receipt-' }
    Invoke-MilepostSigner -ArtifactPath $m -ReceiptName ($receiptPrefix + [IO.Path]::GetFileNameWithoutExtension($leaf) + ".json")
    & $signer -Mode Verify -Artifact $m
    if ($LASTEXITCODE -ne 0) { throw "Verification of $m failed." }
  }
  if ($SigningMode -eq 'Test') {
    Write-Host "    NOTE: Test-signed templates are for pipeline validation only. They are NOT for the byte-patched" -ForegroundColor Yellow
    Write-Host "    portal delivery path (download.php would mutate them and break the signature)." -ForegroundColor Yellow
  } else {
    Write-Host "    PRODUCTION-SIGNED templates: Phase 1D immutable delivery only (msiexec ENROLLKEY=<key>)." -ForegroundColor Yellow
    Write-Host "    Never place them behind the byte-patched legacy mode - the patch would break the signature." -ForegroundColor Yellow
  }
}

# -- Version-stamped COPIES, made AFTER signing so the embedded signature is preserved byte-for-byte. --
foreach ($m in $builtMsis) {
  $vName = [IO.Path]::GetFileNameWithoutExtension($m) + "-v$ver.msi"
  Copy-Item $m (Join-Path $outDir $vName) -Force   # a copy preserves the signature; it is never re-signed
  Write-Host ("    + versioned copy: $vName") -ForegroundColor Gray
  $v = ([IO.Path]::GetFileNameWithoutExtension($m) -replace '^agent-template-', '')
  $destination = Join-Path $packageRoot ($layout + '/' + $v)
  if (Test-Path -LiteralPath $destination) { throw 'Package source/layout already exists; preserve that release evidence and use a new build checkout.' }
  New-Item -ItemType Directory -Path $destination -Force | Out-Null
  Copy-Item -LiteralPath $m -Destination $destination
  foreach ($p in $payloadRecords[$v]) {
    $cab = Join-Path $outDir $p.filename
    if ((Get-Item -LiteralPath $cab).Length -ne $p.bytes -or (Get-FileHash -LiteralPath $cab -Algorithm SHA256).Hash.ToLowerInvariant() -cne $p.sha256) { throw 'External cabinet changed after MSI sealing.' }
    Copy-Item -LiteralPath $cab -Destination $destination
  }
  $signature = Get-AuthenticodeSignature -LiteralPath $m
  $catalog.packages[$layout][$v] = [ordered]@{ filename=[IO.Path]::GetFileName($m)
    bytes=[long](Get-Item -LiteralPath $m).Length; sha256=(Get-FileHash -LiteralPath $m -Algorithm SHA256).Hash.ToLowerInvariant()
    payloads=@($payloadRecords[$v]); signature=[ordered]@{ status=[string]$signature.Status
      signerSubject=$(if ($signature.SignerCertificate) { [string]$signature.SignerCertificate.Subject } else { '' })
      thumbprint=$(if ($signature.SignerCertificate) { [string]$signature.SignerCertificate.Thumbprint } else { '' })
      digestAlgorithm=$(if ($signing) { 'SHA256' } else { '' }); timestamp=$(if ($signature.TimeStamperCertificate) { 'rfc3161' } else { $null }) } }
}
}
# Do not bless source that changed while the build was running. Native signing receipts alone
# cannot establish that the completed media came from one unchanged reviewed source inventory.
$unchanged = ((& git -C $repoRoot rev-parse HEAD).Trim() -ceq $packageSource) -and
  (@(& git -C $repoRoot status --porcelain --untracked-files=normal).Count -eq 0) -and
  ((Get-MpPackageSourceHash) -ceq $inventoryHash)
$catalog.source_clean = $sourceClean -and $unchanged
if ($signing -and -not $catalog.source_clean) { throw 'Source changed during the signed build; no publishable package catalog will be emitted.' }
$catalogPath = Join-Path $packageRoot 'windows-package-catalog.json'
[IO.File]::WriteAllText($catalogPath, ($catalog | ConvertTo-Json -Depth 10), [Text.UTF8Encoding]::new($false))
Write-Host ("Package catalog: {0} SHA256={1}. Publishable only with both layouts/variants, clean source and valid timestamped signatures." -f $catalogPath, (Get-FileHash -LiteralPath $catalogPath -Algorithm SHA256).Hash.ToLowerInvariant())

Write-Host ""
Write-Host "==> Templates built in: $outDir  (agent version $ver, signing $SigningMode)" -ForegroundColor Green
if ($SigningMode -eq 'None') {
  Write-Host '    Unsigned development measurements only; this catalog is not eligible for customer delivery.' -ForegroundColor Yellow
}
Write-Host '    Keep every layout/variant directory with its matching catalog. Promotion is separate; see docs/WINDOWS_MODULAR_PACKAGING.md.'
