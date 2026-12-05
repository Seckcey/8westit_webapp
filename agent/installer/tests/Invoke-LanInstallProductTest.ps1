[CmdletBinding()]
param()
$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest
if ($env:GITHUB_ACTIONS -ne 'true' -or $env:ImageOS -ne 'win22' -or !$env:RUNNER_TEMP -or ![Environment]::Is64BitProcess) {
    throw 'The LAN install product test requires a disposable x64 GitHub windows-2022 runner.'
}

$repo = (Resolve-Path (Join-Path $PSScriptRoot '../../..')).Path
$root = Join-Path $env:RUNNER_TEMP ('milepost-lan-product-' + [guid]::NewGuid().ToString('N'))
$request = Join-Path $root 'request.json'
$exe = Join-Path $repo 'agent/EightWestAgent.Tests/bin/Release/net48/EightWestAgent.Tests.exe'
$systemTemp = Join-Path ([Environment]::GetFolderPath('Windows')) 'Temp'
$registry = 'HKLM:\SOFTWARE\8WestIT\LanInstallFixture'
$product = @{ ok = '{A65E3C2B-3857-4398-A9FC-C288BEC20756}'; fail = '{C66BD9C7-604B-437D-A859-F1BD1073A258}' }
$jobs = [Collections.Generic.HashSet[int]]::new()
$nonces = [Collections.Generic.HashSet[string]]::new([StringComparer]::OrdinalIgnoreCase)
$hashes = [Collections.Generic.HashSet[string]]::new([StringComparer]::OrdinalIgnoreCase)
$baseline = [Collections.Generic.HashSet[string]]::new([StringComparer]::OrdinalIgnoreCase)
$cleanupFailures = [Collections.Generic.List[string]]::new()

