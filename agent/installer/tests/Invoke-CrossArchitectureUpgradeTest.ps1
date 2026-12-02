<#
  Destructive only to a freshly-created, CI-owned Milepost fixture.

  The script refuses to run unless it is on a 64-bit elevated Windows GitHub
  Actions runner (or an operator explicitly supplies -AllowLocal), and refuses
  if any Milepost product, service, registry configuration, install tree, or
  ProgramData tree already exists. It installs a network-inert, faithfully
  reconstructed 1.21.0 x86 fixture, proves a forced post-removal x64 failure
  rolls 1.21.0 back intact, then upgrades with the current production x64
  Product.wxs. It also proves legacy-config migration, retained-source repair,
  and exact cleanup. A second executed scenario installs the pinned 1.26.3
  predecessor source, then proves rollback and upgrade to the current version.
  These unsigned CI builds are not the published signed MSI or live-PC acceptance.
#>
[CmdletBinding()]
param(
    [switch]$AllowLocal
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

$script:ServiceName = 'EightWestAgent'
$script:UninstallKey = 'SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall'
$script:ConfigKey = 'SOFTWARE\8WestIT\Agent'

function Test-IsAdministrator {
    $identity = [Security.Principal.WindowsIdentity]::GetCurrent()
    $principal = New-Object Security.Principal.WindowsPrincipal($identity)
    return $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)
}

function Get-MilepostRegistrations {
    $items = New-Object 'System.Collections.Generic.List[object]'
    foreach ($view in @([Microsoft.Win32.RegistryView]::Registry64,
                         [Microsoft.Win32.RegistryView]::Registry32)) {
        $base = [Microsoft.Win32.RegistryKey]::OpenBaseKey(
            [Microsoft.Win32.RegistryHive]::LocalMachine, $view)
        $uninstall = $null
        try {
            $uninstall = $base.OpenSubKey($script:UninstallKey)
            if ($null -eq $uninstall) { continue }
            foreach ($subName in $uninstall.GetSubKeyNames()) {
                $sub = $null
                try {
                    $sub = $uninstall.OpenSubKey($subName)
                    if ($null -ne $sub -and
                        [string]$sub.GetValue('DisplayName', '') -eq 'Milepost Agent') {
                        $items.Add([pscustomobject]@{
                            ProductCode = $subName
                            Version = [string]$sub.GetValue('DisplayVersion', '')
                            View = [string]$view
                        })
                    }
                }
                finally {
                    if ($null -ne $sub) { $sub.Dispose() }
                }
            }
        }
        finally {
            if ($null -ne $uninstall) { $uninstall.Dispose() }
            $base.Dispose()
        }
    }
    return $items.ToArray()
}

function Test-RegistryKeyInView {
    param([Parameter(Mandatory)][Microsoft.Win32.RegistryView]$View)
    $base = [Microsoft.Win32.RegistryKey]::OpenBaseKey(
        [Microsoft.Win32.RegistryHive]::LocalMachine, $View)
    $key = $null
    try {
        $key = $base.OpenSubKey($script:ConfigKey)
        return $null -ne $key
    }
    finally {
        if ($null -ne $key) { $key.Dispose() }
        $base.Dispose()
    }
}

function Set-RegistryStrings {
    param(
        [Parameter(Mandatory)][Microsoft.Win32.RegistryView]$View,
        [Parameter(Mandatory)][hashtable]$Values
    )
    $base = [Microsoft.Win32.RegistryKey]::OpenBaseKey(
        [Microsoft.Win32.RegistryHive]::LocalMachine, $View)
    $key = $null
    try {
        $key = $base.CreateSubKey($script:ConfigKey)
        foreach ($name in $Values.Keys) {
            $key.SetValue($name, [string]$Values[$name], [Microsoft.Win32.RegistryValueKind]::String)
        }
    }
    finally {
        if ($null -ne $key) { $key.Dispose() }
        $base.Dispose()
    }
}

function Remove-RegistryValues {
    param(
        [Parameter(Mandatory)][Microsoft.Win32.RegistryView]$View,
        [Parameter(Mandatory)][string[]]$Names
    )
    $base = [Microsoft.Win32.RegistryKey]::OpenBaseKey(
        [Microsoft.Win32.RegistryHive]::LocalMachine, $View)
    $key = $null
    try {
        $key = $base.OpenSubKey($script:ConfigKey, $true)
        if ($null -eq $key) { return }
        foreach ($name in $Names) { $key.DeleteValue($name, $false) }
    }
    finally {
        if ($null -ne $key) { $key.Dispose() }
        $base.Dispose()
    }
}

function Get-RegistryString {
    param(
        [Parameter(Mandatory)][Microsoft.Win32.RegistryView]$View,
        [Parameter(Mandatory)][string]$Name
    )
    $base = [Microsoft.Win32.RegistryKey]::OpenBaseKey(
        [Microsoft.Win32.RegistryHive]::LocalMachine, $View)
    $key = $null
    try {
        $key = $base.OpenSubKey($script:ConfigKey)
        if ($null -eq $key) { return $null }
        $value = $key.GetValue($Name, $null)
        if ($null -eq $value) { return $null }
        return [string]$value
    }
    finally {
        if ($null -ne $key) { $key.Dispose() }
        $base.Dispose()
    }
}

function Remove-TestRegistryConfiguration {
    foreach ($view in @([Microsoft.Win32.RegistryView]::Registry64,
                         [Microsoft.Win32.RegistryView]::Registry32)) {
        $base = [Microsoft.Win32.RegistryKey]::OpenBaseKey(
            [Microsoft.Win32.RegistryHive]::LocalMachine, $view)
        try {
            $base.DeleteSubKeyTree($script:ConfigKey, $false)
        }
        finally {
            $base.Dispose()
        }
    }
}

function Get-MsiProperty {
    param(
        [Parameter(Mandatory)][string]$Path,
        [Parameter(Mandatory)][string]$Name
    )
    $installer = $null
    $database = $null
    $view = $null
    $record = $null
    try {
        $installer = New-Object -ComObject WindowsInstaller.Installer
        $database = $installer.OpenDatabase((Resolve-Path -LiteralPath $Path).Path, 0)
        $query = "SELECT ``Value`` FROM ``Property`` WHERE ``Property``='$Name'"
        $view = $database.OpenView($query)
        $null = $view.Execute()
        $record = $view.Fetch()
        if ($null -eq $record) { throw "MSI property '$Name' was not found." }
        return [string]$record.StringData(1)
    }
    finally {
        if ($null -ne $view) { try { $null = $view.Close() } catch { } }
        foreach ($comObject in @($record, $view, $database, $installer)) {
            if ($null -ne $comObject -and [Runtime.InteropServices.Marshal]::IsComObject($comObject)) {
                [void][Runtime.InteropServices.Marshal]::FinalReleaseComObject($comObject)
            }
        }
    }
}

function Assert-InstalledPayload {
    param(
        [Parameter(Mandatory)][string]$Path,
        [Parameter(Mandatory)][string]$Source,
        [Parameter(Mandatory)][string]$ExpectedVersion
    )
    if (-not (Test-Path -LiteralPath $Path -PathType Leaf)) { throw "Expected installed $Path version $ExpectedVersion. Observed missing file." }
    $version = [Diagnostics.FileVersionInfo]::GetVersionInfo($Path).FileVersion
    $sameBytes = (Get-FileHash -LiteralPath $Path -Algorithm SHA256).Hash -ceq (Get-FileHash -LiteralPath $Source -Algorithm SHA256).Hash
    if ($version -cne $ExpectedVersion -or !$sameBytes) {
        throw "Expected $Path version $ExpectedVersion with the source bytes. Observed version=$version, bytes matched=$sameBytes."
    }
}

function Invoke-MsiInstall {
    param(
        [Parameter(Mandatory)][string]$Path,
        [string]$EnrollKey = '',
        [string]$Portal = '',
        [string]$LogPath,
        [switch]$RequireNoRestart
    )
    $arguments = '/i "' + $Path + '" /qn /norestart'
    if (-not [string]::IsNullOrEmpty($EnrollKey)) { $arguments += ' ENROLLKEY=' + $EnrollKey }
    if (-not [string]::IsNullOrEmpty($Portal)) { $arguments += ' PORTAL=' + $Portal }
    if ($LogPath) { $arguments += ' /l*v! "' + $LogPath + '"' }
    $process = Start-Process -FilePath (Join-Path $env:SystemRoot 'System32\msiexec.exe') `
        -ArgumentList $arguments -Wait -PassThru -WindowStyle Hidden
    $allowed = if ($RequireNoRestart) { @(0) } else { @(0, 3010) }
    if ($process.ExitCode -notin $allowed) {
        throw "Expected installer exit $($allowed -join ' or ') for $(Split-Path -Leaf $Path). Observed $($process.ExitCode)."
    }
    if ($RequireNoRestart) { Write-Host 'Major upgrade installer exit code 0 (no restart required).' }
}

function Invoke-MsiInstallExpectingFailure {
    param(
        [Parameter(Mandatory)][string]$Path,
        [Parameter(Mandatory)][string]$LogPath,
        [string[]]$SensitiveValues = @()
    )
    # Status + error logging is sufficient to prove ordering and the expected
    # 1603 without asking Windows Installer to emit verbose property/action data.
    # Legacy 1.21.0 registry values can contain enrollment material, so /l*v is
    # deliberately forbidden for this diagnostic proof.
    $arguments = '/i "' + $Path + '" /qn /norestart /l!ie "' + $LogPath + '"'
    $process = Start-Process -FilePath (Join-Path $env:SystemRoot 'System32\msiexec.exe') `
        -ArgumentList $arguments -Wait -PassThru -WindowStyle Hidden
    if (-not (Test-Path -LiteralPath $LogPath -PathType Leaf)) {
        if ($process.ExitCode -ne 1603) {
            throw "Forced-rollback MSI returned $($process.ExitCode); expected transactional failure 1603."
        }
        throw 'Forced-rollback MSI did not produce its local verification log.'
    }
    $log = [IO.File]::ReadAllText($LogPath)
    foreach ($value in $SensitiveValues) {
        if (-not [string]::IsNullOrEmpty($value) -and
            $log.IndexOf($value, [StringComparison]::OrdinalIgnoreCase) -ge 0) {
            throw 'Forced-rollback MSI log exposed a value that must remain hidden.'
        }
    }
    # /li emits bounded status records, including the exact action-start lines
    # needed here. Do not accept action-ended or error-description mentions.
    $removeStart = [regex]::Match($log,
        '(?im)^Action start [^\r\n]*: RemoveExistingProducts\.\s*$')
    $failureStart = [regex]::Match($log,
        '(?im)^Action start [^\r\n]*: ForceRollbackAfterRemove\.\s*$')
    if ($process.ExitCode -ne 1603 -or -not $removeStart.Success -or -not $failureStart.Success -or
        $failureStart.Index -le $removeStart.Index) {
        # Only fixed action names and numeric results may survive exact cleanup.
        # Never print raw lines, properties, arguments or error-message bodies.
        $actionPattern = 'FindRelatedProducts|AppSearch|LaunchConditions|CloseCompanionBeforeCost|CostInitialize|FileCost|CostFinalize|InstallValidate|InstallInitialize|CloseCompanionBeforeMaintenance|InstallExecute|RemoveExistingProducts|ForceRollbackAfterRemove|InstallFinalize'
        $nativePrefix = '(?:MSI \([cs]\) \([0-9a-f]{2}:[0-9a-f]{2}\) \[\d{2}:\d{2}:\d{2}:\d{3}\]:\s*)?'
        $records = [Collections.Generic.Queue[string]]::new()
        foreach ($line in ($log -split '\r?\n')) {
            $start = [regex]::Match($line, ('(?i)^Action start \d{1,2}:\d{2}:\d{2}: (?<action>' + $actionPattern + ')\.\s*$'))
            $ended = [regex]::Match($line, ('(?i)^Action ended \d{1,2}:\d{2}:\d{2}: (?<action>' + $actionPattern + ')\. Return value (?<result>\d{1,5})\.\s*$'))
            $actual = [regex]::Match($line, ('(?i)^' + $nativePrefix + 'CustomAction (?<action>' + $actionPattern + ') returned actual error code (?<result>-?\d{1,10})\b'))
            if ($start.Success) {
                $records.Enqueue(('action={0} phase=start' -f $start.Groups['action'].Value))
            }
            if ($ended.Success) {
                $records.Enqueue(('action={0} phase=end result={1}' -f $ended.Groups['action'].Value, $ended.Groups['result'].Value))
            }
            if ($actual.Success) {
                $records.Enqueue(('action={0} actual_exit={1}' -f $actual.Groups['action'].Value, $actual.Groups['result'].Value))
            }
            while ($records.Count -gt 32) { [void]$records.Dequeue() }
        }
        Write-Host ('Bounded rollback-failure evidence: installer_exit={0} records={1}' -f $process.ExitCode, $records.Count)
        foreach ($record in $records) { Write-Host $record }
        if ($process.ExitCode -ne 1603) {
            throw "Forced-rollback MSI returned $($process.ExitCode); expected transactional failure 1603."
        }
        throw "Expected RemoveExistingProducts before ForceRollbackAfterRemove. Observed log offsets $($removeStart.Index) (found=$($removeStart.Success)) and $($failureStart.Index) (found=$($failureStart.Success))."
    }
    Remove-Item -LiteralPath $LogPath -Force
}

