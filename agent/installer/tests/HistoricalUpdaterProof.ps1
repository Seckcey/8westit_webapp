# The old executables, their MSIs, and the portal all belong to this disposable runner.
function Park-ProcessId {
    if ($parkMsiBuilt) {
        $service = Get-CimInstance Win32_Service -Filter "Name='EightWestAgent'"
        if ($service -and $service.State -eq 'Running') { return $service.ProcessId }
    } elseif ($parkProcess -and !$parkProcess.HasExited) { return $parkProcess.Id }
    return 0
}

function Test-ParkedAgent {
    Phase park
    $parkExe = Join-Path $root 'Park/EightWestAgent.exe'
    $parkProcess = $null
    $consoleRule = $false
    try {
        if ($parkMsiBuilt) { Install-Fixture 'Park.msi' }
        else {
            New-NetFirewallRule -Name "$rule-Park" -DisplayName "$rule-Park" -Direction Outbound -Action Block -Program $parkExe `
                -RemoteAddress $blockedAddresses -Profile Any | Out-Null
            $consoleRule = $true
            $null = New-Item -Path $reg -Force
            Set-ItemProperty -LiteralPath $reg -Name PortalUrl -Value "https://127.0.0.1:$port"
            Set-ItemProperty -LiteralPath $reg -Name EnrollKey -Value $enrollment
            $parkProcess = Start-Process $parkExe -ArgumentList 'console' -WindowStyle Hidden -PassThru
        }
        Wait-For 'two park enrollments from agent 1.24.0' { @(Events park enroll).Count -ge 2 }
        $requests = @((Events park request) | ForEach-Object op)
        $enrolls = @(Events park enroll)
        $uid = $enrolls[0].uid
        $processIdBefore = Park-ProcessId
        if (($requests -join ',') -cne 'enroll,heartbeat,enroll' -or !$processIdBefore -or !$uid -or
            $enrolls.Count -ne 2 -or @($enrolls | Where-Object { $_.uid -cne $uid -or $_.version -cne '1.24.0' -or $_.aware }).Count -or
            (Field (State) AgentUid) -cne $uid) {
            throw "P8 first requests were [$($requests -join ', ')], process=$processIdBefore, UID matched=$((Field (State) AgentUid) -ceq $uid). $(Observed)"
        }
        Start-Sleep -Seconds 300
        $requests = @((Events park request) | ForEach-Object op)
        $s = State
        if (($requests -join ',') -cne 'enroll,heartbeat,enroll' -or (Park-ProcessId) -ne $processIdBefore -or
            (Field $s AgentUid) -cne $uid -or (Field $s AuthToken)) {
            throw "P8 after five minutes saw [$($requests -join ', ')], process=$(Park-ProcessId), expected=$processIdBefore, UID matched=$((Field $s AgentUid) -ceq $uid). $(Observed)"
        }
        Phase unpark
        if ($parkMsiBuilt) { Restart-Service EightWestAgent }
        else {
            $parkProcess.Kill(); $parkProcess.WaitForExit()
            $parkProcess = Start-Process $parkExe -ArgumentList 'console' -WindowStyle Hidden -PassThru
        }
        Wait-For '1.24.0 enrolling with the same UID, saving its token and sending an authenticated heartbeat' {
            $s = State
            @(Events unpark enroll | Where-Object uid -ceq $uid).Count -eq 1 -and (Field $s AgentUid) -ceq $uid -and
                (Field $s AuthToken) -and (Park-ProcessId) -gt 0 -and (Beat unpark '1.24.0')
        }
        Write-Host "PASS P8. Agent 1.24.0 ($($requests -join ', ')) kept its PID and UID for 300 seconds, then enrolled and sent an authenticated heartbeat."
    } finally {
        if ($parkProcess -and !$parkProcess.HasExited) { $parkProcess.Kill(); $parkProcess.WaitForExit() }
        if ($consoleRule) {
            Remove-NetFirewallRule -Name "$rule-Park"
            Remove-ItemProperty -LiteralPath $reg -Name PortalUrl,EnrollKey
        }
    }
    Fresh-Data
}

function Test-OldUpdater {
    Phase old_update
    $since = Get-Date
    Install-Fixture 'N.msi'
    Wait-For 'the 1.28.0 heartbeat and its own v1 package download' {
        (Beat old_update '1.28.0') -and @(Events old_update download | Where-Object authorized).Count -eq 1
    }
    Wait-For 'B running, one successful receipt and the old task gone or finished' {
        $task = Lookup $update
        $done = !$task -or ($task.State -in 1,3 -and $task.LastRunTime -ge $since.AddSeconds(-1) -and $task.LastTaskResult -ne 0x41303)
        $done -and (Beat old_update $versionB) -and (IsRunning) -and (ZeroReceipt $versionB)
    } 480
    $first = ZeroReceipt $versionB
    $beats = @(Events old_update heartbeat | Where-Object version -ceq $versionB).Count
    Wait-For 'two more B heartbeats without a second receipt' { @(Events old_update heartbeat | Where-Object version -ceq $versionB).Count -ge $beats + 2 }
    $again = ZeroReceipt $versionB
    $actual = [Reflection.AssemblyName]::GetAssemblyName($exe).Version.ToString(3)
    if (!$again -or $again.FullName -cne $first.FullName -or $again.LastWriteTimeUtc -ne $first.LastWriteTimeUtc -or
        $actual -cne $versionB -or (Field (State) LaunchedUpdateDirectory) -or !(IsRunning) -or
        !@(TaskEvents $since $update @(100)).Count) {
        throw "P0 observed service image $actual, expected $versionB, old task starts=$(@(TaskEvents $since $update @(100)).Count). $(Observed)"
    }
    Write-Host "PASS P0. 1.28.0 updated itself to $actual. Its single exit-0 receipt survived two more B heartbeats."
    return $again
}
