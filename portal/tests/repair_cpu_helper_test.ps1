param([switch]$EmitPrestate)
# Run the shipped script with synthetic measurements and service actions. One child uses the real read-only PID mismatch.
$ErrorActionPreference = 'Stop'
$catalog = [IO.File]::ReadAllText((Join-Path $PSScriptRoot '../lib/script_catalog.php')) -replace '\r\n', [char]10
$match = [regex]::Match($catalog, "(?s)'key' => 'maint_cpu_helper_restart'.*?'body' => <<<'PS'\n(?<body>.*?)\nPS,")
if (!$match.Success) { throw 'CPU helper catalog body missing.' }
$body = $match.Groups['body'].Value
$crlfBody=$body.Replace([string][char]10,([string][char]13+[char]10))
if ([Convert]::ToBase64String([Text.Encoding]::Unicode.GetBytes($crlfBody)).Length -gt 24000) {
    throw 'The agent would spill this recipe to a temporary script file.'
}
$tokens = $null; $errors = $null
$ast = [Management.Automation.Language.Parser]::ParseInput($body,[ref]$tokens,[ref]$errors)
if ($errors.Count) { throw 'Invalid PowerShell.' }
$commands = $ast.FindAll({param($n) $n -is [Management.Automation.Language.CommandAst]},$true)
$allowed = 'Get-CimInstance','Get-Process','New-Object','Read-CpuSample','Get-CpuShare','Get-LiveCpuSample',
    'Start-Sleep','Measure-HelperCpu','Invoke-WSearchHelper','ConvertTo-Json','Stop-Process','Restart-Service','Get-Command'
foreach ($command in $commands) {
    if ($command.InvocationOperator -ne 'Unknown' -or $command.GetCommandName() -cnotin $allowed) {
        throw "Unreviewed command: $($command.Extent.Text)"
    }
}
if (@($commands | Where-Object { $_.GetCommandName() -ceq 'Restart-Service' }).Count -ne 1 -or
    @($commands | Where-Object { $_.GetCommandName() -ceq 'Stop-Process' }).Count -ne 1) { throw 'Expected one of each action.' }
# The worker accepts only the local function definition and a numeric PID. Its process handle
# is the only object whose Kill method may run, even if the service cmdlet cannot be interrupted.
$calls=$ast.FindAll({param($n) $n -is [Management.Automation.Language.InvokeMemberExpressionAst]},$true)
$workerFunction=$ast.Find({param($n) $n -is [Management.Automation.Language.FunctionDefinitionAst] -and $n.Name -ceq 'Invoke-WSearchHelper'},$true)
if (!$workerFunction -or $workerFunction.Extent.Text.Contains('"') -or
    (@($calls | Where-Object { $_.Member.Value -eq 'Kill' } | ForEach-Object { $_.Extent.Text }) -join '|') -cne '$worker.Kill()') {
    throw 'Unexpected restart worker or input.'
}

