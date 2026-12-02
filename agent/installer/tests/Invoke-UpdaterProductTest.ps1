[CmdletBinding()]
param()
$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest
if ($env:GITHUB_ACTIONS -ne 'true' -or $env:ImageOS -ne 'win22' -or !$env:RUNNER_TEMP) {
    throw 'This install proof requires a disposable GitHub windows-2022 runner.'
}
$repo = (Resolve-Path (Join-Path $PSScriptRoot '../../..')).Path
$root = [IO.Directory]::CreateDirectory((Join-Path $env:RUNNER_TEMP ('mpu-' + [guid]::NewGuid().ToString('N').Substring(0,12)))).FullName
$vendor = [IO.Path]::GetFullPath((Join-Path $env:ProgramData '8WestIT'))
$statePath = Join-Path $vendor 'Agent/state.json'
$cache = Join-Path $vendor 'InstallerCache'
$install = Join-Path ([Environment]::GetFolderPath('ProgramFiles')) '8 West IT/Agent'
$exe = Join-Path $install 'EightWestAgent.exe'
$reg = 'HKLM:\SOFTWARE\8WestIT\Agent'
$rule = 'Milepost-Updater-' + [guid]::NewGuid().ToString('N')
if ((Test-Path -LiteralPath $vendor) -or (Test-Path -LiteralPath $install) -or (Test-Path -LiteralPath $reg) -or (Get-Service EightWestAgent -ErrorAction SilentlyContinue)) {
    throw 'An empty machine is required for these installations.'
}
. (Join-Path $PSScriptRoot 'UpdaterTestEvidence.ps1')
. (Join-Path $PSScriptRoot 'New-UpdaterTestMedia.ps1')
. (Join-Path $PSScriptRoot 'HistoricalUpdaterProof.ps1')
$scheduler = New-Object -ComObject Schedule.Service
$scheduler.Connect()
$folder = $scheduler.GetFolder('\')
$update = 'EightWestAgentUpdate'
$heal = 'EightWestAgentSelfHeal'
if ((Lookup $update) -or (Lookup $heal)) { throw 'A fixture task name already exists.' }
$proofLog = 'Microsoft-Windows-TaskScheduler/Operational'
& wevtutil sl $proofLog /e:true
if ($LASTEXITCODE) { throw 'Task Scheduler history is required.' }
$project = [xml](Get-Content -Raw (Join-Path $repo 'agent/EightWestAgent/EightWestAgent.csproj'))
$baseVersion = [version]$project.SelectSingleNode('/Project/PropertyGroup/Version').InnerText
$versionB = "$($baseVersion.Major).$($baseVersion.Minor).$($baseVersion.Build+1)"
$versionC = "$($baseVersion.Major).$($baseVersion.Minor).$($baseVersion.Build+2)"
$legacyVersion = "$($baseVersion.Major).$($baseVersion.Minor).$($baseVersion.Build+3)"
$blockedAddresses = @('0.0.0.0-127.0.0.0','127.0.0.2-255.255.255.255','::2-ffff:ffff:ffff:ffff:ffff:ffff:ffff:ffff')
$signerParameters = @{ CertStoreLocation='Cert:\CurrentUser\My'; KeyExportPolicy='NonExportable'; NotAfter=(Get-Date).AddDays(2) }
$kits = Join-Path ([Environment]::GetFolderPath('ProgramFilesX86')) 'Windows Kits/10/bin'
$signTool = (Get-ChildItem -Path "$kits/*/x64/signtool.exe" | Sort-Object FullName -Descending | Select-Object -First 1).FullName
$enrollment = [guid]::NewGuid().ToString('N') + [guid]::NewGuid().ToString('N')
$goodSigner = $null; $otherSigner = $null; $tls = $null; $portal = $null; $watch = $null
$installed = $false; $firewall = $false; $parkMsiBuilt = $false
try {
    $goodSigner = New-TestSigner 'release'
    $otherSigner = New-TestSigner 'other'
    Build-UpdaterMedia
    & openssl req -x509 -newkey rsa:2048 -nodes -sha256 -days 1 -subj /CN=localhost -addext 'subjectAltName=IP:127.0.0.1' `
        -keyout (Join-Path $root 'tls-key.pem') -out (Join-Path $root 'tls.pem') 2>$null
    if ($LASTEXITCODE) { throw 'Could not create the loopback TLS certificate.' }
    $tls = Import-Certificate -FilePath (Join-Path $root 'tls.pem') -CertStoreLocation Cert:\LocalMachine\Root
    Phase park
    $fixture = Join-Path $PSScriptRoot 'updater_test_portal.py'
    $portal = Start-Process python -ArgumentList @('-B',('"{0}"' -f $fixture),('"{0}"' -f $root)) -WindowStyle Hidden -PassThru
    Wait-For 'loopback HTTPS' { Test-Path -LiteralPath (Join-Path $root 'port') } 30
    $port = [int][IO.File]::ReadAllText((Join-Path $root 'port'))
    New-NetFirewallRule -Name $rule -DisplayName $rule -Direction Outbound -Action Block -Program $exe `
        -RemoteAddress $blockedAddresses -Profile Any | Out-Null
    $firewall = $true
    Test-ParkedAgent
    Test-OldUpdater | Out-Host
    $oldReceipt = ZeroReceipt $versionB
    # The 1.28.0 updater created scripts. Observe file creation from the first S6 update onward.
    $watch = [UpdaterFileWitness]::new($env:ProgramData, $vendor)
    $priorDirs = @(Dirs | ForEach-Object FullName)
    Phase interrupt
    Wait-For 'partial C transfer by B' {
        $new = @(Dirs | Where-Object FullName -notin $priorDirs)
        $new.Count -eq 1 -and [IO.File]::Exists((Join-Path $new[0].FullName 'download.msi')) -and
            (Get-Item -LiteralPath (Join-Path $new[0].FullName 'download.msi')).Length -gt 0
    } 420
    $partial = @(Dirs | Where-Object FullName -notin $priorDirs)[0].FullName
    Stop-Service EightWestAgent
    if ((Field (State) VerifyFailCount) -gt 0) { throw "P2 service stop recorded a failure. $(Observed)" }
    Phase upgrade
    Start-Service EightWestAgent
    Wait-For 'interrupted source removal' { !(Test-Path -LiteralPath $partial) } 90
    Wait-For 'complete slow transfer' { @(Events upgrade download_end).Count -eq 1 } 700
    Wait-For 'registered upgrade definition and recorded source' {
        $src = Field (State) LaunchedUpdateDirectory
        $task = Lookup $update
        if (!$src -or !$task) { return $false }
        # A finished old task can still occupy this name before the new one is registered.
        $command = ([xml]$task.Xml).Task.Actions.Exec.Command
        if ([IO.Path]::GetFileName($command) -ine 'msiexec.exe') { return $false }
        Assert-Task $task @('msiexec.exe') @(('/i "{0}" /qn /norestart' -f (Join-Path $src 'download.msi')))
        $script:upgradeSource = $src
        return $true
    } 120
    Wait-For 'running C, one exit-0 receipt and its repair source' {
        (Beat upgrade $versionC) -and (IsRunning) -and (ZeroReceipt $versionC) -and !(Lookup $update) -and
            (Field (State) RepairSourceDirectory) -ieq $upgradeSource -and [IO.File]::Exists((Join-Path $upgradeSource 'download.msi'))
    } 420
    $remainingReceipt = ZeroReceipt $versionB
    if (!$remainingReceipt -or $remainingReceipt.FullName -cne $oldReceipt.FullName -or
        $remainingReceipt.LastWriteTimeUtc -ne $oldReceipt.LastWriteTimeUtc) { throw "P0 old receipt changed during B to C. $(Observed)" }
    $began = @(Events upgrade download)
    $ended = @(Events upgrade download_end)
    if ($began.Count -ne 1 -or $ended.Count -ne 1 -or !$began[0].authorized -or ($ended[0].at - $began[0].at) -lt 180) {
        $starts = ($began | ForEach-Object at) -join ','
        $ends = ($ended | ForEach-Object at) -join ','
        throw "P1 transfer starts=[$starts], ends=[$ends]. $(Observed)"
    }
    $times = @($began[0].at) + @(Events upgrade heartbeat | Where-Object { $_.version -ceq $versionB -and $_.at -gt $began[0].at -and $_.at -lt $ended[0].at } |
        ForEach-Object at) + @($ended[0].at)
    for ($i=1; $i -lt $times.Count; $i++) {
        $gap = $times[$i] - $times[$i-1]
        if ($gap -gt 60) { throw "P1 B heartbeat gap was $gap seconds, limit 60. $(Observed)" }
    }
    Write-Host "PASS P1/P2. B recovered the interrupted transfer, sent $($times.Count-2) heartbeats during download and updated to C ($versionC), exit 0."

    Fresh-Data
    Phase stop
    Install-Fixture 'baseline.msi'
    Wait-For 'a refused enrollment' { @(Events stop enroll).Count -gt 0 }
    Start-Sleep -Seconds 360
    $rows = @(Events stop enroll)
    $st = State
    $aware = $rows.Count -gt 0 -and (Field $rows[0] aware)
    $validFingerprint = (Field $st EnrollStopFingerprint) -cmatch '^[a-f0-9]{16}$'
    try { $untilUtc = ([datetime](Field $st EnrollStopUntilUtc)).ToUniversalTime() }
    catch { $untilUtc = [datetime]::MinValue }
    $savedKey = [IO.File]::Exists($statePath) -and [IO.File]::ReadAllText($statePath).Contains($enrollment)
    if ($rows.Count -ne 1 -or !$aware -or !(IsRunning) -or !$validFingerprint -or $untilUtc -lt [datetime]::UtcNow.AddDays(2) -or $savedKey) {
        throw "P6 enrollments=$($rows.Count), stop-aware=$aware, valid fingerprint=$validFingerprint, until=$($untilUtc.ToString('o')), key present=$savedKey. $(Observed)"
    }
    Phase rekey
    Set-ItemProperty -LiteralPath $reg -Name EnrollKey -Value ([guid]::NewGuid().ToString('N') + [guid]::NewGuid().ToString('N'))
    $rekey = [Diagnostics.Stopwatch]::StartNew()
    Restart-Service EightWestAgent
    Wait-For 'enrollment with the changed key' { @(Events rekey enroll | Where-Object changed).Count -gt 0 } 60
    if ($rekey.Elapsed.TotalSeconds -gt 60) { throw "P6 re-enrollment took $($rekey.Elapsed.TotalSeconds) seconds." }
    Wait-For 'version B after re-key' { Beat rekey $versionB }
    Write-Host 'PASS P6. One request in six minutes and a successful re-key.'

    $from = Get-Date
    $failures = 0
    foreach ($stage in 'legacy','other','unsigned') {
        Phase $stage
        if ($stage -eq 'legacy') {
            Wait-For 'two answered heartbeats without a package' { @(Events legacy heartbeat).Count -ge 2 }
            if (@(Events legacy download).Count -or (Field (State) VerifyFailCount) -gt 0) { throw "The four-field case must run with no download and a clear back-off. $(Observed)" }
        } else {
            $failures++
            Wait-For "a rejected $stage MSI" {
                $state = State
                $state -and $state.VerifyFailCount -eq $failures -and
                    @(Events $stage download_end).Count -eq 1 -and @(Dirs).Count -eq 0
            } 540
        }
        if (!(Beat $stage $versionB) -or @(Events $stage heartbeat | Where-Object version -cne $versionB).Count -or
            !(IsRunning) -or @(Dirs).Count -or (Lookup $update) -or @(TaskEvents $from $update @(106,140)).Count) { throw "P5 failed for $stage. $(Observed)" }
        Write-Host "PASS P5 $stage."
    }

    Phase selfheal
    $oldImage = Join-Path $install 'EightWestAgent.s6-running'
    [IO.File]::Move($exe, $oldImage)
    Copy-Item -LiteralPath (Join-Path $root 'C/EightWestAgent.exe') -Destination $exe
    Wait-For 'the self-heal task' {
        $task = Lookup $heal
        if (!$task) { return $false }
        Assert-Task $task @('net.exe','net.exe') @('stop EightWestAgent','start EightWestAgent')
        return $true
    } 420
    Wait-For 'version C after service restart' { (Beat selfheal $versionC) -and (IsRunning) }
    if (!@(TaskEvents $from $heal @(100)).Count) { throw "P7 self-heal starts=0. $(Observed)" }
    Wait-For 'self-heal actions finished' { $task = Lookup $heal; !$task -or $task.State -in 1,3 }
    if (Lookup $heal) { Restart-Service EightWestAgent }
    Wait-For 'finished self-heal task removed on startup' { !(Lookup $heal) -and (IsRunning) }
    [IO.File]::Delete($oldImage)
    Write-Host "PASS P7. The two-action task restarted the service into $versionC and was removed."

    Fresh-Data
    Phase rollback
    $rollbackSince = Get-Date
    Install-Fixture 'baseline.msi'
    Wait-For 'rollback installer launch' { (Lookup $update) -or @(TaskEvents $rollbackSince $update @(100)).Count } 420
    Wait-For 'rollback receipt and source removal' {
        $code = Receipt $versionC
        (Beat rollback $versionB) -and (IsRunning) -and $code -is [long] -and $code -notin 0,3010 -and
            !(Lookup $update) -and @(Dirs).Count -eq 0
    } 420
    $before = @(Events rollback heartbeat).Count
    Start-Sleep -Seconds 600
    if (@(Events rollback heartbeat).Count -le $before -or @(Events rollback download).Count -ne 1 -or
        @(Events rollback heartbeat | Where-Object version -cne $versionB).Count) { throw "P4 rollback service or retry result changed. $(Observed)" }
    Write-Host "PASS P4. MSI exit $(Receipt $versionC), continued B heartbeats and one download in ten minutes."
    if ($watch.Failure) { throw $watch.Failure }
}
finally {
    try { Remove-Product }
    finally {
        if ($watch) { $watch.Dispose() }
        if ($portal -and !$portal.HasExited) { $portal.Kill(); $portal.WaitForExit() }
        if ($firewall -and !(Get-Service EightWestAgent -ErrorAction SilentlyContinue)) { Remove-NetFirewallRule -Name $rule }
        foreach ($cert in @($tls,$goodSigner,$otherSigner)) {
            if ($cert) { Remove-Item -LiteralPath ('Cert:\LocalMachine\Root\' + $cert.Thumbprint) -ErrorAction SilentlyContinue }
        }
        foreach ($cert in @($goodSigner,$otherSigner)) {
            if ($cert) { Remove-Item -LiteralPath ('Cert:\CurrentUser\My\' + $cert.Thumbprint) -DeleteKey -ErrorAction SilentlyContinue }
        }
        [IO.File]::Delete((Join-Path $root 'tls-key.pem'))
    }
}
