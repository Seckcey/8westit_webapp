param([switch]$EmitPrestate)
# All computer reads and actions below are synthetic. Exercise the literal shipped body.
$ErrorActionPreference = 'Stop'
$source = [IO.File]::ReadAllText((Join-Path $PSScriptRoot '../lib/script_catalog.php'))
$source = $source -replace '\r\n', [char]10
$match = [regex]::Match($source, "(?s)'key' => 'maint_memory_helper_restart'.*?'body' => <<<'PS'\n(?<body>.*?)\nPS,")
if (!$match.Success) { throw 'Memory helper catalog body missing.' }
$body = $match.Groups['body'].Value
$tokens = $null; $errors = $null
$ast = [Management.Automation.Language.Parser]::ParseInput($body,[ref]$tokens,[ref]$errors)
$commands = $ast.FindAll({param($n) $n -is [Management.Automation.Language.CommandAst]},$true)
if ($errors.Count) { throw 'Invalid PowerShell.' }
foreach ($command in $commands) {
    if ($command.GetCommandName() -cnotin 'Get-CimInstance','Get-Process','Stop-Process','ConvertTo-Json',
        'Test-WSearchProcess','Get-Command','New-TimeSpan') {
        throw 'Unreviewed command in synthetic test.'
    }
}
# A worker may invoke only the intercepted restart command and the fixed status reader.
foreach ($call in $ast.FindAll({param($n) $n -is [Management.Automation.Language.InvokeMemberExpressionAst]},$true)) {
    if ($call.Member.Value -eq 'AddScript' -or ($call.Member.Value -eq 'AddCommand' -and
        $call.Arguments[0].Extent.Text -cnotin '$restartCommand',"'ForEach-Object'")) { throw 'Unmocked worker command.' }
    if ($call.Member.Value -eq 'AddParameter' -and $call.Arguments[0].Extent.Text -ceq "'Process'" -and
        $call.Arguments[1] -is [Management.Automation.Language.ScriptBlockExpressionAst]) {
        throw 'The status reader must not run a caller-bound script block in the worker.'
    }
    if ($call.Member.Value -eq 'NewScriptBlock') {
        $sourceArgument = $call.Arguments[0]
        if ($call.Expression.Extent.Text -cne '$worker.Runspace.SessionStateProxy.InvokeCommand' -or
            $sourceArgument.Member.Value -cne 'ToString' -or $sourceArgument.Expression -isnot [Management.Automation.Language.ScriptBlockExpressionAst]) {
            throw 'Only a literal status reader may be bound to the worker runspace.'
        }
    }
}

