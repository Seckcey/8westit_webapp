# Installed-agent proofs run only through Invoke-UpdaterProductTest on a clean runner.
function Start-StandardUserTask {
    $password = ConvertTo-SecureString ([guid]::NewGuid().ToString('N') + '!Aa7') -AsPlainText -Force
    $script:fixtureUser = New-LocalUser -Name ('mpu' + [guid]::NewGuid().ToString('N').Substring(0,12)) -Password $password
    $account = "$env:COMPUTERNAME\$($fixtureUser.Name)"
    if ($fixtureUser.SID.Value -notin @(Get-LocalGroupMember -SID 'S-1-5-32-545' | ForEach-Object { $_.SID.Value })) {
        Add-LocalGroupMember -SID 'S-1-5-32-545' -Member $fixtureUser
    }
    $admins = @(Get-LocalGroupMember -SID 'S-1-5-32-544' | ForEach-Object { $_.SID.Value })
    if ($fixtureUser.SID.Value -in $admins) { throw 'The fixture user is an administrator.' }
    $prior = Lookup $update
    if ($prior -and $prior.State -notin 1,3) { throw 'The previous installer has not finished.' }
    $principal = New-ScheduledTaskPrincipal -UserId $account -LogonType S4U -RunLevel Limited
    $action = New-ScheduledTaskAction -Execute (Join-Path ([Environment]::SystemDirectory) 'WindowsPowerShell/v1.0/powershell.exe') -Argument '-NoProfile -NonInteractive -Command "Start-Sleep -Seconds 2700"'
    $null = Register-ScheduledTask -TaskName $update -Action $action -Principal $principal -Force
    Start-ScheduledTask -TaskName $update
    Wait-For 'the standard user task running before the C offer' {
        $t = Lookup $update
        if (!$t -or $t.State -ne 4) { return $false }
        $id = $t.Definition.Principal.UserId
        if ($id -ne $fixtureUser.SID.Value -and ([Security.Principal.NTAccount]$id).Translate([Security.Principal.SecurityIdentifier]).Value -ne $fixtureUser.SID.Value) { return $false }
        $instances = @($t.GetInstances(0) | ForEach-Object InstanceGuid)
        if ($instances.Count -ne 1 -or !$instances[0]) { return $false }
        $script:fixtureInstance = $instances[0]
        return $true
    } 30
}
function Test-NewUpdater($oldReceipt) {
    $priorDirs = @(Dirs | ForEach-Object FullName)
    Start-StandardUserTask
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
    $definitionError = $null
    try {
        Wait-For 'registered upgrade definition and recorded source' {
            $src = Field (State) LaunchedUpdateDirectory
            $task = Lookup $update
            if (!$src -or !$task) { return $false }
            $command = ([xml]$task.Xml).Task.Actions.Exec.Command
            if ([IO.Path]::GetFileName($command) -ine 'msiexec.exe') { return $false }
            $script:upgradeSource = $src
            Assert-Task $task @('msiexec.exe') @(('/i "{0}" /qn /norestart' -f (Join-Path $src 'download.msi')))
            return $true
        } 120
    } catch { $definitionError = $_.Exception.Message }
    Wait-For 'C sending an authenticated heartbeat after the interrupted transfer' { (Beat upgrade $versionC) -and (IsRunning) } 420
    Pass-Proof P2 'B removed the partial download and completed the retry into C.'
    if ($definitionError) { throw $definitionError }
    Wait-For 'one C exit-0 receipt, task cleanup and the retained repair source' {
        (ZeroReceipt $versionC) -and !(Lookup $update) -and (Field (State) RepairSourceDirectory) -ieq $upgradeSource -and
            [IO.File]::Exists((Join-Path $upgradeSource 'download.msi'))
    } 120
    if ($fixtureInstance -in @($scheduler.GetRunningTasks(1) | ForEach-Object InstanceGuid)) {
        throw "P1 the standard user's original task instance still runs. $(Observed)"
    }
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
    Pass-Proof P1 "B replaced the standard user's task, sent $($times.Count-2) heartbeats during transfer, and updated to C ($versionC), exit 0."
    if ($oldReceipt) {
        $remainingReceipt = ZeroReceipt $versionB
        if (!$remainingReceipt -or $remainingReceipt.FullName -cne $oldReceipt.FullName -or
            $remainingReceipt.LastWriteTimeUtc -ne $oldReceipt.LastWriteTimeUtc) {
            $passed.Remove('P0')
            [IO.File]::Delete((Join-Path $root 'P0.pass'))
            throw "P0 old receipt changed during B to C. $(Observed)"
        }
    }
}

function Test-EnrollmentStop {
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
    Set-ItemProperty -LiteralPath $reg -Name EnrollKey -Value $replacementKey
    $rekey = [Diagnostics.Stopwatch]::StartNew()
    Restart-Service EightWestAgent
    Wait-For 'enrollment with the changed key' { @(Events rekey enroll | Where-Object changed).Count -gt 0 } 60
    if ($rekey.Elapsed.TotalSeconds -gt 60) { throw "P6 re-enrollment took $($rekey.Elapsed.TotalSeconds) seconds." }
    Wait-For 'version B after re-key' { Beat rekey $versionB }
    Pass-Proof P6 'One request in six minutes and a successful re-key.'
}

function Test-RefusedPackages {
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
        Write-Host "Verified P5 $stage."
    }
    Pass-Proof P5 'All three offers were refused and B stayed running.'
}

function Test-SelfHeal {
    $from = Get-Date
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
    Pass-Proof P7 "The two-action task restarted the service into $versionC and was removed."
}

function Test-Rollback {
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
    Pass-Proof P4 "MSI exit $(Receipt $versionC), continued B heartbeats and one download in ten minutes."
}
