[CmdletBinding()]
param([string]$Destination = (Join-Path $PSScriptRoot 'bin/pinned'))
$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
$runtime = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'runtime.json') -Raw | ConvertFrom-Json
$directory = [IO.Path]::GetFullPath($Destination)
New-Item -ItemType Directory -Path $directory -Force | Out-Null
$target = Join-Path $directory $runtime.filename
. (Join-Path $PSScriptRoot '../Invoke-MilepostHttpsDownload.ps1')
if (!(Test-Path -LiteralPath $target)) {
    $download = Join-Path $directory ('cua-download-' + [Guid]::NewGuid().ToString('N') + '.zip')
    $candidate = Join-Path $directory ('cua-verified-' + [Guid]::NewGuid().ToString('N') + '.exe')
    try {
        $null = Invoke-MilepostHttpsDownload -Url $runtime.url -OutFile $download -MaximumBytes ([long]$runtime.archive_size)
        if ((Get-Item -LiteralPath $download).Length -ne $runtime.archive_size -or
            (Get-FileHash -LiteralPath $download -Algorithm SHA256).Hash.ToLowerInvariant() -cne $runtime.archive_sha256) { throw 'Cua archive failed verification.' }
        Add-Type -AssemblyName System.IO.Compression.FileSystem
        $archive = [IO.Compression.ZipFile]::OpenRead($download)
        try {
            $entries = @($archive.Entries | Where-Object { $_.FullName -ceq $runtime.filename })
            if ($entries.Count -ne 1 -or $entries[0].Length -ne $runtime.size) { throw 'Cua executable missing or duplicated in archive.' }
            [IO.Compression.ZipFileExtensions]::ExtractToFile($entries[0], $candidate, $false)
        } finally { $archive.Dispose() }
        $null = & (Join-Path $PSScriptRoot 'Test-Runtime.ps1') -Path $candidate
        Move-Item -LiteralPath $candidate -Destination $target
    } finally {
        foreach ($temporary in @($download,$candidate)) { if (Test-Path -LiteralPath $temporary) { Remove-Item -LiteralPath $temporary } }
    }
}
# A mismatched existing binary is preserved for investigation, never replaced.
$null = & (Join-Path $PSScriptRoot 'Test-Runtime.ps1') -Path $target
foreach ($name in @('CUA-LICENSE.txt','CUA-NOTICE.txt')) { Copy-Item -LiteralPath (Join-Path $PSScriptRoot ('upstream/' + $name)) -Destination (Join-Path $directory $name) -Force }
Write-Output $target