function Invoke-MsiProductAction {
    param(
        [Parameter(Mandatory)][ValidateSet('Repair', 'Uninstall')][string]$Action,
        [Parameter(Mandatory)][string]$ProductCode,
        [string]$LogPath,
        [switch]$RequireNoRestart,
        [switch]$Cleanup
    )
    $arguments = if ($Action -eq 'Repair') {
        '/fvomus ' + $ProductCode + ' /qn /norestart'
    } else {
        '/x ' + $ProductCode + ' /qn /norestart'
    }
    if ($LogPath) { $arguments += ' /l*v! "' + $LogPath + '"' }
    $process = Start-Process -FilePath (Join-Path $env:SystemRoot 'System32\msiexec.exe') `
        -ArgumentList $arguments -Wait -PassThru -WindowStyle Hidden
    $allowed = if ($Cleanup) { @(0, 1605, 3010) } elseif ($RequireNoRestart) { @(0) } else { @(0, 3010) }
    if ($process.ExitCode -notin $allowed) {
        throw "Expected MSI $Action exit $($allowed -join ' or ') for $ProductCode. Observed $($process.ExitCode)."
    }
}

function Assert-MsiClosedLeaseHolder([string]$LogPath, [int]$HolderId, [int]$HolderSessionId) {
    if (![IO.File]::Exists($LogPath)) { throw "Expected the replacement MSI log for fixture PID $HolderId. Observed no log at $LogPath." }
    # The replacement and its nested uninstall can share this log. Follow each
    # MSI engine's RM sessions. A single session can log from different threads.
    $sessions = @{}
    $record = '^MSI \((?<side>[cs])\) \((?<process>[0-9a-f]{2}):[0-9a-f]{2}\) \[\d{2}:\d{2}:\d{2}:\d{3}\]: RESTART MANAGER: (?<message>.+)$'
    $fileInUse = "^Detected that application with id $HolderId, friendly name .* of type \S+ and status (?<status>\d+) holds file\[s\] in use\.$"
    $sawHolder = $false
    foreach ($entry in (Select-String -LiteralPath $LogPath -Pattern $record -ErrorAction Stop)) {
        $line = $entry.Line
        $fields = $entry.Matches[0].Groups
        $engine = $fields['side'].Value + ':' + $fields['process'].Value
        $message = $fields['message'].Value
        if ($message -eq 'Session opened.') {
            if (!$sessions.ContainsKey($engine)) { $sessions[$engine] = [Collections.Stack]::new() }
            $sessions[$engine].Push(@{ Opened = $line; Holder = $null })
            continue
        }
        $stack = $sessions[$engine]
        if ($null -eq $stack -or $stack.Count -eq 0) { continue }
        $session = $stack.Peek()
        if ($message -eq 'Session closed.') {
            [void]$stack.Pop()
        } elseif ($message -match $fileInUse) {
            # A group shutdown covers a running PID only if RM did not mask its shutdown.
            $status = [int]$Matches.status
            $session.Holder = if (($status -band 1) -and !($status -band 0x40)) { $line }
            $sawHolder = $true
        } elseif ($message -like 'Failed*' -or $message -like 'Did not detect any app*') {
            $session.Holder = $null
        } elseif ($session.Holder -and ($message -eq 'Successfully shut down all applications that held files in use.' -or
            ($HolderSessionId -eq 0 -and $message -eq "Successfully shut down all applications in the service's session that held files in use."))) {
            Write-Host $session.Opened
            Write-Host $session.Holder
            Write-Host $line
            return
        }
    }
    throw "Expected Restart Manager to identify fixture PID $HolderId and confirm its shutdown in the same replacement MSI session. Observed PID detection=$sawHolder, no matching shutdown for Windows session $HolderSessionId."
}

function Invoke-WithModuleLeases([string[]]$Paths, [string]$HolderExe, [string]$UpgradeLog, [scriptblock]$Upgrade, [scriptblock]$Verify) {
    # Only the native fixture holds these two leases. PowerShell observes its original process handle.
    $info = [Diagnostics.ProcessStartInfo]::new($HolderExe, ('--hold-module-leases "{0}" "{1}"' -f $Paths[0],$Paths[1]))
    $info.UseShellExecute = $false
    $info.CreateNoWindow = $true
    $info.RedirectStandardInput = $true
    $info.RedirectStandardOutput = $true
    $holder = [Diagnostics.Process]::Start($info)
    try {
        $ready = $holder.StandardOutput.ReadLineAsync()
        if (!$ready.Wait(30000) -or $ready.Result -cne 'held' -or $holder.HasExited) {
            throw "Expected fixture PID $($holder.Id) to acquire both leases. Observed ready=$($ready.Status), exited=$($holder.HasExited)."
        }
        $holderSessionId = $holder.SessionId
        Write-Host "Both share-read leases acquired by fixture PID $($holder.Id) in Windows session $holderSessionId."
        & $Upgrade
        # An exit during file hashing or service verification cannot be attributed to MSI.
        $exitedDuringUpgrade = $holder.HasExited
        & $Verify
        if ($exitedDuringUpgrade) {
            if ($holder.ExitCode -ne -1073741510) {
                throw "Expected Restart Manager shutdown with 0xC000013A. Observed fixture PID $($holder.Id) exit $($holder.ExitCode) before release."
            }
            Assert-MsiClosedLeaseHolder -LogPath $UpgradeLog -HolderId $holder.Id -HolderSessionId $holderSessionId
            Write-Host "Holder outcome: Windows Installer Restart Manager closed fixture PID $($holder.Id) with exit -1073741510 (0xC000013A)."
        } else {
            if ($holder.HasExited) {
                throw "Expected fixture PID $($holder.Id) to release on request. Observed exit $($holder.ExitCode) after MSI returned and before release."
            }
            $command = [Text.Encoding]::ASCII.GetBytes("release" + [char]10)
            $pipe = $holder.StandardInput.BaseStream
            $pipe.Write($command, 0, $command.Length)
            $pipe.Flush()
            if (!$holder.WaitForExit(10000)) { throw "Expected fixture PID $($holder.Id) to exit after release. Observed still running." }
            if ($holder.ExitCode -ne 0) {
                throw "Expected fixture PID $($holder.Id) to acknowledge release with exit 0. Observed $($holder.ExitCode)."
            }
            Write-Host "Holder outcome: fixture PID $($holder.Id) released both leases on request and exited 0."
        }
    } catch {
        [Console]::Error.WriteLine("S2 lease test | $($_.Exception.Message) | fixture PID $($holder.Id), exited=$($holder.HasExited)")
        try {
            Initialize-ModuleFileDiagnostics
            foreach ($file in $Paths) { Write-ModuleFileUsers $file }
        } catch { [Console]::Error.WriteLine("File-holder diagnostics unavailable: $($_.Exception.Message)") }
        throw
    } finally {
        try {
            if (!$holder.HasExited) {
                $holder.StandardInput.BaseStream.Close()
                if (!$holder.WaitForExit(5000)) { $holder.Kill(); $holder.WaitForExit() }
            }
        } finally { $holder.Dispose() }
    }
}

function Get-EightWestService {
    $items = @(Get-CimInstance -ClassName Win32_Service -Filter "Name='EightWestAgent'")
    return $items
}

function Wait-EightWestServiceRunning {
    param([int]$TimeoutSeconds = 30)
    $deadline = [DateTime]::UtcNow.AddSeconds($TimeoutSeconds)
    do {
        $services = @(Get-EightWestService)
        if ($services.Count -eq 1 -and $services[0].State -eq 'Running') { return $services[0] }
        Start-Sleep -Seconds 1
    } while ([DateTime]::UtcNow -lt $deadline)
    $observed = @($services | ForEach-Object { $_.State }) -join ', '
    throw "Expected one Running EightWestAgent within $TimeoutSeconds seconds. Observed $($services.Count) service(s) [$observed]."
}

function Wait-LegacyInstallTreeRemoved {
    param(
        [Parameter(Mandatory)][string]$Path,
        [int]$TimeoutSeconds = 75
    )
    $deadline = [DateTime]::UtcNow.AddSeconds($TimeoutSeconds)
    do {
        if (-not (Test-Path -LiteralPath $Path)) { return }
        Start-Sleep -Seconds 1
    } while ([DateTime]::UtcNow -lt $deadline)
    throw "The legacy install tree remained after the bounded committed-upgrade cleanup window."
}

function Read-AgentStateJson {
    param([Parameter(Mandatory)][string]$Path)
    for ($attempt = 1; $attempt -le 20; $attempt++) {
        try {
            return Get-Content -LiteralPath $Path -Raw | ConvertFrom-Json
        }
        catch {
            if ($attempt -eq 20) {
                throw 'The agent state file was not readable as JSON after bounded retries.'
            }
            Start-Sleep -Milliseconds 250
        }
    }
}

function Assert-OneAutomaticRunningService {
    param([Parameter(Mandatory)][string]$ExpectedExe)
    $services = @(Get-EightWestService)
    if ($services.Count -ne 1) { throw "Expected one EightWestAgent service; found $($services.Count)." }
    $service = $services[0]
    if ($service.StartMode -ne 'Auto' -or $service.State -ne 'Running') {
        throw "Expected EightWestAgent Automatic + Running. Observed $($service.StartMode) + $($service.State)."
    }
    $actualExe = ([string]$service.PathName).Trim().Trim('"')
    if (-not [string]::Equals($actualExe, $ExpectedExe, [StringComparison]::OrdinalIgnoreCase)) {
        throw "Expected EightWestAgent at $ExpectedExe. Observed $actualExe."
    }
}

function New-FakeEnrollmentKey {
    $bytes = New-Object byte[] 32
    $rng = [Security.Cryptography.RandomNumberGenerator]::Create()
    try { $rng.GetBytes($bytes) } finally { $rng.Dispose() }
    return ([BitConverter]::ToString($bytes)).Replace('-', '')
}

function Set-ProtectedInstallerCacheAcl {
    param([Parameter(Mandatory)][string]$Path)
    $systemSid = New-Object -TypeName System.Security.Principal.SecurityIdentifier `
        -ArgumentList 'S-1-5-18'
    $adminsSid = New-Object -TypeName System.Security.Principal.SecurityIdentifier `
        -ArgumentList 'S-1-5-32-544'
    $acl = New-Object System.Security.AccessControl.DirectorySecurity
    $acl.SetOwner($adminsSid)
    $acl.SetAccessRuleProtection($true, $false)
    foreach ($sid in @($systemSid, $adminsSid)) {
        $rule = New-Object System.Security.AccessControl.FileSystemAccessRule(
            $sid,
            [System.Security.AccessControl.FileSystemRights]::FullControl,
            ([System.Security.AccessControl.InheritanceFlags]::ContainerInherit -bor
             [System.Security.AccessControl.InheritanceFlags]::ObjectInherit),
            [System.Security.AccessControl.PropagationFlags]::None,
            [System.Security.AccessControl.AccessControlType]::Allow)
        $acl.AddAccessRule($rule) | Out-Null
    }
    Set-Acl -LiteralPath $Path -AclObject $acl

    $actual = Get-Acl -LiteralPath $Path
    if (-not $actual.AreAccessRulesProtected) {
        throw 'Installer cache ACL still inherits access rules.'
    }
    $expectedSids = @('S-1-5-18', 'S-1-5-32-544')
    if (@($actual.Access).Count -ne 2) {
        throw 'Installer cache ACL does not contain exactly the two intended access rules.'
    }
    foreach ($rule in $actual.Access) {
        $sid = $rule.IdentityReference.Translate(
            [System.Security.Principal.SecurityIdentifier]).Value
        if ($sid -notin $expectedSids -or
            $rule.AccessControlType -ne [System.Security.AccessControl.AccessControlType]::Allow -or
            ($rule.FileSystemRights -band [System.Security.AccessControl.FileSystemRights]::FullControl) -ne
                [System.Security.AccessControl.FileSystemRights]::FullControl) {
            throw 'Installer cache ACL contains an unexpected access rule.'
        }
    }
}

function Remove-ExactOwnedTree {
    param(
        [Parameter(Mandatory)][string]$Path,
        [Parameter(Mandatory)][string[]]$AllowedPaths
    )
    if (-not (Test-Path -LiteralPath $Path)) { return }
    $full = [IO.Path]::GetFullPath($Path).TrimEnd('\')
    $allowed = @($AllowedPaths | ForEach-Object { [IO.Path]::GetFullPath($_).TrimEnd('\') })
    if (-not ($allowed | Where-Object {
        [string]::Equals($_, $full, [StringComparison]::OrdinalIgnoreCase)
    })) {
        throw 'Refusing recursive cleanup outside the exact test-owned paths.'
    }
    Remove-Item -LiteralPath $full -Recurse -Force
}

function Assert-EffectiveOutboundProgramBlock {
    param(
        [Parameter(Mandatory)][string]$RuleName,
        [Parameter(Mandatory)][string]$Program
    )
    $firewallService = Get-Service -Name MpsSvc -ErrorAction Stop
    if ($firewallService.Status -ne [System.ServiceProcess.ServiceControllerStatus]::Running) {
        throw 'Windows Firewall is not running; the no-production-contact boundary is unavailable.'
    }
    $profiles = @(Get-NetFirewallProfile -PolicyStore ActiveStore -ErrorAction Stop)
    if ($profiles.Count -lt 3 -or @($profiles | Where-Object {
            [string]$_.Enabled -ne 'True' -or [string]$_.AllowLocalFirewallRules -eq 'False'
        }).Count -gt 0) {
        throw 'Every firewall profile must be enabled and allow local rules for this integration proof.'
    }
    $rules = @(Get-NetFirewallRule -PolicyStore ActiveStore -Name $RuleName -ErrorAction Stop)
    if ($rules.Count -ne 1 -or [string]$rules[0].Enabled -ne 'True' -or
        [string]$rules[0].Direction -ne 'Outbound' -or
        [string]$rules[0].Action -ne 'Block' -or [string]$rules[0].Profile -ne 'Any') {
        throw 'The exact outbound fixture rule is not effective in the ActiveStore.'
    }
    $filters = @(Get-NetFirewallApplicationFilter -AssociatedNetFirewallRule $rules[0] `
        -ErrorAction Stop)
    if ($filters.Count -ne 1 -or -not [string]::Equals(
            [IO.Path]::GetFullPath([string]$filters[0].Program),
            [IO.Path]::GetFullPath($Program), [StringComparison]::OrdinalIgnoreCase)) {
        throw 'The active outbound block is not scoped to the exact fixture executable.'
    }
}

