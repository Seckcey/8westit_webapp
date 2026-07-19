<#
  Invoke-MilepostAuthenticode.ps1 - provider-neutral Authenticode signing + verification for the Milepost
  agent. Phase 1C: READINESS. No production certificate exists; production signing is NOT executed here.

  Modes:
    Plan        Validate parameters and print what WOULD be signed, in what order, with what provider.
                No signing occurs. Fail-closed validation still runs.
    Test        Sign with an already-present CertificateStore certificate (e.g. the ephemeral self-signed
                cert created by Test-AuthenticodeReadiness.ps1). SHA-256. Timestamp OPTIONAL in Test.
    Production  Full fail-closed signing. RFC 3161 timestamp MANDATORY. Verifies every artifact. Never
                publishes/uploads. Refuses to run against the byte-patched portal delivery path.
    Verify      Verify only (signtool verify /pa /all /v). No signing.

  Providers:
    CertificateStore  A code-signing certificate exposed through the Windows certificate store, selected by
                      exact thumbprint. Includes hardware-token-backed certificates. EXECUTES signing.
    ArtifactSigning   Microsoft Artifact Signing (formerly Trusted Signing) - the official SignTool /dlib
                      /dmdf flow. Plan mode constructs the argument plan; Production EXECUTES it (approved
                      signing sprint, 2026-07-19, Mary + Frankie). Authentication is ambient OIDC
                      established by the calling workflow (azure/login) - this script takes NO credential,
                      and the private key never leaves Azure's HSM.

  Hard rules enforced below: no PFX/P12 path, no password parameter, no private-key export, no SHA-1, no
  secret logging, argument arrays only (never a shell-constructed command string), fail closed.
#>
[CmdletBinding()]
param(
  [Parameter(Mandatory = $true)]
  [ValidateSet('Plan', 'Test', 'Production', 'Verify')]
  [string]$Mode,

  [ValidateSet('CertificateStore', 'ArtifactSigning')]
  [string]$Provider = 'CertificateStore',

  # CertificateStore: exact SHA-1 thumbprint of the code-signing certificate. NOT a PFX path.
  [string]$CertificateThumbprint,

  # ArtifactSigning: path to a NON-SECRET metadata JSON (Endpoint / CodeSigningAccountName /
  # CertificateProfileName / CorrelationId). No credentials belong in that file.
  [string]$ArtifactSigningMetadataPath,

  # ArtifactSigning: path to the Azure Artifact Signing SignTool dlib (Azure.CodeSigning.Dlib.dll, x64).
  # Required in Production with the ArtifactSigning provider. There is deliberately NO credential
  # parameter beside it: auth is ambient OIDC from the calling workflow.
  [string]$TrustedSigningDlibPath,

  # RFC 3161 timestamp authority URL. MANDATORY in Production; optional in Test.
  [string]$TimestampUrl,

  # Artifacts to sign/verify (full paths). For Verify mode these are the files to verify.
  [string[]]$Artifact = @(),

  # Emit a receipt JSON here (only after every artifact verifies). Optional.
  [string]$ReceiptPath,

  [string]$BuildCommitSha = ''
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

# Shared, import-safe policy/parser module: signature-digest evidence, timestamp evidence, cert-store sign
# arguments (with /sm), and manifest enforcement. Production code and the focused unit tests call the SAME
# implementation, so a green test proves the real parser rather than a copy.
Import-Module (Join-Path $PSScriptRoot 'MilepostSigningPolicy.psm1') -Force

# -- constants ------------------------------------------------------------------------------------
$Script:CODE_SIGNING_EKU = '1.3.6.1.5.5.7.3.3'
$Script:FILE_DIGEST      = 'SHA256'   # SHA-1 is never used.
$Script:TS_DIGEST        = 'SHA256'
$Script:TS_RETRIES       = 3
$Script:SIGNING_DIR      = $PSScriptRoot
$Script:REPO_ROOT        = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)

function Write-Step($m) { Write-Host "==> $m" -ForegroundColor Cyan }
function Fail($m)       { throw "SIGNING FAILED (fail-closed): $m" }