function Get-CimInstance($ClassName,$Property,$Filter,$OperationTimeoutSec) {
    $f.reads.Add($ClassName)
    switch ($ClassName) {
        'Win32_OperatingSystem' { [pscustomobject]@{ProductType=$f.product} }
        'Win32_ComputerSystem' { [pscustomobject]@{NumberOfLogicalProcessors=$f.logical} }
        'Win32_Service' {
            if ($Filter -cne "Name='WSearch'") { throw 'Unexpected service query.' }
            $f.serviceReads++
            if ($f.service -eq 'missing') { return }
            if ($f.service -eq 'unreadable') { throw 'Private service detail.' }
            $owner = if ($f.serviceReads -gt 1 -and $f.ContainsKey('laterPid')) { $f.laterPid } else { $f.owner }
            $mode = if ($f.serviceReads -gt 1 -and $f.laterMode) { $f.laterMode } else { $f.mode }
            [pscustomobject]@{Name='WSearch';State=$f.service;StartMode=$mode;ProcessId=$owner}
        }
        default { throw 'Unexpected CIM class.' }
    }
}
function New-Object($TypeName) {
    if ($TypeName -ceq 'System.Diagnostics.Process') { return New-FixtureWorker }
    if ($TypeName -cne 'System.Diagnostics.Stopwatch') { throw 'Unexpected clock.' }
    $clock = [pscustomobject]@{Elapsed=[timespan]::Zero}
    $clock | Add-Member ScriptMethod Start {}
    $clock | Add-Member ScriptMethod Restart { $this.Elapsed=[timespan]::Zero }
    $f.clock = $clock
    $clock
}
function Start-Sleep($Seconds,$Milliseconds) {
    if ($Milliseconds -eq 250) { $f.statusWaits++; return }
    $f.sleeps.Add([int]$Seconds)
    $actual = switch ($Seconds) { 10 { $f.longSeconds } 5 { $f.shortSeconds } default { throw 'Unexpected sample length.' } }
    $f.clock.Elapsed = $f.clock.Elapsed.Add([timespan]::FromSeconds($actual))
    if ($Seconds -eq 5 -and $f.loseHandle) { $f.first[0].Handle = [IntPtr]::Zero }
    if ($Seconds -eq 5 -and $f.exited) { $f.first[0].HasExited = $true }
}
function Get-Process($Id,$ErrorAction) {
    $f.reads.Add('process')
    if ($null -eq $Id) {
        $f.scans++
        if ($f.scans -eq 1) { return $f.first }
        if ($f.scans -eq 2) { return $f.second }
        throw 'Unexpected third process scan.'
    }
    $f.lookups++
    if ($f.lookups -eq 1) { return $f.freshA }
    if ($f.lookups -eq 2) { return $f.freshB }
    throw 'Unexpected third process lookup.'
}
function Stop-Process($InputObject,[switch]$Force,[switch]$Confirm,$ErrorAction) {
    if (!$f.marker -or !$Force -or $Confirm -or ![object]::ReferenceEquals($InputObject,$f.expectedHeld)) {
        throw 'Wrong target, flags or prestate order.'
    }
    $f.actions.Add("end_process $($InputObject.Id)")
}
# Child service actions use these fixtures. The literal-worker case uses a PID the real service cannot own.
function Restart-Service { throw 'Service action outside its worker.' }
$workerFixtures={
    $fixture=$env:MP_CPU_TEST_SERVICE | ConvertFrom-Json
    if ($fixture.workerDeadline) {
        $testClock=[pscustomobject]@{Elapsed=[timespan]::Zero}
        $testClock | Add-Member ScriptMethod Start { [Console]::Error.WriteLine('clock_started') }
        function New-Object($TypeName) {
            if ($TypeName -cne 'Diagnostics.Stopwatch') { throw 'Unexpected worker clock.' }
            return $testClock
        }
        function Start-Sleep($Milliseconds) {
            if ($Milliseconds -ne 250) { throw 'Unexpected polling interval.' }
            $seconds=switch ($testClock.Elapsed.TotalSeconds) {
                0 { 149 }
                149 { 150 }
                default { throw 'Worker continued polling beyond 150 seconds.' }
            }
            $testClock.Elapsed=[timespan]::FromSeconds($seconds)
            [Console]::Error.WriteLine('elapsed_'+$seconds)
        }
    }
    function Get-CimInstance($ClassName,$Filter,$Property,$OperationTimeoutSec,$ErrorAction) {
        if ($ClassName -cne 'Win32_Service' -or $Filter -cne 'Name=''WSearch''') { throw 'Unexpected query.' }
        [Console]::Error.WriteLine('service_read')
        [pscustomobject]@{Name='WSearch';StartMode=$fixture.mode;State='Running';ProcessId=$fixture.owner}
    }
    function Restart-Service($Name,[switch]$PassThru,[switch]$Force,[switch]$Confirm,$ErrorAction,$WarningAction) {
        if ($Name -cne 'WSearch' -or $Force -or $Confirm -or !$PassThru) { throw 'Wrong service action.' }
        [Console]::Error.WriteLine('restart_service WSearch')
        if ($fixture.cleanupFailure -eq 'kill') { [void][Console]::ReadLine() }
        elseif ($fixture.timeout -eq 'restart') { [Threading.Thread]::Sleep(30000) }
        if ($fixture.failure) { throw 'Private service error.' }
        if ($fixture.pipeLoad) {
            [Console]::Error.WriteLine('private stderr '+('e'*262144))
            if ($fixture.pipeLoad -eq 'both') { [Console]::Out.WriteLine('private stdout '+('o'*262144)) }
        }
        $controller=[pscustomobject]@{Status='StartPending';Refreshes=0}
        $controller | Add-Member ScriptMethod Refresh {
            if ($fixture.timeout -eq 'status') { [Threading.Thread]::Sleep(30000) }
            $this.Refreshes++
            if (!$fixture.workerDeadline -and $this.Refreshes -eq 2) { $this.Status='Running' }
        }
        $controller
    }
}
function Get-Command($Name,$CommandType,$ErrorAction) {
    if ($Name -cne 'Invoke-WSearchHelper' -or $CommandType -cne 'Function') { throw 'Unexpected worker source.' }
    $command=Microsoft.PowerShell.Core\Get-Command -Name Invoke-WSearchHelper -CommandType Function
    if ($f.literalWorker) {
        $f.definition=$command.Definition
        return $command
    }
    $definition=@('param([int]$id,[bool]$restart)',$workerFixtures.ToString(),'function Invoke-ShippedWorker {',
        $command.Definition,'}','Invoke-ShippedWorker $id $restart') -join [Environment]::NewLine
    $f.definition=$definition
    [pscustomobject]@{Definition=$definition}
}

