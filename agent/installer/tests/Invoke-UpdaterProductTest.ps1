[CmdletBinding()]
param()
$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest
if ($env:GITHUB_ACTIONS -ne 'true' -or $env:ImageOS -ne 'win22' -or !$env:RUNNER_TEMP) {
    throw 'This install proof requires a disposable GitHub windows-2022 runner.'
}
$repo = (Resolve-Path (Join-Path $PSScriptRoot '../../..')).Path
$root = [IO.Directory]::CreateDirectory((Join-Path $env:RUNNER_TEMP ('milepost-updater-' + [guid]::NewGuid().ToString('N')))).FullName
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
$versionA = $baseVersion.ToString(3)
$versionB = "$($baseVersion.Major).$($baseVersion.Minor).$($baseVersion.Build+1)"
$legacyVersion = "$($baseVersion.Major).$($baseVersion.Minor).$($baseVersion.Build+2)"
$signerParameters = @{ CertStoreLocation='Cert:\CurrentUser\My'; KeyExportPolicy='NonExportable'; NotAfter=(Get-Date).AddDays(2) }
$kits = Join-Path ([Environment]::GetFolderPath('ProgramFilesX86')) 'Windows Kits/10/bin'
$signTool = (Get-ChildItem -Path "$kits/*/x64/signtool.exe" | Sort-Object FullName -Descending | Select-Object -First 1).FullName
$enrollment = [guid]::NewGuid().ToString('N') + [guid]::NewGuid().ToString('N')
$goodSigner = $null; $otherSigner = $null; $tls = $null; $portal = $null; $watch = $null
$installed = $false; $firewall = $false
try {
    $goodSigner = New-TestSigner 'release'
    $otherSigner = New-TestSigner 'other'
    Build-UpdaterMedia
    & openssl req -x509 -newkey rsa:2048 -nodes -sha256 -days 1 -subj /CN=localhost -addext 'subjectAltName=IP:127.0.0.1' `
        -keyout (Join-Path $root 'tls-key.pem') -out (Join-Path $root 'tls.pem') 2>$null
    if ($LASTEXITCODE) { throw 'Could not create the loopback TLS certificate.' }
    $tls = Import-Certificate -FilePath (Join-Path $root 'tls.pem') -CertStoreLocation Cert:\LocalMachine\Root
    Phase stop
    $watch = [UpdaterFileWitness]::new($env:ProgramData, $vendor)
    $fixture = Join-Path $PSScriptRoot 'updater_test_portal.py'
    $portal = Start-Process python -ArgumentList @('-B',('"{0}"' -f $fixture),('"{0}"' -f $root)) -WindowStyle Hidden -PassThru
    Wait-For 'loopback HTTPS' { Test-Path -LiteralPath (Join-Path $root 'port') } 30
    $port = [int][IO.File]::ReadAllText((Join-Path $root 'port'))
    New-NetFirewallRule -Name $rule -DisplayName $rule -Direction Outbound -Action Block -Program $exe `
        -RemoteAddress @('0.0.0.0-127.0.0.0','127.0.0.2-255.255.255.255','::2-ffff:ffff:ffff:ffff:ffff:ffff:ffff:ffff') -Profile Any | Out-Null
    $firewall = $true
    Install-A
    Wait-For 'a refused enrollment' { @(Events stop enroll).Count -gt 0 }
    Start-Sleep -Seconds 360
    $rows = @(Events stop enroll)
    $st = State
    if ($rows.Count -ne 1 -or !$rows[0].aware -or !(IsRunning) -or $st.EnrollStopFingerprint -cnotmatch '^[a-f0-9]{16}$' -or
        ([datetime]$st.EnrollStopUntilUtc).ToUniversalTime() -lt [datetime]::UtcNow.AddDays(2) -or [IO.File]::ReadAllText($statePath).Contains($enrollment)) {
        throw 'P6 did not persist a key-free stop with exactly one request.'
    }
    Phase rekey
    Set-ItemProperty -LiteralPath $reg -Name EnrollKey -Value ([guid]::NewGuid().ToString('N') + [guid]::NewGuid().ToString('N'))
    $rekey = [Diagnostics.Stopwatch]::StartNew()
    Restart-Service EightWestAgent
    Wait-For 'enrollment with the changed key' { @(Events rekey enroll | Where-Object changed).Count -gt 0 } 60
    if ($rekey.Elapsed.TotalSeconds -gt 60) { throw 'Re-enrollment took over a minute.' }
    Wait-For 'version A after re-key' { Beat rekey $versionA }
    Write-Host 'PASS P6. One request in six minutes and a successful re-key.'

    $from = Get-Date
    $failures = 0
    foreach ($stage in 'other','unsigned','legacy') {
        Phase $stage
        if ($stage -eq 'legacy') {
            Wait-For 'two answered heartbeats without a package' { @(Events legacy heartbeat).Count -ge 2 }
            if (@(Events legacy download).Count) { throw 'The four-field offer caused a download.' }
        } else {
            $failures++
            Wait-For "a rejected $stage MSI" {
                $state = State
                $state -and $state.LastVerifyFailVersion -ceq $versionB -and $state.VerifyFailCount -eq $failures -and
                    @(Events $stage download_end).Count -eq 1 -and @(Dirs).Count -eq 0
            } 540
        }
        if (!(Beat $stage $versionA) -or @(Events $stage heartbeat | Where-Object version -cne $versionA).Count -or
            !(IsRunning) -or @(Dirs).Count -or (Lookup $update) -or @(TaskEvents $from $update @(106,140)).Count) { throw "P5 failed for $stage." }
        Write-Host "PASS P5 $stage."
    }

    Phase selfheal
    $oldImage = Join-Path $install 'EightWestAgent.s6-running'
    [IO.File]::Move($exe, $oldImage)
    Copy-Item -LiteralPath (Join-Path $root 'B/EightWestAgent.exe') -Destination $exe
    Wait-For 'the self-heal task' { $null -ne (Lookup $heal) } 420
    Assert-Task (Lookup $heal) @('net.exe','net.exe') @('stop EightWestAgent','start EightWestAgent')
    Wait-For 'version B after service restart' { (Beat selfheal $versionB) -and (IsRunning) }
    if (!@(TaskEvents $from $heal @(100)).Count) { throw 'Missing self-heal task start.' }
    [IO.File]::Delete($oldImage)
    Write-Host 'PASS P7. The service restarted through the two-action task and reported B.'

    Fresh-Data
    Phase rollback
    Install-A
    Wait-For 'rollback installer launch' { $null -ne (Lookup $update) } 420
    Wait-For 'rollback receipt and source removal' {
        $code = Receipt $versionB
        (Beat rollback $versionA) -and (IsRunning) -and $null -ne $code -and $code -notin 0,3010 -and
            !(Lookup $update) -and @(Dirs).Count -eq 0
    } 420
    $before = @(Events rollback heartbeat).Count
    Start-Sleep -Seconds 600
    if (@(Events rollback heartbeat).Count -le $before -or @(Events rollback download).Count -ne 1 -or
        @(Events rollback heartbeat | Where-Object version -cne $versionA).Count) { throw 'P4 rollback service or retry result changed.' }
    Write-Host "PASS P4. MSI exit $(Receipt $versionB), continued A heartbeats and one download in ten minutes."

    Fresh-Data
    Phase interrupt
    Install-A
    Wait-For 'partial transfer' {
        $dir = @(Dirs)
        $dir.Count -eq 1 -and [IO.File]::Exists((Join-Path $dir[0].FullName 'download.msi')) -and
            (Get-Item -LiteralPath (Join-Path $dir[0].FullName 'download.msi')).Length -gt 0
    } 420
    $partial = @(Dirs)[0].FullName
    Stop-Service EightWestAgent
    Phase upgrade
    Start-Service EightWestAgent
    Wait-For 'interrupted source removal' { !(Test-Path -LiteralPath $partial) } 90
    Wait-For 'complete slow transfer' { @(Events upgrade download_end).Count -eq 1 } 700
    Wait-For 'registered upgrade definition' { $null -ne (Lookup $update) } 120
    $src = (State).LaunchedUpdateDirectory
    Assert-Task (Lookup $update) @('msiexec.exe') @(('/i "{0}" /qn /norestart' -f (Join-Path $src 'download.msi')))
    Wait-For 'running version B, receipt and repair source' {
        $s = State
        (Beat upgrade $versionB) -and (IsRunning) -and (Receipt $versionB) -ceq 0 -and !(Lookup $update) -and
            $s.RepairSourceDirectory -ieq $src -and [IO.File]::Exists((Join-Path $src 'download.msi'))
    } 420
    $began = @(Events upgrade download)
    $ended = @(Events upgrade download_end)
    if ($began.Count -ne 1 -or !$began[0].authorized -or ($ended[0].at - $began[0].at) -lt 180) { throw 'P1 slow download duration or count failed.' }
    $times = @($began[0].at) + @(Events upgrade heartbeat | Where-Object { $_.at -gt $began[0].at -and $_.at -lt $ended[0].at } |
        ForEach-Object at) + @($ended[0].at)
    for ($i=1; $i -lt $times.Count; $i++) { if ($times[$i] - $times[$i-1] -gt 60) { throw 'Heartbeat gap exceeded two intervals.' } }
    if ($watch.Failure) { throw $watch.Failure }
    Write-Host "PASS P1/P2. The interrupted directory was removed. $($times.Count-2) heartbeats during the complete download, B running, MSI exit 0 and repair source retained."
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