# -- signtool discovery ---------------------------------------------------------------------------
function Resolve-SignTool {
  # Prefer the newest x64 SignTool from the Windows SDK. Never fall back to an unsigned/unknown tool.
  $roots = @(
    (Join-Path ${env:ProgramFiles(x86)} 'Windows Kits\10\bin'),
    (Join-Path $env:ProgramFiles 'Windows Kits\10\bin')
  ) | Where-Object { $_ -and (Test-Path $_) }
  foreach ($r in $roots) {
    $cand = Get-ChildItem -Path (Join-Path $r '*\x64\signtool.exe') -ErrorAction SilentlyContinue |
      Sort-Object FullName -Descending | Select-Object -First 1
    if ($cand) { return $cand.FullName }
  }
  $onPath = Get-Command signtool.exe -ErrorAction SilentlyContinue
  if ($onPath) { return $onPath.Source }
  Fail 'SignTool not found. Install the Windows 10/11 SDK (Signing Tools).'
}

function Get-SignToolVersion([string]$signtool) {
  try { return (Get-Item $signtool).VersionInfo.ProductVersion } catch { return 'unknown' }
}

# -- certificate-store provider validation --------------------------------------------------------
# Returns BOTH the certificate object and the store location it was found in ('CurrentUser' or
# 'LocalMachine'), because the signtool argument set depends on the store: a LocalMachine\My certificate
# requires /sm, which signtool does not add by default. No PFX file, no password, no key export.
function Resolve-CodeSigningCertificate([string]$thumbprint) {
  if ([string]::IsNullOrWhiteSpace($thumbprint)) { Fail 'CertificateStore provider requires -CertificateThumbprint.' }
  $tp = ($thumbprint -replace '[^0-9A-Fa-f]', '').ToUpperInvariant()
  if ($tp.Length -ne 40) { Fail "Thumbprint must be a 40-char SHA-1 hex value (got length $($tp.Length))." }

  # Search CurrentUser and LocalMachine 'My' stores, retaining which store each match came from.
  # ($certMatches, not $matches: $matches is a PowerShell automatic variable and must not be assigned.)
  $certMatches = @()
  foreach ($loc in @('CurrentUser', 'LocalMachine')) {
    $found = @(Get-ChildItem "Cert:\$loc\My" -ErrorAction SilentlyContinue | Where-Object { $_.Thumbprint -eq $tp })
    foreach ($c in $found) { $certMatches += [pscustomobject]@{ Certificate = $c; StoreLocation = $loc } }
  }
  if ($certMatches.Count -eq 0) { Fail "No certificate with thumbprint $tp in CurrentUser\My or LocalMachine\My." }
  if ($certMatches.Count -gt 1) { Fail "Ambiguous certificate selection: $($certMatches.Count) certificates match $tp." }
  $cert  = $certMatches[0].Certificate
  $store = $certMatches[0].StoreLocation

  if (-not $cert.HasPrivateKey) { Fail "Certificate $tp has no private key; cannot sign." }
  $hasEku = $false
  foreach ($ext in $cert.Extensions) {
    if ($ext -is [System.Security.Cryptography.X509Certificates.X509EnhancedKeyUsageExtension]) {
      foreach ($oid in $ext.EnhancedKeyUsages) { if ($oid.Value -eq $Script:CODE_SIGNING_EKU) { $hasEku = $true } }
    }
  }
  if (-not $hasEku) { Fail "Certificate $tp lacks the Code Signing EKU ($Script:CODE_SIGNING_EKU)." }

  $now = Get-Date
  if ($cert.NotBefore -gt $now) { Fail "Certificate $tp is not yet valid (NotBefore $($cert.NotBefore))." }
  if ($cert.NotAfter  -lt $now) { Fail "Certificate $tp is expired (NotAfter $($cert.NotAfter))." }
  return [pscustomobject]@{ Certificate = $cert; StoreLocation = $store }
}