function Get-CimInstance($ClassName,$Property,$OperationTimeoutSec,$ErrorAction,$Filter) {
    $reads.Add($ClassName)
    switch ($ClassName) {
        'Win32_OperatingSystem' { [pscustomobject]@{ProductType=$case.product} }
        'Win32_PhysicalMemory' {
            if ($case.moduleError) { throw 'Private CIM detail.' }
            foreach ($bytes in $case.modules) { [pscustomobject]@{Capacity=$bytes} }
        }
        'Win32_ComputerSystem' { [pscustomobject]@{TotalPhysicalMemory=$case.systemBytes} }
        'Win32_Service' {
            if ($Filter -cne "Name='WSearch'") { throw 'Unexpected service filter.' }
            $case.serviceReads++
            if ($case.status -eq 'unreadable') { throw 'Private service detail.' }
            if ($case.status -eq 'missing') { return }
            $pidValue=if ($case.serviceReads -eq 2 -and $case.ContainsKey('laterPid')) { $case.laterPid } else { $case.servicePid }
            $mode=if ($case.serviceReads -eq 2 -and $case.laterStartType) { $case.laterStartType } else { $case.startType }
            if ($mode -eq 'Automatic') { $mode='Auto' }
            [pscustomobject]@{Name='WSearch';State=$case.status;StartMode=$mode;ProcessId=$pidValue}
        }
        default { throw 'Unexpected CIM class.' }
    }
}
function Get-Process($Id,$ErrorAction) {
    $reads.Add('process')
    if ($null -eq $Id) { return $case.processes }
    if ($case.replacement) { return $case.replacement }
    return $case.processes | Where-Object Id -eq $Id
}
function Stop-Process($InputObject,[switch]$Force,[switch]$Confirm,$ErrorAction) {
    $actions.Add("end_process $($InputObject.Id)")
    if ($case.failure) { throw 'Private failure detail.' }
}
function Get-Command($Name,$CommandType,$ErrorAction) {
    if ($Name -cne 'Microsoft.PowerShell.Management\Restart-Service' -or $CommandType -cne 'Cmdlet') { throw 'Unexpected command lookup.' }
    Microsoft.PowerShell.Core\Get-Command -Name Restart-Service -CommandType Function
}
function New-TimeSpan($Seconds) {
    if ($Seconds -ne 120) { throw 'Unexpected restart deadline.' }
    if ($case.stall) { return [TimeSpan]::FromMilliseconds(1000) }
    [TimeSpan]::FromSeconds($Seconds)
}
function Restart-Service {
    [CmdletBinding(SupportsShouldProcess)]
    param($Name,[switch]$PassThru,[switch]$Force)
    # The exact same fixture is visible to the script and its in-process PowerShell worker.
    $fixture=[AppDomain]::CurrentDomain.GetData('MilepostMemoryRestartFixture')
    $fixture.actions.Add("restart_service $Name")
    if ($Force -or $Name -cne 'WSearch' -or $fixture.failure) { throw 'Unexpected restart or private failure detail.' }
    if ($fixture.stall -eq 'restart') { Start-Sleep -Seconds 10 }
    if ($PassThru) {
        $controller=[pscustomobject]@{Status='StartPending';Fixture=$fixture}
        $controller | Add-Member ScriptMethod WaitForStatus {
            param($status,$timeout)
            if ($status -cne 'Running' -or $timeout.TotalSeconds -ne 120) { throw 'Wrong target state or deadline.' }
            if ($this.Fixture.stall -eq 'status') { Start-Sleep -Seconds 10 }
            if (!$this.Fixture.neverRunning) { $this.Status='Running' }
        }
        $controller | Add-Member ScriptMethod Refresh {}
        $controller
    }
}
function New-Reading($id,$name,$path,$bytes) {
    [pscustomobject]@{Id=$id;ProcessName=$name;MainModule=[pscustomobject]@{FileName=$path};WorkingSet64=[long]$bytes
        StartTime=[datetime]'2026-01-01';Handle=[IntPtr]1;HasExited=$false}
}
function Check-Run($processes,$total,$category,$helper,$helperBytes,$action,$reason,$wantAction,$code,
                   $product=1,$status='Running',$startType='Automatic',$replacement=$null,$laterStartType=$null,[switch]$Failure,
                   [hashtable]$fixture=@{}) {
    $case=@{processes=$processes;modules=@(($total/2),($total/2));product=$product;status=$status
        startType=$startType;serviceReads=0;servicePid=13;laterStartType=$laterStartType;replacement=$replacement;failure=$Failure}
    foreach ($key in $fixture.Keys) { $case[$key]=$fixture[$key] }
    $actions=[Collections.Generic.List[string]]::new()
    $reads=[Collections.Generic.List[string]]::new()
    $case.actions=$actions
    [AppDomain]::CurrentDomain.SetData('MilepostMemoryRestartFixture',$case)
    $clock=[Diagnostics.Stopwatch]::StartNew()
    $lines=@(& $file | ForEach-Object {
        if ($_ -like 'MP-PRESTATE-V1 *' -and $actions.Count) { throw 'Changed the computer before emitting pre-state.' }
        $_
    })
    if ($LASTEXITCODE -ne $code -or $reads[0] -cne 'Win32_OperatingSystem' -or ($product -ne 1 -and $reads.Count -ne 1)) {
        throw "Workstation gate or exit status for $helper/$reason ($LASTEXITCODE)."
    }
    if (($actions -join '|') -cne $wantAction) { throw "Incorrect actions for $helper/$reason ($actions)." }
    if ($reads.Contains('Win32_ComputerSystem') -ne $case.ContainsKey('systemBytes')) { throw 'Unexpected RAM fallback behavior.' }
    if ($reason -ceq 'measurement_failed') {
        if ($reads.Contains('process') -or $lines.Count -ne 1 -or $lines[0] -cne 'Memory use could not be measured. No memory helper was changed.') {
            throw 'Unexpected measurement failure output.'
        }
        return
    }
    if ($case.stall -and $clock.Elapsed.TotalSeconds -gt 6) { throw 'The synthetic deadline did not bound the wait.' }
    $expected=[ordered]@{total_bytes=if($product -eq 1){$total}else{0};top_category=$category;helper=$helper
        helper_bytes=$helperBytes;action=$action;reason=$reason}
    $sentence=if ($action -ceq 'none') { 'No memory helper was changed.' }
        elseif ($case.stall -or $case.neverRunning) { 'Windows Search could not be confirmed running within the time limit.' }
        elseif ($code -eq 0) { 'The memory helper action completed.' } else { 'The memory helper action could not be completed.' }
    if ($lines.Count -ne 2 -or $lines[0] -cne ('MP-PRESTATE-V1 ' + ($expected | ConvertTo-Json -Compress)) -or $lines[1] -cne $sentence) {
        throw "Unexpected output for $helper/$reason ($lines)."
    }
    if ($EmitPrestate) { $lines[0] }
}

