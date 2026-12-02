# Called only by the disposable Windows runner fixture.
function FileHash([string]$Path) { (Get-FileHash -Algorithm SHA256 -LiteralPath $Path).Hash.ToLowerInvariant() }

function New-TestSigner([string]$Label) {
    $certificate = New-SelfSignedCertificate -Type CodeSigningCert -Subject "CN=Milepost CI $Label" -HashAlgorithm SHA256 @signerParameters
    $public = Join-Path $root "$Label.cer"
    $null = Export-Certificate -Cert $certificate -FilePath $public
    $null = Import-Certificate -FilePath $public -CertStoreLocation Cert:\LocalMachine\Root
    return $certificate
}

function Sign-Fixture([string]$Path, $Certificate) {
    & $signTool sign /fd SHA256 /sha1 $Certificate.Thumbprint $Path
    if ($LASTEXITCODE) { throw "Signing $([IO.Path]::GetFileName($Path)) returned $LASTEXITCODE." }
    $signature = Get-AuthenticodeSignature -LiteralPath $Path
    if ($signature.Status -ne 'Valid' -or $signature.SignerCertificate.Thumbprint -cne $Certificate.Thumbprint) {
        throw "Signature status for $([IO.Path]::GetFileName($Path)) was $($signature.Status), expected Valid and the fixture signer."
    }
}

function Set-TestSeal([string]$Path, $Properties) {
    if ((Get-AuthenticodeSignature -LiteralPath $Path).SignerCertificate) { throw 'Seal must precede signing.' }
    $installer = New-Object -ComObject WindowsInstaller.Installer
    $db = $null
    try {
        $db = $installer.OpenDatabase($Path, 1)
        foreach ($entry in $Properties.GetEnumerator()) {
            $view = $db.OpenView('INSERT INTO `Property` (`Property`, `Value`) VALUES (?, ?)')
            $record = $installer.CreateRecord(2)
            try {
                $record.StringData(1) = $entry.Key
                $record.StringData(2) = $entry.Value
                $null = $view.Execute($record)
            } finally {
                $view.Close()
                [void][Runtime.InteropServices.Marshal]::FinalReleaseComObject($record)
                [void][Runtime.InteropServices.Marshal]::FinalReleaseComObject($view)
            }
        }
        $db.Commit()
    } finally {
        if ($db) { [void][Runtime.InteropServices.Marshal]::FinalReleaseComObject($db) }
        [void][Runtime.InteropServices.Marshal]::FinalReleaseComObject($installer)
    }
}

function Build-HistoricalAgent([string]$Revision, [string]$Label, [string]$Expected) {
    $archive = Join-Path $root "$Label.zip"
    $sourceDir = Join-Path $root "src-$Label"
    & git -C $repo archive --format=zip -o $archive $Revision
    if ($LASTEXITCODE) { throw "Cannot build $Expected. git archive $Revision returned $LASTEXITCODE." }
    [IO.Compression.ZipFile]::ExtractToDirectory($archive, $sourceDir)
    $bin = Join-Path $root $Label
    & dotnet build (Join-Path $sourceDir 'agent/EightWestAgent/EightWestAgent.csproj') -c Release -o $bin --nologo
    if ($LASTEXITCODE) { throw "Cannot build agent $Expected from $Revision. dotnet build returned $LASTEXITCODE. See compiler output above." }
    $actual = [Reflection.AssemblyName]::GetAssemblyName((Join-Path $bin 'EightWestAgent.exe')).Version.ToString(3)
    if ($actual -cne $Expected) { throw "Archive $Revision produced $actual, expected $Expected." }
}