# -- artifact-signing (Microsoft) provider - PLAN ONLY in Phase 1C ---------------------------------
function Read-ArtifactSigningMetadata([string]$path) {
  if ([string]::IsNullOrWhiteSpace($path)) { Fail 'ArtifactSigning provider requires -ArtifactSigningMetadataPath.' }
  if (-not (Test-Path $path)) { Fail "ArtifactSigning metadata not found: $path" }
  $meta = Get-Content $path -Raw | ConvertFrom-Json
  foreach ($k in @('Endpoint', 'CodeSigningAccountName', 'CertificateProfileName', 'CorrelationId')) {
    if (-not $meta.PSObject.Properties.Name.Contains($k)) { Fail "ArtifactSigning metadata is missing '$k'." }
  }
  # Defensive: this file must never carry a credential.
  $forbidden = @('password', 'clientsecret', 'client_secret', 'token', 'accesstoken', 'pfx', 'privatekey', 'tenantsecret')
  foreach ($p in $meta.PSObject.Properties.Name) {
    if ($forbidden -contains $p.ToLowerInvariant()) { Fail "ArtifactSigning metadata must contain no credential; found '$p'." }
  }
  return $meta
}

function Get-ArtifactSigningSignArgs([object]$meta, [string]$dlib, [string]$dmdf, [string]$timestampUrl, [string]$artifact) {
  # The official Artifact Signing SignTool DLib flow. Constructed as an argument ARRAY. Phase 1C plans it;
  # it is not executed (no Azure account, no auth, no OIDC).
  return @(
    'sign', '/v',
    '/fd', $Script:FILE_DIGEST,
    '/tr', $timestampUrl,
    '/td', $Script:TS_DIGEST,
    '/dlib', $dlib,
    '/dmdf', $dmdf,
    $artifact
  )
}

# -- signing-command construction -----------------------------------------------------------------
# The cert-store argument builder (Get-CertStoreSignArgs, with /sm handling) lives in
# MilepostSigningPolicy.psm1 so the focused unit tests exercise the exact same argument logic.

function Invoke-Sign([string]$signtool, [string[]]$signArgs, [bool]$requireTimestamp) {
  # Bounded retry: timestamping can be transiently unreachable. A persistent timestamp failure is FATAL
  # in Production (never silently produce an untimestamped signature).
  $attempt = 0
  while ($true) {
    $attempt++
    & $signtool @signArgs
    if ($LASTEXITCODE -eq 0) { return }
    if ($requireTimestamp -and $attempt -lt $Script:TS_RETRIES) {
      Write-Host "    sign/timestamp attempt $attempt failed (exit $LASTEXITCODE) - retrying" -ForegroundColor Yellow
      Start-Sleep -Seconds ([math]::Min(5 * $attempt, 15))
      continue
    }
    Fail "signtool sign returned exit $LASTEXITCODE after $attempt attempt(s)."
  }
}

