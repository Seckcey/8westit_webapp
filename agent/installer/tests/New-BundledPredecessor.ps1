# Rebuild the actual predecessor from its immutable source and run its own runtime validators.
[CmdletBinding()]
param([Parameter(Mandatory)][string]$Directory, [Parameter(Mandatory)][string]$RustDesk,
      [switch]$Lite, [string]$ExecutionCache, [string]$CuaCache)
$ErrorActionPreference = 'Stop'
$repo = (Resolve-Path "$PSScriptRoot/../../..").Path
$commit = 'bc82f05dd94d3f5aa2814bf70a55d3de09a538a1'
$Directory = [IO.Path]::GetFullPath($Directory)
if (Test-Path $Directory) { throw "Predecessor build directory already exists: $Directory" }
$null = New-Item -ItemType Directory $Directory
$zip = Join-Path $Directory 'source.zip'
git -C $repo archive --format=zip "--output=$zip" $commit -- agent portal/resources/endpoint-shell-policy.json
if ($LASTEXITCODE) { throw "A2: cannot archive N at $commit." }
Expand-Archive -LiteralPath $zip -DestinationPath $Directory
$agent = Join-Path $Directory 'agent'
foreach ($project in 'EightWestAgent','WestyDesktop') {
    dotnet build "$agent/$project/$project.csproj" -c Release --nologo | Out-Host
    if ($LASTEXITCODE) { throw "A2: predecessor $project build failed." }
}
$bind = Join-Path $agent 'EightWestAgent/bin/Release/net48'
$westy = Join-Path $agent 'WestyDesktop/bin/Release/net48'
if (((Get-Item "$bind/EightWestAgent.exe").VersionInfo.ProductVersion -split '\+')[0] -cne '1.28.0') { throw 'A2: wrong predecessor version.' }
$execution = if ($ExecutionCache) { & "$agent/EndpointRuntime/Fetch-Runtime.ps1" -Destination $ExecutionCache } else { & "$agent/EndpointRuntime/Fetch-Runtime.ps1" }
$cua = if ($CuaCache) { & "$agent/CuaRuntime/Fetch-Runtime.ps1" -Destination $CuaCache } else { & "$agent/CuaRuntime/Fetch-Runtime.ps1" }
$flags = @()
if (!$Lite) { Copy-Item -LiteralPath $RustDesk -Destination "$bind/rustdesk-setup.exe"; $flags = @('-d','BundleRustDesk=1') }
$msi = Join-Path $Directory 'predecessor.msi'
wix build -arch x64 "$agent/installer/Product.wxs" -ext WixToolset.Util.wixext -defaultcompressionlevel low @flags -d "WestyBin=$westy" -d "RuntimeBin=$(Split-Path $execution)" -d "CuaBin=$(Split-Path $cua)" -b $bind -o $msi | Out-Host
if ($LASTEXITCODE) { throw 'A2: predecessor WiX build failed.' }
& "$agent/Test-MilepostMsi.ps1" -MsiPath $msi -ExpectedVersion '1.28.0.0'
$msi
