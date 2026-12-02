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
    if ($LASTEXITCODE) { throw "Signing failed for $([IO.Path]::GetFileName($Path))." }
    $signature = Get-AuthenticodeSignature -LiteralPath $Path
    if ($signature.Status -ne 'Valid' -or $signature.SignerCertificate.Thumbprint -cne $Certificate.Thumbprint) {
        throw 'The test signature must be trusted on the runner.'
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

function Build-UpdaterMedia {
    $product = Join-Path $repo 'agent/installer/Product.wxs'
    $rollback = Join-Path $root 'Rollback.wxs'
    & (Join-Path $PSScriptRoot 'New-ForcedRollbackProduct.ps1') -InputWxs $product -OutputWxs $rollback
    $execution = & (Join-Path $repo 'agent/EndpointRuntime/Fetch-Runtime.ps1') -Destination (Join-Path $root 'runtime')
    $cua = & (Join-Path $repo 'agent/CuaRuntime/Fetch-Runtime.ps1') -Destination (Join-Path $root 'cua')
    $westy = Join-Path $root 'westy'
    dotnet build (Join-Path $repo 'agent/WestyDesktop/WestyDesktop.csproj') -c Release -o $westy --nologo
    if ($LASTEXITCODE) { throw 'Companion build failed.' }
    $companion = Join-Path $westy 'WestyDesktop.exe'
    Sign-Fixture $companion $goodSigner
    $project = Join-Path $repo 'agent/EightWestAgent/EightWestAgent.csproj'
    foreach ($pair in @(@('A',$versionA), @('B',$versionB))) {
        $output = Join-Path $root $pair[0]
        dotnet build $project -c Release -o $output "-p:Version=$($pair[1])" --nologo
        if ($LASTEXITCODE) { throw 'Agent build failed.' }
        $exe = Join-Path $output 'EightWestAgent.exe'
        if ([Reflection.AssemblyName]::GetAssemblyName($exe).Version.ToString(3) -cne $pair[1]) { throw 'Build version mismatch.' }
        Sign-Fixture $exe $goodSigner
    }

    $source = (git -C $repo rev-parse HEAD).Trim()
    if ($source -cnotmatch '^[0-9a-f]{40}$') { throw 'Missing source commit.' }
    $runtimeInfo = Get-Content -Raw (Join-Path $repo 'agent/EndpointRuntime/runtime.json') | ConvertFrom-Json
    $media = @{}
    foreach ($kind in 'baseline','good','rollback') {
        $version = if ($kind -eq 'baseline') { $versionA } else { $versionB }
        $bin = Join-Path $root $(if ($kind -eq 'baseline') { 'A' } else { 'B' })
        $wxs = if ($kind -eq 'rollback') { $rollback } else { $product }
        $msi = Join-Path $root "$kind.msi"
        & wix build -arch x64 $wxs -ext WixToolset.Util.wixext -d "AgentVersion=$version.0" -d "RuntimeBin=$(Split-Path $execution)" `
            -d "CuaBin=$(Split-Path $cua)" -d "WestyBin=$westy" -b $bin -intermediateFolder (Join-Path $root "wix-$kind") -o $msi
        if ($LASTEXITCODE) { throw "WiX build failed for $kind." }
        & (Join-Path $repo 'agent/Test-MilepostMsi.ps1') -MsiPath $msi -ExpectedVersion "$version.0"
        $features = [ordered]@{ included=@('agent','westy','execution'); agent_exe_sha256=FileHash (Join-Path $bin 'EightWestAgent.exe')
            companion_exe_sha256=FileHash $companion; executor_sha256=FileHash $execution; source_inventory_sha256=FileHash $wxs }
        $versions = [ordered]@{ agent=$version; msi="$version.0"; companion=[Reflection.AssemblyName]::GetAssemblyName($companion).Version.ToString(3)
            executor=$runtimeInfo.release }
        Set-TestSeal $msi @{ MP_PACKAGE_SOURCE=$source; MP_PACKAGE_FEATURES=($features | ConvertTo-Json -Compress)
            MP_PACKAGE_VERSIONS=($versions | ConvertTo-Json -Compress); MP_PACKAGE_PAYLOADS='[]' }
        if ($kind -eq 'good') {
            foreach ($variant in 'unsigned','other') { Copy-Item -LiteralPath $msi -Destination (Join-Path $root "$variant.msi") }
            Sign-Fixture (Join-Path $root 'other.msi') $otherSigner
            if ((Get-AuthenticodeSignature -LiteralPath (Join-Path $root 'unsigned.msi')).Status -ne 'NotSigned') { throw 'Unsigned fixture has a signature.' }
        }
        Sign-Fixture $msi $goodSigner
        $variants = if ($kind -eq 'good') { 'good','unsigned','other' } else { $kind }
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