if ($env:OS -ne 'Windows_NT' -or -not [Environment]::Is64BitOperatingSystem -or
    -not [Environment]::Is64BitProcess) {
    throw 'The cross-architecture upgrade proof requires 64-bit Windows and 64-bit PowerShell.'
}
if (-not (Test-IsAdministrator)) {
    throw 'The cross-architecture upgrade proof requires an elevated administrator runner.'
}
if (-not $AllowLocal -and $env:GITHUB_ACTIONS -ne 'true') {
    throw 'REFUSED: this mutating integration test runs only on GitHub Actions unless -AllowLocal is explicit.'
}

$repoRoot = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..\..\..')).Path
$productWxs = Join-Path $repoRoot 'agent\installer\Product.wxs'
. (Join-Path $PSScriptRoot 'ModuleFileEvidence.ps1')
$legacyWxs = Join-Path $PSScriptRoot 'Legacy1210X86.wxs'
$legacyProject = Join-Path $PSScriptRoot 'LegacyServiceFixture.csproj'
$rollbackSeam = Join-Path $PSScriptRoot 'New-ForcedRollbackProduct.ps1'
$agentProject = Join-Path $repoRoot 'agent\EightWestAgent\EightWestAgent.csproj'
$validator = Join-Path $repoRoot 'agent\Test-MilepostMsi.ps1'

$programFiles = [Environment]::GetFolderPath([Environment+SpecialFolder]::ProgramFiles)
$programFilesX86 = [Environment]::GetFolderPath([Environment+SpecialFolder]::ProgramFilesX86)
$oldInstallDir = Join-Path $programFilesX86 '8 West IT\Agent'
$newInstallDir = Join-Path $programFiles '8 West IT\Agent'
$newVendorDir = Split-Path -Parent $newInstallDir
$vendorWasPresent = Test-Path -LiteralPath $newVendorDir
$oldExe = Join-Path $oldInstallDir 'EightWestAgent.exe'
$newExe = Join-Path $newInstallDir 'EightWestAgent.exe'
$programDataRoot = Join-Path ([Environment]::GetFolderPath(
        [Environment+SpecialFolder]::CommonApplicationData)) '8WestIT'
$stateDir = Join-Path $programDataRoot 'Agent'
$statePath = Join-Path $stateDir 'state.json'
$cacheDir = Join-Path $programDataRoot 'InstallerCache'

$existingProducts = @(Get-MilepostRegistrations)
$existingServices = @(Get-EightWestService)
$occupiedPaths = @(
    @($oldInstallDir, $newInstallDir, $programDataRoot) |
        Where-Object { Test-Path -LiteralPath $_ }
)
if ($existingProducts.Count -gt 0 -or $existingServices.Count -gt 0 -or
    $occupiedPaths.Count -gt 0 -or
    (Test-RegistryKeyInView -View ([Microsoft.Win32.RegistryView]::Registry64)) -or
    (Test-RegistryKeyInView -View ([Microsoft.Win32.RegistryView]::Registry32))) {
    throw 'REFUSED: an existing Milepost product, service, path, ProgramData tree, or registry configuration is present.'
}

$wix = Get-Command wix -ErrorAction Stop
$wixVersion = (& $wix.Source --version | Out-String).Trim()
if ($LASTEXITCODE -ne 0 -or $wixVersion -notmatch '^5\.0\.2(?:\+|$)') {
    throw "WiX 5.0.2 is required; received '$wixVersion'."
}

$versionNode = Select-Xml -LiteralPath $agentProject -XPath '/Project/PropertyGroup/Version' |
    Select-Object -First 1
if ($null -eq $versionNode -or [string]::IsNullOrWhiteSpace($versionNode.Node.InnerText)) {
    throw 'Could not determine the current agent version.'
}
$agentVersion = $versionNode.Node.InnerText.Trim()
$msiVersion = $agentVersion
if (($msiVersion -split '\.').Count -eq 3) { $msiVersion += '.0' }
if ([version]$msiVersion -le [version]'1.21.0.0') {
    throw "The current version '$msiVersion' is not newer than the x86 fixture."
}

