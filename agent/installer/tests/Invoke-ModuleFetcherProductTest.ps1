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
        foreach ($line in [IO.File]::ReadAllLines($eventsFile)) {
            if (!$line.TrimEnd().EndsWith('}')) { continue }
            $event = $line | ConvertFrom-Json
            if ($event.phase -ceq $phase) { $event }
        }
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
    if ($p -ine $store -and !$p.StartsWith($store + '\',[StringComparison]::OrdinalIgnoreCase)) { throw 'Unexpected module fixture path.' }
    if (!(Test-Path -LiteralPath $p)) { return }
    $entry = Get-Item -Force -LiteralPath $p
    if (!$entry.PSIsContainer) { [IO.File]::Delete($p); return }
    if (!($entry.Attributes -band [IO.FileAttributes]::ReparsePoint)) {
        foreach ($child in [IO.Directory]::EnumerateFileSystemEntries($p)) { Remove-FixtureEntry $child }
    }
    [IO.Directory]::Delete($p,$false)
}
function Msi([string[]]$arguments) {
    $process = Start-Process -FilePath "$env:SystemRoot\System32\msiexec.exe" -ArgumentList $arguments -Wait -PassThru -WindowStyle Hidden
    if ($process.ExitCode -ne 0) { throw "Installer returned $($process.ExitCode)." }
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
function Store-Checks {
    & (Join-Path $repo 'agent/EndpointRuntime/Test-Runtime.ps1') -Path $executionStore | Out-Null
    & (Join-Path $repo 'agent/CuaRuntime/Test-Runtime.ps1') -Path $cuaStore | Out-Null
    & (Join-Path $build 'bin/EndpointRuntime.Tests/release/EndpointRuntime.Tests.exe') --module-image $executionStore
    if ($LASTEXITCODE) { throw 'Store executor failed its real initialization.' }
    & (Join-Path $build 'bin/WestyDesktop.Windows.Tests/release/WestyDesktop.Windows.Tests.exe') --module-image $cuaStore
    if ($LASTEXITCODE) { throw 'Store Cua image failed verification under a held lock.' }
}
function Same-File([string]$a,[string]$b) {
    $first = (& fsutil file queryfileid $a | Out-String).Trim()
    if ($LASTEXITCODE -or $first -notmatch '0x[0-9a-fA-F]+') { throw 'First NTFS file identity is unavailable.' }
    $id = $Matches[0]
    $second = (& fsutil file queryfileid $b | Out-String).Trim()
    if ($LASTEXITCODE -or $second -notmatch '0x[0-9a-fA-F]+' -or $id -ine $Matches[0] -or
        [IO.Path]::GetPathRoot($a) -ine [IO.Path]::GetPathRoot($b)) { throw 'The adopted names do not share a volume and file index.' }
}
$portal = $null; $cert = $null; $installed = $false; $firewall = $false; $subscription = $false
$msi = Join-Path $root 'bundled.msi'
$build = Join-Path $root 'build'
$port = 0
try {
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
    Msi @('/i',('"{0}"' -f $msi),'/qn','/norestart',"PORTAL=https://127.0.0.1:$port",('ENROLLKEY=' + [guid]::NewGuid().ToString('N')))
    $installed = $true
    Wait-Proof 'both adopted modules and the verified service peer' { (Ready bundled) -and @(Events bundled | Where-Object kind -eq terminal_poll).Count }
    if (@(Events bundled | Where-Object kind -eq module).Count) { throw 'Bundled adoption contacted the module endpoint.' }
    Same-File $executionStore $executionBundle; Same-File $cuaStore $cuaBundle; Store-Checks

    Stop-Service EightWestAgent
    Remove-FixtureEntry $store
    [IO.File]::Delete($executionBundle); [IO.File]::Delete($cuaBundle)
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
    for ($i=1; $i -lt $beats.Count; $i++) { if ($beats[$i].at - $beats[$i-1].at -gt 120) { throw 'Gap exceeded two heartbeat intervals.' } }
    Store-Checks
    try { $writer = [IO.File]::OpenWrite($executionStore); $writer.Dispose(); throw 'Service has no execution image lease.' }
    catch [IO.IOException] { if (($_.Exception.GetBaseException().HResult -band 65535) -ne 32) { throw } }

    Stop-Service EightWestAgent; Remove-FixtureEntry $store
    $eventId = 'MilepostRuntimeStart-' + [guid]::NewGuid().ToString('N')
    Register-CimIndicationEvent -Namespace root/cimv2 -Query "SELECT * FROM Win32_ProcessStartTrace WHERE ProcessName='codex.exe' OR ProcessName='cua-driver.exe'" -SourceIdentifier $eventId | Out-Null
    $subscription = $true
    Set-Phase 'tamper'; Start-Service EightWestAgent
    Wait-Proof 'both tampered files refused' { (Saw-State tamper execution failed hash_mismatch) -and (Saw-State tamper computer_use failed hash_mismatch) }
    foreach ($path in @($executionStore,$cuaStore)) {
        if ((Test-Path -LiteralPath $path) -or (Test-Path -LiteralPath ($path+'.part'))) { throw 'Tampered content survived.' }
    }
    if (@(Get-Event -SourceIdentifier $eventId -ErrorAction SilentlyContinue).Count -or @(Events tamper | Where-Object kind -eq terminal_poll).Count) { throw 'Tampered phase started or advertised a runtime.' }
    Stop-Service EightWestAgent; Remove-FixtureEntry $moduleDir
    [IO.File]::WriteAllText((Join-Path $canary 'keep.txt'),'canary')
    New-Item -ItemType Junction -Path $moduleDir -Target $canary | Out-Null
    Set-Phase 'junction'; Start-Service EightWestAgent
    Wait-Proof 'junction blocked' { Saw-State junction execution blocked store_acl }
    if (@([IO.Directory]::GetFileSystemEntries($canary)).Count -ne 1 -or [IO.File]::ReadAllText((Join-Path $canary 'keep.txt')) -cne 'canary') { throw 'Junction target changed.' }
    Stop-Service EightWestAgent; [IO.Directory]::Delete($moduleDir,$false)
    [void][IO.Directory]::CreateDirectory($moduleDir)
    $acl = Get-Acl -LiteralPath $moduleDir
    $acl.AddAccessRule([Security.AccessControl.FileSystemAccessRule]::new([Security.Principal.SecurityIdentifier]::new('S-1-5-32-545'),'Modify','Allow'))
    Set-Acl -LiteralPath $moduleDir -AclObject $acl
    Set-Phase 'acl'; Start-Service EightWestAgent
    Wait-Proof 'Users-modify ACL blocked' { Saw-State acl execution blocked store_acl }
    if (@([IO.Directory]::GetFileSystemEntries($moduleDir)).Count) { throw 'Service wrote beneath an unprotected directory.' }
    Stop-Service EightWestAgent
    # Keep a real junction in the tree during uninstall to test WiX's removal as well.
    New-Item -ItemType Junction -Path (Join-Path $store 'uninstall-link') -Target $canary | Out-Null
    Save-ServiceLog
    Msi @('/x',('"{0}"' -f $msi),'/qn','/norestart'); $installed = $false
    if ((Test-Path -LiteralPath $install) -or [IO.File]::ReadAllText((Join-Path $canary 'keep.txt')) -cne 'canary') { throw 'Uninstall containment or cleanup failed.' }
}
finally {
    try {
        if ($subscription) { Unregister-Event -SourceIdentifier $eventId }
        try {
            if (!(Test-Path -LiteralPath (Join-Path $evidence 'agent.log')) -and (Test-Path -LiteralPath (Join-Path $state 'agent.log'))) { Save-ServiceLog }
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