# Register-ObjectEvent dispatches each notification on a separate work item. The native
# reader calls its handler in stream order, including the final null, so enqueue there.
if (-not ('CpuHelperStderrObserver' -as [type])) {
    Add-Type -TypeDefinition @'
using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Threading;

public sealed class CpuHelperStderrObserver : IDisposable {
    private readonly Process worker;
    private readonly Queue<string> lines = new Queue<string>();

    public CpuHelperStderrObserver(Process worker) {
        this.worker = worker;
        worker.ErrorDataReceived += Record;
    }

    private void Record(object sender, DataReceivedEventArgs args) {
        lock (lines) {
            lines.Enqueue(args.Data);
            Monitor.Pulse(lines);
        }
    }

    public string NextLine(int milliseconds) {
        lock (lines) {
            if (lines.Count == 0) Monitor.Wait(lines, milliseconds);
            if (lines.Count == 0) throw new TimeoutException("No worker stderr event arrived.");
            return lines.Dequeue();
        }
    }

    public void Dispose() { worker.ErrorDataReceived -= Record; }
}
'@
}

function New-FixtureWorker {
    if (!$f.marker -or $f.worker -or $f.serviceReads -ne 1) { throw 'Worker before prestate or service selection.' }
    $native=[Diagnostics.Process]::new()
    $proxy=[pscustomobject]@{Native=$native;StartInfo=$native.StartInfo;StandardOutput=$null}
    $proxy | Add-Member ScriptMethod Start {
        $s=$this.StartInfo
        $expected='-NoProfile -NonInteractive -Command "& {'+$f.definition+'} '+$f.expectedHeld.Id+' $true"'
        if ($s.FileName -cne [IO.Path]::Combine($PSHOME,'powershell.exe') -or $s.Arguments -cne $expected -or
            $s.UseShellExecute -or !$s.CreateNoWindow -or !$s.RedirectStandardOutput -or !$s.RedirectStandardError) {
            throw 'Unexpected child invocation.'
        }
        # The Windows job runs the shipped powershell.exe. The PHP CI job supplies pwsh on Linux.
        if ($PSVersionTable.PSEdition -ne 'Desktop') { $s.FileName=[Diagnostics.Process]::GetCurrentProcess().MainModule.FileName }
        $s.EnvironmentVariables['TERM']='dumb'
        if ($f.literalWorker) {
            if ($f.expectedHeld.Id -ne $PID) { throw 'The literal worker may query only the test host PID.' }
        } else {
            if ($f.cleanupFailure -eq 'kill') { $s.RedirectStandardInput=$true }
            $s.EnvironmentVariables['MP_CPU_TEST_SERVICE']=@{
                owner=if ($f.ContainsKey('laterPid')) { $f.laterPid } else { $f.owner }
                mode=if ($f.laterMode) { $f.laterMode } else { $f.mode }
                timeout=$f.timeout;failure=$f.restartError;cleanupFailure=$f.cleanupFailure
                workerDeadline=$f.workerDeadline;pipeLoad=$f.pipeLoad
            } | ConvertTo-Json -Compress
        }
        $ok=$this.Native.Start()
        $reader=[pscustomobject]@{Native=$this.Native.StandardOutput}
        $reader | Add-Member ScriptMethod ReadToEndAsync {
            $f.stdoutTask=$this.Native.ReadToEndAsync()
            return $f.stdoutTask
        }
        $this.StandardOutput=$reader
        return $ok
    }
    $proxy | Add-Member ScriptMethod BeginErrorReadLine {
        $observer=[CpuHelperStderrObserver]::new($this.Native)
        try { $this.Native.BeginErrorReadLine() } catch { $observer.Dispose(); throw }
        $f.stderrObserver=$observer
    }
    $proxy | Add-Member ScriptMethod NextErrorLine {
        $line=$f.stderrObserver.NextLine(10000)
        if ($null -eq $line) { $f.stderrClosed=$true } else { $f.workerEvents.Add($line) }
        return $line
    }
    $proxy | Add-Member ScriptMethod WaitForExit {
        param($milliseconds)
        if ($milliseconds -eq 5000) {
            $done=$this.Native.WaitForExit(5000)
            if ($done -and $f.cleanupFailure -eq 'wait') { $f.injected='wait'; throw 'Cleanup wait failed.' }
            return $done
        }
        if ($milliseconds -ne 120000) { throw 'Wrong restart deadline.' }
        if (!$f.stdoutTask -or !$f.stderrObserver) { throw 'Worker must drain both pipes before waiting.' }
        if ($f.literalWorker -or $f.workerDeadline) { return $this.Native.WaitForExit(20000) }
        if ($f.timeout) {
            # Start the synthetic deadline when the worker has entered its uninterruptible operation.
            foreach ($event in 'service_read','restart_service WSearch') {
                if ($this.NextErrorLine() -cne $event) { throw 'Worker did not reach its blocked restart.' }
            }
            return $this.Native.WaitForExit(150)
        }
        return $this.Native.WaitForExit(10000)
    }
    $proxy | Add-Member ScriptProperty HasExited { $this.Native.HasExited }
    $proxy | Add-Member ScriptProperty ExitCode { $this.Native.ExitCode }
    $proxy | Add-Member ScriptMethod Kill {
        $f.stops++
        if ($f.cleanupFailure -eq 'kill') {
            # Release the child after HasExited returned false and reproduce Kill on an exited worker.
            $this.Native.StandardInput.Close()
            if (!$this.Native.WaitForExit(10000)) { $this.Native.Kill(); throw 'Race fixture did not exit.' }
            $f.injected='kill'
            throw [InvalidOperationException]::new('Worker already exited.')
        }
        $this.Native.Kill()
    }
    $proxy | Add-Member ScriptMethod Dispose {
        try {
            if (!$this.Native.HasExited) { throw 'Restart worker is still running.' }
            if (!$f.stderrObserver -or !$f.stdoutTask) { throw 'Missing worker pipe drain.' }
            while (!$f.stderrClosed) { [void]$this.NextErrorLine() }
            $f.childExit=$this.Native.ExitCode
            $f.childOutput=$f.stdoutTask.Result
        } finally {
            if ($f.stderrObserver) { $f.stderrObserver.Dispose() }
            $this.Native.Dispose()
        }
        $f.removals++
        if ($f.cleanupFailure -eq 'dispose') { $f.injected='dispose'; throw 'Cleanup disposal failed.' }
    }
    $f.worker=$proxy
    $proxy
}