function Fixture-Tasks {
    Get-ScheduledTask -TaskPath '\' | Where-Object { $_.TaskName -like 'Milepost install *' }
}
function Fixture-Folders {
    Get-ChildItem -LiteralPath $systemTemp -Directory -Force -Filter 'milepost-*' |
        Where-Object { $_.Name -cmatch '^milepost-[a-f0-9]{32}$' }
}
function Product-Installed([string]$Code) {
    $installer = New-Object -ComObject WindowsInstaller.Installer
    try { $installer.ProductState($Code) -eq 5 }
    finally { [void][Runtime.InteropServices.Marshal]::FinalReleaseComObject($installer) }
}
function Remove-FixtureProduct([string]$Code) {
    if (Product-Installed $Code) {
        $msi = Start-Process -FilePath msiexec.exe -ArgumentList @('/x', $Code, '/qn', '/norestart') -Wait -PassThru -WindowStyle Hidden
        if ($msi.ExitCode -ne 0 -or (Product-Installed $Code)) { throw "Fixture uninstall failed ($($msi.ExitCode))." }
    }
}
function Assert-NoResidue {
    if (@(Fixture-Tasks).Count) { throw 'An install task is still registered.' }
    if (@(Fixture-Folders | Where-Object { !$baseline.Contains($_.Name) }).Count) { throw 'A new installer folder is still present.' }
}
function Invoke-Entry([string]$Variant, [switch]$Expiry) {
    $jobId = Get-Random -Minimum 100000 -Maximum 2000000000
    if (!$jobs.Add($jobId)) { throw 'Fixture job ID collision.' }
    $nonce = [guid]::NewGuid().ToString('N')
    [void]$nonces.Add("milepost-$nonce")
    $body = @{ ip = $address; fixture = $Variant; level = $level; job_id = $jobId; nonce = $nonce }
    [IO.File]::WriteAllText($request, ($body | ConvertTo-Json -Compress), [Text.UTF8Encoding]::new($false))
    $mode = if ($Expiry) { '--lan-install-task-expiry' } else { '--lan-install-product' }
    $lines = @(& $exe $mode $request 2>&1 | ForEach-Object { "$_" })
    $exitCode = $LASTEXITCODE
    foreach ($line in $lines) {
        if ($line -cmatch '^LAN-INSTALL-PRODUCT-ERROR [a-zA-Z0-9_]+ 0x[0-9A-F]{8}$') { Write-Host $line }
    }
    $receipt = @($lines | Where-Object { $_.StartsWith('LAN-INSTALL-PRODUCT-RESULT ') })
    if ($exitCode -ne 0 -or $receipt.Count -ne 1) { throw "Fixture entry failed ($exitCode)." }
    Write-Host $receipt[0]
    $receipt[0].Substring('LAN-INSTALL-PRODUCT-RESULT '.Length) | ConvertFrom-Json
}
function Test-Fixture([string]$Variant) {
    $result = Invoke-Entry $Variant
    if ($result.v -ne 1 -or @($result.targets).Count -ne 1) { throw 'Unexpected fixture result envelope.' }
    $row = $result.targets[0]
    $success = $Variant -ceq 'ok'
    $state = if ($success) { 'installed' } else { 'failed' }
    $exitCode = if ($success) { 0 } else { 1603 }
    if ($row.ip -cne $address -or $row.state -cne $state -or $row.cleanup -cne 'done' -or $null -eq $row.msi_exit -or
        $row.msi_exit -ne $exitCode -or $row.detail -cne '' -or
        ($result.states -join ',') -cne "checking,copying,starting,installing,$state") { throw 'Unexpected fixture result or progress sequence.' }
    if ($success) {
        if ($null -ne $row.reason_code) { throw 'Installed fixture had a failure reason.' }
        $marker = Get-ItemProperty -LiteralPath $registry
        if ($marker.Marker -ne 1 -or $marker.PortalSeen -cne 'https://portal.example.test' -or $marker.TokenSeen -ne 1) {
            throw 'The installer did not record the expected properties.'
        }
        if (!(Product-Installed $product.ok)) { throw 'The fixture is absent from Windows Installer.' }
    } elseif ($row.reason_code -cne 'msi_exit' -or (Test-Path -LiteralPath $registry) -or (Product-Installed $product.fail)) {
        throw 'The refused fixture left install state or returned the wrong reason.'
    }
    Assert-NoResidue
    if ($success) { Remove-FixtureProduct $product.ok }
    if (Test-Path -LiteralPath $registry) { throw 'A fixture registry marker remains.' }
}
function Remove-FixtureFolder([IO.DirectoryInfo]$Folder) {
    if ($Folder.Parent.FullName -ine $systemTemp -or $baseline.Contains($Folder.Name) -or $Folder.Name -cnotmatch '^milepost-[a-f0-9]{32}$' -or
        ($Folder.Attributes -band [IO.FileAttributes]::ReparsePoint)) { return }
    $children = @(Get-ChildItem -LiteralPath $Folder.FullName -Force)
    if (@($children | Where-Object { $_.PSIsContainer -or ($_.Attributes -band [IO.FileAttributes]::ReparsePoint) -or
        $_.Name -cnotin @('.milepost-lan-deploy','milepost-agent-push.msi') }).Count) { return }
    $msiFile = Join-Path $Folder.FullName 'milepost-agent-push.msi'
    $ours = $nonces.Contains($Folder.Name) -or ((Test-Path -LiteralPath $msiFile -PathType Leaf) -and
        $hashes.Contains((Get-FileHash -LiteralPath $msiFile -Algorithm SHA256).Hash))
    if ($ours) {
        foreach ($child in $children) { [IO.File]::Delete($child.FullName) }
        [IO.Directory]::Delete($Folder.FullName, $false)
    }
}

if ((Test-Path -LiteralPath $root) -or (Test-Path -LiteralPath $registry) -or (Product-Installed $product.ok) -or
    (Product-Installed $product.fail) -or @(Fixture-Tasks).Count) { throw 'The runner already has fixture state.' }
