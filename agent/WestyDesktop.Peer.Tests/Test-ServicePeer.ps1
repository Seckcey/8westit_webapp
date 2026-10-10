# Disposable GitHub-hosted Windows runner only. Never run on an endpoint.
# No MSI, app service binary, signing, production credentials or backend access.
[CmdletBinding()]
param()
$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest
if ($env:GITHUB_ACTIONS -ne 'true' -or $env:RUNNER_ENVIRONMENT -ne 'github-hosted' -or $env:RUNNER_OS -ne 'Windows') {
    throw 'This test requires a disposable GitHub-hosted Windows runner.'
}
# Keep in-process token tests on the production .NET Framework runtime as well.
# Re-enter before creating the ephemeral account or its in-memory credential.
if ($PSEdition -ne 'Desktop') {
    & "$env:SystemRoot/System32/WindowsPowerShell/v1.0/powershell.exe" -NoProfile -NonInteractive -File $PSCommandPath
    if ($LASTEXITCODE -ne 0) { throw 'Windows PowerShell peer fixture failed.' }
    return
}

$fixtureExe = Join-Path $PSScriptRoot 'bin/Release/net48/WestyDesktop.Peer.Tests.exe'
if (-not (Test-Path -LiteralPath $fixtureExe)) { throw 'Build the fixture first.' }
$productionCompanion = Join-Path $PSScriptRoot '../WestyDesktop/bin/Release/net48/WestyDesktop.exe'
if (-not (Test-Path -LiteralPath $productionCompanion)) { throw 'Build the production companion first.' }
$desktopFixture = Join-Path $PSScriptRoot '../WestyDesktop.Windows.Tests/bin/Release/net48/WestyDesktop.Windows.Tests.exe'
if (-not (Test-Path -LiteralPath $desktopFixture)) { throw 'Build the desktop fixture first.' }
$installRoot = Join-Path $env:ProgramFiles '8 West IT'
$agentDir = Join-Path $installRoot 'Agent'
$agentExe = Join-Path $agentDir 'EightWestAgent.exe'
$companionDir = Join-Path $agentDir 'Westy'
$companionExe = Join-Path $companionDir 'WestyDesktop.exe'
$work = Join-Path $env:RUNNER_TEMP ('westy-peer-' + [guid]::NewGuid().ToString('N'))
$testUser = 'wp' + [guid]::NewGuid().ToString('N').Substring(0, 12)
$serviceNames = @('EightWestAgent', 'WestyPeerOther')
foreach ($name in $serviceNames) {
    if (Get-Service -Name $name -ErrorAction SilentlyContinue) { throw 'Refusing an existing service.' }
}
if (Test-Path -LiteralPath $installRoot) { throw 'Refusing an existing installation directory.' }
$createdServices = [System.Collections.Generic.List[string]]::new()
$userCreated = $false
$rootCreated = $false
$children = [System.Collections.Generic.List[System.Diagnostics.Process]]::new()
$clientReads = @{}

