[CmdletBinding()]
param([Parameter(Mandatory)][string]$Path)
Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$runtime = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'runtime.json') -Raw | ConvertFrom-Json
$file = Get-Item -LiteralPath $Path
if ($file.PSIsContainer -or $file.Length -ne $runtime.size -or ($file.Attributes -band [IO.FileAttributes]::ReparsePoint)) { throw 'Pinned Cua file identity or size is invalid.' }
$hash = (Get-FileHash -LiteralPath $file.FullName -Algorithm SHA256).Hash.ToLowerInvariant()
if ($hash -cne $runtime.sha256) { throw 'Pinned Cua digest mismatch.' }
$signature = Get-AuthenticodeSignature -LiteralPath $file.FullName
if ($signature.Status -ne 'Valid' -or $null -eq $signature.SignerCertificate -or
    $signature.SignerCertificate.GetNameInfo([Security.Cryptography.X509Certificates.X509NameType]::SimpleName,$false) -cne $runtime.publisher) {
    throw 'Cua must retain its valid original publisher signature.'
}
[pscustomobject]@{ Path=$file.FullName; Sha256=$hash; Bytes=$file.Length; Publisher=$runtime.publisher; Release=$runtime.release }