function Build-MsiDependencies([string]$AgentDir, [string]$Label) {
    $execution = & (Join-Path $AgentDir 'EndpointRuntime/Fetch-Runtime.ps1') -Destination (Join-Path $root "runtime-$Label")
    $cua = & (Join-Path $AgentDir 'CuaRuntime/Fetch-Runtime.ps1') -Destination (Join-Path $root "cua-$Label")
    $westy = Join-Path $root "westy-$Label"
    & dotnet build (Join-Path $AgentDir 'WestyDesktop/WestyDesktop.csproj') -c Release -o $westy --nologo | Out-Host
    if ($LASTEXITCODE) { throw "Companion build for $Label returned $LASTEXITCODE." }
    $companion = Join-Path $westy 'WestyDesktop.exe'
    Sign-Fixture $companion $goodSigner | Out-Host
    return @{ Execution=$execution; Cua=$cua; Westy=$westy; Companion=$companion }
}

function Build-ParkMedia {
    Build-HistoricalAgent 'a357b0e9~1' 'Park' '1.24.0'
    $parkProduct = Join-Path $root 'src-Park/agent/installer/Product.wxs'
    & wix build -arch x64 $parkProduct -ext WixToolset.Util.wixext -b (Join-Path $root 'Park') -intermediateFolder (Join-Path $root 'wix-Park') -o (Join-Path $root 'Park.msi')
    $script:parkMsiBuilt = $LASTEXITCODE -eq 0
    if (!$parkMsiBuilt) { Write-Host "P8 archived 1.24.0 MSI build returned $LASTEXITCODE. Testing its compiled console executable." }
}