# -- verification ---------------------------------------------------------------------------------
function Invoke-Verify([string]$signtool, [string]$artifact, [bool]$requireTimestamp) {
  if (-not (Test-Path $artifact)) { Fail "Cannot verify a missing artifact: $artifact" }
  $out = & $signtool verify /pa /all /v $artifact 2>&1
  $code = $LASTEXITCODE
  $text = ($out | Out-String)
  if ($code -ne 0) { Write-Host $text; Fail "Verification failed (exit $code) for $artifact." }
  # signtool prints a warning COUNT ("Number of warnings: N"). Do NOT read the mere WORD "warning" as a
  # failure: the benign summary line "Number of warnings: 0" contains it. Parse the count and fail only on
  # a genuine nonzero count (the exit code already gates hard errors).
  $warnCount = 0
  $wm = [regex]::Match($text, '(?im)Number of warnings:\s*(\d+)')
  if ($wm.Success) { $warnCount = [int]$wm.Groups[1].Value }
  if ($warnCount -gt 0) { Write-Host $text; Fail "Verification produced a warning (count=$warnCount) for $artifact; treated as failure." }

  # Extract LEAF signer evidence via the module parser. signtool prints the certificate chain
  # ROOT-FIRST, so a first-match regex reads the root - the real Artifact Signing chain exposed
  # this (root reported instead of the 8 West Ventures leaf) and the publisher enforcement
  # correctly refused. The leaf is the LAST chain entry before the timestamp section.
  $leaf      = Get-LeafSignerEvidence -VerifyOutput $text
  $subject   = [string]$leaf.Subject
  $issuer    = [string]$leaf.Issuer
  $thumb     = [string]$leaf.Thumbprint
  # M1: parse the ACTUAL signature digest and fail closed. Assert-Sha256Digest throws when the digest is
  # absent, SHA-1, or anything other than SHA256 - it never defaults. The RETURNED value is what we record,
  # so the receipt reflects what was really parsed.
  $digestAlg = Assert-Sha256Digest -VerifyOutput $text -Artifact $artifact
  # M4: parse timestamp evidence (Timestamped + the actual TSA time). Never fabricate a time.
  $ts        = Get-TimestampEvidence -VerifyOutput $text
  $hasTs     = $ts.Timestamped
  if ($requireTimestamp -and -not $hasTs) { Fail "No timestamp found on $artifact (Production requires RFC 3161 timestamping)." }
  if ($requireTimestamp -and [string]::IsNullOrEmpty($ts.TimestampTimeUtc)) {
    Fail "Timestamp present on $artifact but its time could not be parsed; refusing to record fabricated timestamp evidence."
  }

  return [pscustomobject]@{
    Artifact = $artifact; VerificationResult = 'verified'; SignerSubject = $subject
    CertificateThumbprint = $thumb; CertificateIssuer = $issuer; SignatureDigestAlgorithm = $digestAlg
    Timestamped = $hasTs; TimestampTimeUtc = $ts.TimestampTimeUtc
  }
}

# -- receipt --------------------------------------------------------------------------------------
function New-Receipt([string]$path, [string]$signtool, [string]$provider, [string]$mode, [object[]]$results) {
  # Only reached after EVERY artifact verified. Never contains a credential.
  # Wrap in @() so .Count is valid even when the filter matches nothing (a bare pipeline emits $null, and
  # $null.Count throws under Set-StrictMode -Version Latest).
  $notVerified = @($results | Where-Object { $_.Verify.VerificationResult -ne 'verified' })
  $allVerified = ($notVerified.Count -eq 0)
  $receipt = [ordered]@{
    receiptVersion  = '1.0.0'
    generatedAtUtc  = (Get-Date).ToUniversalTime().ToString('o')
    buildCommitSha  = $BuildCommitSha
    signToolVersion = (Get-SignToolVersion $signtool)
    signingProvider = $provider
    mode            = $mode
    allVerified     = $allVerified
    artifacts       = @()
  }
  foreach ($r in $results) {
    $fi = Get-Item $r.Path
    $receipt.artifacts += [ordered]@{
      filename                 = $fi.Name
      logicalRole              = $r.LogicalRole
      productVersion           = $r.ProductVersion
      fileSizeBytes            = $fi.Length
      sha256                   = (Get-FileHash $r.Path -Algorithm SHA256).Hash
      signingProvider          = $provider
      signerSubject            = $r.Verify.SignerSubject
      certificateThumbprint    = $r.Verify.CertificateThumbprint
      certificateIssuer        = $r.Verify.CertificateIssuer
      certificateNotBefore     = $r.CertNotBefore
      certificateNotAfter      = $r.CertNotAfter
      signatureDigestAlgorithm = $r.Verify.SignatureDigestAlgorithm
      timestampAuthority       = $r.TimestampUrl
      timestampTimeUtc         = $r.TimestampTimeUtc
      verificationResult       = $r.Verify.VerificationResult
    }
  }
  if (-not $allVerified) { Fail 'Refusing to write a release receipt: not every artifact verified.' }
  $receipt | ConvertTo-Json -Depth 6 | Set-Content -Path $path -Encoding UTF8
  Write-Host "    receipt: $path" -ForegroundColor Green
}

