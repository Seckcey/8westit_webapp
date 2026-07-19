<#
  New-ImmutableArtifactEvidence.ps1 - emits the Phase 1D immutable-artifact-evidence JSON for SIGNED
  installer templates.

  The portal's immutable delivery (portal/lib/installer_delivery.php) validates each record with
  id_validate_evidence_record(): variant in {lite,full}; filename exactly agent-template-<variant>.msi;
  positive integer sizeBytes; lowercase 64-hex sha256; and a signature object carrying string
  status/signerSubject/thumbprint/digestAlgorithm plus a timestamp key (string or null). This script
  mirrors those rules FAIL-CLOSED so a malformed record can never be produced, and refuses any template
  whose Authenticode status is not 'Valid' - evidence is only ever written for genuinely signed artifacts.

  Reads files only. No network, no upload, no secret material (and it verifies that before writing).
#>
[CmdletBinding()]
param(
  [Parameter(Mandatory = $true)] [string]$TemplatesDir,
  [Parameter(Mandatory = $true)] [string]$OutPath,
  [string[]]$Variants = @('lite', 'full'),
  [string]$BuildCommitSha = ''
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

$records = @()
foreach ($v in $Variants) {
  if (@('lite', 'full') -notcontains $v) { throw "Unknown variant '$v' (only lite/full exist)." }
  $file = Join-Path $TemplatesDir "agent-template-$v.msi"
  if (-not (Test-Path $file)) { throw "Missing template for evidence: $file" }

  $sig = Get-AuthenticodeSignature -LiteralPath $file
  if ([string]$sig.Status -ne 'Valid') {
    throw "Refusing evidence for $file - Authenticode status is '$($sig.Status)', not 'Valid'."
  }
  $ts = if ($sig.TimeStamperCertificate) { 'rfc3161' } else { $null }

  $record = [ordered]@{
    variant   = $v
    filename  = "agent-template-$v.msi"
    sizeBytes = [int]((Get-Item -LiteralPath $file).Length)
    sha256    = ((Get-FileHash -LiteralPath $file -Algorithm SHA256).Hash.ToLowerInvariant())
    signature = [ordered]@{
      status          = [string]$sig.Status
      signerSubject   = [string]$sig.SignerCertificate.Subject
      thumbprint      = [string]$sig.SignerCertificate.Thumbprint
      digestAlgorithm = 'SHA256'
      timestamp       = $ts
    }
  }

  # The exact shapes the portal enforces - fail here, not at delivery time.
  if ($record.sizeBytes -le 0) { throw "Evidence size for $file is not positive." }
  if ($record.sha256 -notmatch '^[a-f0-9]{64}$') { throw "Evidence SHA-256 for $file is malformed." }
  if ($record.signature.thumbprint -notmatch '^[0-9A-Fa-f]{40}$') { throw "Signer thumbprint for $file is malformed." }
  $records += $record
}

$evidence = [ordered]@{
  kind           = 'milepost-immutable-artifact-evidence'
  schemaVersion  = '1.0.0'
  generatedAtUtc = (Get-Date).ToUniversalTime().ToString('o')
  buildCommitSha = $BuildCommitSha
  artifacts      = $records
}

$json = $evidence | ConvertTo-Json -Depth 6
foreach ($needle in @('password', 'privatekey', 'pfx', 'BEGIN PRIVATE KEY', 'enrollkey', 'client_secret', 'clientsecret', 'accesstoken')) {
  if ($json -match [regex]::Escape($needle)) { throw "Evidence contains forbidden material: $needle" }
}

[IO.File]::WriteAllText($OutPath, [string]$json, [Text.UTF8Encoding]::new($false))
Write-Host "==> immutable-artifact evidence ($($records.Count) record(s)): $OutPath" -ForegroundColor Green