$file=Join-Path $PSScriptRoot ('memory-helper-fixture-' + [guid]::NewGuid().ToString('N') + '.ps1')
$savedRoot=$env:SystemRoot
try {
    [IO.File]::WriteAllText($file,$body)
    if (!$env:SystemRoot) { $env:SystemRoot='Q:\SyntheticWindows' }
    $sys="$env:SystemRoot\System32"
    $wmi=New-Reading 11 'wmiprvse' "$sys\WBEM\WMIPRVSE.EXE" 600MB
    $wow=New-Reading 12 'WmiPrvSE' "$env:SystemRoot\sysWOW64\wbem\WmiPrvSE.exe" 550MB
    $search=New-Reading 13 'SearchIndexer' "$sys\SearchIndexer.exe" 700MB
    $compat=New-Reading 14 'CompatTelRunner' "$sys\CompatTelRunner.exe" 500MB
    $user=New-Reading 15 'WmiPrvSE' 'Q:\Private\WmiPrvSE.exe' 1GB
    $unknown=New-Reading 16 'SearchIndexer' $null 900MB
    $other=New-Reading 17 'Other' "$sys\CompatTelRunner.exe" 800MB
    $wrong=New-Reading 19 'WmiPrvSE' "$sys\WmiPrvSE.exe" 1GB
    Check-Run @($wrong) 2GB ordinary_program none 0 none below_threshold '' 1
    Check-Run @($user,$unknown) 2GB ordinary_program none 0 none below_threshold '' 1
    Check-Run @($other) 2GB windows_component none 0 none below_threshold '' 1
    Check-Run @() 2GB none none 0 none below_threshold '' 1
    Check-Run @($wmi,$search) 2GB none none 0 none not_workstation '' 1 -product 3
    Check-Run @($wmi) 2GB none none 0 none not_workstation '' 1 -product 2
    Check-Run @($wmi,$wow,$user) 4000MB ordinary_program WmiPrvSE 600MB end_process acted 'end_process 11' 0
    Check-Run @($wow) 2GB listed_helper WmiPrvSE 550MB end_process acted 'end_process 12' 0
    Check-Run @($wmi) (4000MB+2) listed_helper WmiPrvSE 600MB none below_threshold '' 1
    Check-Run @($wow,$wmi) 8GB listed_helper WmiPrvSE 600MB none below_threshold '' 1
    $tie=New-Reading 20 'CompatTelRunner' "$sys\CompatTelRunner.exe" 600MB
    Check-Run @($tie,$wmi) 2GB listed_helper WmiPrvSE 600MB end_process acted 'end_process 11' 0
    Check-Run @($compat) 2GB listed_helper CompatTelRunner 500MB end_process acted 'end_process 14' 0
    $small=New-Reading 18 'CompatTelRunner' "$sys\CompatTelRunner.exe" (500MB-1)
    Check-Run @($small) 2GB listed_helper CompatTelRunner (500MB-1) none below_threshold '' 1
    Check-Run @($search,$compat,$wmi) 2GB listed_helper SearchIndexer 700MB restart_service acted 'restart_service WSearch' 0 -startType Manual
    foreach ($state in 'Stopped','missing','unreadable') {
        Check-Run @($search,$wmi) 2GB listed_helper SearchIndexer 700MB none service_unavailable '' 1 -status $state
    }
    Check-Run @($search,$wmi) 2GB listed_helper SearchIndexer 700MB none service_unavailable '' 1 -startType Disabled
    Check-Run @($search,$wmi) 2GB listed_helper SearchIndexer 700MB none service_unavailable '' 1 -startType $null
    Check-Run @($search,$wmi) 2GB listed_helper SearchIndexer 700MB restart_service acted '' 1 -laterStartType Disabled
    Check-Run @($search,$wmi) 2GB listed_helper SearchIndexer 700MB none service_unavailable '' 1 -fixture @{servicePid=14}
    Check-Run @($search) 2GB listed_helper SearchIndexer 700MB none service_unavailable '' 1 -fixture @{servicePid=0}
    Check-Run @($search,$wmi) 2GB listed_helper SearchIndexer 700MB restart_service acted '' 1 -fixture @{laterPid=27}
    foreach ($stall in 'restart','status') {
        Check-Run @($search) 2GB listed_helper SearchIndexer 700MB restart_service acted 'restart_service WSearch' 1 -fixture @{stall=$stall}
    }
    Check-Run @($search) 2GB listed_helper SearchIndexer 700MB restart_service acted 'restart_service WSearch' 1 -fixture @{neverRunning=$true}
    Check-Run @($wmi) 2GB listed_helper WmiPrvSE 600MB end_process acted 'end_process 11' 0 -fixture @{modules=@();systemBytes=2GB}
    Check-Run @($wmi) 8GB listed_helper WmiPrvSE 600MB none below_threshold '' 1 -fixture @{moduleError=$true;systemBytes=8GB}
    Check-Run @($wmi) 2GB listed_helper WmiPrvSE 600MB end_process acted 'end_process 11' 0 -fixture @{modules=@(1GB,0);systemBytes=2GB}
    Check-Run @($wmi) 0 none none 0 none measurement_failed '' 1 -fixture @{modules=@();systemBytes=$null}
    Check-Run @($wmi) 2GB listed_helper WmiPrvSE 600MB end_process acted 'end_process 11' 1 -Failure
    # A PID recycled between measurement and execution must never reach Stop-Process.
    $impostor=New-Reading 11 'WmiPrvSE' 'Q:\Private\WmiPrvSE.exe' 600MB
    Check-Run @($wmi) 2GB listed_helper WmiPrvSE 600MB end_process acted '' 1 -replacement $impostor
    $newProcess=New-Reading 11 'WmiPrvSE' $wmi.MainModule.FileName 600MB
    $newProcess.StartTime=$wmi.StartTime.AddSeconds(1)
    Check-Run @($wmi) 2GB listed_helper WmiPrvSE 600MB end_process acted '' 1 -replacement $newProcess
    $unheld=New-Reading 11 'WmiPrvSE' $wmi.MainModule.FileName 600MB
    $unheld.Handle=[IntPtr]::Zero
    Check-Run @($unheld,$wow) 2GB listed_helper WmiPrvSE 600MB end_process acted '' 1 -replacement $wmi
    $shrank=New-Reading 11 'WmiPrvSE' $wmi.MainModule.FileName 400MB
    Check-Run @($wmi,$wow) 2GB listed_helper WmiPrvSE 600MB end_process acted '' 1 -replacement $shrank
} finally {
    [AppDomain]::CurrentDomain.SetData('MilepostMemoryRestartFixture',$null)
    $env:SystemRoot=$savedRoot
    if ([IO.File]::Exists($file)) { [IO.File]::Delete($file) }
}
if (!$EmitPrestate) { 'PASS memory helper process, service, pre-state and no-action cases.' }
exit 0
