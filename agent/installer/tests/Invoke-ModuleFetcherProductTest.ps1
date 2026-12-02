[CmdletBinding()]
param([ValidateSet('Fresh','Protection','Resume','Updater','BadSeal','Manual','Lite','Rollback')][string]$Scenario='Protection',
      [string]$PredecessorMsi, [string]$PredecessorSha256)
$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest
if ($env:GITHUB_ACTIONS -ne 'true' -or $env:RUNNER_OS -ne 'Windows' -or -not $env:RUNNER_TEMP) {
    throw 'This install/uninstall proof requires a disposable GitHub Windows runner.'
}
if ([bool]$PredecessorMsi -ne [bool]$PredecessorSha256 -or
    ($PredecessorMsi -and ($Scenario -notin 'Updater','Manual' -or $PredecessorSha256 -notmatch '\A[0-9a-fA-F]{64}\z'))) {
    throw "${Scenario}: a supplied predecessor requires both an MSI path and its 64-hex SHA-256 for Updater or Manual."
}
$repo = (Resolve-Path (Join-Path $PSScriptRoot '../../..')).Path
$root = Join-Path $env:RUNNER_TEMP ('milepost-module-' + [guid]::NewGuid().ToString('N'))
$evidence = Join-Path $env:RUNNER_TEMP 'milepost-module-evidence'
$install = Join-Path ([Environment]::GetFolderPath('ProgramFiles')) '8 West IT\Agent'
$rdInstalled = Join-Path $env:ProgramFiles 'RustDesk/rustdesk.exe'
$vendorDir = Split-Path $install
$state = Join-Path $env:ProgramData '8WestIT\Agent'
$dataVendor = Split-Path $state
$cache = Join-Path $dataVendor 'InstallerCache'
$rootTask = 'EightWestAgentUpdate'
$store = Join-Path $install 'modules'
$moduleDir = Join-Path $store 'execution'
$cuaModuleDir = Join-Path $store 'computer_use'
$runtimeDir = Join-Path $install 'Runtime'
$cuaDir = Join-Path $install 'Cua'
. (Join-Path $PSScriptRoot 'ModuleFileEvidence.ps1')
$canary = Join-Path $root 'canary'
$agentExe = Join-Path $install 'EightWestAgent.exe'
$rule = 'MilepostModuleProof-' + [guid]::NewGuid().ToString('N')
if ((Get-ScheduledTask -TaskName $rootTask -TaskPath '\' -ErrorAction SilentlyContinue) -or (Test-Path $dataVendor) -or (Test-Path 'HKLM:\SOFTWARE\WOW6432Node\8WestIT\Agent') -or (Test-Path $rdInstalled) -or (Get-Service RustDesk -ErrorAction SilentlyContinue) -or (Test-Path $vendorDir) -or (Test-Path -LiteralPath $install) -or (Test-Path -LiteralPath $state) -or (Test-Path -LiteralPath $evidence) -or
    (Get-Service EightWestAgent -ErrorAction SilentlyContinue) -or (Test-Path 'HKLM:\SOFTWARE\8WestIT\Agent')) {
    throw 'The Windows product fixture requires a clean machine.'
}
foreach ($dir in @($root,$evidence,$canary,(Join-Path $root 'evidence'))) { [void][IO.Directory]::CreateDirectory($dir) }
$modeFile = Join-Path $root 'mode'
$eventsFile = Join-Path $root 'evidence\events.jsonl'
function Set-Phase([string]$value) { [IO.File]::WriteAllText($modeFile, $value, [Text.Encoding]::ASCII) }
function Events([string]$phase) {
    if (Test-Path -LiteralPath $eventsFile) {
        $file = [IO.File]::Open($eventsFile, 'Open', 'Read', 'ReadWrite')
        $reader = [IO.StreamReader]::new($file)
        try {
            while ($null -ne ($line = $reader.ReadLine())) {
                if (!$line.TrimEnd().EndsWith('}')) { continue }
                $event = $line | ConvertFrom-Json
                if (!$phase -or $event.phase -ceq $phase) { $event }
            }
        } finally { $reader.Dispose() }
    }
}
function Wait-Proof([string]$what, [scriptblock]$predicate, [int]$seconds = 720) {
    $timer = [Diagnostics.Stopwatch]::StartNew()
    do { if (& $predicate) { return }; Start-Sleep -Seconds 2 } while ($timer.Elapsed.TotalSeconds -lt $seconds)
    $events = @(Events '')
    $counts = @($events | Group-Object kind | ForEach-Object { "$($_.Name)=$($_.Count)" })
    $last = $events | Where-Object kind -eq heartbeat | Select-Object -Last 1
    $heartbeat = if ($last) { "phase=$($last.phase), version=$($last.version), modules=$(ConvertTo-Json -InputObject $last.modules -Compress)" } else { 'none' }
    throw "${Scenario}: timed out after ${seconds}s waiting for [$what]. Events [$($counts -join ', ')], last heartbeat [$heartbeat]."
}
function Ready([string]$phase,[string]$version) {
    foreach ($beat in @(Events $phase | Where-Object kind -eq heartbeat)) {
        if ($version -and $beat.version -cne $version) { continue }
        if (@($beat.modules).Count -eq 2 -and @($beat.modules | Where-Object { $_.state -ceq 'ready' -and $_.pct -eq 100 }).Count -eq 2 -and
            'execution' -cin $beat.modules.name -and 'computer_use' -cin $beat.modules.name -and 'modules_v1' -in $beat.capabilities) { return $true }
    }
    return $false
}
function Saw-State([string]$phase,[string]$name,[string]$status,[string]$errorSlug) {
    foreach ($beat in @(Events $phase | Where-Object kind -eq heartbeat)) {
        if (@($beat.modules | Where-Object { $_.name -ceq $name -and $_.state -ceq $status -and $_.error -ceq $errorSlug }).Count) { return $true }
    }
    return $false
}
function Remove-FixtureEntry([string]$path,[string[]]$AllowedRoots = @($store,$runtimeDir,$cuaDir)) {
    $p = [IO.Path]::GetFullPath($path)
    if (!($AllowedRoots | Where-Object { $p -ieq $_ -or $p.StartsWith($_ + '\',[StringComparison]::OrdinalIgnoreCase) })) {
        throw 'Unexpected module fixture path.'
    }
    if (!(Test-Path -LiteralPath $p)) { return }
    $entry = Get-Item -Force -LiteralPath $p
    if (!$entry.PSIsContainer) {
        try { [IO.File]::Delete($p) } catch { Write-ModuleFileUsers $p; throw }
        return
    }
    if (!($entry.Attributes -band [IO.FileAttributes]::ReparsePoint)) {
        foreach ($child in [IO.Directory]::EnumerateFileSystemEntries($p)) { Remove-FixtureEntry $child $AllowedRoots }
    }
    try { [IO.Directory]::Delete($p,$false) } catch { Write-ModuleFileUsers $p; throw }
}
function Stop-ProductService {
    $scm = Get-CimInstance Win32_Service -Filter "Name='EightWestAgent'"
    $process = Get-Process -Id $scm.ProcessId -ErrorAction Stop
    try {
        if ($process.Path -ine $agentExe) { throw 'Unexpected service process.' }
        $null = $process.Handle
        Stop-Service EightWestAgent
        if (!$process.WaitForExit(20000) -or (Get-Service EightWestAgent).Status -ne 'Stopped') {
            throw "Fixture service PID $($process.Id) did not stop and exit."
        }
        Write-Host "Fixture service PID $($process.Id) stopped and exited."
    } finally { $process.Dispose() }
}
function Msi([ValidateSet('/i','/x')][string]$Action, [string]$Package, [string[]]$Options = @()) {
    # Cleanup can uninstall by registered product code even after the updater changes products.
    if ($Action -ne '/x' -or $Package -notmatch '^\{[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\}$') {
        $Package = Resolve-FixtureFile $Package "$Scenario msiexec $Action"
    }
    $arguments = @($Action,('"{0}"' -f $Package),'/qn','/norestart') + $Options
    $process = Start-Process -FilePath "$env:SystemRoot\System32\msiexec.exe" -ArgumentList $arguments -Wait -PassThru -WindowStyle Hidden
    if ($process.ExitCode -ne 0) { throw "${Scenario}: msiexec $Action [$Package] returned $($process.ExitCode), expected 0 without a restart." }
}
function Save-ServiceLog {
    $snapshot = Join-Path $root 'agent-log.pending'
    Copy-Item -LiteralPath (Join-Path $state 'agent.log') -Destination $snapshot -Force
    try {
        if (!$port -or !(Invoke-RestMethod -Method Post -Uri "https://127.0.0.1:$port/fixture/check-evidence" -Body '{}' -ContentType 'application/json').clean) {
            throw 'Service log could not be verified for publication.'
        }
        Copy-Item -LiteralPath $snapshot -Destination (Join-Path $evidence 'agent.log') -Force
    }
    finally { [IO.File]::Delete($snapshot) }
}
function Test-InstalledRuntimes([string]$executionPath,[string]$cuaPath) {
    & (Join-Path $repo 'agent/EndpointRuntime/Test-Runtime.ps1') -Path $executionPath | Out-Null
    & (Join-Path $repo 'agent/CuaRuntime/Test-Runtime.ps1') -Path $cuaPath | Out-Null
    & (Join-Path $build 'bin/EndpointRuntime.Tests/release/EndpointRuntime.Tests.exe') --module-image $executionPath
    if ($LASTEXITCODE) { throw 'The selected executor failed its real initialization.' }
    $begin = [DateTime]::UtcNow
    $probe = @(& (Join-Path $build 'bin/WestyDesktop.Windows.Tests/release/WestyDesktop.Windows.Tests.exe') --module-image $cuaPath)
    $code = $LASTEXITCODE
    $probe | ForEach-Object { Write-Host $_ }
    $rootLine = @($probe | Where-Object { $_ -match '^Cua probe root PID [0-9]+$' })
    if ($code -ne 0 -or $rootLine.Count -ne 1) { Write-ModuleFileUsers $cuaPath; throw 'The selected Cua image failed the installed runtime probe.' }
    $driverId = [int]($rootLine[0] -replace '^Cua probe root PID ')
    # The pinned upstream driver can spawn a short-lived first-run telemetry child
    # from its own image. Its lifetime is separate from the disposed MCP client.
    foreach ($child in @(Get-CimInstance Win32_Process -Filter "ParentProcessId=$driverId AND Name='cua-driver.exe'")) {
        if ($child.CreationDate.ToUniversalTime() -lt $begin -or $child.ExecutablePath -notin @($cuaStore,$cuaBundle)) { continue }
        if ((Get-ModuleFileIdentity $child.ExecutablePath) -ine (Get-ModuleFileIdentity $cuaPath)) { continue }
        try { $owned = [Diagnostics.Process]::GetProcessById($child.ProcessId) } catch [ArgumentException] { continue }
        try {
            Write-Host "Cua probe child PID $($owned.Id), parent $driverId, image $($child.ExecutablePath)"
            if (!$owned.WaitForExit(30000)) { Write-ModuleFileUsers $cuaPath; throw "Cua probe child PID $($owned.Id) outlived disposal by 30 seconds." }
        } finally { $owned.Dispose() }
    }
}
function Same-File([string]$a,[string]$b) {
    if ((Get-ModuleFileIdentity $a) -ine (Get-ModuleFileIdentity $b)) { throw 'The adopted names do not share a volume and file index.' }
}
function Set-FixtureOwner([string]$path,[Security.Principal.SecurityIdentifier]$sid) {
    $acl = Get-Acl -LiteralPath $path
    $acl.SetOwner($sid)
    Set-Acl -LiteralPath $path -AclObject $acl
    if ((Get-Acl -LiteralPath $path).GetOwner([Security.Principal.SecurityIdentifier]).Value -ne $sid.Value) {
        throw "Fixture owner was not applied to $path."
    }
}
function Assert-Unsupported([string]$phase) {
    & (Join-Path $build 'bin/EightWestAgent.Tests/release/EightWestAgent.Tests.exe') --core-terminal-unavailable $install
    if ($LASTEXITCODE -or @(Events $phase | Where-Object kind -eq terminal_poll).Count -or
        @(Get-Event -SourceIdentifier $eventId -ErrorAction SilentlyContinue).Count) { throw "A5 $phase started a runtime or reported an available terminal." }
}
function Test-BlockedStore([string]$phase) {
    Set-Phase $phase
    Start-Service EightWestAgent
    Wait-Proof "A5 $phase blocked without losing heartbeats" {
        (Saw-State $phase execution blocked store_acl) -and (Saw-State $phase computer_use blocked store_acl) -and
            @(Events $phase | Where-Object kind -eq heartbeat).Count -ge 2
    }
    Assert-Unsupported $phase
    if (@(Events $phase | Where-Object kind -eq module).Count) { throw "A5: blocked store requested a module in $phase." }
    Stop-ProductService
}
function Assert-Canary {
    $entries = @(Get-ChildItem -LiteralPath $canary -Force -ErrorAction Stop)
    $file = Join-Path $canary 'keep.txt'
    $intact = [IO.File]::Exists($file) -and [IO.File]::ReadAllText($file) -ceq 'canary'
    $observedId = if ([IO.File]::Exists($file)) { Get-ModuleFileIdentity $file } else { '<missing>' }
    if ($entries.Count -ne 1 -or !$intact -or $observedId -ine $canaryId) {
        throw "Expected the original external canary file (ID $canaryId). Observed $($entries.Count) entries, ID=$observedId, contents matched=$intact."
    }
}
function Assert-NoPendingCanaryRemoval([string]$LinkPath) {
    $sessionManager = Get-Item -LiteralPath 'HKLM:\SYSTEM\CurrentControlSet\Control\Session Manager'
    try {
        foreach ($name in @('PendingFileRenameOperations','PendingFileRenameOperations2')) {
            foreach ($entry in $sessionManager.GetValue($name)) {
                $path = ([string]$entry -replace '^!?(?:\\\?\?\\|\\\\\?\\)', '').TrimEnd('\')
                if ($path -ieq $canary -or $path.StartsWith($canary + '\', [StringComparison]::OrdinalIgnoreCase) -or
                    ($LinkPath -and $path.StartsWith($LinkPath + '\', [StringComparison]::OrdinalIgnoreCase))) {
                    throw "Expected no deferred operation on the external canary. Observed $name entry for $path."
                }
            }
        }
    } finally { $sessionManager.Close() }
}
function Install-ProductFixture {
    Msi /i $msi @("PORTAL=https://127.0.0.1:$port",('ENROLLKEY=' + $fixtureEnrollment))
    $script:installed = $true
}
function Assert-UninstalledTree([string]$LinkPath) {
    $remaining = @(Get-ModuleFixtureTree $install)
    $vendor = Split-Path -Parent $install
    if ((Test-Path -LiteralPath $vendor) -and !(Get-ChildItem -Force -LiteralPath $vendor | Select-Object -First 1)) {
        throw "Expected the empty vendor folder to be removed. Observed $vendor."
    }
    if (!$remaining.Count) { return 0 }
    if (!$LinkPath) { throw "Expected no installation tree after a plain uninstall. Observed $($remaining.Count) entries." }
    # WiX 5.0.2 skips a junction before writing its removal rows. Only the
    # original link and its two otherwise empty ancestors may survive.
    if (Compare-Object @($install,$store,$LinkPath) @($remaining.FullName)) {
        throw "Expected only the junction and its ancestors. Observed [$($remaining.FullName -join ', ')]."
    }
    $entry = Get-Item -Force -LiteralPath $LinkPath
    if ($entry.LinkType -ne 'Junction' -or @($entry.Target) -notcontains $canary) {
        throw "Expected the original junction to $canary. Observed link type=$($entry.LinkType), target=[$($entry.Target)]."
    }
    return $remaining.Count
}
$portal = $null; $cert = $null; $installed = $false; $firewall = $false; $subscription = $false
$msi = Join-Path $root 'fixture-core.msi'
$rdEvent = $null; $signCert = $null; $cleanupPackages = @()
$vendorCanary = Join-Path $vendorDir 'other-product.txt'
$upgradeScenario = $Scenario -in 'Updater','BadSeal','Manual','Lite','Rollback'
$build = Join-Path $root 'build'
$fixtureEnrollment = [guid]::NewGuid().ToString('N') + [guid]::NewGuid().ToString('N')
$port = 0
try {
    Initialize-ModuleFileDiagnostics
    foreach ($project in @('EightWestAgent','WestyDesktop','EndpointRuntime.Tests','WestyDesktop.Windows.Tests','EightWestAgent.Tests')) {
        dotnet build (Join-Path $repo "agent/$project/$project.csproj") -c Release --artifacts-path $build --nologo
        if ($LASTEXITCODE) { throw "$project build failed." }
    }
    $executionPin = Get-Content -Raw (Join-Path $repo 'agent/EndpointRuntime/runtime.json') | ConvertFrom-Json
    $cuaPin = Get-Content -Raw (Join-Path $repo 'agent/CuaRuntime/runtime.json') | ConvertFrom-Json
    $executionSource = & (Join-Path $repo 'agent/EndpointRuntime/Fetch-Runtime.ps1') -Destination (Join-Path $root 'execution')
    $cuaSource = & (Join-Path $repo 'agent/CuaRuntime/Fetch-Runtime.ps1') -Destination (Join-Path $root 'cua')
    if ($Scenario -eq 'Resume') {
        # Genuine immediately preceding upstream release. Use it only as read-only
        # negative input. It is never installed, run or served by the fixture.
        . (Join-Path $repo 'agent/Invoke-MilepostHttpsDownload.ps1')
        $older = Join-Path $root 'older-codex.exe'
        $oldRelease = 'https://github.com/openai/codex/releases/download/rust-v0.160.0/codex-x86_64-pc-windows-msvc.exe'
        $null = Invoke-MilepostHttpsDownload -Url $oldRelease -OutFile $older -MaximumBytes 536870912
        $oldSignature = Get-AuthenticodeSignature -LiteralPath $older
        if ($oldSignature.Status -ne 'Valid' -or $oldSignature.SignerCertificate.GetNameInfo('SimpleName',$false) -cne 'OpenAI OpCo, LLC') {
            throw 'The older test image must be an authentic OpenAI release.'
        }
        & (Join-Path $build 'bin/EndpointRuntime.Tests/release/EndpointRuntime.Tests.exe') --reject-older-module $older
        if ($LASTEXITCODE) { throw 'The older genuine release passed the current pin.' }
    }
    $bound = Join-Path $build 'bin/EightWestAgent/release'
    $coreVersion = ((Get-Item "$bound/EightWestAgent.exe").VersionInfo.ProductVersion -split '\+')[0]
    . "$repo/agent/installer/CorePackage.ps1"
    if ($Scenario -in 'Protection','Resume') {
        Copy-Item "$bound/EightWestAgent.exe" "$bound/rustdesk-setup.exe"
        wix build -arch x64 "$repo/agent/installer/Product.wxs" -ext WixToolset.Util.wixext -d "AgentVersion=$coreVersion.0" -d "WestyBin=$build/bin/WestyDesktop/release" -b $bound -o $msi
        if ($LASTEXITCODE) { throw 'A4: refused RustDesk fixture MSI build failed.' }
        $null = Set-MpCoreSeal $msi "$bound/EightWestAgent.exe" "$build/bin/WestyDesktop/release/WestyDesktop.exe"
    } else {
        $signing = @{}
        if ($Scenario -in 'Updater','BadSeal' -or ($Scenario -eq 'Manual' -and $PredecessorMsi)) {
            $signCert = New-SelfSignedCertificate -Type CodeSigningCert -Subject 'CN=Milepost Core Upgrade Fixture' -CertStoreLocation Cert:\LocalMachine\My -KeyExportPolicy NonExportable -NotAfter (Get-Date).AddDays(1)
            $trust = [Security.Cryptography.X509Certificates.X509Store]::new('Root','LocalMachine')
            try { $trust.Open('ReadWrite'); $trust.Add($signCert) } finally { $trust.Close() }
            if ($Scenario -ne 'BadSeal') { $signing = @{ SigningMode='Test'; CertificateThumbprint=$signCert.Thumbprint } }
        }
        & "$repo/agent/build-templates.ps1" @signing
        $coreMsi = Resolve-FixtureFile (Join-Path $repo 'agent/dist/templates/agent-template-core.msi') "$Scenario core MSI"
        $catalogPath = Resolve-FixtureFile (Join-Path $repo ("agent/dist/packages/" + (& git -C $repo rev-parse HEAD).Trim() + '/windows-package-catalog.json')) "$Scenario core catalog"
        if ($Scenario -in 'Fresh','Updater') { & "$repo/agent/signing/Test-CoreReleaseInterlock.ps1" -CatalogPath $catalogPath -MsiPath $coreMsi }
        $msi = $coreMsi
    }
    & "$repo/agent/Test-MilepostMsi.ps1" -MsiPath $msi -ExpectedVersion $coreVersion
    $executionStore = Join-Path $moduleDir "$($executionPin.release)\$($executionPin.filename)"
    $cuaStore = Join-Path $store "computer_use\$($cuaPin.release)\$($cuaPin.filename)"
    $executionBundle = Join-Path $install 'Runtime\codex.exe'
    $cuaBundle = Join-Path $install 'Cua\cua-driver.exe'
    Set-Phase $Scenario
    & openssl req -x509 -newkey rsa:2048 -nodes -sha256 -days 1 -subj /CN=localhost -addext 'subjectAltName=DNS:localhost,IP:127.0.0.1' `
        -keyout (Join-Path $root 'private.pem') -out (Join-Path $root 'cert.pem') 2>$null
    if ($LASTEXITCODE) { throw 'Runner certificate generation failed.' }
    $cert = Import-Certificate -FilePath (Join-Path $root 'cert.pem') -CertStoreLocation Cert:\LocalMachine\Root
    $fixture = Join-Path $PSScriptRoot 'module_test_portal.py'
    $portal = Start-Process python -ArgumentList @('-B',('"{0}"' -f $fixture),('"{0}"' -f $root),('"{0}"' -f $executionSource),
        ('"{0}"' -f $cuaSource),$executionPin.sha256,$cuaPin.sha256) -WindowStyle Hidden -PassThru
    Wait-Proof 'local TLS portal' { Test-Path -LiteralPath (Join-Path $root 'port') } 30
    $port = [int][IO.File]::ReadAllText((Join-Path $root 'port'))
    New-NetFirewallRule -Name $rule -DisplayName $rule -Direction Outbound -Action Block -Program $agentExe `
        -RemoteAddress @('0.0.0.0-127.0.0.0','127.0.0.2-255.255.255.255','::2-ffff:ffff:ffff:ffff:ffff:ffff:ffff:ffff') -Profile Any | Out-Null
    $firewall = $true
    if ($upgradeScenario) {
        . "$PSScriptRoot/Invoke-CoreUpgradeScenario.ps1"
        try { Invoke-CoreUpgradeScenario -PredecessorMsi $PredecessorMsi -PredecessorSha256 $PredecessorSha256 }
        catch {
            if ($Scenario -ceq 'Updater') { throw "A7 Updater: $($_.Exception.Message) | UpdateResults: $(Get-PredecessorReceiptListing)" }
            throw
        }
        return
    }
    $rdEvent = 'MilepostRustDeskStart-' + [guid]::NewGuid().ToString('N')
    Register-CimIndicationEvent -Namespace root/cimv2 -Query "SELECT * FROM Win32_ProcessStartTrace WHERE ProcessName='rustdesk-setup.exe'" -SourceIdentifier $rdEvent | Out-Null
    $phase = if ($Scenario -eq 'Resume') { 'fetch' } else { $Scenario }
    Set-Phase $phase
    $begin = [DateTimeOffset]::UtcNow
    Install-ProductFixture
    $installSeconds = ([DateTimeOffset]::UtcNow - $begin).TotalSeconds
    Wait-Proof "first enrollment and heartbeat ($phase)" { @(Events $phase | Where-Object kind -eq heartbeat).Count }
    $firstBeat = @(Events $phase | Where-Object kind -eq heartbeat)[0]
    $enroll = @(Events $phase | Where-Object kind -eq enroll)
    if ($enroll.Count -ne 1) { throw "A3 ${phase}: observed $($enroll.Count) enrollments, expected one." }
    if ($enroll[0].at -gt $firstBeat.at) { throw "A3 ${phase}: enrollment at $($enroll[0].at) followed heartbeat at $($firstBeat.at)." }
    Write-Host ("{0}: msiexec {1:N2}s; first heartbeat {2:N2}s from install start" -f $phase,$installSeconds,($firstBeat.at - $begin.ToUnixTimeMilliseconds()/1000))
    if ($Scenario -ne 'Resume') {
        Wait-Proof "$phase two ready modules" { (Ready $phase) -and @(Events $phase | Where-Object kind -eq terminal_poll).Count }
        foreach ($name in 'execution','computer_use') {
            $request = @(Events $phase | Where-Object { $_.kind -ceq 'module' -and $_.name -ceq $name })
            if (!$request.Count) { throw "A3 ${phase}: no $name request after first heartbeat at $($firstBeat.at)." }
            if ($request[0].at -le $firstBeat.at) { throw "A3 ${phase}: $name first requested at $($request[0].at), first heartbeat at $($firstBeat.at)." }
        }
        Test-InstalledRuntimes $executionStore $cuaStore
        if ($Scenario -eq 'Fresh') {
            Wait-Proof 'A3 installed RustDesk with an ID and observed installer process' {
                @(Events $phase | Where-Object { $_.kind -ceq 'heartbeat' -and $_.rust_installed -and $_.rust_id }).Count -and
                @(Get-Event -SourceIdentifier $rdEvent -ErrorAction SilentlyContinue).Count
            }
            $firstDownload = @(Events $phase | Where-Object kind -ceq module | Sort-Object at)[0].at
            $firstInstaller = [double]::PositiveInfinity
            foreach ($event in @(Get-Event -SourceIdentifier $rdEvent)) {
                $started = [DateTimeOffset]::new([datetime]::FromFileTimeUtc([long]$event.SourceEventArgs.NewEvent.TIME_CREATED))
                $firstInstaller = [Math]::Min($firstInstaller,$started.ToUnixTimeMilliseconds()/1000)
                if ($started.ToUnixTimeMilliseconds()/1000 -le $firstBeat.at) { throw "A3 Fresh: RustDesk started at $firstInstaller, first heartbeat at $($firstBeat.at)." }
            }
            $validated = Select-String -LiteralPath "$state/agent.log" -Pattern 'rustdesk_installer_validation_succeeded.*source=bundled' -Quiet
            if ($firstInstaller -ge $firstDownload -or !$validated) {
                throw "A3 Fresh: bundled installer validated=$validated, first heartbeat=$($firstBeat.at), first installer=$firstInstaller, first module request=$firstDownload."
            }
            [IO.File]::WriteAllText($vendorCanary,'other product')
            Msi /x $msi
            $installed=$false
            if ((Test-Path $install) -or [IO.File]::ReadAllText($vendorCanary) -cne 'other product') { throw 'A6: uninstall damaged the sibling or left the agent tree.' }
            return
        }
        Wait-Proof 'A4 blocked RustDesk and continuing heartbeats' { @(Events $phase | Where-Object { $_.kind -ceq 'heartbeat' -and $_.rust_state -ceq 'degraded' -and !$_.rust_installed }).Count }
        if (@(Get-Event -SourceIdentifier $rdEvent -ErrorAction SilentlyContinue).Count) { throw 'A4: refused installer started.' }
    }
    if ($Scenario -eq 'Resume') {
        Wait-Proof 'interrupted partial before retry' { (Saw-State fetch execution failed network) -and (Test-Path -LiteralPath ($executionStore + '.part')) }
        $offset = (Get-Item -LiteralPath ($executionStore + '.part')).Length
        if ($offset -le 0 -or $offset -ge $executionPin.size -or (Test-Path -LiteralPath $executionStore)) { throw 'Invalid interrupted file state.' }
        Wait-Proof 'a ranged response actively writing' {
            @(Events fetch | Where-Object { $_.kind -eq 'module' -and $_.name -eq 'execution' -and $_.offset -eq $offset }).Count -gt 0 -and
                (Get-Item -LiteralPath ($executionStore + '.part')).Length -gt $offset + 1MB
        }
        $ownedService = Get-CimInstance Win32_Service -Filter "Name='EightWestAgent'"
        $ownedProcess = Get-Process -Id $ownedService.ProcessId -ErrorAction Stop
        if ($ownedProcess.Path -ine $agentExe) { throw 'Expected the disposable fixture service process.' }
        $ownedProcess.Kill()
        if (!$ownedProcess.WaitForExit(20000)) { throw 'The fixture service did not exit.' }
        $restartOffset = (Get-Item -LiteralPath ($executionStore + '.part')).Length
        if ((Test-Path -LiteralPath $executionStore) -or $restartOffset -le $offset -or $restartOffset -ge $executionPin.size) {
            throw 'Service termination did not leave only a bounded resumable partial.'
        }
        $service = Get-Service EightWestAgent
        if ($service.Status -ne 'Running') { Start-Service EightWestAgent }
        Wait-Proof 'resumed modules and peer' { (Ready fetch) -and @(Events fetch | Where-Object kind -eq terminal_poll).Count } 1200
        $fetch = @(Events fetch)
        if (!@($fetch | Where-Object { $_.kind -eq 'module' -and $_.name -eq 'execution' -and $_.offset -eq $offset }).Count) { throw 'Range did not match the partial length.' }
        if (!@($fetch | Where-Object { $_.kind -eq 'module' -and $_.name -eq 'execution' -and $_.offset -eq $restartOffset }).Count) { throw 'Restart did not resume the interrupted service transfer.' }
        $beats = @($fetch | Where-Object kind -eq heartbeat)
        if ($beats.Count -lt 3) { throw 'Insufficient heartbeats during the transfer and retry.' }
        foreach ($name in @('execution','computer_use')) {
            $requests = @($fetch | Where-Object { $_.kind -ceq 'module' -and $_.name -ceq $name })
            if (!$requests.Count -or $requests[0].offset -ne 0 -or $beats[0].at -gt $requests[0].at -or $beats[-1].at -lt $requests[-1].at) {
                throw "The heartbeat ledger did not cover the full $name fetch."
            }
        }
        for ($i=1; $i -lt $beats.Count; $i++) { if ($beats[$i].at - $beats[$i-1].at -gt 120) { throw 'Gap exceeded two heartbeat intervals.' } }
        if ((Test-Path -LiteralPath $executionBundle) -or (Test-Path -LiteralPath $cuaBundle)) { throw 'A bundled folder reappeared during the store-only fetch.' }
        Test-InstalledRuntimes $executionStore $cuaStore
        try { $writer = [IO.File]::OpenWrite($executionStore); $writer.Dispose(); throw 'Service has no execution image lease.' }
        catch [IO.IOException] { if (($_.Exception.GetBaseException().HResult -band 65535) -ne 32) { throw } }

        return
    }
    Stop-ProductService; Remove-FixtureEntry $store
    $eventId = 'MilepostRuntimeStart-' + [guid]::NewGuid().ToString('N')
    Register-CimIndicationEvent -Namespace root/cimv2 -Query "SELECT * FROM Win32_ProcessStartTrace WHERE ProcessName='codex.exe' OR ProcessName='cua-driver.exe'" -SourceIdentifier $eventId | Out-Null
    $subscription = $true
    Set-Phase 'tamper'; Start-Service EightWestAgent
    Wait-Proof 'both tampered files refused' { (Saw-State tamper execution failed hash_mismatch) -and (Saw-State tamper computer_use failed hash_mismatch) }
    foreach ($name in @('execution','computer_use')) {
        if (!@(Events tamper | Where-Object { $_.kind -ceq 'module' -and $_.name -ceq $name -and $_.offset -eq 0 }).Count) {
            throw "No complete tampered response was requested for $name."
        }
    }
    foreach ($path in @($executionStore,$cuaStore)) {
        if ((Test-Path -LiteralPath $path) -or (Test-Path -LiteralPath ($path+'.part'))) { throw 'Tampered content survived.' }
    }
    if (@(Get-Event -SourceIdentifier $eventId -ErrorAction SilentlyContinue).Count -or @(Events tamper | Where-Object kind -eq terminal_poll).Count) { throw 'Tampered phase started or advertised a runtime.' }
    Wait-Proof 'two healthy heartbeats during tamper refusal' { @(Events tamper | Where-Object kind -eq heartbeat).Count -ge 2 }
    Assert-Unsupported tamper
    Stop-ProductService
    Remove-FixtureEntry $store
    $admins = [Security.Principal.SecurityIdentifier]::new('S-1-5-32-544')
    $runnerSid = [Security.Principal.WindowsIdentity]::GetCurrent().User
    [void][IO.Directory]::CreateDirectory($store)
    Set-FixtureOwner $store $runnerSid
    Test-BlockedStore 'store-owner'
    Set-FixtureOwner $store $admins
    [IO.File]::WriteAllText((Join-Path $canary 'keep.txt'),'canary')
    $canaryId = Get-ModuleFileIdentity (Join-Path $canary 'keep.txt')
    foreach ($directory in @($moduleDir,$cuaModuleDir)) { New-Item -ItemType Junction -Path $directory -Target $canary | Out-Null }
    Test-BlockedStore 'junction'
    Assert-Canary
    foreach ($directory in @($moduleDir,$cuaModuleDir)) {
        Remove-FixtureEntry $directory
        [void][IO.Directory]::CreateDirectory($directory)
        Set-FixtureOwner $directory $admins
        $acl = Get-Acl -LiteralPath $directory
        $acl.AddAccessRule([Security.AccessControl.FileSystemAccessRule]::new([Security.Principal.SecurityIdentifier]::new('S-1-5-32-545'),'Modify','Allow'))
        Set-Acl -LiteralPath $directory -AclObject $acl
    }
    Test-BlockedStore 'acl'
    foreach ($directory in @($moduleDir,$cuaModuleDir)) {
        if (@([IO.Directory]::GetFileSystemEntries($directory)).Count) { throw 'Service wrote beneath an unprotected directory.' }
    }
    Assert-Canary
    Unregister-Event -SourceIdentifier $eventId; $subscription = $false
    Remove-FixtureEntry $store # Discard step 4's deliberately altered ACLs before repopulating.
    $ordinaryDirs = @($store, $moduleDir, (Split-Path $executionStore), $cuaModuleDir, (Split-Path $cuaStore))
    foreach ($case in @('plain','junction')) {
        $phase = "uninstall-$case"
        $uninstallLog = Join-Path $root "$phase.log"
        $link = $null
        try {
            Set-Phase $phase
            if ($case -eq 'plain') {
                Start-Service EightWestAgent
            } else {
                # Independent installation of exactly the same package against the same loopback portal.
                Install-ProductFixture
            }
            Wait-Proof "two ready modules for $phase" { Ready $phase }
            Stop-ProductService
            Test-InstalledRuntimes $executionStore $cuaStore
            if ($case -eq 'junction') {
                $link = Join-Path $store 'uninstall-link'
                New-Item -ItemType Junction -Path $link -Target $canary | Out-Null
            }
            Save-ServiceLog
            Msi /x $msi @('/l*v!',('"{0}"' -f $uninstallLog))
            $installed = $false
            Assert-Canary
            Assert-NoPendingCanaryRemoval $link
            Assert-ModuleRemovalPlan $uninstallLog $ordinaryDirs $link
            Assert-ModuleUninstallOrder $uninstallLog $install
            $count = Assert-UninstalledTree $link
            Write-Host "PASS $phase | MSI exit 0 | remaining entries=$count | outside canary intact with no pending removal."
        } catch {
            [Console]::Error.WriteLine("FAILED $phase | $($_.Exception.Message)")
            Write-ModuleMsiEvidence $install $uninstallLog @($fixtureEnrollment)
            try { Assert-Canary; Assert-NoPendingCanaryRemoval $link; [Console]::Error.WriteLine('Outside canary intact with no pending removal.') }
            catch { [Console]::Error.WriteLine("Outside canary check failed: $($_.Exception.Message)") }
            throw
        } finally {
            # Only the selected evidence is published. The raw per-case log stays private.
            if ([IO.File]::Exists($uninstallLog)) { [IO.File]::Delete($uninstallLog) }
        }
    }
}
finally {
    try {
        if ($rdEvent) { Unregister-Event -SourceIdentifier $rdEvent -ErrorAction SilentlyContinue }
        if ($subscription) { Unregister-Event -SourceIdentifier $eventId }
        try {
            if (Test-Path -LiteralPath (Join-Path $state 'agent.log')) { Save-ServiceLog }
        }
        finally {
            if ($installed) { Msi /x $msi }
            foreach ($code in $cleanupPackages) {
                $uninstall = "HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall\$code"
                if (Test-Path -LiteralPath $uninstall) { Msi /x $code }
            }
        }
    }
    finally {
        if ($portal -and !$portal.HasExited) { $portal.Kill(); $portal.WaitForExit() }
        if (Test-Path -LiteralPath $eventsFile) { Copy-Item -LiteralPath $eventsFile -Destination $evidence }
        [IO.File]::Delete((Join-Path $root 'private.pem'))
        if ($cert) { Remove-Item -LiteralPath ('Cert:\LocalMachine\Root\' + $cert.Thumbprint) }
        if ($signCert) {
            foreach ($storeName in 'Root','My') {
                $ownedCert = "Cert:\LocalMachine\$storeName\$($signCert.Thumbprint)"
                if (Test-Path $ownedCert) { Remove-Item -LiteralPath $ownedCert }
            }
        }
        if ([IO.File]::Exists($vendorCanary) -and [IO.File]::ReadAllText($vendorCanary) -ceq 'other product') { [IO.File]::Delete($vendorCanary) }
        if ([IO.Directory]::Exists($vendorDir) -and ![IO.Directory]::GetFileSystemEntries($vendorDir).Length) { [IO.Directory]::Delete($vendorDir) }
        if (Test-Path $rdInstalled) {
            $rdCleanup = Start-Process $rdInstalled -ArgumentList '--uninstall' -PassThru -WindowStyle Hidden
            Wait-Proof 'fixture RustDesk removal' { !(Get-Service RustDesk -ErrorAction SilentlyContinue) -and !(Test-Path $rdInstalled) } 120
        }
        if (Get-Service EightWestAgent -ErrorAction SilentlyContinue) { throw 'Fixture cleanup found the agent service still registered.' }
        if ($firewall) { Remove-NetFirewallRule -Name $rule }
        if (Get-ScheduledTask -TaskName $rootTask -TaskPath '\' -ErrorAction SilentlyContinue) { Unregister-ScheduledTask -TaskName $rootTask -TaskPath '\' -Confirm:$false }
        foreach ($key in 'HKLM:\SOFTWARE\8WestIT\Agent','HKLM:\SOFTWARE\WOW6432Node\8WestIT\Agent') {
            if (Test-Path -LiteralPath $key) { Remove-Item -LiteralPath $key -Recurse -Force }
        }
        $owned = @($install,$state,$cache,$root)
        foreach ($path in $owned) { Remove-FixtureEntry $path $owned }
        foreach ($parent in $vendorDir,$dataVendor) {
            if ([IO.Directory]::Exists($parent) -and ![IO.Directory]::GetFileSystemEntries($parent).Length) { [IO.Directory]::Delete($parent) }
        }
    }
}