# -- production preflight (fail-closed) ------------------------------------------------------------
function Assert-ProductionPolicy {
  if ([string]::IsNullOrWhiteSpace($TimestampUrl)) { Fail 'Production requires -TimestampUrl (RFC 3161). Refusing to sign without a timestamp.' }
  if ([string]::IsNullOrWhiteSpace($ReceiptPath)) { Fail 'Production requires -ReceiptPath (a signing receipt is mandatory).' }
  if ($Script:FILE_DIGEST -eq 'SHA1' -or $Script:TS_DIGEST -eq 'SHA1') { Fail 'SHA-1 is prohibited.' }
  # There is intentionally NO -PfxPath / -PfxPassword parameter. A production build must NOT use an
  # exportable PFX workflow: the key must be non-exportable and hardware/HSM-backed.
  if ($Artifact.Count -eq 0) { Fail 'Production signing requires at least one -Artifact.' }
  foreach ($a in $Artifact) { if (-not (Test-Path $a)) { Fail "Missing artifact: $a" } }
  # A signed MSI must NOT be destined for the byte-patched portal path (download.php mutates it).
  foreach ($a in $Artifact) {
    if ($a -match '(?i)installers[\\/].*\.msi$' -and $a -notmatch '(?i)dist[\\/]templates') {
      Fail "Refusing to produce a signed MSI for the byte-patched delivery path ($a). Signed MSIs must ship via 'msiexec ENROLLKEY=<key>', not placeholder patching."
    }
  }
  if ($Provider -eq 'ArtifactSigning') {
    # Approved signing sprint (2026-07-19): ArtifactSigning Production executes the real SignTool /dlib
    # flow, fail-closed. Auth is ambient OIDC established by the calling workflow (azure/login); this
    # script still takes NO credential and logs NO secret.
    if ([string]::IsNullOrWhiteSpace($ArtifactSigningMetadataPath)) { Fail 'ArtifactSigning Production requires -ArtifactSigningMetadataPath (non-secret Endpoint/Account/Profile JSON).' }
    if ([string]::IsNullOrWhiteSpace($TrustedSigningDlibPath)) { Fail 'ArtifactSigning Production requires -TrustedSigningDlibPath (Azure.CodeSigning.Dlib.dll).' }
    if (-not (Test-Path $TrustedSigningDlibPath)) { Fail "ArtifactSigning dlib not found: $TrustedSigningDlibPath" }
    if ([IO.Path]::GetExtension($TrustedSigningDlibPath).ToLowerInvariant() -ne '.dll') { Fail 'TrustedSigningDlibPath must point at the Azure.CodeSigning dlib DLL.' }
  }
}

# -- entry point ----------------------------------------------------------------------------------
$signtool = Resolve-SignTool
Write-Step "Mode=$Mode Provider=$Provider  SignTool=$signtool ($(Get-SignToolVersion $signtool))"

