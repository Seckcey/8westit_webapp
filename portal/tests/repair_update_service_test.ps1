# Execute the pinned catalog bytes with synthetic Windows services, CIM, registry and COM.
$ErrorActionPreference = 'Stop'
$render = & node (Join-Path $PSScriptRoot '../../tests/repo/repair_update_service_catalog.js')
if ($LASTEXITCODE -ne 0) { throw 'Update service catalog unavailable.' }
$catalog = $render | ConvertFrom-Json
function Get-Service($Name) {
    if ($Name -cne $expectedName -or $mode -eq 'missing') { throw 'Private service detail' }
    $result=[pscustomobject]@{Name=$Name;Status=$f.status;StartType=$f.startType}
    $result | Add-Member ScriptMethod Start { Start-Service $this.Name }
    $result
}
function Get-CimInstance($ClassName,$Property,$OperationTimeoutSec) {
    switch ($ClassName) {
        Win32_OperatingSystem { return [pscustomobject]@{ProductType=$(if ($mode -eq 'server') {3} else {1})} }
        Win32_ComputerSystem {
            if ($mode -eq 'domainUnreadable') { throw 'Private domain detail' }
            return [pscustomobject]@{PartOfDomain=($mode -eq 'domain')}
        }
        default { throw 'Unexpected CIM class' }
    }
}
function Invoke-CimMethod($ClassName,$Namespace,$MethodName,$Arguments,$OperationTimeoutSec) {
    $paths = @('SOFTWARE\Policies\Microsoft\Windows\WindowsUpdate','SOFTWARE\Policies\Microsoft\Windows\WindowsUpdate\AU','SOFTWARE\Microsoft\PolicyManager\current\device\Update')
    $index = [array]::IndexOf($paths,$Arguments.sSubKeyName)
    if ($ClassName -cne 'StdRegProv' -or $MethodName -cne 'EnumValues' -or $Arguments.hDefKey -ne 2147483650 -or $index -lt 0) { throw 'Unexpected registry read' }
    if ($mode -eq 'policyUnreadable') { return [pscustomobject]@{ReturnValue=[uint32]5} }
    if ($mode -ceq @('gpo','au','mdm')[$index]) { return [pscustomobject]@{ReturnValue=[uint32]0;sNames=@('Private policy value')} }
    [pscustomobject]@{ReturnValue=[uint32]2}
}
function Set-Service($Name,$StartupType) {
    if ($Name -cne $expectedName) { throw 'Wrong mutation target' }
    $trace.Add($StartupType); $f.startType=$StartupType
    if ($mode -eq 'setFailsAfter' -and $StartupType -eq 'Manual') { throw 'Private error after setting change' }
}
function Start-Service($Name) {
    if ($Name -cne $expectedName) { throw 'Wrong start target' }
    $trace.Add('start')
    if ($mode -eq 'alreadyRunning') { throw [ComponentModel.Win32Exception]::new(1056) }
    if ($mode -in 'startFails','runningStartFails') { throw 'Private start error' }
    if ($mode -ne 'timeout') { $f.status='Running' }
}
function Start-Process($FilePath,$ArgumentList,$WindowStyle,[switch]$PassThru) {
    if ($FilePath -cne "$PSHOME\powershell.exe" -or $WindowStyle -ne 'Hidden' -or !$PassThru -or $ArgumentList.Count -ne 4 -or
        ($ArgumentList[0..2] -join ',') -cne '-NoProfile,-NonInteractive,-EncodedCommand') { throw 'Unexpected interface process' }
    $command=[Text.Encoding]::Unicode.GetString([Convert]::FromBase64String($ArgumentList[3]))
    [IO.File]::WriteAllText($interfaceFile,$command)
    $null=& $interfaceFile
    $proc=[pscustomobject]@{ExitCode=$LASTEXITCODE}
    $proc | Add-Member ScriptMethod WaitForExit { param($milliseconds)
        if ($milliseconds -ne 30000) { throw 'Unexpected interface timeout' }
        return $mode -ne 'interfaceTimeout'
    }
    $proc | Add-Member ScriptMethod Kill { $f.killed=$true }
    $proc | Add-Member ScriptMethod Dispose {}
    $proc
}
function Stop-Service($Name) {
    if ($Name -cne $expectedName) { throw 'Wrong stop target' }
    $trace.Add('stop'); $f.status='Stopped'
}
function Start-Sleep($Seconds) { $f.wait += $Seconds }
function New-Object($ComObject) {
    if ($expectedName -cne 'wuauserv' -or $ComObject -cne 'Microsoft.Update.Session') { throw 'Wrong COM object' }
    $s = [pscustomobject]@{}
    $s | Add-Member ScriptMethod CreateUpdateSearcher {
        $searcher = [pscustomobject]@{}
        $searcher | Add-Member ScriptMethod GetTotalHistoryCount {
            $trace.Add('interface')
            if ($mode -eq 'interfaceFails') { throw 'Private COM detail' }
            return 0
        }
        return $searcher
    }
    return $s
}
function Get-BitsTransfer([switch]$AllUsers) {
    if (!$AllUsers -or $expectedName -cne 'BITS') { throw 'Wrong BITS read' }
    $trace.Add('interface')
    if ($mode -eq 'interfaceFails') { throw 'Private job detail' }
    'Private job detail'
}
$file=Join-Path $PSScriptRoot ('.wu-fixture-'+[guid]::NewGuid()+'.ps1')
$interfaceFile=$file+'.interface.ps1'
try {
    foreach ($expectedName in 'wuauserv','BITS') {
        foreach ($op in 'diag','fix','undo') {
            $body=$catalog.$expectedName.$op
            $tokens=$null; $errors=$null
            $ast=[Management.Automation.Language.Parser]::ParseInput($body,[ref]$tokens,[ref]$errors)
            if ($errors.Count) { throw 'Invalid PowerShell' }
            $allowed=@('Get-Service','Get-CimInstance','Invoke-CimMethod','ConvertTo-Json')
            if ($op -eq 'fix') { $allowed+=@('Set-Service','Start-Process','Start-Sleep',$(if ($expectedName -ceq 'BITS') {'Get-BitsTransfer'} else {'New-Object'})) }
            if ($op -eq 'undo') { $allowed+=@('Stop-Service','Set-Service') }
            foreach ($cmd in $ast.FindAll({param($n) $n -is [Management.Automation.Language.CommandAst]},$true)) {
                if ($cmd.GetCommandName() -cnotin $allowed -or $cmd.InvocationOperator -ne 'Unknown') { throw "Unexpected command $($cmd.Extent.Text)" }
            }
            [IO.File]::WriteAllText($file,$body)
            foreach ($mode in 'idle','running','disabled','alreadyRunning','runningStartFails','domain','gpo','au','mdm','domainUnreadable','policyUnreadable','server','missing','startFails','interfaceFails','timeout','setFailsAfter','interfaceTimeout','pending','boot') {
                $trace=[Collections.Generic.List[string]]::new()
                $f=@{status='Stopped';startType='Disabled';wait=0}
                if ($mode -eq 'idle') { $f.startType='Manual' }
                if ($mode -eq 'running') { $f.startType='Automatic'; $f.status='Running' }
                if ($mode -in 'alreadyRunning','runningStartFails') { $f.status='Running' }
                if ($mode -eq 'pending') { $f.status='StartPending'; $f.startType='Manual' }
                if ($mode -eq 'boot') { $f.startType='Boot' }
                $start=$f.startType; $status=$f.status
                $lines=@(& $file | ForEach-Object {
                    if ($_ -like 'MP-PRESTATE-V1 *') { $trace.Add('prestate') }
                    $_
                })
                $code=$LASTEXITCODE
                if ($lines -match 'Private') { throw 'Leaked free text' }
                if ($op -eq 'undo') {
                    if ($mode -ne 'missing' -and ($code -ne 0 -or $f.startType -cne 'Disabled' -or $f.status -ceq 'Running')) { throw 'Undo failed' }
                    continue
                }
                if ($mode -eq 'missing') {
                    if ($code -ne 1 -or $trace.Count -or $lines.Count -ne 1 -or $lines[0] -like 'MP-*') { throw 'Missing-state contract' }
                    continue
                }
                $values=[ordered]@{name=$expectedName;status=$status;start_type=$start;workstation=($mode -ne 'server');policy_managed=($mode -in 'domain','gpo','au','mdm','domainUnreadable','policyUnreadable')}
                $expected=@(); $want=0; $marker='MP-CHECK-V1 '
                if ($op -eq 'fix') {
                    $marker='MP-PRESTATE-V1 '; $expected+='prestate'
                    $reason=switch ($mode) {
                        server {'not_workstation'}
                        {$_ -in 'domain','gpo','au','mdm','domainUnreadable','policyUnreadable'} {'policy_managed'}
                        {$_ -in 'idle','running'} {'healthy'}
                        {$_ -in 'pending','boot'} {'unsupported_state'}
                        default {'disabled'}
                    }
                    $values.action=if ($reason -ceq 'disabled') {'restore_start_type'} else {'none'}
                    $values.reason=$reason
                    if ($reason -ne 'disabled') { $want=1 }
                    elseif ($mode -eq 'setFailsAfter') { $expected+=@('Manual','Disabled'); $want=1 }
                    else {
                        $expected+=@('Manual','start')
                        if ($mode -notin 'startFails','runningStartFails','timeout') { $expected+='interface' }
                        if ($mode -in 'startFails','runningStartFails','interfaceFails','timeout','interfaceTimeout') { $expected+='Disabled'; $want=1 }
                    }
                }
                if ($code -ne $want -or $lines[0] -cne ($marker+($values | ConvertTo-Json -Compress)) -or
                    ($trace -join ',') -cne ($expected -join ',') -or ($op -eq 'fix' -and $mode -eq 'interfaceTimeout' -and !$f.killed) -or $f.wait -gt 30 -or ($mode -eq 'timeout' -and $op -eq 'fix' -and $f.wait -ne 30)) {
                    throw "$expectedName/$op/$mode exit $code, trace [$trace], output [$lines]"
                }
            }
        }
    }
} finally { foreach ($path in $file,$interfaceFile) { if (Test-Path -LiteralPath $path) { Remove-Item -LiteralPath $path } } }
'Windows Update service fixtures passed.'