$tempParent = if ([string]::IsNullOrWhiteSpace($env:RUNNER_TEMP)) {
    [IO.Path]::GetTempPath()
} else {
    $env:RUNNER_TEMP
}
$testRoot = Join-Path $tempParent ('milepost-cross-arch-' + [guid]::NewGuid().ToString('N'))
$legacyBind = Join-Path $testRoot 'legacy-bind'
$newBind = Join-Path $testRoot 'new-bind'
$packageDir = Join-Path $testRoot 'packages'
$legacyMsi = Join-Path $packageDir 'milepost-1.21.0-x86.msi'
$newStagingMsi = Join-Path $packageDir ('milepost-' + $msiVersion + '-x64.msi')
$rollbackWxs = Join-Path $testRoot 'Product.ForcedRollback.wxs'
$rollbackMsi = Join-Path $packageDir ('milepost-' + $msiVersion + '-forced-rollback.msi')
$rollbackLog = Join-Path $testRoot 'forced-rollback.log'
$legacyProductCode = ''
$newProductCode = ''
$rollbackProductCode = ''
$predecessorProductCode = ''
$s2PredecessorCode = ''
$replacementCode = ''
$cachedMsi = ''
$firewallRuleName = 'MilepostHotfixUpgradeProof-' + [guid]::NewGuid().ToString('N')
$firewallRuleCreated = $false
$fakeEnrollKey = New-FakeEnrollmentKey
$fakeAgentUid = 'ci-agent-' + [guid]::NewGuid().ToString('N')
$fakeAuthToken = 'ci-token-' + [guid]::NewGuid().ToString('N')
$legacyFileHashes = @{}
$stateHash = ''
$s2Expected = ''
$s2Log = ''
$s2FailurePrinted = $false

$ownedTrees = @($oldInstallDir, $newInstallDir, $stateDir, $cacheDir,
    $testRoot, $legacyBind, $newBind, $packageDir)