function Invoke-Sc([string[]] $ScArguments) {
    # Bypass Windows PowerShell's legacy native argument binder. Preserve literal
    # service-path quotes for both the exact path and the unexpected-argument test.
    $nativeArguments = @($ScArguments | ForEach-Object {
        '"' + [regex]::Replace([regex]::Replace($_, '(\\*)"', '$1$1\"'), '(\\+)$', '$1$1') + '"'
    })
    $info = [Diagnostics.ProcessStartInfo]::new()
    $info.FileName = "$env:SystemRoot/System32/sc.exe"
    $info.Arguments = $nativeArguments -join ' '
    $info.UseShellExecute = $false
    $info.CreateNoWindow = $true
    $info.RedirectStandardOutput = $true
    $command = [Diagnostics.Process]::Start($info)
    try {
        $output = $command.StandardOutput.ReadToEndAsync()
        if (-not $command.WaitForExit(30000)) {
            $command.Kill(); $command.WaitForExit()
            throw "Fixture SCM $($ScArguments[0]) timed out."
        }
        if ($command.ExitCode -ne 0) {
            $details = $output.GetAwaiter().GetResult().Trim()
            throw "Fixture SCM $($ScArguments[0]) failed (exit code $($command.ExitCode)): $($details.Substring(0, [Math]::Min(600, $details.Length)))"
        }
    }
    finally { $command.Dispose() }
}
function Run-Client([string] $Mode, [string[]] $Extra = @(), [switch] $Async, [string] $Executable = $companionExe) {
    $tag = $Mode.TrimStart('-')
    $arguments = @($Mode) + @($Extra | ForEach-Object { '"' + $_ + '"' })
    # Keep the process handle returned by creation. Windows PowerShell 5.1's
    # redirected Start-Process can return an object without a usable exit code.
    # The same Users-only credentials and profile still execute every assertion.
    $info = [Diagnostics.ProcessStartInfo]::new()
    $info.FileName = $Executable
    $info.Arguments = $arguments -join ' '
    $info.WorkingDirectory = $work
    $info.UseShellExecute = $false
    $info.CreateNoWindow = $true
    $info.WindowStyle = [Diagnostics.ProcessWindowStyle]::Hidden
    $info.UserName = $testUser
    $info.Domain = $env:COMPUTERNAME
    $info.Password = $password
    $info.LoadUserProfile = $true
    $info.RedirectStandardOutput = $true
    $info.RedirectStandardError = $true
    $child = [Diagnostics.Process]::Start($info)
    $children.Add($child)
    $clientReads[$child.Id] = @{
        Output = $child.StandardOutput.ReadToEndAsync()
        Error = $child.StandardError.ReadToEndAsync()
    }
    if ($Async) { return $child }
    Complete-Client $child $tag
}
function Complete-Client([System.Diagnostics.Process] $Child, [string] $Tag) {
    if (-not $Child.WaitForExit(45000)) { throw 'Standard-user fixture timed out.' }
    $reads = $clientReads[$Child.Id]
    if (-not [Threading.Tasks.Task]::WaitAll([Threading.Tasks.Task[]]@($reads.Output, $reads.Error), 5000)) {
        throw 'Standard-user fixture output did not close.'
    }
    [IO.File]::WriteAllText((Join-Path $work ($Tag + '.out')), $reads.Output.GetAwaiter().GetResult())
    [IO.File]::WriteAllText((Join-Path $work ($Tag + '.err')), $reads.Error.GetAwaiter().GetResult())
    Get-Content -LiteralPath (Join-Path $work ($Tag + '.out'))
    Get-Content -LiteralPath (Join-Path $work ($Tag + '.err'))
    # Invoke the getter explicitly so a native query error cannot become a null
    # property value through PowerShell's adapter. A nonzero result still fails.
    $exitCode = $Child.get_ExitCode()
    if ($null -eq $exitCode) { throw "Standard-user $Tag exit code unavailable." }
    if ($exitCode -ne 0) { throw "Standard-user $Tag test failed (exit code $exitCode)." }
}

