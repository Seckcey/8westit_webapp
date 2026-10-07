[CmdletBinding()]
param([string]$Destination = (Join-Path $PSScriptRoot 'bin/pinned'))
$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
$runtime = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'runtime.json') -Raw | ConvertFrom-Json
$directory = [IO.Path]::GetFullPath($Destination)
New-Item -ItemType Directory -Path $directory -Force | Out-Null
$target = Join-Path $directory $runtime.filename
. (Join-Path $PSScriptRoot '../Invoke-MilepostHttpsDownload.ps1')
if (Test-Path -LiteralPath $target) {
    if ((Get-FileHash -LiteralPath $target -Algorithm SHA256).Hash.ToLowerInvariant() -ne $runtime.sha256) { throw 'Existing Codex runtime has the wrong digest. Preserve it and review the build directory.' }
} else {
    $download = Join-Path $directory ('runtime-download-' + [Guid]::NewGuid().ToString('N') + '.tmp')
    try {
        $null = Invoke-MilepostHttpsDownload -Url $runtime.url -OutFile $download -MaximumBytes ([long]$runtime.size)
        if ((Get-Item -LiteralPath $download).Length -ne $runtime.size -or (Get-FileHash -LiteralPath $download -Algorithm SHA256).Hash.ToLowerInvariant() -ne $runtime.sha256) { throw 'Codex runtime download failed digest verification.' }
        if ((Get-AuthenticodeSignature -LiteralPath $download).Status -ne 'Valid') { throw 'Codex runtime signature verification failed.' }
        Move-Item -LiteralPath $download -Destination $target
    } finally { if (Test-Path -LiteralPath $download) { Remove-Item -LiteralPath $download } }
}
$null = & (Join-Path $PSScriptRoot 'Test-Runtime.ps1') -Path $target
foreach ($name in @('LICENSE', 'NOTICE')) { Copy-Item -LiteralPath (Join-Path $PSScriptRoot ('upstream/' + $name)) -Destination (Join-Path $directory $name) -Force }
Write-Output $target
