# Used by the disposable-machine product fixture after its real TLS portal and firewall are ready.
function Read-FixtureIdentity {
    $saved = Get-Content -Raw -LiteralPath "$state/state.json" | ConvertFrom-Json
    $key = (Get-ItemProperty -LiteralPath 'HKLM:\SOFTWARE\8WestIT\Agent').EnrollKey
    if (!$saved.AgentUid) { throw "${Scenario}: persisted device UID present=False." }
    if (!$saved.AuthToken) { throw "${Scenario}: persisted token present=False." }
    if ($saved.TerminalAgentId -ne 73) { throw "${Scenario}: terminal ID=$($saved.TerminalAgentId), expected 73." }
    if ($key -cne $fixtureEnrollment) { throw "${Scenario}: registry enrollment key matches fixture=False." }
    @($saved.AgentUid,$saved.AuthToken,$saved.TerminalAgentId,$key)
}
function Assert-FixtureIdentity([object[]]$Before) {
    $current = @(Read-FixtureIdentity)
    $fields = @('device UID','bearer token','terminal agent ID','registry enrollment key')
    for ($index = 0; $index -lt $fields.Count; $index++) {
        if ($current[$index] -cne $Before[$index]) { throw "$Scenario changed $($fields[$index])." }
    }
}
function Get-VerifiedPredecessor([string]$Path,[string]$ExpectedSha256) {
    $Path = Resolve-FixtureFile $Path "$Scenario signed predecessor"
    $digest = (Get-FileHash -LiteralPath $Path -Algorithm SHA256).Hash
    if ($digest -ine $ExpectedSha256) { throw "${Scenario}: predecessor [$Path] SHA-256 [$digest], expected [$ExpectedSha256]." }
    $sig = Get-AuthenticodeSignature -LiteralPath $Path
    if ($sig.Status -ne 'Valid') { throw "${Scenario}: predecessor [$Path] signature status [$($sig.Status)]: $($sig.StatusMessage)." }
    if (!$sig.SignerCertificate) { throw "${Scenario}: predecessor [$Path] signer certificate present=False." }
    $manifest = Get-Content -Raw -LiteralPath (Join-Path $repo 'agent/signing/signing-manifest.json') | ConvertFrom-Json
    $publisher = $manifest.signingPolicy.firstPartyPublisherSubjectContains
    $subject = $sig.SignerCertificate.Subject
    if (!$publisher) { throw "${Scenario}: predecessor publisher pin is empty in the signing manifest." }
    if ($subject.IndexOf($publisher,[StringComparison]::OrdinalIgnoreCase) -lt 0) {
        throw "${Scenario}: predecessor [$Path] signer [$subject], expected publisher [$publisher]."
    }
    $version = Get-FixtureMsiProperty $Path ProductVersion
    if ($version -cne '1.28.0.0') { throw "${Scenario}: predecessor [$Path] ProductVersion [$version], expected [1.28.0.0]." }
    # Modular N installs from adjacent cabinets. Their hashes and lengths are sealed inside this signed MSI.
    $payloads = Get-FixtureMsiProperty $Path MP_PACKAGE_PAYLOADS | ConvertFrom-Json
    foreach ($cab in $payloads) {
        if ($cab.filename -cnotin 'milepost-execution.cab','milepost-remote.cab') { throw "${Scenario}: unexpected predecessor cabinet name [$($cab.filename)]." }
        $cabPath = Resolve-FixtureFile (Join-Path (Split-Path $Path) $cab.filename) "$Scenario predecessor cabinet"
        $cabHash = (Get-FileHash -LiteralPath $cabPath -Algorithm SHA256).Hash
        $cabBytes = (Get-Item -LiteralPath $cabPath).Length
        if ($cabHash -ine $cab.sha256) { throw "${Scenario}: cabinet [$cabPath] SHA-256 [$cabHash], expected [$($cab.sha256)]." }
        if ($cabBytes -ne $cab.bytes) { throw "${Scenario}: cabinet [$cabPath] bytes=$cabBytes, expected $($cab.bytes)." }
    }
    Write-Host "${Scenario}: verified predecessor [$Path], version $version, signer [$subject], SHA-256 $digest."
    $Path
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
function Get-ManualProcessStatus($Process) {
    if (!$Process) { return 'not started' }
    if ($Process.HasExited) { return "PID $($Process.Id) exit=$($Process.ExitCode)" }
    "PID $($Process.Id) running"
}
function Get-PredecessorReceiptListing {
    $directory = Join-Path $state 'UpdateResults'
    if (!(Test-Path -LiteralPath $directory -PathType Container)) { return "[$directory] missing" }
    $entries = @(foreach ($file in Get-ChildItem -LiteralPath $directory -File -Force) {
        try {
            $raw = [IO.File]::ReadAllText($file.FullName)
            "$($file.Name) ($($file.Length) bytes) text=[$raw]"
        } catch { "$($file.Name) unreadable: $($_.Exception.Message)" }
    })
    if (!$entries.Count) { return "[$directory] empty" }
    $entries -join ', '
}
function Get-PredecessorInstallerExit([string]$CatalogHash) {
    Set-FixtureStep "observe N launch msiexec for catalog $CatalogHash"
    # Observe N's own msiexec client. The Windows Installer service and other installers use different arguments.
    $prefix = Join-Path $cache ("milepost-package-$CatalogHash-")
    $command = '\s/i\s+"' + [regex]::Escape($prefix) + '[0-9a-f]{32}\\download\.msi"\s+/qn\s+/norestart(?:\s|$)'
    $exe = Join-Path $env:SystemRoot 'System32\msiexec.exe'
    $timer = [Diagnostics.Stopwatch]::StartNew()
    do {
        foreach ($candidate in Get-CimInstance Win32_Process -Filter "Name='msiexec.exe'" -Property ProcessId,ExecutablePath,CommandLine) {
            if ($candidate.ExecutablePath -ine $exe -or $candidate.CommandLine -notmatch $command) { continue }
            $client = [Diagnostics.Process]::GetProcessById($candidate.ProcessId)
            try {
                $null = $client.Handle
                Set-FixtureStep "wait for N msiexec PID $($client.Id) to exit"
                if (!$client.WaitForExit(720000)) { throw "A7: N's msiexec PID $($client.Id) for catalog [$CatalogHash] still ran after 720 seconds." }
                $exitCode = $client.get_ExitCode()
                Write-Host "A7: N's msiexec PID $($client.Id) for catalog [$CatalogHash] exited $exitCode."
                return $exitCode
            } finally { $client.Dispose() }
        }
        Start-Sleep -Milliseconds 250
    } while ($timer.Elapsed.TotalSeconds -lt 720)
    throw "A7: no msiexec /i client observed for [$prefix<guid>\download.msi] in 720 seconds."
}
function Assert-PredecessorInstallerResult($ClientExit) {
    if ($ClientExit -isnot [int]) { throw 'A7: Windows returned no integer exit code for the matched msiexec client.' }
    $attempt = Get-Content -Raw -LiteralPath (Join-Path $state 'state.json') | ConvertFrom-Json
    $target = $attempt.LastUpdateAttemptVersion
    if ($target -cne $coreVersion) { throw "A7: N recorded target [$target], expected [$coreVersion]." }
    $at = $attempt.LastUpdateAttemptAtUtc
    # PowerShell 7 can already have converted the round-trip JSON string to DateTime.
    if ($at -isnot [datetime]) { $at = [datetime]::ParseExact($at,'o',[Globalization.CultureInfo]::InvariantCulture,[Globalization.DateTimeStyles]::RoundtripKind) }
    if ($at.Kind -ne 'Utc') { throw "A7: N's attempt timestamp [$at] has kind [$($at.Kind)], expected UTC." }
    $directory = Join-Path $state 'UpdateResults'
    $name = "msi-$target-$($at.Ticks).exit"
    $receipt = Join-Path $directory $name
    $unavailable = Select-String -LiteralPath (Join-Path $state 'agent.log') -SimpleMatch 'Updater: installer result storage unavailable; completion will remain unknown.' -Quiet
    if ($ClientExit -ne 0) { throw "A7: N's msiexec client exited $ClientExit, expected 0 (3010 requests a restart)." }
    Wait-Proof "A7 N to finalize [$receipt] or explicitly decline receipt storage" { [IO.File]::Exists($receipt) -or $unavailable } 30
    $files = @(Get-ChildItem -LiteralPath $directory -Filter "msi-$target-*.exit" -File -ErrorAction SilentlyContinue)
    if ($unavailable -and !$files.Count -and ![IO.File]::Exists("$receipt.pending")) {
        Write-Host "A7: N logged unavailable receipt storage; its exact msiexec client exited $ClientExit."
        return
    }
    if ($files.Count -ne 1) { throw "A7: finalized receipt count=$($files.Count), expected one [$name]; found [$(@($files | ForEach-Object Name) -join ', ')]." }
    if ($files[0].Name -cne $name) { throw "A7: finalized receipt [$($files[0].Name)], expected [$name]." }
    if ($files[0].Length -gt 32) { throw "A7: [$name] is $($files[0].Length) bytes, above N's 32-byte receipt limit." }
    $raw = [IO.File]::ReadAllText($receipt)
    if ($raw.Length -eq 0) {
        # Frozen N writes 'echo %MP_INSTALL_EXIT%> "..."'. cmd parses '0>' as stdin redirection.
        # Its empty file alone proves nothing. The exact client's independent exit above must be zero.
        Write-Host "A7: [$name] is empty as written by 1.28.0 for exit 0; Windows reported client exit $ClientExit."
    } else {
        $value = $raw.Trim()
        $code = 0
        if ($value.Length -gt 12 -or $value -cnotmatch '\A-?[0-9]+\z' -or ![int]::TryParse($value,[ref]$code)) { throw "A7: [$name] has invalid decimal exit text [$raw]." }
        if ($code -ne $ClientExit) { throw "A7: [$name] records [$raw], observed client exit $ClientExit." }
        Write-Host "A7: [$name] records exit $code and matches the installer process."
    }
}
function Start-ManualTerminal([string]$Image,[string]$TerminalHome) {
    $start = [Diagnostics.ProcessStartInfo]::new($image,'exec-server --listen stdio -c analytics.enabled=false -c otel.exporter="none" -c otel.trace_exporter="none" -c cli_auth_credentials_store="file"')
    $start.WorkingDirectory = $terminalHome
    $start.UseShellExecute = $false
    $start.CreateNoWindow = $true
    $start.RedirectStandardInput = $start.RedirectStandardOutput = $start.RedirectStandardError = $true
    $start.EnvironmentVariables.Clear()
    foreach ($name in 'SystemRoot','WINDIR','ComSpec','PATH','PATHEXT','TEMP','TMP','USERPROFILE','APPDATA','LOCALAPPDATA','ProgramFiles','ProgramData','ALLUSERSPROFILE','SystemDrive','NUMBER_OF_PROCESSORS','PROCESSOR_ARCHITECTURE') {
        $value = [Environment]::GetEnvironmentVariable($name)
        if ($value) { $start.EnvironmentVariables[$name] = $value }
    }
    $start.EnvironmentVariables['CODEX_HOME'] = $terminalHome
    [Diagnostics.Process]::Start($start)
}
function Initialize-ManualTerminal([Diagnostics.Process]$Runtime,[string]$ExpectedProvider) {
    $replyText = '<no reply>'
    $runtime.StandardInput.WriteLine('{"id":"1","method":"initialize","params":{"clientName":"8West-Westy-v2"}}')
    $runtime.StandardInput.Flush()
    $timer = [Diagnostics.Stopwatch]::StartNew()
    do {
        $remaining = 20000 - $timer.ElapsedMilliseconds
        if ($remaining -le 0) { throw "initialize timed out after 20 seconds; last reply=[$replyText]" }
        $line = $runtime.StandardOutput.ReadLineAsync()
        if (!$line.Wait([int]$remaining)) { throw "initialize timed out after 20 seconds; last reply=[$replyText]" }
        $replyText = $line.GetAwaiter().GetResult()
        if ($null -eq $replyText) { throw 'terminal closed stdout before replying to initialize' }
        try { $reply = $replyText | ConvertFrom-Json -ErrorAction Stop }
        catch { throw "invalid initialize JSON [$replyText]: $($_.Exception.Message)" }
    } until ($reply.PSObject.Properties['id'])
    if ([string]$reply.id -cne '1') { throw "initialize reply id [$($reply.id)], expected [1]; reply=[$replyText]" }
    $session = [guid]::Empty
    if (!$reply.PSObject.Properties['result']) { throw "initialize reply has no result: [$replyText]" }
    if ($reply.result.environmentInfo.providerId -cne $ExpectedProvider) { throw "initialize provider [$($reply.result.environmentInfo.providerId)], expected [$ExpectedProvider]" }
    if ($reply.result.environmentInfo.platformOs -cne 'windows') { throw "initialize platform [$($reply.result.environmentInfo.platformOs)], expected [windows]" }
    if (!([guid]::TryParse($reply.result.sessionId,[ref]$session))) { throw "initialize session [$($reply.result.sessionId)] is not a GUID" }
    $runtime.StandardInput.WriteLine('{"method":"initialized","params":{}}')
    $runtime.StandardInput.Flush()
    $replyText
}
function Start-InstalledTestCompanion([string]$ExpectedPath) {
    $buildDir = Join-Path $root 'companion-launcher'
    & "$PSScriptRoot/Invoke-CompanionUpdateCloseTest.ps1" -AgentExe $agentExe -OutputDirectory $buildDir -BuildLauncherOnly | Out-Host
    # Run the close test's fixed launcher in its normal SYSTEM context. Stage only the
    # compiled helper under Program Files; the runner's writable build directory is never executed by the task.
    $taskName = 'Milepost-A9-' + $ScenarioRun.ToString('N')
    $stage = (New-Item -ItemType Directory -Path (Join-Path $env:ProgramFiles $taskName)).FullName
    $registered = $false
    try {
        $helper = Join-Path $stage 'MaintenanceFixture.exe'
        Copy-Item -LiteralPath "$buildDir/bin/Release/net48/MaintenanceFixture.exe" -Destination $helper
        $action = New-ScheduledTaskAction -Execute $helper -Argument '--launch-installed'
        Register-ScheduledTask -TaskName $taskName -Action $action -User SYSTEM -RunLevel Highest -ErrorAction Stop | Out-Null
        $registered = $true
        Start-ScheduledTask -TaskName $taskName
        $receipt = Join-Path $stage 'installed.txt'
        $errorPath = Join-Path $stage 'launch-error.txt'
        $timer = [Diagnostics.Stopwatch]::StartNew()
        while (![IO.File]::Exists($receipt)) {
            if ([IO.File]::Exists($errorPath)) { throw "A9 Manual: Explorer launcher failed: $([IO.File]::ReadAllText($errorPath))" }
            if ($timer.Elapsed.TotalSeconds -gt 30) {
                throw "A9 Manual: no Companion launch receipt after 30s; task state=$((Get-ScheduledTask -TaskName $taskName).State), result=$((Get-ScheduledTaskInfo -TaskName $taskName).LastTaskResult)."
            }
            Start-Sleep -Milliseconds 100
        }
        $childId,$creation,$session = [IO.File]::ReadAllLines($receipt)
        $child = [Diagnostics.Process]::GetProcessById([int]$childId)
        $null = $child.Handle
        if ($child.StartTime.ToUniversalTime().ToFileTimeUtc() -ne [long]$creation -or $child.Path -ine $ExpectedPath -or $child.SessionId -ne [int]$session) {
            try { throw "A9 Manual: launcher reported PID $childId creation $creation session $session [$ExpectedPath]; observed creation $($child.StartTime.ToUniversalTime().ToFileTimeUtc()) session $($child.SessionId) [$($child.Path)]." }
            finally { $child.Dispose() }
        }
        $child
    } finally {
        if ($registered) {
            # The receipt is written just before process exit. Wait for the executable to be released.
            $finish = [Diagnostics.Stopwatch]::StartNew()
            while ((Get-ScheduledTask -TaskName $taskName).State -eq 'Running' -and $finish.Elapsed.TotalSeconds -lt 10) { Start-Sleep -Milliseconds 100 }
            Unregister-ScheduledTask -TaskName $taskName -Confirm:$false
        }
        foreach ($name in 'installed.txt','installed.pending','launch-error.txt','MaintenanceFixture.exe') { [IO.File]::Delete((Join-Path $stage $name)) }
        [IO.Directory]::Delete($stage)
    }
}
function Invoke-LiveManualUpgrade {
    Set-FixtureStep 'start and initialize the live Companion and store runtime'
    $runtime = $companion = $stderrRead = $failure = $null
    $replyText = '<no reply>'
    try {
        $companionPath = Resolve-FixtureFile (Join-Path $install 'Westy/WestyDesktop.exe') 'A9 installed Companion'
        $companion = Start-InstalledTestCompanion $companionPath

        # Match the terminal's exec-server transport and handshake (CodexExecutionRuntime.Start).
        $image = Resolve-FixtureFile $executionStore 'A9 execution store image'
        $terminalHome = [IO.Directory]::CreateDirectory((Join-Path $root 'terminal-home')).FullName
        $runtime = Start-ManualTerminal $image $terminalHome
        $stderrRead = $runtime.StandardError.ReadToEndAsync()
        $replyText = Initialize-ManualTerminal $runtime $executionPin.provider_id
        if ($companion.HasExited) { throw 'installed Companion exited before the upgrade' }
        if (!$companion.WaitForInputIdle(10000)) { throw 'installed Companion did not enter its message loop within 10 seconds' }
        if ($runtime.HasExited) { throw 'store runtime exited before the upgrade' }
        if ($companion.HasExited) { throw 'installed Companion exited before msiexec started' }
        if ($runtime.Path -ine $image) { throw "terminal PID $($runtime.Id) image [$($runtime.Path)], expected store path [$image]" }
        Write-Host "A9: initialized [$image] PID $($runtime.Id); installed Companion [$companionPath] PID $($companion.Id) running in Explorer session $($companion.SessionId)."
        $manualLog = Join-Path $root 'manual-upgrade.log'
        $started = [datetime]::UtcNow
        Msi /i $coreMsi -LogPath $manualLog
        if (!$companion.HasExited) { throw "installer returned 0 with Companion PID $($companion.Id) still running" }
        $closed = $companion.ExitTime.ToUniversalTime()
        if ($closed -lt $started) { throw "Companion PID $($companion.Id) exited at $($closed.ToString('o')), before upgrade at $($started.ToString('o'))" }
        $closeAction = Select-String -LiteralPath $manualLog -Pattern '^Action ended .*: CloseCompanionBefore(?:Cost|Maintenance)\. Return value 1\.\s*$' | Select-Object -First 1
        if (!$closeAction) { throw "Companion PID $($companion.Id) exited but successful installer close-action records=0" }
        Write-Host "A9: installer returned 0; Companion PID $($companion.Id) exited at $($closed.ToString('o')), exit=$($companion.ExitCode); $($closeAction.Line)"
    } catch {
        $failure = "$($_.Exception.Message); runtime=$(Get-ManualProcessStatus $runtime); Companion=$(Get-ManualProcessStatus $companion); reply=[$replyText]"
        if ($runtime -and !$runtime.HasExited) {
            Write-ModuleFileUsers $executionStore
            Write-ModuleFileUsers $executionBundle
        }
    } finally {
        try {
            if ($runtime) {
                if (!$runtime.HasExited) {
                    $runtime.StandardInput.Close()
                    if (!$runtime.WaitForExit(5000)) { $runtime.Kill(); $runtime.WaitForExit() }
                }
                $runtime.Dispose()
            }
        } finally {
            if ($companion) {
                if (!$companion.HasExited) { $companion.Kill(); $companion.WaitForExit() }
                $companion.Dispose()
            }
        }
    }
    if ($failure) {
        $tail = if ($stderrRead -and $stderrRead.Wait(2000)) { ($stderrRead.Result -split '\r?\n' | Select-Object -Last 12) -join ' ' } else { '<unavailable>' }
        throw "A9 Manual: $failure; runtime stderr tail=[$tail]"
    }
}
function Assert-UpgradeImageBytes([string]$File,$Pin) {
    $file = Resolve-FixtureFile $File "$Scenario pinned image"
    $bytes = (Get-Item -LiteralPath $file).Length
    if ($bytes -ne $Pin.size) { throw "$Scenario [$file] bytes=$bytes, expected $($Pin.size)." }
    $digest = (Get-FileHash -LiteralPath $file).Hash
    if ($digest -ine $Pin.sha256) { throw "$Scenario [$file] SHA-256 [$digest], expected [$($Pin.sha256)]." }
}
function Invoke-CoreUpgradeScenario {
    param([string]$PredecessorMsi,[string]$PredecessorSha256)
    Set-FixtureStep 'prepare the 1.28.0 predecessor'
    . "$repo/agent/Test-MilepostMsi.ps1" -MsiPath $coreMsi
    if ($PredecessorMsi) {
        $n = Get-VerifiedPredecessor $PredecessorMsi $PredecessorSha256
        if ($Scenario -eq 'Updater') {
            $media = @(Get-FixtureMsiProperty $n MP_PACKAGE_PAYLOADS | ConvertFrom-Json)
            $cabs = @($media | ForEach-Object { $_.filename })
            if ($cabs.Count -eq 1 -and $cabs[0] -ceq 'milepost-execution.cab') {
                Set-FixtureStep 'prepare existing RustDesk on the signed modular Lite computer'
                $manifest = Get-Content -Raw "$repo/agent/signing/signing-manifest.json" | ConvertFrom-Json
                $pin = $manifest.artifacts | Where-Object logicalName -eq 'rustdesk-bundled-installer'
                $setup = & "$repo/agent/Test-RustDeskInstaller.ps1" -Path "$repo/agent/installer/rustdesk-setup.exe" -ExpectedSha256 $pin.pinnedSha256
                $start = [Diagnostics.ProcessStartInfo]::new($setup.Path, '--silent-install')
                $start.UseShellExecute = $false
                $start.CreateNoWindow = $true
                $process = [Diagnostics.Process]::Start($start)
                try {
                    if (!$process.WaitForExit(180000)) { throw 'A7 signed Lite: RustDesk pre-install was still running after 180s.' }
                    if ($process.ExitCode) { throw "A7 signed Lite: RustDesk pre-install returned $($process.ExitCode), expected 0." }
                } finally { $process.Dispose() }
                Wait-Proof 'signed Lite baseline has the real RustDesk executable and running service' {
                    [IO.File]::Exists($rdInstalled) -and (Get-Service RustDesk -ErrorAction SilentlyContinue | Where-Object Status -eq Running)
                } 60 -Observation { "exe exists=$([IO.File]::Exists($rdInstalled)), service=[$(Get-Service RustDesk -ErrorAction SilentlyContinue | Select-Object -ExpandProperty Status)]." }
            }
        }
    } else {
        $rebuilt = & "$PSScriptRoot/New-BundledPredecessor.ps1" -Directory "$root/N" -RustDesk "$repo/agent/installer/rustdesk-setup.exe" -ExecutionCache (Split-Path $executionSource) -CuaCache (Split-Path $cuaSource) -Lite:($Scenario -eq 'Lite')
        $n = Resolve-FixtureFile $rebuilt "$Scenario rebuilt predecessor"
        if ($Scenario -ceq 'Updater') {
            & "$PSScriptRoot/Compare-CoreMsi.ps1" -Predecessor $n -Core $coreMsi
            & powershell.exe -NoProfile -ExecutionPolicy Bypass -File "$PSScriptRoot/Test-PredecessorCoreDirective.ps1" -CatalogPath $catalogPath -MsiPath $coreMsi -PredecessorExe "$root/N/agent/EightWestAgent/bin/Release/net48/EightWestAgent.exe"
            if ($LASTEXITCODE) { throw "A7: frozen N validator exited $LASTEXITCODE for core [$coreMsi], catalog [$catalogPath]." }
        }
    }
    $script:cleanupPackages = @((Get-FixtureMsiProperty $n ProductCode),(Get-FixtureMsiProperty $coreMsi ProductCode))
    [IO.File]::WriteAllLines((Join-Path $root 'products.txt'), [string[]]$cleanupPackages)
    $msi = $n
    Set-Phase 'predecessor'
    Install-ProductFixture
    # Cleanup must use the registered code after an agent-owned or partially completed upgrade.
    $script:installed = $false
    Wait-Proof "$Scenario N adopted both modules and polled the terminal" { (Ready predecessor) -and @(Events predecessor | Where-Object kind -eq terminal_poll).Count } -Observation {
        "modules ready=$(Ready predecessor), terminal polls=$(@(Events predecessor | Where-Object kind -eq terminal_poll).Count)."
    }
    Same-File $executionStore $executionBundle
    Same-File $cuaStore $cuaBundle
    $before = @(Read-FixtureIdentity)
    $ids = @((Get-ModuleFileIdentity $executionStore),(Get-ModuleFileIdentity $cuaStore))
    if (@(Events '' | Where-Object kind -eq module).Count) { throw "$Scenario N downloaded a bundled module." }
    if ($Scenario -ceq 'Lite' -and (Test-Path "$install/rustdesk-setup.exe")) { throw 'A10: Lite unexpectedly contains RustDesk setup.' }
    Set-Phase 'upgrade'
    if ($Scenario -in 'Updater','BadSeal') {
        Set-FixtureStep 'stage and publish the offered core directive'
        $delivery = Join-Path $root 'update.msi'
        Copy-Item -LiteralPath $coreMsi -Destination $delivery
        $delivery = Resolve-FixtureFile $delivery "$Scenario package delivery"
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
            $catalogPath = Resolve-FixtureFile $catalogPath "$Scenario mismatch catalog"
        }
        if ((Get-AuthenticodeSignature $delivery).Status -ne 'Valid') { throw "$Scenario delivery did not verify with the test certificate." }
        $directive = New-CoreTestDirective $catalogPath "https://127.0.0.1:$port" $signCert.Subject $signCert.Thumbprint
        $staged = Join-Path $root 'directive.pending'
        [IO.File]::WriteAllText($staged,(ConvertTo-Json $directive -Depth 8),[Text.UTF8Encoding]::new($false))
        [IO.File]::Move($staged,(Join-Path $root 'directive.json'))
        if ($Scenario -ceq 'Updater') { $clientExit = Get-PredecessorInstallerExit $directive.package.catalog_sha256 }
        Wait-Proof "$Scenario N authenticated and requested the real core" { @(Events upgrade | Where-Object kind -eq package).Count }
        if ($Scenario -ceq 'BadSeal') {
            Wait-Proof 'A8 N recorded the verification refusal' {
                (Get-Content -Raw "$state/state.json" | ConvertFrom-Json).LastVerifyFailVersion -ceq $coreVersion
            }
            $afterFailure = [DateTimeOffset]::UtcNow.ToUnixTimeMilliseconds()/1000
            Wait-Proof 'A8 two subsequent healthy N heartbeats' { @(Events upgrade | Where-Object { $_.kind -ceq 'heartbeat' -and $_.version -ceq '1.28.0' -and $_.at -gt $afterFailure }).Count -ge 2 }
            $saved = Get-Content -Raw "$state/state.json" | ConvertFrom-Json
            if ($saved.LastUpdateAttemptVersion -ceq $coreVersion) { throw "A8 BadSeal: refused version [$coreVersion] recorded as an install attempt." }
            $status = (Get-Service EightWestAgent).Status
            if ($status -ne 'Running') { throw "A8 BadSeal: service status [$status], expected Running." }
            $version = ((Get-Item $agentExe).VersionInfo.ProductVersion -split '\+')[0]
            if ($version -cne '1.28.0') { throw "A8 BadSeal: installed version [$version], expected 1.28.0." }
            return
        }
    } elseif ($Scenario -ceq 'Rollback') {
        $wxs = Join-Path $root 'Rollback.wxs'; $rollback = Join-Path $root 'rollback.msi'
        & "$PSScriptRoot/New-ForcedRollbackProduct.ps1" -InputWxs "$repo/agent/installer/Product.wxs" -OutputWxs $wxs
        $bin = "$repo/agent/EightWestAgent/bin/Release/net48"; $westy = "$repo/agent/WestyDesktop/bin/Release/net48"
        wix build -arch x64 $wxs -ext WixToolset.Util.wixext -d "WestyBin=$westy" -b $bin -b "$repo/agent/installer" -o $rollback
        if ($LASTEXITCODE) { throw 'A11: forced rollback build failed.' }
        $rollback = Resolve-FixtureFile $rollback 'A11 forced rollback MSI'
        $null = Set-MpCoreSeal $rollback "$bin/EightWestAgent.exe" "$westy/WestyDesktop.exe"
        $log = Join-Path $root 'rollback.log'
        Msi /i $rollback -LogPath $log -ExpectedExit 1603
        if (!(Select-String -LiteralPath $log -Pattern '^Action start .*: ForceRollbackAfterRemove\.\s*$' -Quiet)) {
            throw "A11 Rollback: installer exited 1603 but ForceRollbackAfterRemove start count=0. $(Get-ModuleMsiFailureExcerpt $log @($fixtureEnrollment))"
        }
        Wait-Proof 'A11 restored N is heartbeating with both modules ready' { Ready upgrade '1.28.0' }
        foreach ($pair in @(@($executionBundle,$executionPin),@($cuaBundle,$cuaPin))) {
            Assert-UpgradeImageBytes $pair[0] $pair[1]
        }
        Assert-FixtureIdentity $before
        $status = (Get-Service EightWestAgent).Status
        if ($status -ne 'Running') { throw "A11 Rollback: restored N service status [$status], expected Running." }
        Test-InstalledRuntimes $executionStore $cuaStore
        return
    } elseif ($Scenario -ceq 'Manual') {
        $partial = $executionStore + '.part'
        $expectedBytes = [guid]::NewGuid().ToByteArray()
        $stream = [IO.File]::Open($partial,'CreateNew','Write','None')
        try { $stream.Write($expectedBytes,0,$expectedBytes.Length) } finally { $stream.Dispose() }
        Set-FixtureOwner $partial ([Security.Principal.SecurityIdentifier]::new('S-1-5-32-544'))
        Invoke-LiveManualUpgrade
        $null = Resolve-FixtureFile $partial 'A9 partial after major upgrade'
        $observed = [Convert]::ToBase64String([IO.File]::ReadAllBytes($partial))
        $expected = [Convert]::ToBase64String($expectedBytes)
        if ($observed -cne $expected) { throw "A9 Manual: [$partial] bytes (base64) [$observed], expected [$expected]." }
    } else { Msi /i $coreMsi }
    Wait-Proof "$Scenario installed core and sent a new-version heartbeat" {
        Ready upgrade $coreVersion
    }
    Assert-FixtureIdentity $before
    $installedVersion = ((Get-Item -LiteralPath $agentExe).VersionInfo.ProductVersion -split '\+')[0]
    $serviceStatus = (Get-Service EightWestAgent).Status
    $enrolls = @(Events '' | Where-Object kind -eq enroll).Count
    $requests = @(Events '' | Where-Object kind -eq module).Count
    if ($installedVersion -cne $coreVersion) { throw "${Scenario}: installed version [$installedVersion], expected [$coreVersion]." }
    if ($serviceStatus -ne 'Running') { throw "${Scenario}: service status [$serviceStatus], expected Running." }
    if ($enrolls -ne 1) { throw "${Scenario}: enrollments=$enrolls, expected one." }
    if ($requests) { throw "${Scenario}: module requests=$requests, expected zero." }
    foreach ($file in $executionBundle,$cuaBundle) {
        if (Test-Path -LiteralPath $file) { throw "$Scenario retained old bundled executable [$file]." }
    }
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
        $fileId = Get-ModuleFileIdentity $file
        if ($fileId -ine $ids[$index]) { throw "$Scenario [$file] NTFS ID [$fileId], expected [$($ids[$index])]." }
        Assert-UpgradeImageBytes $file $pin
        $acl=Get-Acl $file
        Write-Host "$Scenario $($pin.filename) owner=$($acl.Owner) SDDL=$($acl.Sddl) file-id=$($ids[$index])"
        $index++
    }
    Test-InstalledRuntimes $executionStore $cuaStore
    if ($Scenario -ceq 'Updater') { Assert-PredecessorInstallerResult $clientExit }
    Write-Host "$Scenario passed: core $coreVersion, one enrollment, same token and NTFS identities, both store runtimes verified."
}