switch ($Mode) {

  'Plan' {
    Write-Step 'PLAN - no signing will occur.'
    Write-Host "  file digest:      $Script:FILE_DIGEST (SHA-1 prohibited)"
    Write-Host "  timestamp digest: $Script:TS_DIGEST"
    $tsDisplay = if ([string]::IsNullOrWhiteSpace($TimestampUrl)) { '(none - MANDATORY in Production)' } else { $TimestampUrl }
    Write-Host "  timestamp URL:    $tsDisplay"
    if ($Provider -eq 'CertificateStore') {
      $planStore = 'CurrentUser'
      $planTp = if ($CertificateThumbprint) { $CertificateThumbprint } else { '<thumbprint>' }
      if ($CertificateThumbprint) {
        $r = Resolve-CodeSigningCertificate $CertificateThumbprint
        $planStore = $r.StoreLocation
        Write-Host "  certificate:      validated (code-signing EKU, private key, in-date, unambiguous; store=$planStore, /sm=$($planStore -eq 'LocalMachine'))"
      } else { Write-Host '  certificate:      (supply -CertificateThumbprint to validate)' }
      foreach ($a in $Artifact) {
        $planArgs = Get-CertStoreSignArgs -Thumbprint $planTp -StoreLocation $planStore -TimestampUrl $TimestampUrl -Artifact $a -FileDigest $Script:FILE_DIGEST -TimestampDigest $Script:TS_DIGEST
        Write-Host "  would sign (cert-store): signtool $($planArgs -join ' ')"
      }
    } else {
      $meta = if ($ArtifactSigningMetadataPath) { Read-ArtifactSigningMetadata $ArtifactSigningMetadataPath } else { $null }
      Write-Host "  Artifact Signing (Microsoft; formerly Trusted Signing): argument PLAN only in Plan mode - Production executes it under the approved signing sprint."
      if ($meta) { Write-Host "    endpoint=$($meta.Endpoint) account=$($meta.CodeSigningAccountName) profile=$($meta.CertificateProfileName)" }
      foreach ($a in $Artifact) { Write-Host "  would plan (artifact-signing): signtool $((Get-ArtifactSigningSignArgs $meta '<Azure.CodeSigning.Dlib.dll>' '<metadata.json>' $TimestampUrl $a) -join ' ')" }
    }
    return
  }

  'Verify' {
    if ($Artifact.Count -eq 0) { Fail 'Verify requires at least one -Artifact.' }
    foreach ($a in $Artifact) { $v = Invoke-Verify $signtool $a $false; Write-Host "    verified: $a  signer='$($v.SignerSubject)' thumb=$($v.CertificateThumbprint) ts=$($v.Timestamped)" -ForegroundColor Green }
    return
  }

  'Test' {
    if ($Provider -ne 'CertificateStore') { Fail 'Test mode signs with the CertificateStore provider (an ephemeral or real cert already in the store).' }
    $resolved = Resolve-CodeSigningCertificate $CertificateThumbprint
    $cert  = $resolved.Certificate
    $store = $resolved.StoreLocation
    $results = @()
    foreach ($a in $Artifact) {
      Write-Step "Test-sign $a (store=$store)"
      $signArgs = Get-CertStoreSignArgs -Thumbprint $CertificateThumbprint -StoreLocation $store -TimestampUrl $TimestampUrl -Artifact $a -FileDigest $Script:FILE_DIGEST -TimestampDigest $Script:TS_DIGEST
      Invoke-Sign $signtool $signArgs $false   # timestamp optional in Test
      $v = Invoke-Verify $signtool $a $false
      if ($v.SignatureDigestAlgorithm -ne 'SHA256') { Fail "Expected SHA-256 signature on $a." }
      $results += [pscustomobject]@{ Path = $a; LogicalRole = 'test'; ProductVersion = ((Get-Item $a).VersionInfo.ProductVersion); Verify = $v
        CertNotBefore = $cert.NotBefore.ToString('o'); CertNotAfter = $cert.NotAfter.ToString('o'); TimestampUrl = $TimestampUrl; TimestampTimeUtc = $v.TimestampTimeUtc }
    }
    if ($ReceiptPath) { New-Receipt $ReceiptPath $signtool 'EphemeralSelfSigned' 'Test' $results }
    return
  }

  'Production' {
    Assert-ProductionPolicy
    # M3: the committed manifest is the enforcement boundary. Classify EVERY artifact by its canonical path
    # BEFORE any certificate lookup, so a rejection (RustDesk, a versioned copy, an unknown or out-of-repo
    # payload, path traversal) is deterministic and testable without a production certificate. The caller's
    # role is NOT trusted - only the manifest match decides.
    $manifest = Get-Content (Join-Path $Script:SIGNING_DIR 'signing-manifest.json') -Raw | ConvertFrom-Json
    $decisions = @{}
    foreach ($a in $Artifact) {
      $d = Get-ManifestSigningDecision -Manifest $manifest -RepoRoot $Script:REPO_ROOT -ArtifactPath $a
      if (-not $d.Allowed) { Fail "Manifest refuses to sign '$a': $($d.Reason)" }
      $decisions[$a] = $d
    }
    $results = @()
    if ($Provider -eq 'ArtifactSigning') {
      # Approved signing sprint: the real /dlib flow. No store certificate exists in this path - the key
      # is HSM-held in Azure - so certificate-validity evidence is read back from the SIGNED ARTIFACT.
      $meta = Read-ArtifactSigningMetadata $ArtifactSigningMetadataPath
      $subjectMustContain = [string]$manifest.signingPolicy.firstPartyPublisherSubjectContains
      if ([string]::IsNullOrWhiteSpace($subjectMustContain)) { Fail 'Manifest firstPartyPublisherSubjectContains is empty; refusing to sign without a required publisher subject.' }
      foreach ($a in $Artifact) {
        Write-Step "Production-sign $a (artifact-signing account=$($meta.CodeSigningAccountName), manifest=$($decisions[$a].LogicalName))"
        $signArgs = Get-ArtifactSigningSignArgs $meta $TrustedSigningDlibPath $ArtifactSigningMetadataPath $TimestampUrl $a
        Invoke-Sign $signtool $signArgs $true    # timestamp MANDATORY
        $v = Invoke-Verify $signtool $a $true
        if ($v.SignatureDigestAlgorithm -ne 'SHA256') { Fail "Expected SHA-256 signature on $a." }
        # The signer must be the approved legal entity - signing with a wrong profile fails closed.
        if ($v.SignerSubject -notlike "*$subjectMustContain*") {
          Fail "Signer subject '$($v.SignerSubject)' does not contain the required publisher '$subjectMustContain'."
        }
        $sc = (Get-AuthenticodeSignature -LiteralPath $a).SignerCertificate
        if (-not $sc) { Fail "Cannot read the signer certificate back from signed artifact $a." }
        # M4: the receipt timestamp is the ACTUAL parsed TSA time from verification - never Get-Date.
        $results += [pscustomobject]@{ Path = $a; LogicalRole = $decisions[$a].LogicalName; ProductVersion = ((Get-Item $a).VersionInfo.ProductVersion); Verify = $v
          CertNotBefore = $sc.NotBefore.ToString('o'); CertNotAfter = $sc.NotAfter.ToString('o'); TimestampUrl = $TimestampUrl; TimestampTimeUtc = $v.TimestampTimeUtc }
      }
    } else {
      $resolved = Resolve-CodeSigningCertificate $CertificateThumbprint
      $cert  = $resolved.Certificate
      $store = $resolved.StoreLocation
      foreach ($a in $Artifact) {
        Write-Step "Production-sign $a (store=$store, manifest=$($decisions[$a].LogicalName))"
        $signArgs = Get-CertStoreSignArgs -Thumbprint $CertificateThumbprint -StoreLocation $store -TimestampUrl $TimestampUrl -Artifact $a -FileDigest $Script:FILE_DIGEST -TimestampDigest $Script:TS_DIGEST
        Invoke-Sign $signtool $signArgs $true    # timestamp MANDATORY
        $v = Invoke-Verify $signtool $a $true
        if ($v.SignatureDigestAlgorithm -ne 'SHA256') { Fail "Expected SHA-256 signature on $a." }
        # M4: the receipt timestamp is the ACTUAL parsed TSA time from verification - never Get-Date.
        $results += [pscustomobject]@{ Path = $a; LogicalRole = $decisions[$a].LogicalName; ProductVersion = ((Get-Item $a).VersionInfo.ProductVersion); Verify = $v
          CertNotBefore = $cert.NotBefore.ToString('o'); CertNotAfter = $cert.NotAfter.ToString('o'); TimestampUrl = $TimestampUrl; TimestampTimeUtc = $v.TimestampTimeUtc }
      }
    }
    # Receipt is MANDATORY in Production (Assert-ProductionPolicy enforces -ReceiptPath) and is written ONLY
    # after every artifact verified. Never uploads or publishes.
    New-Receipt $ReceiptPath $signtool $Provider 'Production' $results
    Write-Host "==> Production signing complete and verified. No artifact was uploaded or published." -ForegroundColor Green
    return
  }
}
