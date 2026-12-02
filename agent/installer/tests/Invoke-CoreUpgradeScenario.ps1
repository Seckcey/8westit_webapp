# Used by the disposable-machine product fixture after its real TLS portal and firewall are ready.
function Read-FixtureIdentity {
    $saved = Get-Content -Raw -LiteralPath "$state/state.json" | ConvertFrom-Json
    $key = (Get-ItemProperty -LiteralPath 'HKLM:\SOFTWARE\8WestIT\Agent').EnrollKey
    if (!$saved.AgentUid -or !$saved.AuthToken -or $saved.TerminalAgentId -ne 73 -or $key -cne $fixtureEnrollment) {
        throw "$Scenario missing enrolled device identity, persisted token, or original enrollment key."
    }
    @($saved.AgentUid,$saved.AuthToken,$saved.TerminalAgentId,$key)
}
function Assert-FixtureIdentity([object[]]$Before) {
    $current = @(Read-FixtureIdentity)
    $fields = @('device UID','bearer token','terminal agent ID','registry enrollment key')
    for ($index = 0; $index -lt $fields.Count; $index++) {
        if ($current[$index] -cne $Before[$index]) { throw "$Scenario changed $($fields[$index])." }
    }
}
function Get-FixtureProductCode([string]$Path) {
    $installer = New-Object -ComObject WindowsInstaller.Installer
    $db = $installer.OpenDatabase((Resolve-Path $Path).Path,0)
    try { Get-MpMsiScalar $db "SELECT ``Value`` FROM ``Property`` WHERE ``Property``='ProductCode'" }
    finally { foreach ($o in $db,$installer) { [void][Runtime.InteropServices.Marshal]::FinalReleaseComObject($o) } }
}
function New-CoreTestDirective([string]$CatalogPath,[string]$Portal,[string]$Publisher,[string]$Thumbprint) {
    $c = Get-Content -Raw -LiteralPath $CatalogPath | ConvertFrom-Json
    $catalogHash = (Get-FileHash -LiteralPath $CatalogPath).Hash.ToLowerInvariant()
    $p = $c.packages.core
    $package = [ordered]@{ schema=$c.schema; layout='core'; variant='core'; catalog_sha256=$catalogHash
        source_commit=$c.source_commit; features=$c.features; versions=$c.versions; bytes=$p.bytes; modules=$c.modules; payloads=$p.payloads }
    $directive = [ordered]@{ variant='core'; target_version=$c.versions.agent; sha256=$p.sha256
        url="$Portal/api/agent_update.php?catalog=$catalogHash&layout=core&variant=core&module=core"
        authenticode=@{required=$true; expected_publisher=$Publisher; allowed_thumbprints=@($Thumbprint)}
        package=$package }
    $directive
}
function Invoke-CoreUpgradeScenario {
    . "$repo/agent/Test-MilepostMsi.ps1" -MsiPath $coreMsi
    $n = & "$PSScriptRoot/New-BundledPredecessor.ps1" -Directory "$root/N" -RustDesk "$repo/agent/installer/rustdesk-setup.exe" -ExecutionCache (Split-Path $executionSource) -CuaCache (Split-Path $cuaSource) -Lite:($Scenario -eq 'Lite')
    if ($Scenario -ceq 'Updater') {
        & "$PSScriptRoot/Compare-CoreMsi.ps1" -Predecessor $n -Core $coreMsi
        & powershell.exe -NoProfile -ExecutionPolicy Bypass -File "$PSScriptRoot/Test-PredecessorCoreDirective.ps1" -CatalogPath $catalogPath -MsiPath $coreMsi -PredecessorExe "$root/N/agent/EightWestAgent/bin/Release/net48/EightWestAgent.exe"
        if ($LASTEXITCODE) { throw 'A7: frozen N rejected the catalog or the sealed properties.' }
    }
    $script:cleanupPackages = @((Get-FixtureProductCode $n),(Get-FixtureProductCode $coreMsi))
    $msi = $n
    Set-Phase 'predecessor'
    Install-ProductFixture
    # Cleanup must use the registered code after an agent-owned or partially completed upgrade.
    $script:installed = $false
    Wait-Proof "$Scenario N adopted both modules" { (Ready predecessor) -and @(Events predecessor | Where-Object kind -eq terminal_poll).Count }
    Same-File $executionStore $executionBundle
    Same-File $cuaStore $cuaBundle
    $before = @(Read-FixtureIdentity)
    $ids = @((Get-ModuleFileIdentity $executionStore),(Get-ModuleFileIdentity $cuaStore))
    if (@(Events '' | Where-Object kind -eq module).Count) { throw "$Scenario N downloaded a bundled module." }
    if ($Scenario -ceq 'Lite' -and (Test-Path "$install/rustdesk-setup.exe")) { throw 'A10: Lite unexpectedly contains RustDesk setup.' }
    Set-Phase 'upgrade'
    if ($Scenario -in 'Updater','BadSeal') {
        $delivery = Join-Path $root 'update.msi'
        Copy-Item -LiteralPath $coreMsi -Destination $delivery
        if ($Scenario -ceq 'BadSeal') {
            # Start with the unsigned real core. Change one sealed pin, sign, and describe the new outer bytes truthfully.
            $installer = New-Object -ComObject WindowsInstaller.Installer
            $db = $installer.OpenDatabase($delivery,1)
            $pins = @(Get-MpCoreModules); $pins[0].bytes++
            $view = $db.OpenView('UPDATE `Property` SET `Value`=? WHERE `Property`=''MP_PACKAGE_MODULES''')
            $record = $installer.CreateRecord(1)
            try { $record.StringData(1) = ConvertTo-Json -InputObject $pins -Compress; $view.Execute($record); $db.Commit() }
            finally { $view.Close(); foreach ($o in $record,$view,$db,$installer) { [void][Runtime.InteropServices.Marshal]::FinalReleaseComObject($o) } }
            & "$repo/agent/signing/Invoke-MilepostAuthenticode.ps1" -Mode Test -CertificateThumbprint $signCert.Thumbprint -Artifact $delivery
            $c = Get-Content -Raw $catalogPath | ConvertFrom-Json
            $p = $c.packages.core
            $p.sha256 = (Get-FileHash $delivery).Hash.ToLowerInvariant(); $p.bytes = (Get-Item $delivery).Length
            $p.signature = @{status='Valid';signerSubject=$signCert.Subject;thumbprint=$signCert.Thumbprint;digestAlgorithm='SHA256';timestamp=$null}
            $catalogPath = Join-Path $root 'mismatch-catalog.json'
            [IO.File]::WriteAllText($catalogPath,($c | ConvertTo-Json -Depth 8),[Text.UTF8Encoding]::new($false))
        }
        if ((Get-AuthenticodeSignature $delivery).Status -ne 'Valid') { throw "$Scenario delivery did not verify with the test certificate." }
        $directive = New-CoreTestDirective $catalogPath "https://127.0.0.1:$port" $signCert.Subject $signCert.Thumbprint
        $staged = Join-Path $root 'directive.pending'
        [IO.File]::WriteAllText($staged,(ConvertTo-Json $directive -Depth 8),[Text.UTF8Encoding]::new($false))
        [IO.File]::Move($staged,(Join-Path $root 'directive.json'))
        Wait-Proof "$Scenario N authenticated and requested the real core" { @(Events upgrade | Where-Object kind -eq package).Count }
        if ($Scenario -ceq 'BadSeal') {
            Wait-Proof 'A8 N recorded the verification refusal' {
                (Get-Content -Raw "$state/state.json" | ConvertFrom-Json).LastVerifyFailVersion -ceq $coreVersion
            }
            $afterFailure = [DateTimeOffset]::UtcNow.ToUnixTimeMilliseconds()/1000
            Wait-Proof 'A8 two subsequent healthy N heartbeats' { @(Events upgrade | Where-Object { $_.kind -ceq 'heartbeat' -and $_.version -ceq '1.28.0' -and $_.at -gt $afterFailure }).Count -ge 2 }
            $saved = Get-Content -Raw "$state/state.json" | ConvertFrom-Json
            if ($saved.LastUpdateAttemptVersion -ceq $coreVersion -or (Get-Service EightWestAgent).Status -ne 'Running' -or
                ((Get-Item $agentExe).VersionInfo.ProductVersion -split '\+')[0] -cne '1.28.0') { throw 'A8: installer launched or N lost health after refusal.' }
            return
        }
    } elseif ($Scenario -ceq 'Rollback') {
        $wxs = Join-Path $root 'Rollback.wxs'; $rollback = Join-Path $root 'rollback.msi'
        & "$PSScriptRoot/New-ForcedRollbackProduct.ps1" -InputWxs "$repo/agent/installer/Product.wxs" -OutputWxs $wxs
        $bin = "$repo/agent/EightWestAgent/bin/Release/net48"; $westy = "$repo/agent/WestyDesktop/bin/Release/net48"
        wix build -arch x64 $wxs -ext WixToolset.Util.wixext -d "WestyBin=$westy" -b $bin -b "$repo/agent/installer" -o $rollback
        if ($LASTEXITCODE) { throw 'A11: forced rollback build failed.' }
        $null = Set-MpCoreSeal $rollback "$bin/EightWestAgent.exe" "$westy/WestyDesktop.exe"
        $log = Join-Path $root 'rollback.log'
        $failed = Start-Process msiexec.exe -ArgumentList @('/i',('"'+$rollback+'"'),'/qn','/norestart','/li',('"'+$log+'"')) -WindowStyle Hidden -Wait -PassThru
        if ($failed.ExitCode -ne 1603 -or !(Select-String $log -Pattern 'Action start .*ForceRollbackAfterRemove' -Quiet)) { throw "A11: expected post-removal failure 1603, observed $($failed.ExitCode)." }
        Wait-Proof 'A11 restored N is heartbeating with both modules ready' { Ready upgrade '1.28.0' }
        foreach ($pair in @(@($executionBundle,$executionPin),@($cuaBundle,$cuaPin))) {
            if ((Get-Item $pair[0]).Length -ne $pair[1].size -or (Get-FileHash $pair[0]).Hash -ine $pair[1].sha256) { throw 'A11: restored bundled image differs.' }
        }
        Assert-FixtureIdentity $before
        if ((Get-Service EightWestAgent).Status -ne 'Running') { throw 'A11: N lost identity or service.' }
        Test-InstalledRuntimes $executionStore $cuaStore
        return
    } else {
        $runtime = $companion = $null
        try {
            if ($Scenario -ceq 'Manual') {
                $companion = Start-Process "$install/Westy/WestyDesktop.exe" -ArgumentList '--background' -PassThru -WindowStyle Hidden
                $info = [Diagnostics.ProcessStartInfo]::new($executionStore,'app-server --listen stdio://')
                $info.UseShellExecute=$false; $info.CreateNoWindow=$true; $info.RedirectStandardInput=$true; $info.RedirectStandardOutput=$true
                $runtime = [Diagnostics.Process]::Start($info)
                $runtime.StandardInput.WriteLine('{"id":1,"method":"initialize","params":{"clientInfo":{"name":"fixture","version":"1.0"}}}')
                $runtime.StandardInput.Flush()
                $reply = $runtime.StandardOutput.ReadLineAsync()
                if (!$reply.Wait(20000) -or ($reply.Result | ConvertFrom-Json).id -ne 1 -or $runtime.HasExited -or $companion.HasExited) { throw 'A9: genuine terminal and Companion did not stay running.' }
            }
            Msi @('/i',('"'+$coreMsi+'"'),'/qn','/norestart')
        } finally {
            if ($runtime) { if (!$runtime.HasExited) { $runtime.StandardInput.Close(); if (!$runtime.WaitForExit(5000)) { $runtime.Kill() } }; $runtime.Dispose() }
            if ($companion) { if (!$companion.HasExited) { $companion.Kill(); $companion.WaitForExit() }; $companion.Dispose() }
        }
    }
    Wait-Proof "$Scenario installed core and sent a new-version heartbeat" {
        Ready upgrade $coreVersion
    }
    Assert-FixtureIdentity $before
    if (((Get-Item $agentExe).VersionInfo.ProductVersion -split '\+')[0] -cne $coreVersion -or
        (Get-Service EightWestAgent).Status -ne 'Running' -or
        @(Events '' | Where-Object kind -eq enroll).Count -ne 1 -or @(Events '' | Where-Object kind -eq module).Count) {
        throw "${Scenario}: core lost identity, enrolled twice, downloaded a module, or failed service validation."
    }
    if ((Test-Path $executionBundle) -or (Test-Path $cuaBundle)) { throw "$Scenario retained an old bundled executable." }
    foreach ($path in 'Runtime/LICENSE','Runtime/NOTICE','Cua/CUA-LICENSE.txt','Cua/CUA-NOTICE.txt','rustdesk-setup.exe') {
        if (!(Test-Path -LiteralPath "$install/$path" -PathType Leaf)) { throw "$Scenario missing $path." }
    }
    if ($Scenario -ceq 'Lite') {
        & "$build/bin/EightWestAgent.Tests/release/EightWestAgent.Tests.exe" --core-healthy-rustdesk
        if ($LASTEXITCODE) { throw 'A10: the new bundle did not preserve a healthy Lite-installed RustDesk.' }
    }
    $index=0
    foreach ($pair in @(@($executionStore,$executionPin),@($cuaStore,$cuaPin))) {
        $file,$pin=$pair
        if ((Get-ModuleFileIdentity $file) -ine $ids[$index] -or (Get-Item $file).Length -ne $pin.size -or (Get-FileHash $file).Hash -ine $pin.sha256) { throw "$Scenario $($pin.filename) identity, size or digest changed." }
        $acl=Get-Acl $file
        Write-Host "$Scenario $($pin.filename) owner=$($acl.Owner) SDDL=$($acl.Sddl) file-id=$($ids[$index])"
        $index++
    }
    Test-InstalledRuntimes $executionStore $cuaStore
    if ($Scenario -ceq 'Updater') {
        Wait-Proof 'A7 an unambiguous successful installer result with no reboot' {
            $receipts = @(Get-ChildItem "$state/UpdateResults/msi-$coreVersion-*.exit" -ErrorAction SilentlyContinue)
            $receipts.Count -eq 1 -and [IO.File]::ReadAllText($receipts[0].FullName).Trim() -ceq '0'
        }
    }
    Write-Host "$Scenario passed: core $coreVersion, one enrollment, same token and NTFS identities, both store runtimes verified."
}
