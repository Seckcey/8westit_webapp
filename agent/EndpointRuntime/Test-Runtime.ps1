[CmdletBinding()]
param([Parameter(Mandatory)][string]$Path)
Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$runtime = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'runtime.json') -Raw | ConvertFrom-Json
$file = Get-Item -LiteralPath $Path
if ($file.Length -ne $runtime.size -or ($file.Attributes -band [IO.FileAttributes]::ReparsePoint)) {
    throw 'Pinned Codex runtime size or file identity is invalid.'
}
$hash = (Get-FileHash -LiteralPath $file.FullName -Algorithm SHA256).Hash.ToLowerInvariant()
if ($hash -cne $runtime.sha256) { throw 'Pinned Codex runtime digest mismatch.' }
$signature = Get-AuthenticodeSignature -LiteralPath $file.FullName
if ($signature.Status -ne 'Valid' -or $null -eq $signature.SignerCertificate -or
    $signature.SignerCertificate.GetNameInfo([Security.Cryptography.X509Certificates.X509NameType]::SimpleName,$false) -cne 'OpenAI OpCo, LLC') {
    throw 'Pinned Codex runtime must retain its valid original OpenAI publisher signature.'
}
[pscustomobject]@{ Path=$file.FullName; Sha256=$hash; Bytes=$file.Length; Publisher='OpenAI OpCo, LLC'; Release=$runtime.release }