function Build-OldUpdaterMedia {
    Build-HistoricalAgent 'bc82f05d' 'N' '1.28.0'
    $nRoot = Join-Path $root 'src-N/agent'
    $n = Build-MsiDependencies $nRoot 'N'
    Sign-Fixture (Join-Path $root 'N/EightWestAgent.exe') $goodSigner
    & wix build -arch x64 (Join-Path $nRoot 'installer/Product.wxs') -ext WixToolset.Util.wixext -d 'AgentVersion=1.28.0.0' -d "RuntimeBin=$(Split-Path $n.Execution)" `
        -d "CuaBin=$(Split-Path $n.Cua)" -d "WestyBin=$($n.Westy)" -b (Join-Path $root 'N') -intermediateFolder (Join-Path $root 'wix-N') -o (Join-Path $root 'N.msi')
    if ($LASTEXITCODE) { throw "P0 1.28.0 MSI build from bc82f05d returned $LASTEXITCODE." }
    Sign-Fixture (Join-Path $root 'N.msi') $goodSigner
}

function Build-UpdaterMedia {
    if ($Group -eq 'park') {
        Build-ParkMedia
        [IO.File]::WriteAllText((Join-Path $root 'media.json'), '{}')
        return
    }
    if ($Group -eq 'chain') { Build-OldUpdaterMedia }
    $product = Join-Path $repo 'agent/installer/Product.wxs'
    $rollback = Join-Path $root 'Rollback.wxs'
    if ($Group -eq 'rollback') {
        & (Join-Path $PSScriptRoot 'New-ForcedRollbackProduct.ps1') -InputWxs $product -OutputWxs $rollback
    }
    $deps = Build-MsiDependencies (Join-Path $repo 'agent') 'S6'
    $execution = $deps.Execution; $cua = $deps.Cua; $westy = $deps.Westy; $companion = $deps.Companion
    $project = Join-Path $repo 'agent/EightWestAgent/EightWestAgent.csproj'
    foreach ($pair in @(@('B',$versionB), @('C',$versionC))) {
        $output = Join-Path $root $pair[0]
        dotnet build $project -c Release -o $output "-p:Version=$($pair[1])" --nologo
        if ($LASTEXITCODE) { throw "Agent $($pair[1]) build returned $LASTEXITCODE." }
        $exe = Join-Path $output 'EightWestAgent.exe'
        $actual = [Reflection.AssemblyName]::GetAssemblyName($exe).Version.ToString(3)
        if ($actual -cne $pair[1]) { throw "Built $actual, expected $($pair[1])." }
        Sign-Fixture $exe $goodSigner
    }

    $source = (git -C $repo rev-parse HEAD).Trim()
    if ($source -cnotmatch '^[0-9a-f]{40}$') { throw 'Missing source commit.' }
    $runtimeInfo = Get-Content -Raw (Join-Path $repo 'agent/EndpointRuntime/runtime.json') | ConvertFrom-Json
    $media = @{}
    $kinds = @('baseline')
    if ($Group -in 'chain','direct','refusals') { $kinds += 'good' }
    if ($Group -eq 'rollback') { $kinds += 'rollback' }
    foreach ($kind in $kinds) {
        $version = if ($kind -eq 'baseline') { $versionB } else { $versionC }
        $bin = Join-Path $root $(if ($kind -eq 'baseline') { 'B' } else { 'C' })
        $wxs = if ($kind -eq 'rollback') { $rollback } else { $product }
        $msi = Join-Path $root "$kind.msi"
        & wix build -arch x64 $wxs -ext WixToolset.Util.wixext -d "AgentVersion=$version.0" -d "RuntimeBin=$(Split-Path $execution)" `
            -d "CuaBin=$(Split-Path $cua)" -d "WestyBin=$westy" -b $bin -intermediateFolder (Join-Path $root "wix-$kind") -o $msi
        if ($LASTEXITCODE) { throw "WiX build for $kind returned $LASTEXITCODE." }
        & (Join-Path $repo 'agent/Test-MilepostMsi.ps1') -MsiPath $msi -ExpectedVersion "$version.0"
        $features = [ordered]@{ included=@('agent','westy','execution'); agent_exe_sha256=FileHash (Join-Path $bin 'EightWestAgent.exe')
            companion_exe_sha256=FileHash $companion; executor_sha256=FileHash $execution; source_inventory_sha256=FileHash $wxs }
        $versions = [ordered]@{ agent=$version; msi="$version.0"; companion=[Reflection.AssemblyName]::GetAssemblyName($companion).Version.ToString(3)
            executor=$runtimeInfo.release }
        Set-TestSeal $msi @{ MP_PACKAGE_SOURCE=$source; MP_PACKAGE_FEATURES=($features | ConvertTo-Json -Compress)
            MP_PACKAGE_VERSIONS=($versions | ConvertTo-Json -Compress); MP_PACKAGE_PAYLOADS='[]' }
        $signatureTrials = $kind -eq 'good' -and $Group -eq 'refusals'
        if ($signatureTrials) {
            foreach ($variant in 'unsigned','other') { Copy-Item -LiteralPath $msi -Destination (Join-Path $root "$variant.msi") }
            Sign-Fixture (Join-Path $root 'other.msi') $otherSigner
            if ((Get-AuthenticodeSignature -LiteralPath (Join-Path $root 'unsigned.msi')).Status -ne 'NotSigned') { throw 'Unsigned fixture has a signature.' }
        }
        Sign-Fixture $msi $goodSigner
        $variants = if ($signatureTrials) { 'good','unsigned','other' } else { $kind }
        foreach ($variant in $variants) {
            $file = Get-Item -LiteralPath (Join-Path $root "$variant.msi")
            $hash = FileHash $file.FullName
            $claimed = if ($variant -eq 'other') { $otherSigner } else { $goodSigner }
            $media[$variant] = @{ file=$file.Name; sha256=$hash; target=$version; legacy_target=$legacyVersion
                authenticode=@{ required=$true; expected_publisher=$claimed.Subject; allowed_thumbprints=@($claimed.Thumbprint) }
                package=@{ schema='milepost.windows-packages.v1'; layout='embedded'; variant='lite'; source_commit=$source
                    catalog_sha256=$hash; bytes=$file.Length; features=$features; versions=$versions; payloads=@() } }
        }
    }
    [IO.File]::WriteAllText((Join-Path $root 'media.json'), ($media | ConvertTo-Json -Depth 9 -Compress))
}
