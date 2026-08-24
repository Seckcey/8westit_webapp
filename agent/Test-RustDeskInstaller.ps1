<#
  Fail-closed integrity and publisher validation for the upstream RustDesk installer.

  Milepost never re-signs this third-party binary. A package is eligible for
  bundling only when both the release-specific SHA-256 pin and the upstream
  vendor's trusted Authenticode signature validate.
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory)][string]$Path,
    [Parameter(Mandatory)][ValidatePattern('^[A-Fa-f0-9]{64}$')][string]$ExpectedSha256
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

$resolved = (Resolve-Path -LiteralPath $Path -ErrorAction Stop).Path
$actualSha256 = (Get-FileHash -LiteralPath $resolved -Algorithm SHA256 -ErrorAction Stop).Hash
if ($actualSha256 -ine $ExpectedSha256) {
    throw "REFUSED: RustDesk installer SHA-256 does not match the pinned release."
}

$signature = Get-AuthenticodeSignature -LiteralPath $resolved -ErrorAction Stop
if ($signature.Status -ne [System.Management.Automation.SignatureStatus]::Valid -or
    $null -eq $signature.SignerCertificate) {
    throw "REFUSED: RustDesk installer does not have a valid trusted Authenticode signature."
}

$subject = [string]$signature.SignerCertificate.Subject
if ($subject -notmatch '(?i)(?:^|,\s*)O=PURSLANE(?:\s*,|$)') {
    throw "REFUSED: RustDesk installer Authenticode signer is not the pinned upstream vendor."
}

[pscustomobject]@{
    Path = $resolved
    Sha256 = $actualSha256.ToUpperInvariant()
    SignatureStatus = [string]$signature.Status
    Publisher = 'PURSLANE'
}