function New-Reading($id,$name,$path,$cpu,$start=[datetime]'2026-01-01') {
    [pscustomobject]@{Id=$id;ProcessName=$name;MainModule=[pscustomobject]@{FileName=$path};
        TotalProcessorTime=[timespan]::FromSeconds($cpu);StartTime=$start;Handle=[IntPtr]($id+1);HasExited=$false}
}
function New-Pair($id,$name,$path,$delta) {
    @{a=(New-Reading $id $name $path 100); b=(New-Reading $id $name $path (100+$delta))}
}
function New-Load($id,$pct) {
    # CPU seconds over the fixture's ten seconds and four logical processors.
    New-Pair $id 'PrivateApp' 'Q:\Private\App.exe' ($pct * 0.4)
}
function Format-WorkerResult($f) {
    $exitCode=if ($null -eq $f.childExit) { '<unavailable>' } else { $f.childExit }
    $stdout='stdoutLength=<unavailable>'
    if ($null -ne $f.childOutput) {
        $stdout="stdoutLength=$($f.childOutput.Length)"
        if ($f.childOutput.Length -lt 200) { $stdout+=" stdout=$(ConvertTo-Json -InputObject $f.childOutput -Compress)" }
    }
    @(
        "childExit=$exitCode $stdout stderrLines=$($f.workerEvents.Count)"
        foreach ($line in $f.workerEvents) { $line.Substring(0,[Math]::Min(300,$line.Length)) }
    ) -join [Environment]::NewLine
}
function Check-Run($pairs,$category,$helper,$pct,$total,$action,$reason,$expectedAction,$exitCode,[hashtable]$options=@{}) {
    $f=@{logical=4;product=1;longSeconds=10;shortSeconds=5;service='Running';mode='Auto';owner=13;
        scans=0;lookups=0;serviceReads=0;stops=0;removals=0;statusWaits=0;marker=$false;
        reads=[Collections.Generic.List[string]]::new();actions=[Collections.Generic.List[string]]::new();sleeps=[Collections.Generic.List[int]]::new()
        workerEvents=[Collections.Generic.List[string]]::new()}
    $f.first=@(foreach ($p in $pairs) { $p.a.psobject.Copy() })
    $f.second=@(foreach ($p in $pairs) { $p.b.psobject.Copy() })
    foreach ($key in $options.Keys) { $f[$key]=$options[$key] }
    $id=if ($f.targetId) { $f.targetId } else { 11 }
    $f.expectedHeld=$f.first | Where-Object Id -eq $id
    if ($f.expectedHeld) {
        $f.freshA=$f.expectedHeld.psobject.Copy()
        $f.freshB=$f.expectedHeld.psobject.Copy()
        $f.freshA.TotalProcessorTime=[timespan]::FromSeconds(200)
        $delta=if ($f.ContainsKey('freshDelta')) { $f.freshDelta } else { 5 }
        $f.freshB.TotalProcessorTime=[timespan]::FromSeconds(200+$delta)
        if ($f.change) { foreach ($key in $f.change.Keys) { $f.freshB.$key=$f.change[$key] } }
    }
    $lines=@(& $file 2>&1 | ForEach-Object {
        if ($_ -like 'MP-PRESTATE-V1 *') {
            if ($f.marker -or $f.actions.Count -or $f.worker) { throw 'Action preceded prestate.' }
            $f.marker=$true
        }
        $_
    })
    foreach ($event in $f.workerEvents) {
        if ($event -ceq 'service_read') { $f.serviceReads++ }
        elseif ($event -ceq 'restart_service WSearch') { $f.actions.Add($event) }
    }
    $expectedReads=if ($f.product -eq 1) { 'Win32_OperatingSystem,Win32_ComputerSystem' } else { 'Win32_OperatingSystem' }
    if ($LASTEXITCODE -ne $exitCode -or ($f.actions -join '|') -cne $expectedAction -or
        ($f.reads | Select-Object -First 2) -join ',' -cne $expectedReads) {
        throw "Unexpected reads, actions or exit for $helper/$reason. Exit $LASTEXITCODE, actions $($f.actions), output $lines"
    }
    if ($reason -in 'measurement_failed','measurement_timeout') {
        if ($lines.Count -ne 1 -or ($reason -ceq 'measurement_failed' -and $f.reads.Count -ne 2) -or
            $lines[0] -cne 'CPU use could not be measured. No CPU helper was changed.') {
            throw 'Invalid or incomplete measurement escaped.'
        }
        return
    }
    if ($f.product -ne 1 -and ($f.reads.Count -ne 1 -or $f.sleeps.Count)) { throw 'Server attempted to measure CPU.' }
    if ($f.product -eq 1 -and ($f.scans -ne 2 -or $f.sleeps[0] -ne 10)) { throw 'Missing ten-second process sample.' }
    if ($reason -eq 'not_main_cause' -and (($f.sleeps -join ',') -ne '10' -or $f.lookups -or $f.serviceReads -or $f.worker)) {
        throw 'A helper that is not the main cause must stop before the target or service recheck.'
    }
    if ($expectedAction -and ($f.sleeps -join ',') -ne '10,5') { throw 'Action without five-second recheck.' }
    # A native child reads CIM directly. Only the parent's service read passes through the fixture.
    $expectedServiceReads=if ($f.literalWorker) { 1 } else { 2 }
    if ($f.worker -and ($f.serviceReads -ne $expectedServiceReads -or $f.removals -ne 1 -or $f.stops -ne [int][bool]$f.timeout)) {
        throw "Restart worker leaked or omitted its ownership check. $(Format-WorkerResult $f)"
    }
    if ($f.cleanupFailure -and $f.injected -cne $f.cleanupFailure) { throw 'The requested cleanup failure did not occur.' }
    if ($f.literalWorker -and ($f.childExit -ne 0 -or $f.workerEvents.Count -ne 0 -or
        $f.childOutput -cne ('changed'+[Environment]::NewLine))) {
        throw "The literal worker did not return exactly changed. $(Format-WorkerResult $f)"
    }
    if ($f.workerDeadline -and ($f.childExit -ne 1 -or $f.childOutput -cne '' -or
        ($f.workerEvents -join ',') -cne 'service_read,clock_started,restart_service WSearch,elapsed_149,elapsed_150')) {
        throw "The constantly pending service must make exactly one restart and the worker must exit silently at 150 seconds. $(Format-WorkerResult $f)"
    }
    if ($f.pipeLoad) {
        $stdout=if ($f.pipeLoad -eq 'both') { 'private stdout '+('o'*262144)+[Environment]::NewLine } else { '' }
        if ($f.childExit -ne 0 -or $f.workerEvents -cnotcontains ('private stderr '+('e'*262144)) -or
            $f.childOutput -cne ($stdout+'running'+[Environment]::NewLine)) {
            throw "Missing worker pipe-pressure evidence. $(Format-WorkerResult $f)"
        }
    }
    $expectedCount=if ($f.product -eq 1) { $f.logical } else { 1 }
    $expected=[ordered]@{logical_processors=$expectedCount;total_cpu_pct=$total;top_category=$category;helper=$helper;helper_cpu_pct=$pct;action=$action;reason=$reason}
    $sentence=if ($action -eq 'none') { 'No CPU helper was changed.' }
        elseif ($f.timeout) { 'Windows Search could not be confirmed running within the time limit.' }
        elseif ($f.restartError -or $f.workerDeadline -or $f.pipeLoad -eq 'both') { 'The CPU helper action could not be completed.' }
        elseif ($exitCode -eq 1) { 'The helper changed. No CPU helper was changed.' }
        else { 'The CPU helper action completed.' }
    if ($lines.Count -ne 2 -or $lines[0] -cne ('MP-PRESTATE-V1 ' + ($expected | ConvertTo-Json -Compress)) -or $lines[1] -cne $sentence) {
        throw "Unexpected output for $helper/$reason. Got $lines"
    }
    if ($EmitPrestate) { $lines[0] }
}