try {
    New-Item -ItemType Directory -Path $legacyBind, $newBind, $packageDir -Force | Out-Null

    & dotnet build $legacyProject -c Release -o $legacyBind --nologo
    if ($LASTEXITCODE -ne 0) { throw "Legacy service fixture build failed with exit code $LASTEXITCODE." }
    $legacyExe = Join-Path $legacyBind 'EightWestAgent.exe'
    if (-not (Test-Path -LiteralPath $legacyExe -PathType Leaf)) {
        throw 'Legacy service fixture did not produce EightWestAgent.exe.'
    }
    Copy-Item -LiteralPath $legacyExe -Destination (Join-Path $legacyBind 'SharpSnmpLib.dll')
    Copy-Item -LiteralPath $legacyExe -Destination (Join-Path $legacyBind 'rustdesk-setup.exe')

    & $wix.Source build -arch x86 $legacyWxs -b $legacyBind -o $legacyMsi
    if ($LASTEXITCODE -ne 0) { throw "Legacy x86 MSI build failed with exit code $LASTEXITCODE." }

    $legacyRejected = $false
    try { & $validator -MsiPath $legacyMsi -ExpectedVersion '1.21.0.0' }
    catch {
        if ($_.Exception.Message -notmatch 'not an x64 MSI') { throw }
        $legacyRejected = $true
    }
    if (-not $legacyRejected) { throw 'The legacy fixture was not rejected as x86.' }

    & dotnet build $agentProject -c Release --nologo
    if ($LASTEXITCODE -ne 0) { throw "Current agent build failed with exit code $LASTEXITCODE." }
    $westyBin = Join-Path $repoRoot 'agent\WestyDesktop\bin\Release\net48'
    & dotnet build (Join-Path $repoRoot 'agent\WestyDesktop\WestyDesktop.csproj') -c Release --nologo
    if ($LASTEXITCODE -ne 0) { throw 'Westy companion build failed.' }
    $runtimeExe = & (Join-Path $repoRoot 'agent/EndpointRuntime/Fetch-Runtime.ps1')
    $runtimeBin = Split-Path -Parent $runtimeExe
    $cuaExe = & (Join-Path $repoRoot 'agent/CuaRuntime/Fetch-Runtime.ps1')
    $cuaBin = Split-Path -Parent $cuaExe
    $agentBin = Join-Path $repoRoot 'agent\EightWestAgent\bin\Release\net48'
    foreach ($name in @('EightWestAgent.exe', 'SharpSnmpLib.dll')) {
        $source = Join-Path $agentBin $name
        if (-not (Test-Path -LiteralPath $source -PathType Leaf)) {
            throw "Current agent build output is missing $name."
        }
        Copy-Item -LiteralPath $source -Destination (Join-Path $newBind $name)
    }
    # Deliberately invalid as RustDesk, so even an unexpected provisioning attempt
    # exercises the agent's verified-download failure boundary without running a tool.
    Copy-Item -LiteralPath $legacyExe -Destination (Join-Path $newBind 'rustdesk-setup.exe')

    & $wix.Source build -arch x64 $productWxs -ext WixToolset.Util.wixext `
        -d BundleRustDesk=1 '-d' "AgentVersion=$msiVersion" '-d' "WestyBin=$westyBin" '-d' "RuntimeBin=$runtimeBin" "-d" "CuaBin=$cuaBin" -b $newBind -o $newStagingMsi
    if ($LASTEXITCODE -ne 0) { throw "Current x64 MSI build failed with exit code $LASTEXITCODE." }
    & $validator -MsiPath $newStagingMsi -ExpectedVersion $msiVersion

    $productSourceHash = (Get-FileHash -LiteralPath $productWxs -Algorithm SHA256).Hash
    & $rollbackSeam -InputWxs $productWxs -OutputWxs $rollbackWxs
    if ((Get-FileHash -LiteralPath $productWxs -Algorithm SHA256).Hash -cne $productSourceHash) {
        throw 'The CI rollback seam modified production Product.wxs.'
    }
    & $wix.Source build -arch x64 $rollbackWxs -ext WixToolset.Util.wixext `
        -d BundleRustDesk=1 '-d' "AgentVersion=$msiVersion" '-d' "WestyBin=$westyBin" '-d' "RuntimeBin=$runtimeBin" "-d" "CuaBin=$cuaBin" -b $newBind -o $rollbackMsi
    if ($LASTEXITCODE -ne 0) { throw "Forced-rollback x64 MSI build failed with exit code $LASTEXITCODE." }
    & $validator -MsiPath $rollbackMsi -ExpectedVersion $msiVersion

    $legacyProductCode = Get-MsiProperty -Path $legacyMsi -Name 'ProductCode'
    $newProductCode = Get-MsiProperty -Path $newStagingMsi -Name 'ProductCode'
    $rollbackProductCode = Get-MsiProperty -Path $rollbackMsi -Name 'ProductCode'
    if ($legacyProductCode -notmatch '^\{[0-9A-Fa-f-]{36}\}$' -or
        $newProductCode -notmatch '^\{[0-9A-Fa-f-]{36}\}$' -or
        $rollbackProductCode -notmatch '^\{[0-9A-Fa-f-]{36}\}$' -or
        [string]::Equals($legacyProductCode, $newProductCode,
            [StringComparison]::OrdinalIgnoreCase) -or
        [string]::Equals($legacyProductCode, $rollbackProductCode,
            [StringComparison]::OrdinalIgnoreCase)) {
        throw 'The fixture MSIs do not have valid cross-version ProductCodes.'
    }

    Invoke-MsiInstall -Path $legacyMsi -EnrollKey $fakeEnrollKey -Portal 'https://127.0.0.1'
    $null = Wait-EightWestServiceRunning

    $legacyProducts = @(Get-MilepostRegistrations)
    if ($legacyProducts.Count -ne 1 -or
        -not [string]::Equals($legacyProducts[0].ProductCode, $legacyProductCode,
            [StringComparison]::OrdinalIgnoreCase) -or
        $legacyProducts[0].Version -cne '1.21.0.0') {
        throw 'The x86 fixture did not create exactly one expected ARP entry.'
    }
    Assert-OneAutomaticRunningService -ExpectedExe $oldExe
    foreach ($name in @('EightWestAgent.exe', 'SharpSnmpLib.dll', 'rustdesk-setup.exe')) {
        $installedLegacyFile = Join-Path $oldInstallDir $name
        if (-not (Test-Path -LiteralPath $installedLegacyFile -PathType Leaf)) {
            throw "The x86 fixture is missing $name from its legacy install tree."
        }
        $legacyFileHashes[$name] = (Get-FileHash -LiteralPath $installedLegacyFile `
            -Algorithm SHA256).Hash
    }

    # Faithfulness check: the field package was Intel/x86 but its authored
    # components were always64, so MSI-owned config initially lands in Registry64.
    if ((Get-RegistryString -View ([Microsoft.Win32.RegistryView]::Registry64) `
            -Name 'PortalUrl') -cne 'https://127.0.0.1' -or
        (Get-RegistryString -View ([Microsoft.Win32.RegistryView]::Registry64) `
            -Name 'EnrollKey') -cne $fakeEnrollKey -or
        (Test-RegistryKeyInView -View ([Microsoft.Win32.RegistryView]::Registry32))) {
        throw 'The reconstructed 1.21.0 fixture does not match the field registry-view behavior.'
    }

    # Add non-MSI config in the legacy 32-bit view. The current service must
    # canonicalize these supported values into Registry64 and remove Registry32.
    Set-RegistryStrings -View ([Microsoft.Win32.RegistryView]::Registry32) -Values @{
        PortalUrl = 'https://127.0.0.1'
        EnrollKey = $fakeEnrollKey
        RealtimeEnabled = '0'
        AutoUpdateEnabled = '0'
    }

    # Unowned legacy adjacent configuration intentionally keeps the old Agent
    # directory present during early removal. The new runtime must migrate only
    # these known optional values, then remove this file/tree after success.
    $legacyConfigPath = Join-Path $oldInstallDir 'config.json'
    $legacyRustDeskUrl = 'https://127.0.0.1/rustdesk-setup.exe'
    $legacyRustDeskSha = ('a' * 64)
    $legacyRealtimeUrl = 'wss://127.0.0.1/realtime'
    $legacyConfig = [ordered]@{
        PortalUrl = 'https://127.0.0.1'
        EnrollKey = $fakeEnrollKey
        RustDeskUrl = $legacyRustDeskUrl
        RustDeskSha256 = $legacyRustDeskSha
        RealtimeUrl = $legacyRealtimeUrl
        RealtimeEnabled = '0'
        AutoUpdateEnabled = '0'
    }
    [IO.File]::WriteAllText($legacyConfigPath,
        ($legacyConfig | ConvertTo-Json -Depth 3), (New-Object Text.UTF8Encoding($false)))
    $legacyConfigHash = (Get-FileHash -LiteralPath $legacyConfigPath -Algorithm SHA256).Hash

    New-Item -ItemType Directory -Path $stateDir -Force | Out-Null
    $state = [ordered]@{
        AgentUid = $fakeAgentUid
        AuthToken = $fakeAuthToken
        RustDeskPassword = ''
        RustDeskRelayHost = 'relay.invalid'
        RustDeskRelayKey = ('ci-' + 'public-key')
        SeenJobIds = @(42)
        ResultOutbox = @()
    }
    $stateJson = $state | ConvertTo-Json -Depth 5 -Compress
    [IO.File]::WriteAllText($statePath, $stateJson, (New-Object Text.UTF8Encoding($false)))
    $stateHash = (Get-FileHash -LiteralPath $statePath -Algorithm SHA256).Hash

    # Match the field's Error 1706 precondition: the originally delivered 1.21.0
    # MSI no longer exists. Upgrade and rollback must rely on Windows Installer's
    # registered/cache state, never this build-time source path.
    Remove-Item -LiteralPath $legacyMsi -Force
    if (Test-Path -LiteralPath $legacyMsi) {
        throw 'The legacy missing-source precondition could not be established.'
    }

    # First prove rollback. This x64 MSI is the exact current Product.wxs with a
    # CI-only Type-19 action after RemoveExistingProducts. The legacy uninstall
    # must be rolled back completely when that later action returns 1603.
    Invoke-MsiInstallExpectingFailure -Path $rollbackMsi -LogPath $rollbackLog `
        -SensitiveValues @($fakeEnrollKey, $fakeAuthToken)
    $null = Wait-EightWestServiceRunning
    $rollbackProducts = @(Get-MilepostRegistrations)
    if ($rollbackProducts.Count -ne 1 -or
        -not [string]::Equals($rollbackProducts[0].ProductCode, $legacyProductCode,
            [StringComparison]::OrdinalIgnoreCase) -or
        $rollbackProducts[0].Version -cne '1.21.0.0') {
        throw 'Forced x64 failure did not restore the single 1.21.0 ARP entry.'
    }
    Assert-OneAutomaticRunningService -ExpectedExe $oldExe
    foreach ($name in @('EightWestAgent.exe', 'SharpSnmpLib.dll', 'rustdesk-setup.exe')) {
        $restoredLegacyFile = Join-Path $oldInstallDir $name
        if (-not (Test-Path -LiteralPath $restoredLegacyFile -PathType Leaf)) {
            throw "Forced rollback did not restore legacy file $name."
        }
        if ((Get-FileHash -LiteralPath $restoredLegacyFile -Algorithm SHA256).Hash -cne
            $legacyFileHashes[$name]) {
            throw "Forced rollback did not restore legacy file $name byte-for-byte."
        }
    }
    if (Test-Path -LiteralPath $newInstallDir) {
        throw 'Forced rollback left a current x64 install tree behind.'
    }
    if (-not (Test-Path -LiteralPath $legacyConfigPath -PathType Leaf) -or
        (Get-FileHash -LiteralPath $legacyConfigPath -Algorithm SHA256).Hash -cne $legacyConfigHash) {
        throw 'Forced rollback did not preserve the unowned legacy config.json byte-for-byte.'
    }
    if ((Get-RegistryString -View ([Microsoft.Win32.RegistryView]::Registry64) `
            -Name 'PortalUrl') -cne 'https://127.0.0.1' -or
        (Get-RegistryString -View ([Microsoft.Win32.RegistryView]::Registry64) `
            -Name 'EnrollKey') -cne $fakeEnrollKey -or
        (Get-RegistryString -View ([Microsoft.Win32.RegistryView]::Registry32) `
            -Name 'PortalUrl') -cne 'https://127.0.0.1' -or
        (Get-RegistryString -View ([Microsoft.Win32.RegistryView]::Registry32) `
            -Name 'EnrollKey') -cne $fakeEnrollKey -or
        (Get-RegistryString -View ([Microsoft.Win32.RegistryView]::Registry32) `
            -Name 'RealtimeEnabled') -cne '0' -or
        (Get-RegistryString -View ([Microsoft.Win32.RegistryView]::Registry32) `
            -Name 'AutoUpdateEnabled') -cne '0') {
        throw 'Forced rollback did not restore Registry64 and preserve Registry32 configuration.'
    }
    if ($null -ne (Get-RegistryString -View ([Microsoft.Win32.RegistryView]::Registry64) `
            -Name 'InstallCommitVersion')) {
        throw 'Forced rollback left a false x64 transaction commit marker.'
    }
    $rollbackState = Read-AgentStateJson -Path $statePath
    if ($rollbackState.AgentUid -cne $fakeAgentUid -or
        $rollbackState.AuthToken -cne $fakeAuthToken -or
        $rollbackState.RustDeskRelayHost -cne 'relay.invalid' -or
        $rollbackState.RustDeskRelayKey -cne ('ci-' + 'public-key') -or
        42 -notin @($rollbackState.SeenJobIds)) {
        throw 'Forced rollback did not preserve ProgramData identity state.'
    }
    if ((Get-FileHash -LiteralPath $statePath -Algorithm SHA256).Hash -cne $stateHash) {
        throw 'Forced rollback did not preserve ProgramData state.json byte-for-byte.'
    }

    # Make config.json the sole remaining source of portal/enrollment identity.
    # This specifically proves that the incoming MSI defaults cannot shadow and
    # then delete real legacy values. Registry32 still carries optional settings
    # so its independent canonicalization/cleanup path remains covered.
    foreach ($view in @([Microsoft.Win32.RegistryView]::Registry64,
                         [Microsoft.Win32.RegistryView]::Registry32)) {
        Remove-RegistryValues -View $view -Names @('PortalUrl', 'EnrollKey')
        if ($null -ne (Get-RegistryString -View $view -Name 'PortalUrl') -or
            $null -ne (Get-RegistryString -View $view -Name 'EnrollKey')) {
            throw 'The identity-only config.json precondition could not be established.'
        }
    }

    # Fail-safe network boundary for this CI-only service execution. If the
    # config migration regresses, the new executable still cannot contact any
    # production endpoint while the test proves file-only identity migration.
    $null = New-NetFirewallRule -Name $firewallRuleName -DisplayName $firewallRuleName `
        -Direction Outbound -Action Block -Program $newExe -Profile Any -Enabled True
    $firewallRuleCreated = $true
    Assert-EffectiveOutboundProgramBlock -RuleName $firewallRuleName -Program $newExe

    New-Item -ItemType Directory -Path $cacheDir -Force | Out-Null
    Set-ProtectedInstallerCacheAcl -Path $cacheDir
    $newHash = (Get-FileHash -LiteralPath $newStagingMsi -Algorithm SHA256).Hash.ToLowerInvariant()
    $cachedMsi = Join-Path $cacheDir ('milepost-agent-' + $newHash + '.msi')
    Copy-Item -LiteralPath $newStagingMsi -Destination $cachedMsi
    if ((Get-FileHash -LiteralPath $cachedMsi -Algorithm SHA256).Hash.ToLowerInvariant() -ne $newHash) {
        throw 'The retained MSI source did not match the verified build artifact.'
    }

    # Supply neither identity property on the x64 install. The production MSI
    # writes its defaults first; service startup must replace only those defaults
    # from legacy config.json. The loopback result is asserted before PASS.
    Invoke-MsiInstall -Path $cachedMsi
    $null = Wait-EightWestServiceRunning
    # The field crash occurred about 11 seconds after install. Stay beyond that
    # window and prove the service did not merely report a transient Running state.
    Start-Sleep -Seconds 15
    Assert-OneAutomaticRunningService -ExpectedExe $newExe
    # Runtime cleanup intentionally waits 30 seconds before proving the new ARP
    # registration committed. Give that rollback-safe finalizer a bounded window,
    # then reconfirm that the core service stayed healthy throughout it.
    Wait-LegacyInstallTreeRemoved -Path $oldInstallDir
    Assert-OneAutomaticRunningService -ExpectedExe $newExe

    $currentProducts = @(Get-MilepostRegistrations)
    if ($currentProducts.Count -ne 1 -or
        -not [string]::Equals($currentProducts[0].ProductCode, $newProductCode,
            [StringComparison]::OrdinalIgnoreCase) -or
        $currentProducts[0].Version -cne $msiVersion) {
        throw 'The x64 major upgrade did not leave exactly one expected ARP entry.'
    }
    if ((Get-RegistryString -View ([Microsoft.Win32.RegistryView]::Registry64) `
            -Name 'InstallCommitVersion') -cne $agentVersion) {
        throw 'The successful x64 transaction did not publish its durable commit marker.'
    }
    foreach ($name in @('EightWestAgent.exe', 'SharpSnmpLib.dll', 'rustdesk-setup.exe')) {
        if (-not (Test-Path -LiteralPath (Join-Path $newInstallDir $name) -PathType Leaf)) {
            throw "The x64 install is missing $name from its canonical tree."
        }
    }
    if (Test-Path -LiteralPath (Join-Path $newInstallDir 'config.json')) {
        throw 'Legacy config.json was copied into the new install tree instead of canonicalized.'
    }

    $expectedCanonicalConfig = @(
        @('PortalUrl', 'https://127.0.0.1'),
        @('EnrollKey', $fakeEnrollKey),
        @('RustDeskUrl', $legacyRustDeskUrl),
        @('RustDeskSha256', $legacyRustDeskSha),
        @('RealtimeUrl', $legacyRealtimeUrl),
        @('RealtimeEnabled', '0'),
        @('AutoUpdateEnabled', '0')
    )
    foreach ($pair in $expectedCanonicalConfig) {
        if ((Get-RegistryString -View ([Microsoft.Win32.RegistryView]::Registry64) `
                -Name $pair[0]) -cne $pair[1]) {
            throw "Canonical Registry64 value '$($pair[0])' was not preserved."
        }
    }
    if (Test-RegistryKeyInView -View ([Microsoft.Win32.RegistryView]::Registry32)) {
        throw 'Legacy Registry32 configuration remains after canonical migration.'
    }

    $preservedState = Read-AgentStateJson -Path $statePath
    if ($preservedState.AgentUid -cne $fakeAgentUid -or
        $preservedState.AuthToken -cne $fakeAuthToken -or
        $preservedState.RustDeskRelayHost -cne 'relay.invalid' -or
        $preservedState.RustDeskRelayKey -cne ('ci-' + 'public-key') -or
        42 -notin @($preservedState.SeenJobIds)) {
        throw 'ProgramData identity/enrollment state was not preserved by the upgrade.'
    }

    $installer = $null
    try {
        $installer = New-Object -ComObject WindowsInstaller.Installer
        $installSource = [string]$installer.ProductInfo($newProductCode, 'InstallSource')
    }
    finally {
        if ($null -ne $installer -and [Runtime.InteropServices.Marshal]::IsComObject($installer)) {
            [void][Runtime.InteropServices.Marshal]::FinalReleaseComObject($installer)
        }
    }
    $expectedSource = [IO.Path]::GetFullPath($cacheDir).TrimEnd('\')
    if (-not [string]::Equals($installSource.TrimEnd('\'), $expectedSource,
            [StringComparison]::OrdinalIgnoreCase)) {
        throw 'Windows Installer did not retain the protected cache as its install source.'
    }

    # Delete the delivery/build copy and its bind tree. Repair must resolve the
    # exact retained, hash-addressed MSI rather than accidentally using staging.
    # Removing a packaged file makes this an actual source-recovery proof, not
    # merely a successful no-op maintenance transaction.
    $repairProbePath = Join-Path $newInstallDir 'rustdesk-setup.exe'
    $repairProbeHash = (Get-FileHash -LiteralPath $repairProbePath -Algorithm SHA256).Hash
    Remove-Item -LiteralPath $newStagingMsi -Force
    Remove-ExactOwnedTree -Path $newBind -AllowedPaths $ownedTrees
    Remove-Item -LiteralPath $repairProbePath -Force
    if (Test-Path -LiteralPath $repairProbePath) {
        throw 'The packaged repair-probe file could not be removed before source recovery.'
    }
    Invoke-MsiProductAction -Action Repair -ProductCode $newProductCode
    $null = Wait-EightWestServiceRunning
    Start-Sleep -Seconds 3
    Assert-OneAutomaticRunningService -ExpectedExe $newExe
    if (-not (Test-Path -LiteralPath $repairProbePath -PathType Leaf) -or
        (Get-FileHash -LiteralPath $repairProbePath -Algorithm SHA256).Hash -cne $repairProbeHash) {
        throw 'Repair did not restore the missing packaged file from retained source.'
    }
    if (-not (Test-Path -LiteralPath $cachedMsi -PathType Leaf) -or
        (Get-FileHash -LiteralPath $cachedMsi -Algorithm SHA256).Hash.ToLowerInvariant() -ne $newHash) {
        throw 'Repair did not retain the exact verified MSI cache source.'
    }

    $afterRepairProducts = @(Get-MilepostRegistrations)
    if ($afterRepairProducts.Count -ne 1 -or
        -not [string]::Equals($afterRepairProducts[0].ProductCode, $newProductCode,
            [StringComparison]::OrdinalIgnoreCase) -or
        $afterRepairProducts[0].Version -cne $msiVersion) {
        throw 'Repair changed the one-product registration invariant.'
    }
    foreach ($pair in $expectedCanonicalConfig) {
        if ((Get-RegistryString -View ([Microsoft.Win32.RegistryView]::Registry64) `
                -Name $pair[0]) -cne $pair[1]) {
            throw "Repair changed canonical Registry64 value '$($pair[0])'."
        }
    }
    if ((Test-RegistryKeyInView -View ([Microsoft.Win32.RegistryView]::Registry32)) -or
        (Test-Path -LiteralPath $oldInstallDir) -or
        (Test-Path -LiteralPath (Join-Path $newInstallDir 'config.json'))) {
        throw 'Repair recreated a legacy registry or filesystem configuration location.'
    }
    $stateAfterRepair = Read-AgentStateJson -Path $statePath
    if ($stateAfterRepair.AgentUid -cne $fakeAgentUid -or
        $stateAfterRepair.AuthToken -cne $fakeAuthToken -or
        $stateAfterRepair.RustDeskRelayHost -cne 'relay.invalid' -or
        $stateAfterRepair.RustDeskRelayKey -cne ('ci-' + 'public-key') -or
        42 -notin @($stateAfterRepair.SeenJobIds)) {
        throw 'Repair did not preserve the canonical configuration and ProgramData identity state.'
    }
    if ((Get-RegistryString -View ([Microsoft.Win32.RegistryView]::Registry64) `
            -Name 'InstallCommitVersion') -cne $agentVersion) {
        throw 'Repair did not preserve the durable x64 install commit marker.'
    }

    Write-Host "PASS: the reconstructed 1.21.0 x86 fixture upgraded to $msiVersion x64 with one product and one service."
    Write-Host 'PASS: forced failure after RemoveExistingProducts restored the complete 1.21.0 installation.'
    Write-Host 'PASS: file-only legacy identity and optional values migrated to Registry64; the x86 tree was removed.'
    Write-Host 'PASS: Registry64 configuration and ProgramData identity state were preserved; Registry32 was removed.'
    Write-Host 'PASS: the service remained Automatic + Running beyond the field failure window.'
    Write-Host 'PASS: repair succeeded from the protected retained MSI after staging was removed.'

    # Build the exact source used for the prior 1.26.3 signing run. Never retag
    # today's code as the predecessor. Full checkout history is read-only, and
    # only its agent tree is archived into this test's owned temporary root.
    $predecessorCommit = 'c1b94cd5735182393255ce013fdab60f93200b0b'
    $resolvedPredecessor = (& git -C $repoRoot rev-parse ($predecessorCommit + '^{commit}') | Out-String).Trim()
    if ($LASTEXITCODE -ne 0 -or $resolvedPredecessor -cne $predecessorCommit) {
        throw 'The exact 1.26.3 predecessor commit is unavailable.'
    }
    if ([version]$msiVersion -le [version]'1.26.3.0') {
        throw 'The new MSI must be newer than the installed 1.26.3 predecessor.'
    }
    $predecessorRoot = Join-Path $testRoot 'predecessor-source'
    $predecessorArchive = Join-Path $testRoot 'predecessor-agent.zip'
    & git -C $repoRoot archive --format=zip ('--output=' + $predecessorArchive) $predecessorCommit -- agent
    if ($LASTEXITCODE -ne 0) { throw 'The pinned predecessor agent archive could not be created.' }
    Expand-Archive -LiteralPath $predecessorArchive -DestinationPath $predecessorRoot

    # The historical companion embeds this unchanged image outside agent/.
    # Copy it only after proving the current bytes equal the pinned Git blob.
    $avatarRelative = 'portal/public/assets/img/westy-avatar.png'
    $pinnedAvatar = (& git -C $repoRoot rev-parse ($predecessorCommit + ':' + $avatarRelative) | Out-String).Trim()
    if ($LASTEXITCODE -ne 0) { throw 'The predecessor avatar blob is unavailable.' }
    $currentAvatar = (& git -C $repoRoot hash-object -- $avatarRelative | Out-String).Trim()
    if ($LASTEXITCODE -ne 0 -or $currentAvatar -cne $pinnedAvatar) {
        throw 'The companion resource differs from the pinned predecessor.'
    }
    $predecessorAvatar = Join-Path $predecessorRoot $avatarRelative
    New-Item -ItemType Directory -Path (Split-Path -Parent $predecessorAvatar) -Force | Out-Null
    Copy-Item -LiteralPath (Join-Path $repoRoot $avatarRelative) -Destination $predecessorAvatar
    $predecessorAgentProject = Join-Path $predecessorRoot 'agent\EightWestAgent\EightWestAgent.csproj'
    $predecessorCompanionProject = Join-Path $predecessorRoot 'agent\WestyDesktop\WestyDesktop.csproj'
    $predecessorAgentVersion = (Select-Xml -LiteralPath $predecessorAgentProject -XPath '/Project/PropertyGroup/Version').Node.InnerText
    $predecessorCompanionVersion = (Select-Xml -LiteralPath $predecessorCompanionProject -XPath '/Project/PropertyGroup/Version').Node.InnerText
    if ($predecessorAgentVersion -cne '1.26.3' -or $predecessorCompanionVersion -cne '0.1.0') {
        throw 'The pinned predecessor source versions do not match 1.26.3 / 0.1.0.'
    }
    & dotnet build $predecessorAgentProject -c Release --nologo
    if ($LASTEXITCODE -ne 0) { throw 'The pinned predecessor agent build failed.' }
    & dotnet build $predecessorCompanionProject -c Release --nologo
    if ($LASTEXITCODE -ne 0) { throw 'The pinned predecessor companion build failed.' }
    $predecessorBin = Join-Path $predecessorRoot 'agent\EightWestAgent\bin\Release\net48'
    $predecessorWestyBin = Join-Path $predecessorRoot 'agent\WestyDesktop\bin\Release\net48'
    Copy-Item -LiteralPath $legacyExe -Destination (Join-Path $predecessorBin 'rustdesk-setup.exe')
    $predecessorMsi = Join-Path $packageDir 'milepost-1.26.3-predecessor-x64.msi'
    & $wix.Source build -arch x64 (Join-Path $predecessorRoot 'agent\installer\Product.wxs') `
        -ext WixToolset.Util.wixext -d BundleRustDesk=1 '-d' 'AgentVersion=1.26.3.0' `
        '-d' "WestyBin=$predecessorWestyBin" -b $predecessorBin -o $predecessorMsi
    if ($LASTEXITCODE -ne 0) { throw 'The pinned predecessor MSI build failed.' }
    # Validate the immutable historical package with its matching pinned validator.
    # The current validator correctly requires the new execution runtime in new MSIs.
    & (Join-Path $predecessorRoot 'agent\Test-MilepostMsi.ps1') -MsiPath $predecessorMsi -ExpectedVersion '1.26.3.0'
    if ((Get-MsiProperty -Path $predecessorMsi -Name 'UpgradeCode') -cne
        (Get-MsiProperty -Path $cachedMsi -Name 'UpgradeCode')) {
        throw 'The new MSI changed the predecessor upgrade identity.'
    }
    $predecessorProductCode = Get-MsiProperty -Path $predecessorMsi -Name 'ProductCode'
    if ($predecessorProductCode -notmatch '^\{[0-9A-Fa-f-]{36}\}$' -or
        $predecessorProductCode -eq $newProductCode) {
        throw 'The predecessor and new MSI must have distinct valid product codes.'
    }

    # The first scenario is complete. Remove only its exact product, retain
    # synthetic identity/config and the effective outbound block, then install
    # the real predecessor binaries at the same canonical x64 paths.
    Invoke-MsiProductAction -Action Uninstall -ProductCode $newProductCode
    if (@(Get-MilepostRegistrations).Count -ne 0 -or @(Get-EightWestService).Count -ne 0) {
        throw 'The first scenario did not release its exact product/service.'
    }
    Remove-ExactOwnedTree -Path $newInstallDir -AllowedPaths $ownedTrees
    $predecessorConfig = @{}
    foreach ($pair in $expectedCanonicalConfig) { $predecessorConfig[$pair[0]] = $pair[1] }
    Set-RegistryStrings -View ([Microsoft.Win32.RegistryView]::Registry64) -Values $predecessorConfig
    Assert-EffectiveOutboundProgramBlock -RuleName $firewallRuleName -Program $newExe
    Invoke-MsiInstall -Path $predecessorMsi
    $null = Wait-EightWestServiceRunning
    Assert-OneAutomaticRunningService -ExpectedExe $newExe
    $installedCompanion = Join-Path $newInstallDir 'Westy\WestyDesktop.exe'
    $predecessorAgent = Join-Path $predecessorBin 'EightWestAgent.exe'
    $predecessorCompanion = Join-Path $predecessorWestyBin 'WestyDesktop.exe'
    Assert-InstalledPayload -Path $newExe -Source $predecessorAgent -ExpectedVersion '1.26.3.0'
    Assert-InstalledPayload -Path $installedCompanion -Source $predecessorCompanion -ExpectedVersion '0.1.0.0'
    $installedPredecessors = @(Get-MilepostRegistrations)
    if ($installedPredecessors.Count -ne 1 -or
        $installedPredecessors[0].ProductCode -ine $predecessorProductCode -or
        $installedPredecessors[0].Version -cne '1.26.3.0') {
        throw 'The pinned 1.26.3 predecessor was not the single installed product.'
    }

    Invoke-MsiInstallExpectingFailure -Path $rollbackMsi -LogPath $rollbackLog `
        -SensitiveValues @($fakeEnrollKey, $fakeAuthToken)
    $null = Wait-EightWestServiceRunning
    Assert-OneAutomaticRunningService -ExpectedExe $newExe
    Assert-InstalledPayload -Path $newExe -Source $predecessorAgent -ExpectedVersion '1.26.3.0'
    Assert-InstalledPayload -Path $installedCompanion -Source $predecessorCompanion -ExpectedVersion '0.1.0.0'
    $restoredPredecessors = @(Get-MilepostRegistrations)
    if ($restoredPredecessors.Count -ne 1 -or
        $restoredPredecessors[0].ProductCode -ine $predecessorProductCode -or
        $restoredPredecessors[0].Version -cne '1.26.3.0' -or
        (Get-RegistryString -View ([Microsoft.Win32.RegistryView]::Registry64) -Name 'InstallCommitVersion') -cne '1.26.3') {
        throw 'Forced upgrade failure did not restore the 1.26.3 registration and commit marker.'
    }
    if ((Test-Path -LiteralPath (Join-Path $newInstallDir 'Runtime\codex.exe')) -or (Test-Path -LiteralPath (Join-Path $newInstallDir 'Cua\cua-driver.exe'))) {
        throw 'Forced rollback left the candidate execution runtime installed with the predecessor.'
    }
    Write-Host 'PASS: forced post-removal failure restored the installed 1.26.3 agent and 0.1.0 companion byte-for-byte.'

    Invoke-MsiInstall -Path $cachedMsi
    $null = Wait-EightWestServiceRunning
    Start-Sleep -Seconds 15
    Assert-OneAutomaticRunningService -ExpectedExe $newExe
    Assert-InstalledPayload -Path $newExe -Source (Join-Path $agentBin 'EightWestAgent.exe') -ExpectedVersion $msiVersion
    $currentCompanionVersion = (Select-Xml -LiteralPath (Join-Path $repoRoot 'agent\WestyDesktop\WestyDesktop.csproj') -XPath '/Project/PropertyGroup/Version').Node.InnerText + '.0'
    Assert-InstalledPayload -Path $installedCompanion -Source (Join-Path $westyBin 'WestyDesktop.exe') -ExpectedVersion $currentCompanionVersion
    foreach ($runtimeFile in @('codex.exe', 'LICENSE', 'NOTICE')) {
        $installedRuntimeFile = Join-Path (Join-Path $newInstallDir 'Runtime') $runtimeFile
        $sourceRuntimeFile = Join-Path $runtimeBin $runtimeFile
        if (-not (Test-Path -LiteralPath $installedRuntimeFile -PathType Leaf) -or
            (Get-FileHash -LiteralPath $installedRuntimeFile -Algorithm SHA256).Hash -cne
            (Get-FileHash -LiteralPath $sourceRuntimeFile -Algorithm SHA256).Hash) {
            throw "The executed upgrade did not install the exact pinned runtime file '$runtimeFile'."
        }
    }
    $null = & (Join-Path $repoRoot 'agent/EndpointRuntime/Test-Runtime.ps1') -Path (Join-Path $newInstallDir 'Runtime\codex.exe')
    foreach ($cuaFile in @('cua-driver.exe','CUA-LICENSE.txt','CUA-NOTICE.txt')) {
        $installedCuaFile = Join-Path (Join-Path $newInstallDir 'Cua') $cuaFile
        if (!(Test-Path -LiteralPath $installedCuaFile -PathType Leaf) -or
            (Get-FileHash -LiteralPath $installedCuaFile).Hash -cne (Get-FileHash -LiteralPath (Join-Path $cuaBin $cuaFile)).Hash) { throw 'Cua upgrade payload differs from pinned input.' }
    }
    $null = & (Join-Path $repoRoot 'agent/CuaRuntime/Test-Runtime.ps1') -Path (Join-Path $newInstallDir 'Cua\cua-driver.exe')
    $upgradedProducts = @(Get-MilepostRegistrations)
    if ($upgradedProducts.Count -ne 1 -or $upgradedProducts[0].ProductCode -ine $newProductCode -or
        $upgradedProducts[0].Version -cne $msiVersion -or
        (Get-RegistryString -View ([Microsoft.Win32.RegistryView]::Registry64) -Name 'InstallCommitVersion') -cne $agentVersion) {
        throw 'The executed predecessor upgrade did not leave one current product and commit marker.'
    }
    foreach ($pair in $expectedCanonicalConfig) {
        if ((Get-RegistryString -View ([Microsoft.Win32.RegistryView]::Registry64) -Name $pair[0]) -cne $pair[1]) {
            throw "The predecessor upgrade changed synthetic configuration '$($pair[0])'."
        }
    }
    $upgradedIdentity = Read-AgentStateJson -Path $statePath
    if ($upgradedIdentity.AgentUid -cne $fakeAgentUid -or $upgradedIdentity.AuthToken -cne $fakeAuthToken -or
        $upgradedIdentity.RustDeskRelayHost -cne 'relay.invalid' -or
        $upgradedIdentity.RustDeskRelayKey -cne ('ci-' + 'public-key') -or 42 -notin @($upgradedIdentity.SeenJobIds)) {
        throw 'The predecessor upgrade changed synthetic ProgramData identity.'
    }
    Write-Host "PASS: installed pinned-source 1.26.3/0.1.0 upgraded to $agentVersion/$currentCompanionVersion with one product/service and exact payload hashes."
    Write-Host 'PASS: executed predecessor upgrade preserved synthetic configuration and identity; unsigned CI rebuild only, not signed-artifact acceptance.'

    # Build the actual bundled 1.27.0 source. Its product deliberately has no
    # RemoveFolderEx row, so separately exercise N's own nested removal below.
    $s2Expected = '1.28.0 standalone uninstall with no remaining installation tree'
    $s2Log = Join-Path $testRoot 's2-first-uninstall.log'
    Invoke-MsiProductAction -Action Uninstall -ProductCode $newProductCode -LogPath $s2Log -RequireNoRestart
    if (Test-Path -LiteralPath $newInstallDir) { throw "Expected no tree after N uninstall. Observed $newInstallDir." }
    Write-Host "PASS: $s2Expected."
    $s2Log = ''
    $s2Expected = 'archive and build of the pinned 1.27.0 source'
    $s2base = 'fc6ec8d24f7db62aef1a5c8584a143168bcd1c4c'
    $s2archive = Join-Path $testRoot 's2-predecessor.zip'
    $s2source = Join-Path $testRoot 's2-predecessor'
    git -C $repoRoot archive --format=zip ('--output=' + $s2archive) $s2base -- agent portal/resources/endpoint-shell-policy.json
    if ($LASTEXITCODE) { throw "Expected git archive of $s2base to exit 0. Observed $LASTEXITCODE." }
    Expand-Archive -LiteralPath $s2archive -DestinationPath $s2source
    foreach ($project in @('EightWestAgent','WestyDesktop')) {
        dotnet build (Join-Path $s2source "agent/$project/$project.csproj") -c Release --nologo
        if ($LASTEXITCODE) { throw "Expected dotnet build of 1.27.0 $project to exit 0. Observed $LASTEXITCODE." }
    }
    $s2bin = Join-Path $s2source 'agent/EightWestAgent/bin/Release/net48'
    $s2westy = Join-Path $s2source 'agent/WestyDesktop/bin/Release/net48'
    Copy-Item -LiteralPath $legacyExe -Destination (Join-Path $s2bin 'rustdesk-setup.exe')
    $s2previous = Join-Path $packageDir 's2-predecessor.msi'
    & $wix.Source build -arch x64 (Join-Path $s2source 'agent/installer/Product.wxs') -ext WixToolset.Util.wixext `
        -d BundleRustDesk=1 -d "WestyBin=$s2westy" -d "RuntimeBin=$runtimeBin" -d "CuaBin=$cuaBin" -b $s2bin -o $s2previous
    if ($LASTEXITCODE) { throw "Expected WiX to build the 1.27.0 MSI with exit 0. Observed $LASTEXITCODE." }
    $s2PredecessorCode = Get-MsiProperty -Path $s2previous -Name 'ProductCode'
    $s2Expected = 'a running 1.27.0 predecessor with the synthetic identity and configuration'
    Set-RegistryStrings -View ([Microsoft.Win32.RegistryView]::Registry64) -Values $predecessorConfig
    Invoke-MsiInstall -Path $s2previous
    $null = Wait-EightWestServiceRunning
    $verifyIdentity = {
        Assert-OneAutomaticRunningService -ExpectedExe $newExe
        $saved = Read-AgentStateJson -Path $statePath
        $uidMatches = $saved.AgentUid -ceq $fakeAgentUid
        $credentialMatches = $saved.AuthToken -ceq $fakeAuthToken
        if (!$uidMatches -or !$credentialMatches) {
            throw "Expected both enrollment fields to match. Observed device match=$uidMatches, credential match=$credentialMatches."
        }
        foreach ($pair in $expectedCanonicalConfig) {
            if ((Get-RegistryString -View ([Microsoft.Win32.RegistryView]::Registry64) -Name $pair[0]) -cne $pair[1]) {
                throw "Expected preserved Registry64 field '$($pair[0])'. Observed value mismatch."
            }
        }
    }
    $s2Expected = 'forced failure 1603 after old-product removal and restoration of 1.27.0'
    Invoke-MsiInstallExpectingFailure -Path $rollbackMsi -LogPath (Join-Path $testRoot 's2-rollback.log') -SensitiveValues @($fakeEnrollKey,$fakeAuthToken)
    $null = Wait-EightWestServiceRunning
    Assert-InstalledPayload -Path $newExe -Source (Join-Path $s2bin 'EightWestAgent.exe') -ExpectedVersion '1.27.0.0'
    & $verifyIdentity
    Write-Host "PASS: $s2Expected."
    $s2Expected = 'an installed 1.28.0 with the predecessor identity and configuration'
    Invoke-MsiInstall -Path $cachedMsi
    $null = Wait-EightWestServiceRunning
    Assert-InstalledPayload -Path $newExe -Source (Join-Path $agentBin 'EightWestAgent.exe') -ExpectedVersion $msiVersion
    & $verifyIdentity
    Write-Host "PASS: $s2Expected."
    # The replacement fixture omits exactly the two executable components. This
    # forces Windows Installer to remove their old names even with identical pins.
    $s2Expected = 'a distinct major replacement omitting both bundled runtime executable components'
    $replacementWxs = Join-Path $testRoot 'Product.WithoutModuleExecutables.wxs'
    $source = [xml](Get-Content -Raw -LiteralPath $productWxs)
    $ns = [Xml.XmlNamespaceManager]::new($source.NameTable)
    $ns.AddNamespace('w', $source.DocumentElement.NamespaceURI)
    foreach ($componentId in @('cmpCodexRuntime','cmpCuaRuntime')) {
        $components = $source.SelectNodes("//w:Component[@Id='$componentId']", $ns)
        if ($components.Count -ne 1) { throw "Expected one $componentId component. Observed $($components.Count)." }
        [void]$components[0].ParentNode.RemoveChild($components[0])
    }
    $source.Save($replacementWxs)
    $replacement = Join-Path $packageDir 's2-major-replacement.msi'
    # The earlier retained-source repair intentionally deleted new-bind.
    $replacementBind = [IO.Directory]::CreateDirectory((Join-Path $testRoot 'replacement-bind')).FullName
    foreach ($name in @('EightWestAgent.exe','SharpSnmpLib.dll')) {
        Copy-Item -LiteralPath (Join-Path $agentBin $name) -Destination $replacementBind
    }
    Copy-Item -LiteralPath $legacyExe -Destination (Join-Path $replacementBind 'rustdesk-setup.exe')
    & $wix.Source build -arch x64 $replacementWxs -ext WixToolset.Util.wixext -d BundleRustDesk=1 `
        -d "AgentVersion=$msiVersion" -d "WestyBin=$westyBin" -d "RuntimeBin=$runtimeBin" -d "CuaBin=$cuaBin" -b $replacementBind -o $replacement
    if ($LASTEXITCODE) { throw "Expected WiX to build the replacement with exit 0. Observed $LASTEXITCODE." }
    $replacementCode = Get-MsiProperty -Path $replacement -Name 'ProductCode'
    if ($replacementCode -eq $newProductCode) { throw "Expected distinct ProductCodes. Both were $newProductCode." }
    Write-Host "PASS: $s2Expected."
    $s2Expected = 'both installed store files hard-linked to their respective bundles'
    $links = @()
    foreach ($module in @(
        @{ Name='execution'; Manifest='EndpointRuntime'; Bundle='Runtime' },
        @{ Name='computer_use'; Manifest='CuaRuntime'; Bundle='Cua' }
    )) {
        $pin = Get-Content -Raw -LiteralPath (Join-Path $repoRoot "agent/$($module.Manifest)/runtime.json") | ConvertFrom-Json
        $directory = Join-Path $newInstallDir "modules\$($module.Name)\$($pin.release)"
        [void][IO.Directory]::CreateDirectory($directory)
        $stored = Join-Path $directory $pin.filename
        $bundled = Join-Path $newInstallDir "$($module.Bundle)\$($pin.filename)"
        if (!(Test-Path -LiteralPath $stored)) { New-Item -ItemType HardLink -Path $stored -Target $bundled | Out-Null }
        $id = Get-ModuleFileIdentity $bundled
        $actualId = Get-ModuleFileIdentity $stored
        if ($actualId -ine $id) { throw "Expected $stored to share file ID $id. Observed $actualId." }
        $links += @{ Stored=$stored; Bundled=$bundled; Id=$id; Pin=$pin }
    }
    $s2Expected = 'replacement exit 0, both old names gone, verified store and identity preserved, and requested fixture release or MSI-confirmed Restart Manager shutdown'
    $s2Log = Join-Path $testRoot 's2-leased-upgrade.log'
    Write-Host "Starting S2 replacement: expected $s2Expected."
    $receipt = $links[0].Stored + '.part'
    Invoke-WithModuleLeases -Paths @($links[0].Stored,$links[1].Stored) -HolderExe $legacyExe -UpgradeLog $s2Log -Upgrade {
        [IO.File]::WriteAllText($receipt, 'persist across nested uninstall')
        Invoke-MsiInstall -Path $replacement -RequireNoRestart -LogPath $s2Log
    } -Verify {
        $null = Wait-EightWestServiceRunning
        if (![IO.File]::Exists($receipt)) { throw "Expected the store partial $receipt after replacement. Observed missing file." }
        if ([IO.File]::ReadAllText($receipt) -cne 'persist across nested uninstall') { throw "Expected the original store partial at $receipt. Observed changed content." }
        foreach ($link in $links) {
            $oldName = Test-Path -LiteralPath $link.Bundled
            if (![IO.File]::Exists($link.Stored)) { throw "Expected $($link.Stored) after replacement. Observed missing file, bundled name present=$oldName." }
            $actualId = Get-ModuleFileIdentity $link.Stored
            $length = (Get-Item -LiteralPath $link.Stored).Length
            $matchesPin = (Get-FileHash -LiteralPath $link.Stored -Algorithm SHA256).Hash.ToLowerInvariant() -ceq $link.Pin.sha256
            if ($oldName -or $actualId -ine $link.Id -or $length -ne $link.Pin.size -or !$matchesPin) {
                throw ("Expected old bundle absent and {0} at ID {1}, size {2}, matching pin. Observed bundle present={3}, ID={4}, size={5}, pin matched={6}." -f
                    $link.Stored,$link.Id,$link.Pin.size,$oldName,$actualId,$length,$matchesPin)
            }
            Write-Host "PASS: $($link.Pin.filename) | old name absent | original store ID $actualId | $length bytes | SHA-256 matched."
        }
        & $verifyIdentity
        Write-Host 'PASS: replacement preserved synthetic identity and configuration.'
    }
    Write-Host "PASS: $s2Expected."
    $s2Expected = 'standalone uninstall exit 0 and complete removal of the ordinary populated installation tree'
    $s2Log = Join-Path $testRoot 's2-final-uninstall.log'
    $sibling = Join-Path $newVendorDir ([guid]::NewGuid().ToString('N') + '.fixture')
    [IO.File]::WriteAllText($sibling, 'other vendor product')
    try {
        Invoke-MsiProductAction -Action Uninstall -ProductCode $replacementCode -RequireNoRestart -LogPath $s2Log
        Assert-ModuleUninstallOrder $s2Log $newInstallDir
        if (Test-Path -LiteralPath $newInstallDir) { throw "Expected no installation tree after standalone uninstall. Observed $newInstallDir." }
        if (![IO.File]::Exists($sibling) -or [IO.File]::ReadAllText($sibling) -cne 'other vendor product') {
            throw "Expected the unrelated vendor file at $sibling to survive. Observed missing or changed contents."
        }
        Write-Host 'PASS: standalone uninstall returned 0, removed the installation tree and preserved the unrelated vendor file and its contents.'
    } finally {
        [IO.File]::Delete($sibling)
        if (!$vendorWasPresent -and [IO.Directory]::Exists($newVendorDir) -and ![IO.Directory]::GetFileSystemEntries($newVendorDir).Length) {
            [IO.Directory]::Delete($newVendorDir, $false)
        }
    }
    Write-Host 'PASS: 1.27.0 rollback and upgrade preserved identity. MSI removed the old bundled names without a restart, preserved both verified file IDs, and removed the store on uninstall.'
    $s2Expected = ''
}
catch {
    if ($s2Expected) {
        [Console]::Error.WriteLine("S2 FAILED at line $($_.InvocationInfo.ScriptLineNumber) | expected $s2Expected | observed $($_.Exception.Message)")
        $s2FailurePrinted = $true
        Write-ModuleMsiEvidence $newInstallDir $s2Log @($fakeEnrollKey,$fakeAuthToken)
    }
    throw
}
finally {
    if ($s2Expected -and !$s2FailurePrinted) {
        # PowerShell can enter finally directly when its pipeline is interrupted.
        [Console]::Error.WriteLine("S2 interrupted | expected $s2Expected | observed no completion or caught exception before cleanup.")
        Write-ModuleMsiEvidence $newInstallDir $s2Log @($fakeEnrollKey,$fakeAuthToken)
    }
    foreach ($productCode in @($replacementCode, $s2PredecessorCode, $newProductCode, $rollbackProductCode, $legacyProductCode, $predecessorProductCode) | Where-Object {
        -not [string]::IsNullOrWhiteSpace($_)
    } | Select-Object -Unique) {
        try {
            Invoke-MsiProductAction -Action Uninstall -ProductCode $productCode -Cleanup
        }
        catch {
            Write-Warning "Exact cleanup of product $productCode failed: $($_.Exception.Message)"
        }
    }

    $leftoverServices = @(Get-EightWestService)
    if ($leftoverServices.Count -gt 0) {
        $null = Start-Process -FilePath (Join-Path $env:SystemRoot 'System32\sc.exe') `
            -ArgumentList 'stop EightWestAgent' -Wait -PassThru -WindowStyle Hidden
        $stopDeadline = [DateTime]::UtcNow.AddSeconds(15)
        do {
            $leftoverServices = @(Get-EightWestService)
            if ($leftoverServices.Count -eq 0 -or $leftoverServices[0].State -eq 'Stopped') { break }
            Start-Sleep -Seconds 1
        } while ([DateTime]::UtcNow -lt $stopDeadline)
        $null = Start-Process -FilePath (Join-Path $env:SystemRoot 'System32\sc.exe') `
            -ArgumentList 'delete EightWestAgent' -Wait -PassThru -WindowStyle Hidden
    }

    Remove-TestRegistryConfiguration
    [GC]::Collect()
    [GC]::WaitForPendingFinalizers()
    [GC]::Collect()
    foreach ($tree in @($oldInstallDir, $newInstallDir, $stateDir, $cacheDir, $testRoot)) {
        Remove-ExactOwnedTree -Path $tree -AllowedPaths $ownedTrees
    }
    if (Test-Path -LiteralPath $programDataRoot) {
        $remaining = @(Get-ChildItem -LiteralPath $programDataRoot -Force)
        if ($remaining.Count -eq 0) { Remove-Item -LiteralPath $programDataRoot -Force }
    }

    $serviceDeleteDeadline = [DateTime]::UtcNow.AddSeconds(15)
    while (@(Get-EightWestService).Count -gt 0 -and
           [DateTime]::UtcNow -lt $serviceDeleteDeadline) {
        Start-Sleep -Seconds 1
    }
    $serviceStillPresent = @(Get-EightWestService).Count -gt 0
    # Never lift the no-production-contact boundary while the fixture service
    # may still execute. A failed cleanup leaves the rule for the ephemeral
    # runner teardown and fails the exact-cleanup assertion below.
    if (-not $serviceStillPresent -and $firewallRuleCreated) {
        Remove-NetFirewallRule -Name $firewallRuleName -ErrorAction Stop
        $firewallRuleCreated = $false
    }
    if (@(Get-MilepostRegistrations).Count -gt 0 -or
        $null -ne (Get-NetFirewallRule -Name $firewallRuleName -ErrorAction SilentlyContinue) -or
        $serviceStillPresent -or
        (Test-RegistryKeyInView -View ([Microsoft.Win32.RegistryView]::Registry64)) -or
        (Test-RegistryKeyInView -View ([Microsoft.Win32.RegistryView]::Registry32)) -or
        (Test-Path -LiteralPath $oldInstallDir) -or
        (Test-Path -LiteralPath $newInstallDir) -or
        (Test-Path -LiteralPath $programDataRoot) -or
        (Test-Path -LiteralPath $stateDir) -or
        (Test-Path -LiteralPath $cacheDir) -or
        (Test-Path -LiteralPath $testRoot)) {
        throw 'Exact integration-fixture cleanup did not remove every owned product, service, registry key, or path.'
    }
}