try {
    New-Item -ItemType Directory -Path $companionDir | Out-Null
    $rootCreated = $true
    New-Item -ItemType Directory -Path $work | Out-Null
    Copy-Item -LiteralPath $fixtureExe -Destination $agentExe
    Copy-Item -LiteralPath $fixtureExe -Destination $companionExe
    # This distinct assembly is inspected only through its static token guard.
    # The installed-looking paths above still contain the unsigned peer fixture.
    $guardAssembly = Join-Path $work 'production-companion.exe'
    Copy-Item -LiteralPath $productionCompanion -Destination $guardAssembly
    # Use two existing Authenticode-signed Windows/toolchain files with different
    # certificates. No test or release signing and no certificate-store changes.
    $candidates = @(
        (Get-Command pwsh).Source,
        "$env:SystemRoot/System32/WindowsPowerShell/v1.0/powershell.exe",
        (Get-Command dotnet).Source,
        "$env:SystemRoot/Microsoft.NET/Framework64/v4.0.30319/mscorlib.dll",
        "$env:SystemRoot/System32/notepad.exe"
    )
    $trusted = @()
    foreach ($path in $candidates) {
        $signature = Get-AuthenticodeSignature -LiteralPath $path
        if ($signature.Status -eq 'Valid' -and $signature.SignatureType -eq 'Authenticode' -and
            $signature.SignerCertificate.Thumbprint -notin @($trusted | ForEach-Object { $_.Thumbprint })) {
            $trusted += [pscustomobject]@{ Path = $path; Thumbprint = $signature.SignerCertificate.Thumbprint }
        }
        if ($trusted.Count -eq 2) { break }
    }
    if ($trusted.Count -ne 2) { throw 'Two distinct trusted embedded signers are required; do not skip signature tests.' }
    Copy-Item -LiteralPath $trusted[0].Path -Destination (Join-Path $work 'trusted-a.bin')
    Copy-Item -LiteralPath $trusted[1].Path -Destination (Join-Path $work 'trusted-b.bin')
    New-Item -ItemType Junction -Path (Join-Path $work 'linked') -Target $companionDir | Out-Null

    & $fixtureExe --policy
    if ($LASTEXITCODE -ne 0) { throw 'Peer policy tests failed.' }
    & $fixtureExe --pairing-identity
    if ($LASTEXITCODE -ne 0) { throw 'Pipe token identity regression tests failed.' }
    & $fixtureExe --ordinary-process-elevated $guardAssembly
    if ($LASTEXITCODE -ne 0) { throw 'Elevated companion identity refusal failed.' }
    & $fixtureExe --files (Join-Path $work 'trusted-a.bin') (Join-Path $work 'trusted-b.bin') (Join-Path $work 'linked/WestyDesktop.exe')
    if ($LASTEXITCODE -ne 0) { throw 'Real Windows file trust tests failed.' }

    # A fresh local Users-only account, with a random in-memory password never
    # printed, serialized, passed on a command line or retained in artifacts.
    $random = New-Object byte[] 32
    [System.Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($random)
    $password = ConvertTo-SecureString ([Convert]::ToBase64String($random) + 'aA1!') -AsPlainText -Force
    New-LocalUser -Name $testUser -Password $password -AccountNeverExpires | Out-Null
    $userCreated = $true
    $user = Get-LocalUser -Name $testUser
    Add-LocalGroupMember -SID 'S-1-5-32-545' -Member $user
    $acl = Get-Acl -LiteralPath $work
    $acl.AddAccessRule([System.Security.AccessControl.FileSystemAccessRule]::new($user.SID, 'Modify', 'ContainerInherit,ObjectInherit', 'None', 'Allow'))
    Set-Acl -LiteralPath $work -AclObject $acl
    Run-Client '--ordinary-process-identity' @($guardAssembly, [string]$PID)
    # Hosted Windows runs elevated; the real reader and launch resolver must
    # retain their ordinary-user guard. Run their unchanged assertions with
    # this same Users-only token/profile, after the production identity checks.
    Run-Client '--read-clock' @($productionCompanion) -Executable $desktopFixture
    Run-Client '--launch-resolution' @($productionCompanion) -Executable $desktopFixture
    # Credential process launches can share the caller's desktop logon SID.
    # Direct LogonUser plus bounded impersonation supplies the real distinct SID;
    # both the compiled guard and these checks execute under .NET Framework.
    $otherLogon = Run-Client '--ordinary-identity-hold' -Async
    try {
        [Reflection.Assembly]::LoadFrom($fixtureExe) | Out-Null
        [CompanionLaunchIdentityTests]::CrossLogon($guardAssembly, $otherLogon.Id, $testUser, $password)
    }
    finally {
        if (-not $otherLogon.HasExited) { $otherLogon.Kill(); $otherLogon.WaitForExit() }
    }
    # Default service DACLs and process DACLs: no ACL edits or process privileges.
    Invoke-Sc -ScArguments @('create', 'EightWestAgent', 'binPath=', ('"' + $agentExe + '"'), 'type=', 'own', 'start=', 'demand', 'obj=', 'LocalSystem')
    $createdServices.Add('EightWestAgent')
    Start-Service -Name EightWestAgent
    Run-Client '--identity'
    Run-Client '--reply-close'
    Write-Output 'PASS 9 SYSTEM pipe-token checks: managed logon SID absent, dedicated logon SID and user match actual client, wrong session refused, Identification level preserved, impersonation reverted.'

    # Configuration drift is rejected even while the old process remains running.
    Invoke-Sc -ScArguments @('config', 'EightWestAgent', 'binPath=', ('"' + $agentExe + '" --unexpected'))
    Run-Client '--bad-config'
    Invoke-Sc -ScArguments @('config', 'EightWestAgent', 'binPath=', ('"' + $agentExe + '"'))

    $marker = Join-Path $work 'restart'
    $child = Run-Client '--restart' @($marker) -Async
    $watch = [Diagnostics.Stopwatch]::StartNew()
    while (-not (Test-Path -LiteralPath ($marker + '.ready')) -and $watch.ElapsedMilliseconds -lt 20000) { Start-Sleep -Milliseconds 100 }
    if (-not (Test-Path -LiteralPath ($marker + '.ready'))) { throw 'Client did not hold a verified service connection.' }
    Stop-Service -Name EightWestAgent
    Start-Service -Name EightWestAgent
    Set-Content -LiteralPath ($marker + '.continue') -Value 'continue'
    Complete-Client $child 'restart'

    Stop-Service -Name EightWestAgent
    Invoke-Sc -ScArguments @('create', 'WestyPeerOther', 'binPath=', ('"' + $agentExe + '" --other-service'), 'type=', 'own', 'start=', 'demand', 'obj=', 'LocalSystem')
    $createdServices.Add('WestyPeerOther')
    Start-Service -Name WestyPeerOther
    Run-Client '--wrong-service'
    Write-Output 'PASS standard-user SCM identity, wrong service/config, restart, real signatures and unchanged pair-only contract.'
}
finally {
    foreach ($child in $children) {
        if (-not $child.HasExited) { $child.Kill(); $child.WaitForExit() }
        $child.Dispose()
    }
    foreach ($name in $createdServices) {
        Stop-Service -Name $name -ErrorAction SilentlyContinue
        Invoke-Sc -ScArguments @('delete', $name)
    }
    if ($userCreated) { Remove-LocalUser -Name $testUser }
    # Check exact absolute task-owned paths before recursive cleanup; do not follow
    # the test junction into Program Files during work-directory removal.
    $resolvedWork = [IO.Path]::GetFullPath($work)
    $runnerRoot = [IO.Path]::GetFullPath($env:RUNNER_TEMP).TrimEnd('\') + '\'
    if (-not $resolvedWork.StartsWith($runnerRoot, [StringComparison]::OrdinalIgnoreCase)) { throw 'Unsafe work cleanup target.' }
    if (Test-Path -LiteralPath (Join-Path $work 'linked')) { (Get-Item -LiteralPath (Join-Path $work 'linked')).Delete() }
    if (Test-Path -LiteralPath $work) { Remove-Item -LiteralPath $resolvedWork -Recurse -Force }
    $expectedRoot = [IO.Path]::GetFullPath((Join-Path $env:ProgramFiles '8 West IT'))
    if ($rootCreated -and [IO.Path]::GetFullPath($installRoot) -eq $expectedRoot) {
        Remove-Item -LiteralPath $expectedRoot -Recurse -Force
    }
}