function Check-SkippedSample($first,$second,$busyApps) {
    # The same incomplete pair contributes zero both in isolation and on a busy workstation.
    Check-Run @() none none 0 0 none below_threshold '' 1 @{first=$first;second=$second}
    Check-Run @() ordinary_program none 0 75 none below_threshold '' 1 @{first=$first+$busyApps.a;second=$second+$busyApps.b}
}

$file=Join-Path $PSScriptRoot ('cpu-helper-fixture-' + [guid]::NewGuid().ToString('N') + '.ps1')
$savedRoot=$env:SystemRoot
try {
    [IO.File]::WriteAllText($file,$body)
    if (!$env:SystemRoot) { $env:SystemRoot='Q:\SyntheticWindows' }
    $sys="$env:SystemRoot\System32"
    $wmi=New-Pair 11 'wmiprvse' "$sys\WBEM\WMIPRVSE.EXE" 10
    $wow=New-Pair 12 'WmiPrvSE' "$env:SystemRoot\SysWOW64\wbem\WmiPrvSE.exe" 12
    $search=New-Pair 13 'SearchIndexer' "$sys\SearchIndexer.exe" 16
    $compat=New-Pair 14 'CompatTelRunner' "$sys\CompatTelRunner.exe" 10
    $user=New-Pair 15 'PrivateApp' 'Q:\Private\App.exe' 20
    $load20=New-Load 21 20
    $load15=New-Load 22 15
    $background=@($load20,$load15,(New-Load 23 15))
    $busyApps=@((New-Load 31 40),(New-Load 32 35))
    $busyWmi=@($wmi)+$background
    $busySearch=@($search,$load20,$load15)
    $searchAndWmi=@($search,$wmi,$load20)
    foreach ($path in 'Q:\Private\WmiPrvSE.exe',"$sys\WmiPrvSE.exe",$null) {
        Check-Run @((New-Pair 11 'WmiPrvSE' $path 20),$load20,$load15) ordinary_program none 0 85 none below_threshold '' 1
    }
    Check-Run @((New-Pair 4 'System' $null 20),$load20,$load15) windows_component none 0 85 none below_threshold '' 1
    Check-Run @((New-Pair 17 'Other' "$sys\WmiPrvSE.exe" 20),$load20,$load15) windows_component none 0 85 none below_threshold '' 1
    $idle=New-Pair 0 'Idle' $null 40
    Check-Run @($idle) none none 0 0 none below_threshold '' 1
    Check-Run (@($idle)+$busyApps) ordinary_program none 0 75 none below_threshold '' 1
    $low=New-Pair 11 'WmiPrvSE' $wmi.a.MainModule.FileName 9.99
    Check-Run (@($low,(New-Load 24 1))+$background) listed_helper WmiPrvSE 24 75 none below_threshold '' 1
    Check-Run @($compat,$wmi,$user) ordinary_program WmiPrvSE 25 100 none not_main_cause '' 1
    $busier=New-Pair 14 'CompatTelRunner' "$sys\CompatTelRunner.exe" 10.2
    Check-Run @($wmi,$busier,$load20,$load15) listed_helper CompatTelRunner 25 85 none not_main_cause '' 1
    Check-Run @($wmi,(New-Pair 14 'CompatTelRunner' $compat.a.MainModule.FileName 10.4),$load20,$load15) listed_helper CompatTelRunner 26 86 end_process acted 'end_process 14' 0 @{targetId=14}
    Check-Run $busyWmi listed_helper WmiPrvSE 25 75 end_process acted 'end_process 11' 0
    Check-Run @($wmi,$wow,$load20) listed_helper WmiPrvSE 30 75 end_process acted 'end_process 12' 0 @{targetId=12}
    Check-Run (@($compat)+$background) listed_helper CompatTelRunner 25 75 end_process acted 'end_process 14' 0 @{targetId=14}
    Check-Run @($compat) listed_helper CompatTelRunner 25 25 none not_main_cause '' 1

    Check-Run @($wow,(New-Load 24 31),$load20) ordinary_program WmiPrvSE 30 81 none not_main_cause '' 1
    Check-Run @($wow,(New-Pair 4 'System' $null 12),$load20) windows_component WmiPrvSE 30 80 none not_main_cause '' 1
    Check-Run @((New-Pair 12 'WmiPrvSE' $wow.a.MainModule.FileName 12.2),(New-Load 24 30),$load20) listed_helper WmiPrvSE 30 80 none not_main_cause '' 1
    $load22=New-Load 24 22
    $unreadable=New-Load 26 50
    $unreadable.b.TotalProcessorTime=$null
    Check-Run @($wow,$load22,(New-Load 25 22),$idle,$unreadable) listed_helper WmiPrvSE 30 74 none not_main_cause '' 1
    Check-Run @($wow,$load22,(New-Load 25 23),$idle,$unreadable) listed_helper WmiPrvSE 30 75 end_process acted 'end_process 12' 0 @{targetId=12}
    # Two 22.5% processes add 45% before rounding. Neither ties the helper.
    Check-Run @($wow,(New-Load 24 22.5),(New-Load 25 22.5)) listed_helper WmiPrvSE 30 75 end_process acted 'end_process 12' 0 @{targetId=12}
    Check-Run @($wow,(New-Load 24 29),(New-Load 25 28),$load20) listed_helper WmiPrvSE 30 100 end_process acted 'end_process 12' 0 @{targetId=12}
    Check-Run @($search,$user) ordinary_program SearchIndexer 40 90 none not_main_cause '' 1 @{service='missing'}

    Check-Run ($busyWmi+@(New-Load 24 20)) listed_helper WmiPrvSE 20 76 none below_threshold '' 1 @{longSeconds=12.5}
    Check-Run @($wmi) listed_helper WmiPrvSE 0 0 none below_threshold '' 1 @{logical=65536}
    $largeHost=@($wmi,(New-Pair 31 'App' $null (0.40*10*65536)),(New-Pair 32 'App' $null (0.35*10*65536)))
    Check-Run $largeHost ordinary_program WmiPrvSE 0 75 none below_threshold '' 1 @{logical=65536}
    Check-Run @($wmi) listed_helper WmiPrvSE 100 100 end_process acted 'end_process 11' 0 @{logical=1}
    Check-Run $busyWmi none none 0 0 none measurement_timeout '' 1 @{longSeconds=61}
    Check-SkippedSample @($wmi.a) @() $busyApps
    Check-SkippedSample @() @($wmi.b) $busyApps
    $regressed=$wmi.b.psobject.Copy(); $regressed.TotalProcessorTime=[timespan]::Zero
    Check-SkippedSample @($wmi.a) @($regressed) $busyApps
    foreach ($field in 'StartTime','TotalProcessorTime') {
        $bad=$wmi.b.psobject.Copy(); $bad.$field=$null
        Check-SkippedSample @($wmi.a) @($bad) $busyApps
    }
    $new=$wmi.b.psobject.Copy(); $new.StartTime=$new.StartTime.AddSeconds(1)
    Check-SkippedSample @($wmi.a) @($new) $busyApps
    $unheld=$wmi.a.psobject.Copy(); $unheld.Handle=[IntPtr](-1)
    Check-Run $busyWmi listed_helper WmiPrvSE 25 75 end_process acted '' 1 @{first=@($unheld)+$background.a}
    foreach ($change in @{Id=27},@{StartTime=$new.StartTime},@{Handle=[IntPtr]::Zero},@{HasExited=$true},
                        @{ProcessName='Other'},@{MainModule=$user.a.MainModule},@{TotalProcessorTime=$null}) {
        Check-Run $busyWmi listed_helper WmiPrvSE 25 75 end_process acted '' 1 @{change=$change}
    }
    foreach ($option in @{loseHandle=$true},@{exited=$true},@{freshDelta=4.99},@{shortSeconds=6}) {
        Check-Run $busyWmi listed_helper WmiPrvSE 25 75 end_process acted '' 1 $option
    }
    foreach ($invalid in $null,65537) { Check-Run $busyWmi none none 0 0 none not_workstation '' 1 @{product=3;logical=$invalid} }
    foreach ($type in 2,3) { Check-Run $busyWmi none none 0 0 none not_workstation '' 1 @{product=$type} }
    foreach ($invalid in 0,-1,65537,$null,1.5) { Check-Run $busyWmi none none 0 0 none measurement_failed '' 1 @{logical=$invalid} }
    foreach ($option in @{service='Stopped'},@{service='missing'},@{service='unreadable'},@{mode='Disabled'},@{owner=12}) {
        Check-Run $searchAndWmi listed_helper SearchIndexer 40 85 none service_unavailable '' 1 $option
    }
    foreach ($option in @{laterPid=27},@{laterMode='Disabled'}) {
        Check-Run $busySearch listed_helper SearchIndexer 40 75 restart_service acted '' 1 ($option+@{targetId=13})
    }
    Check-Run $searchAndWmi listed_helper SearchIndexer 40 85 restart_service acted 'restart_service WSearch' 0 @{targetId=13;mode='Manual'}
    Check-Run $busySearch listed_helper SearchIndexer 40 75 restart_service acted 'restart_service WSearch' 1 @{targetId=13;workerDeadline=$true}
    Check-Run $busySearch listed_helper SearchIndexer 40 75 restart_service acted 'restart_service WSearch' 0 @{targetId=13;pipeLoad='stderr'}
    Check-Run $busySearch listed_helper SearchIndexer 40 75 restart_service acted 'restart_service WSearch' 1 @{targetId=13;pipeLoad='both'}
    foreach ($blocked in 'restart','status') {
        Check-Run $busySearch listed_helper SearchIndexer 40 75 restart_service acted 'restart_service WSearch' 1 @{targetId=13;timeout=$blocked}
    }
    foreach ($fault in 'kill','wait','dispose') {
        Check-Run $busySearch listed_helper SearchIndexer 40 75 restart_service acted 'restart_service WSearch' 1 @{targetId=13;timeout='restart';cleanupFailure=$fault}
    }
    Check-Run $busySearch listed_helper SearchIndexer 40 75 restart_service acted 'restart_service WSearch' 1 @{targetId=13;restartError=$true}
    $probe=$workerFunction.Body.EndBlock.Statements[0]
    $reads=$probe.FindAll({param($n) $n -is [Management.Automation.Language.CommandAst]},$true)
    if ($probe -isnot [Management.Automation.Language.TryStatementAst] -or $reads.Count -ne 1 -or
        $reads[0].GetCommandName() -cne 'Get-CimInstance' -or !$probe.Extent.Text.Contains('$service.ProcessId -ne $processId) { return ''changed'' }')) {
        throw 'The literal worker requires a read-only service ownership check before any action.'
    }
    # This PowerShell host owns its PID until the child exits. WSearch cannot own that PID.
    $hostPair=New-Pair $PID 'SearchIndexer' "$sys\SearchIndexer.exe" 16
    Check-Run @($hostPair,(New-Load ($PID+1) 20),(New-Load ($PID+2) 15)) listed_helper SearchIndexer 40 75 restart_service acted '' 1 @{targetId=$PID;owner=$PID;literalWorker=$true}
} finally {
    $env:SystemRoot=$savedRoot
    if ([IO.File]::Exists($file)) { [IO.File]::Delete($file) }
}
if (!$EmitPrestate) { 'PASS CPU helper samples, process identity, service, deadline and prestate.' }
exit 0
