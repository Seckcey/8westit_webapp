[CmdletBinding()]
param()
$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest
if ($env:GITHUB_ACTIONS -ne 'true' -or $env:ImageOS -ne 'win22' -or !$env:RUNNER_TEMP -or ![Environment]::Is64BitProcess) {
    throw 'The installed direct MSI test requires a disposable x64 GitHub windows-2022 runner.'
}
$repo = (Resolve-Path (Join-Path $PSScriptRoot '../../..')).Path
$root = Join-Path $env:RUNNER_TEMP 'milepost-direct-msi'
$vendor = [IO.Path]::GetFullPath((Join-Path $env:ProgramData '8WestIT'))
$install = Join-Path ([Environment]::GetFolderPath('ProgramFiles')) '8 West IT\Agent'
$regPath = 'SOFTWARE\8WestIT\Agent'
$registry = "HKLM:\$regPath"
$serviceLog = Join-Path $vendor 'Agent\agent.log'
$upgradeCode = '{7B3F2A14-9C6E-4D2B-AE51-8F0C2D6A1E90}'
$rule = 'Milepost-DirectMsi-' + [guid]::NewGuid().ToString('N')
$userName = 'mp-s5-' + [guid]::NewGuid().ToString('N').Substring(0,10)
$signer = $tls = $phpServer = $portal = $client = $user = $null
$ownsFirewall = $false
$failures = [Collections.Generic.List[string]]::new()