foreach ($directory in Fixture-Folders) { [void]$baseline.Add($directory.Name) }
[void][IO.Directory]::CreateDirectory($root)
try {
    $route = Get-NetRoute -DestinationPrefix '0.0.0.0/0' -AddressFamily IPv4 |
        Sort-Object @{Expression={ $_.RouteMetric + $_.InterfaceMetric }},InterfaceIndex | Select-Object -First 1
    if (!$route) { throw 'The runner has no default IPv4 route.' }
    $address = Get-NetIPAddress -InterfaceIndex $route.InterfaceIndex -AddressFamily IPv4 -AddressState Preferred |
        Where-Object { !$_.SkipAsSource } | Select-Object -First 1 -ExpandProperty IPAddress
    if (!$address) { throw 'The default-route interface has no usable IPv4 address.' }
    $level = 'starter-only'
    $server = Get-Service LanmanServer -ErrorAction SilentlyContinue
    if ($server -and $server.Status -eq 'Running' -and (Test-Path -LiteralPath ('\\' + $address + '\admin$') -ErrorAction SilentlyContinue)) {
        $level = 'full'
    }
    Write-Host "LAN-INSTALL-PRODUCT LEVEL $level"
    dotnet build (Join-Path $repo 'agent/EightWestAgent.Tests/EightWestAgent.Tests.csproj') -c Release --nologo
    if ($LASTEXITCODE -ne 0) { throw 'Harness build failed.' }
    $agent = Join-Path (Split-Path $exe) 'EightWestAgent.exe'
    $version = [Reflection.AssemblyName]::GetAssemblyName($agent).Version.ToString(3)
    foreach ($variant in 'ok','fail') {
        $msiFile = Join-Path $root "$variant.msi"
        $argsList = @('build','-arch','x64','-d',"FixtureVersion=$version",'-d',"FixtureProduct=$($product[$variant].Trim('{}'))")
        if ($variant -ceq 'fail') { $argsList += @('-d','FailInstall=1') }
        $argsList += @('-intermediateFolder', (Join-Path $root "obj-$variant"), '-o', $msiFile, (Join-Path $PSScriptRoot 'LanInstallFixture.wxs'))
        & wix @argsList
        if ($LASTEXITCODE -ne 0) { throw "Failed to build the $variant fixture." }
        [void]$hashes.Add((Get-FileHash -LiteralPath $msiFile -Algorithm SHA256).Hash)
    }

    Test-Fixture 'ok'
    Test-Fixture 'fail'
    Write-Host 'LAN-INSTALL-PRODUCT explicit-credentials: NOT RUN'

    $expired = $false
    try {
        $expiry = Invoke-Entry 'fail' -Expiry
        $watch = [Diagnostics.Stopwatch]::StartNew()
        do {
            if (!@(Fixture-Tasks | Where-Object TaskName -CEQ $expiry.task).Count) { $expired = $true; break }
            Start-Sleep -Seconds 2
        } while ($watch.Elapsed.TotalMinutes -lt 4)
    } catch { Write-Host ('Expiry observation failed (' + $_.Exception.GetType().Name + ').') }
    if ($expired) { Write-Host 'LAN-INSTALL-PRODUCT task self-delete: PROVEN' }
    else { Write-Host 'LAN-INSTALL-PRODUCT task self-delete: NOT OBSERVED' }
    if ($level -ceq 'full') { throw 'The live explicit-credential product phases are incomplete.' }
} catch {
    foreach ($task in Fixture-Tasks) {
        if ($task.TaskName -cmatch '^Milepost install ([0-9]+)-[0-9a-f]{32}$' -and $jobs.Contains([int]$Matches[1])) {
            Write-Host ('Task: ' + $task.TaskName)
        }
    }
    foreach ($directory in Fixture-Folders) { if (!$baseline.Contains($directory.Name)) { Write-Host ('Folder: ' + $directory.Name) } }
    throw
} finally {
    try {
        foreach ($task in Fixture-Tasks) {
            if ($task.TaskName -cmatch '^Milepost install ([0-9]+)-[0-9a-f]{32}$' -and $jobs.Contains([int]$Matches[1])) {
                try { Unregister-ScheduledTask -TaskName $task.TaskName -TaskPath '\' -Confirm:$false }
                catch { $cleanupFailures.Add('scheduled task') }
            }
        }
    } catch { $cleanupFailures.Add('task inventory') }
    foreach ($code in $product.Values) {
        try { Remove-FixtureProduct $code } catch { $cleanupFailures.Add('fixture product') }
    }
    try {
        foreach ($directory in Fixture-Folders) {
            if (!$baseline.Contains($directory.Name)) {
                try {
                    Remove-FixtureFolder $directory
                    if (Test-Path -LiteralPath $directory.FullName) { $cleanupFailures.Add('unconfirmed staging directory') }
                } catch { $cleanupFailures.Add('staging directory') }
            }
        }
    } catch { $cleanupFailures.Add('folder inventory') }
    try { [IO.File]::Delete($request) } catch { $cleanupFailures.Add('request file') }
    $resolved = (Resolve-Path -LiteralPath $root).Path
    $parent = [IO.Path]::GetFullPath($env:RUNNER_TEMP).TrimEnd('\')
    if ([IO.Path]::GetDirectoryName($resolved) -ine $parent -or [IO.Path]::GetFileName($resolved) -cnotmatch '^milepost-lan-product-[a-f0-9]{32}$' -or
        ((Get-Item -LiteralPath $resolved).Attributes -band [IO.FileAttributes]::ReparsePoint)) { throw 'Unexpected fixture directory.' }
    Remove-Item -LiteralPath $resolved -Recurse -Force
    if ($cleanupFailures.Count) { throw ('Fixture cleanup failed for ' + ($cleanupFailures -join ', ') + '.') }
}
