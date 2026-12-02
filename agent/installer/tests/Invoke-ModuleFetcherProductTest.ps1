[CmdletBinding()]
param()
$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest
if ($env:GITHUB_ACTIONS -ne 'true' -or $env:ImageOS -ne 'win22' -or -not $env:RUNNER_TEMP) {
    throw 'This install/uninstall proof requires a disposable GitHub windows-2022 runner.'
}
$repo = (Resolve-Path (Join-Path $PSScriptRoot '../../..')).Path
$root = Join-Path $env:RUNNER_TEMP ('milepost-module-' + [guid]::NewGuid().ToString('N'))
$evidence = Join-Path $env:RUNNER_TEMP 'milepost-module-evidence'
$install = Join-Path ([Environment]::GetFolderPath('ProgramFiles')) '8 West IT\Agent'
$state = Join-Path $env:ProgramData '8WestIT\Agent'
$store = Join-Path $install 'modules'
$moduleDir = Join-Path $store 'execution'
$cuaModuleDir = Join-Path $store 'computer_use'
$runtimeDir = Join-Path $install 'Runtime'
$cuaDir = Join-Path $install 'Cua'
. (Join-Path $PSScriptRoot 'ModuleFileEvidence.ps1')
$canary = Join-Path $root 'canary'
$agentExe = Join-Path $install 'EightWestAgent.exe'
$rule = 'MilepostModuleProof-' + [guid]::NewGuid().ToString('N')
if ((Test-Path -LiteralPath $install) -or (Test-Path -LiteralPath $state) -or (Test-Path -LiteralPath $evidence) -or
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
                if ($event.phase -ceq $phase) { $event }
            }
        } finally { $reader.Dispose() }
    }
}
function Wait-Proof([string]$what, [scriptblock]$predicate, [int]$seconds = 720) {
    $timer = [Diagnostics.Stopwatch]::StartNew()
    do { if (& $predicate) { return }; Start-Sleep -Seconds 2 } while ($timer.Elapsed.TotalSeconds -lt $seconds)
    throw "Timed out waiting for $what."
}
function Ready([string]$phase) {
    foreach ($beat in @(Events $phase | Where-Object kind -eq heartbeat)) {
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
function Remove-FixtureEntry([string]$path) {
    $p = [IO.Path]::GetFullPath($path)
    if (!(@($store,$runtimeDir,$cuaDir) | Where-Object { $p -ieq $_ -or $p.StartsWith($_ + '\',[StringComparison]::OrdinalIgnoreCase) })) {
        throw 'Unexpected module fixture path.'
    }
    if (!(Test-Path -LiteralPath $p)) { return }
    $entry = Get-Item -Force -LiteralPath $p
    if (!$entry.PSIsContainer) {
        try { [IO.File]::Delete($p) } catch { Write-ModuleFileUsers $p; throw }
        return
    }
    if (!($entry.Attributes -band [IO.FileAttributes]::ReparsePoint)) {
        foreach ($child in [IO.Directory]::EnumerateFileSystemEntries($p)) { Remove-FixtureEntry $child }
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
function Msi([string[]]$arguments) {
    $process = Start-Process -FilePath "$env:SystemRoot\System32\msiexec.exe" -ArgumentList $arguments -Wait -PassThru -WindowStyle Hidden
    if ($process.ExitCode -ne 0) { throw "Expected MSI $($arguments[0]) exit 0 without a restart. Observed $($process.ExitCode)." }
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
function Test-BlockedFallback([string]$phase) {
    Set-Phase $phase
    Start-Service EightWestAgent
    Wait-Proof "blocked heartbeats and live bundled terminal in $phase" {
        (Saw-State $phase execution blocked store_acl) -and (Saw-State $phase computer_use blocked store_acl) -and
            @(Events $phase | Where-Object kind -eq terminal_poll).Count
    }
    Test-InstalledRuntimes $executionBundle $cuaBundle
    if (@(Events $phase | Where-Object kind -eq module).Count) { throw "Blocked store requested a module in $phase." }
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
    Msi @('/i',('"{0}"' -f $msi),'/qn','/norestart',"PORTAL=https://127.0.0.1:$port",('ENROLLKEY=' + $fixtureEnrollment))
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
$msi = Join-Path $root 'bundled.msi'
$build = Join-Path $root 'build'
$fixtureEnrollment = [guid]::NewGuid().ToString('N')
$port = 0
try {
    Initialize-ModuleFileDiagnostics
    foreach ($project in @('EightWestAgent','WestyDesktop','EndpointRuntime.Tests','WestyDesktop.Windows.Tests')) {
        dotnet build (Join-Path $repo "agent/$project/$project.csproj") -c Release --artifacts-path $build --nologo
        if ($LASTEXITCODE) { throw "$project build failed." }
    }
    $executionPin = Get-Content -Raw (Join-Path $repo 'agent/EndpointRuntime/runtime.json') | ConvertFrom-Json
    $cuaPin = Get-Content -Raw (Join-Path $repo 'agent/CuaRuntime/runtime.json') | ConvertFrom-Json
    $executionSource = & (Join-Path $repo 'agent/EndpointRuntime/Fetch-Runtime.ps1') -Destination (Join-Path $root 'execution')
    $cuaSource = & (Join-Path $repo 'agent/CuaRuntime/Fetch-Runtime.ps1') -Destination (Join-Path $root 'cua')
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
    $bound = Join-Path $build 'bin/EightWestAgent/release'
    # Same inert, unsigned remote-support fixture as the upgrade proof. RustDesk trust stays enabled.
    Copy-Item -LiteralPath (Join-Path $bound 'EightWestAgent.exe') -Destination (Join-Path $bound 'rustdesk-setup.exe')
    wix build -arch x64 (Join-Path $repo 'agent/installer/Product.wxs') -ext WixToolset.Util.wixext -d BundleRustDesk=1 `
        -d "RuntimeBin=$root/execution" -d "CuaBin=$root/cua" -d "WestyBin=$build/bin/WestyDesktop/release" -b $bound -o $msi
    if ($LASTEXITCODE) { throw 'Bundled N MSI build failed.' }
    & (Join-Path $repo 'agent/Test-MilepostMsi.ps1') -MsiPath $msi -ExpectedVersion '1.28.0.0'
    $executionStore = Join-Path $moduleDir "$($executionPin.release)\$($executionPin.filename)"
    $cuaStore = Join-Path $store "computer_use\$($cuaPin.release)\$($cuaPin.filename)"
    $executionBundle = Join-Path $install 'Runtime\codex.exe'
    $cuaBundle = Join-Path $install 'Cua\cua-driver.exe'
    Set-Phase 'bundled'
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
    Install-ProductFixture
    Wait-Proof 'both adopted modules and the verified service peer' { (Ready bundled) -and @(Events bundled | Where-Object kind -eq terminal_poll).Count }
    if (@(Events bundled | Where-Object kind -eq module).Count) { throw 'Bundled adoption contacted the module endpoint.' }
    Same-File $executionStore $executionBundle; Same-File $cuaStore $cuaBundle
    Test-InstalledRuntimes $executionStore $cuaStore

    Stop-ProductService
    $admins = [Security.Principal.SecurityIdentifier]::new('S-1-5-32-544')
    foreach ($file in @($executionStore,$cuaStore)) {
        Remove-FixtureEntry $file
        [IO.File]::WriteAllText($file,'damaged store fixture')
        Set-FixtureOwner $file $admins
    }
    Set-Phase 'repair'; Start-Service EightWestAgent
    Wait-Proof 'local repair without a download or one-hour integrity wait' { Ready repair }
    Same-File $executionStore $executionBundle; Same-File $cuaStore $cuaBundle
    if (@(Events repair | Where-Object kind -eq module).Count) { throw 'Local repair downloaded a module.' }
    Stop-ProductService
    foreach ($directory in @($store,$runtimeDir,$cuaDir)) {
        Remove-FixtureEntry $directory
        if (Test-Path -LiteralPath $directory) { throw "Fixture directory remains before fetch: $directory" }
    }
    Set-Phase 'fetch'; Start-Service EightWestAgent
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
    if ((Test-Path -LiteralPath $runtimeDir) -or (Test-Path -LiteralPath $cuaDir)) { throw 'A bundled folder reappeared during the store-only fetch.' }
    Test-InstalledRuntimes $executionStore $cuaStore
    try { $writer = [IO.File]::OpenWrite($executionStore); $writer.Dispose(); throw 'Service has no execution image lease.' }
    catch [IO.IOException] { if (($_.Exception.GetBaseException().HResult -band 65535) -ne 32) { throw } }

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
    Stop-ProductService
    Unregister-Event -SourceIdentifier $eventId; $subscription = $false
    Remove-FixtureEntry $store
    [void][IO.Directory]::CreateDirectory($runtimeDir)
    [void][IO.Directory]::CreateDirectory($cuaDir)
    Copy-Item -LiteralPath $executionSource -Destination $executionBundle
    Copy-Item -LiteralPath $cuaSource -Destination $cuaBundle
    # A non-machine owner prevents hard-link adoption even if the store is absent.
    $runnerSid = [Security.Principal.WindowsIdentity]::GetCurrent().User
    if ($runnerSid.Value -in @('S-1-5-18','S-1-5-32-544','S-1-5-80-956008885-3418522649-1831038044-1853292631-2271478464')) {
        throw 'The bundled-owner case requires the disposable runner user SID.'
    }
    foreach ($file in @($executionBundle,$cuaBundle)) { Set-FixtureOwner $file $admins }
    foreach ($directory in @($runtimeDir,$cuaDir)) {
        Set-FixtureOwner $directory $runnerSid
    }
    Test-InstalledRuntimes $executionBundle $cuaBundle
    Test-BlockedFallback 'bundle-owner'
    if ((Test-Path -LiteralPath $executionStore) -or (Test-Path -LiteralPath $cuaStore)) { throw 'A bundle with an unexpected owner was adopted.' }
    foreach ($directory in @($runtimeDir,$cuaDir)) { Set-FixtureOwner $directory $admins }
    Remove-FixtureEntry $store
    [void][IO.Directory]::CreateDirectory($store)
    Set-FixtureOwner $store $admins
    [IO.File]::WriteAllText((Join-Path $canary 'keep.txt'),'canary')
    $canaryId = Get-ModuleFileIdentity (Join-Path $canary 'keep.txt')
    foreach ($directory in @($moduleDir,$cuaModuleDir)) { New-Item -ItemType Junction -Path $directory -Target $canary | Out-Null }
    Test-BlockedFallback 'junction'
    Assert-Canary
    foreach ($directory in @($moduleDir,$cuaModuleDir)) {
        Remove-FixtureEntry $directory
        [void][IO.Directory]::CreateDirectory($directory)
        Set-FixtureOwner $directory $admins
        $acl = Get-Acl -LiteralPath $directory
        $acl.AddAccessRule([Security.AccessControl.FileSystemAccessRule]::new([Security.Principal.SecurityIdentifier]::new('S-1-5-32-545'),'Modify','Allow'))
        Set-Acl -LiteralPath $directory -AclObject $acl
    }
    Test-BlockedFallback 'acl'
    foreach ($directory in @($moduleDir,$cuaModuleDir)) {
        if (@([IO.Directory]::GetFileSystemEntries($directory)).Count) { throw 'Service wrote beneath an unprotected directory.' }
    }
    Assert-Canary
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
            Same-File $executionStore $executionBundle
            Same-File $cuaStore $cuaBundle
            if ($case -eq 'junction') {
                $link = Join-Path $store 'uninstall-link'
                New-Item -ItemType Junction -Path $link -Target $canary | Out-Null
            }
            Save-ServiceLog
            Msi @('/x',('"{0}"' -f $msi),'/qn','/norestart','/l*v!',('"{0}"' -f $uninstallLog))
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
        if ($subscription) { Unregister-Event -SourceIdentifier $eventId }
        try {
            if (Test-Path -LiteralPath (Join-Path $state 'agent.log')) { Save-ServiceLog }
        }
        finally { if ($installed) { Msi @('/x',('"{0}"' -f $msi),'/qn','/norestart') } }
    }
    finally {
        if ($portal -and !$portal.HasExited) { $portal.Kill(); $portal.WaitForExit() }
        if (Test-Path -LiteralPath $eventsFile) { Copy-Item -LiteralPath $eventsFile -Destination $evidence }
        [IO.File]::Delete((Join-Path $root 'private.pem'))
        if ($cert) { Remove-Item -LiteralPath ('Cert:\LocalMachine\Root\' + $cert.Thumbprint) }
        if ($firewall -and !(Get-Service EightWestAgent -ErrorAction SilentlyContinue)) { Remove-NetFirewallRule -Name $rule }
    }
}