function Products {
    $installer = New-Object -ComObject WindowsInstaller.Installer
    try { @($installer.RelatedProducts($upgradeCode)) }
    finally { [void][Runtime.InteropServices.Marshal]::FinalReleaseComObject($installer) }
}
function Wait-Proof([string]$Reason, [scriptblock]$Check, [int]$Seconds = 90) {
    $watch = [Diagnostics.Stopwatch]::StartNew()
    do {
        if ($portal -and $portal.HasExited) { throw 'Loopback HTTPS process exited.' }
        if ($phpServer -and $phpServer.HasExited) { throw 'Loopback PHP process exited.' }
        if (& $Check) { return }
        Start-Sleep -Milliseconds 300
    } while ($watch.Elapsed.TotalSeconds -lt $Seconds)
    throw "Timed out waiting for $Reason."
}
function Invoke-TestMsi([string[]]$Arguments) {
    $process = Start-Process msiexec.exe -ArgumentList $Arguments -PassThru -WindowStyle Hidden -Wait
    if ($process.ExitCode -ne 0) { throw "Windows Installer exit $($process.ExitCode)." }
}
function Uninstall-Trial {
    $products = @(Products)
    if ($products.Count -gt 1) { throw 'Unexpected number of installed fixture products.' }
    if ($products.Count -eq 1) { Invoke-TestMsi @('/x',$products[0],'/qn') }
    if ((Get-Service EightWestAgent -ErrorAction SilentlyContinue) -or @(Products).Count) { throw 'Test product did not uninstall.' }
    # Uninstall preserves machine identity. Archive this trial's data before the next fresh install.
    $parentDir = [IO.Path]::GetFullPath($env:ProgramData).TrimEnd('\')
    $archive = [IO.Path]::GetFullPath((Join-Path $parentDir ('mp-s5-data-' + [guid]::NewGuid().ToString('N'))))
    if ([IO.Path]::GetDirectoryName($vendor) -ine $parentDir -or [IO.Path]::GetFileName($vendor) -cne '8WestIT' -or
        [IO.Path]::GetDirectoryName($archive) -ine $parentDir -or (Test-Path -LiteralPath $archive)) { throw 'Unexpected fixture data path.' }
    if ([IO.Directory]::Exists($vendor)) { Move-Item -LiteralPath $vendor -Destination $archive }
    if (Test-Path -LiteralPath $registry) {
        $key = Get-Item -LiteralPath $registry
        try {
            if ($key.GetValueNames() -contains 'EnrollKey') { throw 'Uninstall retained the enrollment credential.' }
        } finally { $key.Close() }
    }
}
function Events([string]$Phase) {
    $snapshot = $client.GetStringAsync("$origin/fixture/status").GetAwaiter().GetResult() | ConvertFrom-Json
    @($snapshot.events | Where-Object phase -ceq $Phase)
}
function Test-RegistryValues([Microsoft.Win32.RegistryKey]$Key) {
    foreach ($name in $Key.GetValueNames()) {
        $value = $Key.GetValue($name)
        $text = if ($value -is [byte[]]) {
            [Text.Encoding]::ASCII.GetString($value)
            [Text.Encoding]::Unicode.GetString($value)
        } else { @($value) }
        if ($name -match '[0-9a-f]{64}' -or ($text -join ' ') -match '[0-9a-f]{64}') { throw 'Row 13 found a 64-hex value in the installed registry key.' }
    }
    foreach ($name in $Key.GetSubKeyNames()) {
        $child = $Key.OpenSubKey($name)
        try { Test-RegistryValues $child } finally { $child.Dispose() }
    }
}
function Assert-StandardUserCannotRead {
    # A positive control and the actual logon SID distinguish access denial from a missing key or a broken probe.
    $probe = @'
$ErrorActionPreference = 'Stop'
$identity = [Security.Principal.WindowsIdentity]::GetCurrent()
$principal = New-Object Security.Principal.WindowsPrincipal($identity)
if ($identity.User.Value -ne '__SID__' -or $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) { exit 10 }
$hive = [Microsoft.Win32.RegistryKey]::OpenBaseKey('LocalMachine','Registry64')
if (!$hive.OpenSubKey('SOFTWARE\Microsoft\Windows NT\CurrentVersion')) { exit 11 }
try {
    $key = $hive.OpenSubKey('SOFTWARE\8WestIT\Agent')
    if ($null -eq $key) { exit 12 }
    $null = $key.GetValue('EnrollKey')
    exit 13
} catch {
    $cause = $_.Exception.GetBaseException()
    if ($cause -is [UnauthorizedAccessException] -or $cause -is [Security.SecurityException]) { exit 0 }
    exit 14
}
'@
    $encoded = [Convert]::ToBase64String([Text.Encoding]::Unicode.GetBytes($probe.Replace('__SID__',$user.SID.Value)))
    $system = [Environment]::SystemDirectory
    $process = Start-Process (Join-Path $system 'WindowsPowerShell\v1.0\powershell.exe') -Credential $ordinary -WorkingDirectory $system -WindowStyle Hidden -Wait -PassThru -ArgumentList @('-NoProfile','-NonInteractive','-EncodedCommand',$encoded)
    if ($process.ExitCode -ne 0) { throw "Row 15 standard-user registry probe exit $($process.ExitCode)." }
}
function Assert-Log([string]$Path, [string]$Phase) {
    $number = 0
    $hexLine = 0
    $reader = [IO.File]::OpenText($Path)
    try {
        while ($null -ne ($line = $reader.ReadLine())) {
            $number++
            if ($Phase -ceq 'property' -and $line.IndexOf($instruction,[StringComparison]::OrdinalIgnoreCase) -ge 0) {
                $safeLine = [regex]::Replace($line,[regex]::Escape($instruction),'<ENROLLTOKEN>','IgnoreCase')
                throw "Row 14 token in property-install verbose MSI log at line $number | $safeLine"
            }
            if (!$hexLine -and $line -match '[a-f0-9]{64}') { $hexLine = $number }
        }
    } finally { $reader.Dispose() }
    if ($hexLine) { throw "Row 13 found a 64-hex value in the verbose MSI log at line $hexLine." }
}
function Assert-Events([string]$Phase) {
    $all = @(Events $Phase)
    if ($Phase -ceq 'empty') {
        if ($all.Count) { throw 'Row 18 tokenless installation contacted an enrollment, heartbeat or stage endpoint.' }
        return
    }
    $exchange = @($all | Where-Object event -ceq exchange)
    $beats = @($all | Where-Object event -ceq heartbeat)
    $reports = @($all | Where-Object event -ceq stage)
    if ($exchange.Count -ne 1 -or !$beats.Count -or @($all | Where-Object { !$_.valid -or $_.event -ceq 'key_enrollment' }).Count) {
        throw "Row 13 $Phase requires one token-only exchange and an authenticated heartbeat."
    }
    if (@($all | Where-Object uid -cne $exchange[0].uid).Count) { throw 'Install events named different devices.' }
    if (@($reports | Group-Object stage | Where-Object Count -ne 1).Count) { throw 'An install stage was sent more than once.' }
    $required = @('agent_start','enroll_exchange','complete')
    if ($Phase -ceq 'suffix') {
        $required += 'rustdesk_install','module_fetch'
        if (@($reports | Where-Object status -ne 503).Count) { throw 'The suffix trial must refuse every stage report.' }
    }
    foreach ($stage in $required) {
        if ($stage -cnotin @($reports | ForEach-Object stage)) { throw "Missing $stage report in $Phase." }
    }
}

foreach ($path in $root,$vendor,$install,$registry) {
    if (Test-Path -LiteralPath $path) { throw 'The direct MSI proof requires a fresh runner.' }
}
if (@(Products).Count -or (Get-Service EightWestAgent -ErrorAction SilentlyContinue)) { throw 'Milepost is already installed.' }
[void][IO.Directory]::CreateDirectory($root)
try {
    $signer = New-SelfSignedCertificate -Type CodeSigningCert -Subject 'CN=Milepost Direct MSI Fixture' -CertStoreLocation Cert:\LocalMachine\My -KeyExportPolicy NonExportable -NotAfter (Get-Date).AddDays(1)
    $store = [Security.Cryptography.X509Certificates.X509Store]::new('Root','LocalMachine')
    try { $store.Open('ReadWrite'); $store.Add($signer) } finally { $store.Close() }
    $msiPath = "$repo/agent/dist/templates/agent-template-core.msi"
    $size = $null
    try {
        & "$repo/agent/build-templates.ps1" -SigningMode Test -CertificateThumbprint $signer.Thumbprint -TimestampUrl 'http://timestamp.acs.microsoft.com'
    } finally {
        # The build itself can reject an oversized signed MSI before it writes the catalog.
        if (Test-Path -LiteralPath $msiPath -PathType Leaf) {
            $signature = Get-AuthenticodeSignature -LiteralPath $msiPath
            if ($signature.Status -eq 'Valid' -and $signature.SignerCertificate.Thumbprint -ceq $signer.Thumbprint) {
                $size = (Get-Item -LiteralPath $msiPath).Length
                Write-Host "Test-signed core MSI size = $size bytes"
                Add-Content -LiteralPath $env:GITHUB_STEP_SUMMARY -Value "Test-signed core MSI size = $size bytes"
                if ($size -ge 30000000) { throw 'Test-signed core MSI reached the 30,000,000-byte limit.' }
            }
        }
    }
    if ($null -eq $size) { throw 'No core signed by the fixture certificate.' }
    $commit = (& git -C $repo rev-parse HEAD).Trim()
    $msi = Get-Item -LiteralPath $msiPath
    $catalog = "$repo/agent/dist/packages/$commit/windows-package-catalog.json"
    & "$repo/agent/signing/Test-CoreReleaseInterlock.ps1" -CatalogPath $catalog -MsiPath $msi.FullName

    $site = Join-Path $root 'publication'
    $tree = Join-Path $site 'installers'
    $package = Join-Path $tree "packages/$commit/core"
    [void][IO.Directory]::CreateDirectory($package)
    Copy-Item -LiteralPath $msi.FullName -Destination (Join-Path $package 'agent-template-core.msi')
    Copy-Item -LiteralPath $catalog -Destination (Join-Path $tree 'windows-package-catalog-v2.json')
    [IO.File]::WriteAllText((Join-Path $site 'core-pin'),(Get-FileHash -LiteralPath $catalog).Hash.ToLowerInvariant())
    [IO.File]::WriteAllText((Join-Path $site 'publisher'),$signer.Subject)
    [IO.File]::WriteAllText((Join-Path $site 'thumbprint'),$signer.Thumbprint)
    . "$PSScriptRoot/Invoke-CoreUpgradeScenario.ps1"
    $setup = (Invoke-CorePortalPhp -Arguments @("$repo/portal/tests/fixtures/direct_msi_package.php",$site)) | ConvertFrom-Json
    $instruction = $setup.instruction
    [IO.File]::WriteAllText((Join-Path $root 'instruction'),$instruction,[Text.Encoding]::ASCII)
    [IO.File]::WriteAllText((Join-Path $root 'phase'),'setup',[Text.Encoding]::ASCII)
    $php = & php -r 'echo PHP_BINARY;'
    if ($LASTEXITCODE -or !$php) { throw 'PHP_BINARY unavailable.' }
    $listener = [Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback,0)
    $listener.Start()
    try { $phpPort = $listener.LocalEndpoint.Port } finally { $listener.Stop() }
    [IO.File]::WriteAllText((Join-Path $root 'php-port'),[string]$phpPort)
    $extensions = Join-Path (Split-Path $php) 'ext'
    $phpServer = Start-Process $php -ArgumentList @('-n','-d',('"extension_dir={0}"' -f $extensions),'-d','extension=mbstring','-S',"127.0.0.1:$phpPort",'-t',('"{0}/public"' -f $site)) -PassThru -WindowStyle Hidden
    & openssl req -x509 -newkey rsa:2048 -nodes -sha256 -days 1 -subj /CN=localhost -addext 'subjectAltName=IP:127.0.0.1' -keyout (Join-Path $root 'tls-key.pem') -out (Join-Path $root 'tls.pem') 2>$null
    if ($LASTEXITCODE) { throw 'Loopback certificate creation failed.' }
    $tls = Import-Certificate -FilePath (Join-Path $root 'tls.pem') -CertStoreLocation Cert:\LocalMachine\Root
    $portal = Start-Process python -ArgumentList @('-B',('"{0}/direct_msi_test_portal.py"' -f $PSScriptRoot),('"{0}"' -f $root)) -PassThru -WindowStyle Hidden
    Wait-Proof 'loopback TLS' { Test-Path -LiteralPath (Join-Path $root 'port') }
    $port = [int][IO.File]::ReadAllText((Join-Path $root 'port'))
    $origin = "https://127.0.0.1:$port"
    $handler = [Net.Http.HttpClientHandler]::new()
    $handler.AllowAutoRedirect = $false
    $client = [Net.Http.HttpClient]::new($handler)
    $response = $client.GetAsync("$origin/download.php?t=$($setup.share)",[Net.Http.HttpCompletionOption]::ResponseHeadersRead).GetAwaiter().GetResult()
    try {
        if ([int]$response.StatusCode -ne 200 -or $response.Content.Headers.ContentLength -ne $size) { throw 'The actual download route did not serve the built core MSI.' }
        $name = $response.Content.Headers.ContentDisposition.FileName.Trim('"')
        if ($name -cnotmatch ('^Milepost-[A-Za-z0-9-]{1,40}-' + [regex]::Escape($instruction) + '\.msi$')) { throw 'Unsafe or incorrect response filename.' }
        $saved = Join-Path $root $name
        $file = [IO.File]::Open($saved,'CreateNew','Write','None')
        try { $response.Content.CopyToAsync($file).GetAwaiter().GetResult() } finally { $file.Dispose() }
    } finally { $response.Dispose() }
    $signature = Get-AuthenticodeSignature -LiteralPath $saved
    if ((Get-FileHash -LiteralPath $saved).Hash -cne (Get-FileHash -LiteralPath $msi.FullName).Hash -or
        $signature.Status -ne 'Valid' -or $signature.SignerCertificate.Thumbprint -cne $signer.Thumbprint) { throw 'Saved bytes or Authenticode signer differ from the built core.' }

    $password = ConvertTo-SecureString ('aA1!' + [guid]::NewGuid().ToString('N')) -AsPlainText -Force
    $user = New-LocalUser -Name $userName -Password $password
    $ordinary = [pscredential]::new("$env:COMPUTERNAME\$userName",$password)
    New-NetFirewallRule -Name $rule -DisplayName $rule -Direction Outbound -Action Block -Program (Join-Path $install 'EightWestAgent.exe') -RemoteAddress @('0.0.0.0-127.0.0.0','127.0.0.2-255.255.255.255','::2-ffff:ffff:ffff:ffff:ffff:ffff:ffff:ffff') -Profile Any | Out-Null
    $ownsFirewall = $true
    foreach ($phase in 'named','suffix','property','empty') {
        $media = $saved
        if ($phase -ceq 'suffix') {
            $media = Join-Path $root ([IO.Path]::GetFileNameWithoutExtension($name) + ' (1).msi')
            Copy-Item -LiteralPath $saved -Destination $media
            # Exercise the real "first blocked module" result without transferring the optional runtimes.
            $modulesDir = [IO.Directory]::CreateDirectory((Join-Path $install 'modules')).FullName
            $acl = Get-Acl -LiteralPath $modulesDir
            $acl.SetOwner([Security.Principal.WindowsIdentity]::GetCurrent().User)
            Set-Acl -LiteralPath $modulesDir -AclObject $acl
        } elseif ($phase -in 'property','empty') {
            $media = Join-Path $root 'Milepost.msi'
            if (!(Test-Path -LiteralPath $media)) { Copy-Item -LiteralPath $saved -Destination $media }
        }
        [IO.File]::WriteAllText((Join-Path $root 'phase'),$phase,[Text.Encoding]::ASCII)
        $log = Join-Path $root "$phase-msi.log"
        $options = @('/i',('"{0}"' -f $media),'/qn',"PORTAL=$origin")
        if ($phase -ceq 'property') { $options += "ENROLLTOKEN=$instruction" }
        try {
            Invoke-TestMsi ($options + @('/l*v',('"{0}"' -f $log)))
            if ($phase -ceq 'empty') {
                $expected = 'This installer has no enrollment token. Download it again from the portal, or run msiexec with ENROLLTOKEN=...'
                Wait-Proof 'the local recovery instruction' { (Test-Path -LiteralPath $serviceLog) -and (Select-String -LiteralPath $serviceLog -SimpleMatch $expected -Quiet) }
                $stateFile = Join-Path $vendor 'Agent/state.json'
                if (Test-Path -LiteralPath $stateFile) {
                    $savedState = Get-Content -Raw -LiteralPath $stateFile | ConvertFrom-Json
                    $bearer = $savedState.PSObject.Properties['AuthToken']
                    if ($bearer -and $bearer.Value) { throw 'Tokenless device stored an enrollment bearer.' }
                }
            } else {
                Wait-Proof 'an authenticated heartbeat and the completion report' {
                    $events = @(Events $phase)
                    @($events | Where-Object event -eq heartbeat).Count -and @($events | Where-Object stage -eq complete).Count
                }
                if ($phase -ceq 'suffix') {
                    Wait-Proof 'RustDesk and module results despite refused stage reports' {
                        $events = @(Events $phase)
                        @($events | Where-Object stage -eq rustdesk_install).Count -and @($events | Where-Object stage -eq module_fetch).Count
                    } 720
                }
            }
            $key = Get-Item -LiteralPath $registry
            try {
                if ($phase -cne 'empty' -and $key.GetValue('EnrollKey') -cne $instruction) { throw 'Row 15 protected credential slot differs.' }
                if ($key.GetValue('EnrollToken') -cne '' -or $key.GetValue('InstallSource') -cne '') { throw 'Row 15 intake values were not cleared.' }
                Test-RegistryValues $key
            } finally { $key.Close() }
            Assert-StandardUserCannotRead
        } catch {
            $failures.Add("$phase | $($_.Exception.Message.Replace($instruction,'<ENROLLTOKEN>'))")
        } finally {
            try { Assert-Log $log $phase }
            catch {
                $finding = "$phase | $($_.Exception.Message)"
                Write-Host $finding
                $failures.Add($finding)
            }
            Uninstall-Trial
        }
        try { Assert-Events $phase }
        catch { $failures.Add("$phase | $($_.Exception.Message)") }
    }
    if ($failures.Count) { throw ($failures -join [Environment]::NewLine) }
    Write-Host 'PASS direct MSI download, four installations, standard-user access and stage reports.'
} finally {
    try { if (@(Products).Count) { Uninstall-Trial } } finally {
        if ($client) { $client.Dispose() }
        foreach ($process in $portal,$phpServer) { if ($process -and !$process.HasExited) { $process.Kill(); $process.WaitForExit() } }
        if ($ownsFirewall) { Remove-NetFirewallRule -Name $rule }
        if ($user) { Remove-LocalUser -SID $user.SID }
        if ($tls) { Remove-Item -LiteralPath "Cert:\LocalMachine\Root\$($tls.Thumbprint)" }
        if ($signer) {
            foreach ($location in 'Root','My') {
                $certPath = "Cert:\LocalMachine\$location\$($signer.Thumbprint)"
                if (Test-Path -LiteralPath $certPath) { Remove-Item -LiteralPath $certPath }
            }
        }
    }
}
