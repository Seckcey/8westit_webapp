#requires -version 5.1

[CmdletBinding()]
param(
    [ValidatePattern('^(?=.{1,253}$)(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)*[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?$')]
    [string]$PortalHost = 'support.8westit.com',

    [ValidateRange(1, 720)]
    [int]$EventLookbackHours = 72,

    [ValidateRange(1, 1000)]
    [int]$LogTailLines = 100
)

<#
.SYNOPSIS
Collects a read-only, secret-redacted Milepost endpoint diagnostic report.

.DESCRIPTION
Reads Windows architecture, uninstall registration, service configuration,
Authenticode signatures, the bundled RustDesk hash, SecurityCenter2 antivirus
registration, relevant event logs, connectivity, and the tail of agent.log.

The script does not change files, registry values, services, firewall rules,
antivirus settings, or installer state. It intentionally does not inspect
Milepost configuration or persisted identity data.
#>

function Protect-MilepostDiagnosticText {
    [CmdletBinding()]
    param(
        [AllowNull()]
        [object]$Text
    )

    if ($null -eq $Text) {
        return ''
    }

    $result = [string]$Text

    # Redact credential-like values in key/value, JSON, header, and command-line forms.
    $credentialPattern = '(?i)(?<prefix>["'']?\b(?:x-enrollment-key|enrollment[_ -]?(?:key|token)|enroll[_ -]?(?:key|token)|enrollkey|auth(?:entication)?[_ -]?token|access[_ -]?token|refresh[_ -]?token|rustdesk[_ -]?password|unattended[_ -]?password|password|api[_ -]?(?:key|secret)|client[_ -]?secret|deployment[_ -]?ticket|ticket|authorization)\b["'']?\s*(?:[:=]|\s)\s*)(?<secret>Bearer\s+[A-Za-z0-9._~+/=-]+|Basic\s+[A-Za-z0-9+/=]+|"[^"]*"|''[^'']*''|[^\s,;&]+)'
    $result = [regex]::Replace(
        $result,
        $credentialPattern,
        { param($match) $match.Groups['prefix'].Value + '<redacted>' }
    )

    # Catch authorization values even when no conventional header separator is present.
    $result = [regex]::Replace(
        $result,
        '(?i)\b(?:Bearer|Basic)\s+[A-Za-z0-9._~+/=-]+',
        { param($match) $match.Value.Split(' ')[0] + ' <redacted>' }
    )

    # Redact sensitive URL query parameters while retaining enough URL context for diagnosis.
    $queryPattern = '(?i)(?<prefix>[?&](?:enrollment[_-]?(?:key|token)|enroll[_-]?(?:key|token)|enrollkey|auth[_-]?token|access[_-]?token|refresh[_-]?token|password|api[_-]?(?:key|secret)|client[_-]?secret|deployment[_-]?ticket|ticket|token|secret)=)[^&#\s]*'
    $result = [regex]::Replace(
        $result,
        $queryPattern,
        { param($match) $match.Groups['prefix'].Value + '<redacted>' }
    )

    # JWTs and long opaque values can leak even when an upstream log omitted a label.
    $result = [regex]::Replace(
        $result,
        '(?<![A-Za-z0-9_-])[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}(?![A-Za-z0-9_-])',
        '<redacted-jwt>'
    )

    # Immutable installer tickets are a two-part base64url envelope: a bounded
    # JSON payload and a 32-byte HMAC encoded as exactly 43 base64url characters.
    # Redact that shape even when an upstream error omitted the ticket label.
    # The dot guards prevent this rule from consuming one segment of a JWT.
    $result = [regex]::Replace(
        $result,
        '(?<![A-Za-z0-9_.-])[A-Za-z0-9_-]{32,1024}\.[A-Za-z0-9_-]{43}(?![A-Za-z0-9_.-])',
        '<redacted-install-ticket>'
    )
    $result = [regex]::Replace(
        $result,
        '(?i)(?<![A-F0-9])[A-F0-9]{64}(?![A-F0-9])',
        '<redacted-64-hex>'
    )
    $result = [regex]::Replace(
        $result,
        '(?<![A-Za-z0-9+/_=-])(?=[A-Za-z0-9+/_=-]{48,}(?![A-Za-z0-9+/_=-]))(?=[A-Za-z0-9+/_=-]*[A-Za-z])(?=[A-Za-z0-9+/_=-]*[0-9])[A-Za-z0-9+/_=-]{48,}(?![A-Za-z0-9+/_=-])',
        '<redacted-opaque-value>'
    )

    return $result
}

function Write-SafeLine {
    [CmdletBinding()]
    param(
        [AllowNull()]
        [object]$Text = ''
    )

    Write-Output (Protect-MilepostDiagnosticText -Text $Text)
}

function Write-TrustedSha256Line {
    [CmdletBinding()]
    param(
        [AllowNull()]
        [string]$Hash
    )

    if ($Hash -and $Hash -match '^[A-Fa-f0-9]{64}$') {
        Write-Output ('RustDesk setup SHA-256: {0}' -f $Hash.ToUpperInvariant())
        return
    }

    Write-Output 'RustDesk setup SHA-256: <unavailable>'
}

function Get-UninstallEntries {
    [CmdletBinding()]
    param()

    $uninstallPath = 'SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall'
    $views = @(
        [Microsoft.Win32.RegistryView]::Registry64,
        [Microsoft.Win32.RegistryView]::Registry32
    )

    foreach ($view in $views) {
        $baseKey = $null
        $uninstallKey = $null

        try {
            $baseKey = [Microsoft.Win32.RegistryKey]::OpenBaseKey(
                [Microsoft.Win32.RegistryHive]::LocalMachine,
                $view
            )
            $uninstallKey = $baseKey.OpenSubKey($uninstallPath, $false)

            if ($null -eq $uninstallKey) {
                continue
            }

            foreach ($subKeyName in $uninstallKey.GetSubKeyNames()) {
                $productKey = $null
                try {
                    $productKey = $uninstallKey.OpenSubKey($subKeyName, $false)
                    if ($null -eq $productKey) {
                        continue
                    }

                    $displayName = [string]$productKey.GetValue(
                        'DisplayName',
                        $null,
                        [Microsoft.Win32.RegistryValueOptions]::DoNotExpandEnvironmentNames
                    )
                    if ([string]::IsNullOrWhiteSpace($displayName)) {
                        continue
                    }

                    [pscustomobject]@{
                        RegistryView   = [string]$view
                        DisplayName    = $displayName
                        DisplayVersion = [string]$productKey.GetValue('DisplayVersion', $null, [Microsoft.Win32.RegistryValueOptions]::DoNotExpandEnvironmentNames)
                        Publisher      = [string]$productKey.GetValue('Publisher', $null, [Microsoft.Win32.RegistryValueOptions]::DoNotExpandEnvironmentNames)
                        InstallLocation = [string]$productKey.GetValue('InstallLocation', $null, [Microsoft.Win32.RegistryValueOptions]::DoNotExpandEnvironmentNames)
                    }
                }
                catch {
                    # An unreadable product entry is skipped; collection continues read-only.
                }
                finally {
                    if ($null -ne $productKey) {
                        $productKey.Dispose()
                    }
                }
            }
        }
        catch {
            # Registry-view availability differs across Windows editions and architectures.
        }
        finally {
            if ($null -ne $uninstallKey) {
                $uninstallKey.Dispose()
            }
            if ($null -ne $baseKey) {
                $baseKey.Dispose()
            }
        }
    }
}

function Get-ExecutablePathFromServiceCommandLine {
    [CmdletBinding()]
    param(
        [AllowNull()]
        [string]$CommandLine
    )

    if ([string]::IsNullOrWhiteSpace($CommandLine)) {
        return $null
    }

    $trimmed = [Environment]::ExpandEnvironmentVariables($CommandLine.Trim())
    if ($trimmed -match '^\s*"(?<path>[^"]+\.exe)"') {
        return $matches['path']
    }
    if ($trimmed -match '^\s*(?<path>.+?\.exe)(?:\s|$)') {
        return $matches['path'].Trim('"')
    }

    return $null
}

function Get-SignatureReport {
    [CmdletBinding()]
    param(
        [Parameter(Mandatory = $true)]
        [string]$Path
    )

    if (-not (Test-Path -LiteralPath $Path -PathType Leaf)) {
        return [pscustomobject]@{
            Exists    = $false
            Status    = 'FileMissing'
            Publisher = ''
            Error     = ''
        }
    }

    try {
        $signature = Get-AuthenticodeSignature -LiteralPath $Path -ErrorAction Stop
        $publisher = ''
        if ($null -ne $signature.SignerCertificate) {
            $publisher = [string]$signature.SignerCertificate.Subject
        }

        return [pscustomobject]@{
            Exists    = $true
            Status    = [string]$signature.Status
            Publisher = $publisher
            Error     = [string]$signature.StatusMessage
        }
    }
    catch {
        return [pscustomobject]@{
            Exists    = $true
            Status    = 'QueryFailed'
            Publisher = ''
            Error     = $_.Exception.Message
        }
    }
}

function Test-TcpEndpoint {
    [CmdletBinding()]
    param(
        [Parameter(Mandatory = $true)]
        [string]$HostName,

        [Parameter(Mandatory = $true)]
        [ValidateRange(1, 65535)]
        [int]$Port,

        [ValidateRange(250, 30000)]
        [int]$TimeoutMilliseconds = 5000
    )

    $client = $null
    $asyncResult = $null
    try {
        $client = [System.Net.Sockets.TcpClient]::new()
        $asyncResult = $client.BeginConnect($HostName, $Port, $null, $null)
        if (-not $asyncResult.AsyncWaitHandle.WaitOne($TimeoutMilliseconds, $false)) {
            return [pscustomobject]@{
                Succeeded = $false
                Error     = 'Timed out'
            }
        }

        $client.EndConnect($asyncResult)
        return [pscustomobject]@{
            Succeeded = $true
            Error     = ''
        }
    }
    catch {
        return [pscustomobject]@{
            Succeeded = $false
            Error     = $_.Exception.Message
        }
    }
    finally {
        if ($null -ne $asyncResult -and $null -ne $asyncResult.AsyncWaitHandle) {
            $asyncResult.AsyncWaitHandle.Close()
        }
        if ($null -ne $client) {
            $client.Close()
        }
    }
}

function Get-RecentMilepostEvents {
    [CmdletBinding()]
    param(
        [Parameter(Mandatory = $true)]
        [ValidateSet('System', 'Application')]
        [string]$LogName,

        [Parameter(Mandatory = $true)]
        [datetime]$StartTime,

        [ValidateRange(1, 100)]
        [int]$MaximumResults = 20
    )

    try {
        if ($LogName -eq 'System') {
            $events = Get-WinEvent -FilterHashtable @{
                LogName      = 'System'
                ProviderName = 'Service Control Manager'
                StartTime    = $StartTime
            } -MaxEvents 300 -ErrorAction Stop
        }
        else {
            $events = Get-WinEvent -FilterHashtable @{
                LogName      = 'Application'
                ProviderName = @('.NET Runtime', 'Application Error', 'Windows Error Reporting')
                StartTime    = $StartTime
            } -MaxEvents 500 -ErrorAction Stop
        }

        return @(
            $events |
                Where-Object {
                    $_.Message -match '(?i)Milepost|EightWestAgent|8 West IT\\Agent'
                } |
                Select-Object -First $MaximumResults
        )
    }
    catch {
        return [pscustomobject]@{
            QueryError = $_.Exception.Message
        }
    }
}

function Invoke-MilepostEndpointDiagnostics {
    [CmdletBinding()]
    param(
        [Parameter(Mandatory = $true)]
        [string]$PortalHostName,

        [Parameter(Mandatory = $true)]
        [int]$LookbackHours,

        [Parameter(Mandatory = $true)]
        [int]$TailLines
    )

    Set-StrictMode -Version 2.0

    $programFiles64 = [Environment]::GetEnvironmentVariable('ProgramW6432')
    if ([string]::IsNullOrWhiteSpace($programFiles64)) {
        $programFiles64 = [Environment]::GetEnvironmentVariable('ProgramFiles')
    }
    $programFiles32 = [Environment]::GetEnvironmentVariable('ProgramFiles(x86)')

    $canonicalInstallDirectory = Join-Path $programFiles64 '8 West IT\Agent'
    $canonicalAgentPath = Join-Path $canonicalInstallDirectory 'EightWestAgent.exe'
    $legacyInstallDirectory = $null
    $legacyAgentPath = $null
    $legacyRustDeskSetupPath = $null
    if (-not [string]::IsNullOrWhiteSpace($programFiles32)) {
        $legacyInstallDirectory = Join-Path $programFiles32 '8 West IT\Agent'
        $legacyAgentPath = Join-Path $legacyInstallDirectory 'EightWestAgent.exe'
        $legacyRustDeskSetupPath = Join-Path $legacyInstallDirectory 'rustdesk-setup.exe'
    }

    Write-SafeLine 'Milepost endpoint diagnostics (read-only)'
    Write-SafeLine ('Generated UTC: {0}' -f [datetime]::UtcNow.ToString('o'))
    Write-SafeLine 'Sensitive configuration and persisted identity data are not inspected.'

    Write-SafeLine ''
    Write-SafeLine '[Windows architecture]'
    try {
        $operatingSystem = Get-CimInstance -ClassName Win32_OperatingSystem -ErrorAction Stop
        Write-SafeLine ('Windows: {0} {1}' -f $operatingSystem.Caption, $operatingSystem.Version)
    }
    catch {
        Write-SafeLine ('Windows details: query failed ({0})' -f $_.Exception.Message)
    }
    Write-SafeLine ('OS architecture: {0}' -f $(if ([Environment]::Is64BitOperatingSystem) { '64-bit' } else { '32-bit' }))
    Write-SafeLine ('PowerShell process architecture: {0}' -f $(if ([Environment]::Is64BitProcess) { '64-bit' } else { '32-bit' }))

    $allUninstallEntries = @(Get-UninstallEntries)
    $milepostProducts = @(
        $allUninstallEntries |
            Where-Object {
                $_.DisplayName -match '(?i)^Milepost Agent$|^EightWestAgent$|^8 West IT Agent$'
            }
    )

    Write-SafeLine ''
    Write-SafeLine '[Milepost registration]'
    if ($milepostProducts.Count -eq 0) {
        Write-SafeLine 'Registered product: not found in either machine uninstall registry view'
    }
    else {
        foreach ($product in $milepostProducts) {
            Write-SafeLine ('Registered product: {0}' -f $product.DisplayName)
            Write-SafeLine ('Registry view: {0}' -f $product.RegistryView)
            Write-SafeLine ('Version: {0}' -f $product.DisplayVersion)
            Write-SafeLine ('Publisher: {0}' -f $product.Publisher)
            Write-SafeLine ('Registered install directory: {0}' -f $(if ($product.InstallLocation) { $product.InstallLocation } else { '<not recorded>' }))
        }
    }

    $agentService = $null
    $agentServiceError = ''
    try {
        $agentService = Get-CimInstance -ClassName Win32_Service -Filter "Name='EightWestAgent'" -ErrorAction Stop
    }
    catch {
        $agentServiceError = $_.Exception.Message
    }

    $serviceAgentPath = $null
    if ($null -ne $agentService) {
        $serviceAgentPath = Get-ExecutablePathFromServiceCommandLine -CommandLine $agentService.PathName
    }

    $actualInstallDirectory = $null
    if ($serviceAgentPath) {
        $actualInstallDirectory = Split-Path -Parent $serviceAgentPath
    }
    if (-not $actualInstallDirectory) {
        $registeredLocation = $milepostProducts |
            Where-Object { -not [string]::IsNullOrWhiteSpace($_.InstallLocation) } |
            Select-Object -First 1 -ExpandProperty InstallLocation
        if ($registeredLocation) {
            $actualInstallDirectory = $registeredLocation.TrimEnd('\')
        }
    }
    if (-not $actualInstallDirectory -and (Test-Path -LiteralPath $canonicalAgentPath -PathType Leaf)) {
        $actualInstallDirectory = $canonicalInstallDirectory
    }
    if (-not $actualInstallDirectory -and $legacyAgentPath -and (Test-Path -LiteralPath $legacyAgentPath -PathType Leaf)) {
        $actualInstallDirectory = $legacyInstallDirectory
    }

    $actualAgentPath = $canonicalAgentPath
    if ($serviceAgentPath) {
        $actualAgentPath = $serviceAgentPath
    }
    elseif ($actualInstallDirectory) {
        $actualAgentPath = Join-Path $actualInstallDirectory 'EightWestAgent.exe'
    }

    Write-SafeLine ''
    Write-SafeLine '[Milepost files and signature]'
    Write-SafeLine ('Expected canonical directory: {0}' -f $canonicalInstallDirectory)
    Write-SafeLine ('Actual install directory: {0}' -f $(if ($actualInstallDirectory) { $actualInstallDirectory } else { '<not found>' }))
    Write-SafeLine ('Milepost executable: {0}' -f $actualAgentPath)
    $agentSignature = Get-SignatureReport -Path $actualAgentPath
    Write-SafeLine ('Milepost executable exists: {0}' -f $agentSignature.Exists)
    Write-SafeLine ('Milepost Authenticode status: {0}' -f $agentSignature.Status)
    Write-SafeLine ('Milepost signer/publisher: {0}' -f $(if ($agentSignature.Publisher) { $agentSignature.Publisher } else { '<unavailable>' }))
    if ($agentSignature.Error -and $agentSignature.Status -ne 'Valid') {
        Write-SafeLine ('Milepost signature detail: {0}' -f $agentSignature.Error)
    }

    Write-SafeLine ''
    Write-SafeLine '[Milepost service]'
    if ($null -ne $agentService) {
        Write-SafeLine ('EightWestAgent service exists: True')
        Write-SafeLine ('Status: {0}' -f $agentService.State)
        Write-SafeLine ('Start mode: {0}' -f $agentService.StartMode)
        Write-SafeLine ('Executable path: {0}' -f $(if ($serviceAgentPath) { $serviceAgentPath } else { '<unparseable>' }))
    }
    else {
        Write-SafeLine 'EightWestAgent service exists: False'
        if ($agentServiceError) {
            Write-SafeLine ('Service query detail: {0}' -f $agentServiceError)
        }
    }

    $rustDeskSetupCandidates = @()
    if ($actualInstallDirectory) {
        $rustDeskSetupCandidates += Join-Path $actualInstallDirectory 'rustdesk-setup.exe'
    }
    $rustDeskSetupCandidates += Join-Path $canonicalInstallDirectory 'rustdesk-setup.exe'
    if ($legacyInstallDirectory) {
        $rustDeskSetupCandidates += Join-Path $legacyInstallDirectory 'rustdesk-setup.exe'
    }
    $rustDeskSetupCandidates = @($rustDeskSetupCandidates | Select-Object -Unique)
    $rustDeskSetupPath = $rustDeskSetupCandidates |
        Where-Object { Test-Path -LiteralPath $_ -PathType Leaf } |
        Select-Object -First 1
    if (-not $rustDeskSetupPath) {
        $rustDeskSetupPath = $rustDeskSetupCandidates | Select-Object -First 1
    }

    Write-SafeLine ''
    Write-SafeLine '[RustDesk installer]'
    Write-SafeLine ('RustDesk setup path: {0}' -f $rustDeskSetupPath)
    $rustDeskSetupSignature = Get-SignatureReport -Path $rustDeskSetupPath
    Write-SafeLine ('RustDesk setup exists: {0}' -f $rustDeskSetupSignature.Exists)
    Write-SafeLine ('RustDesk setup Authenticode status: {0}' -f $rustDeskSetupSignature.Status)
    Write-SafeLine ('RustDesk setup signer/publisher: {0}' -f $(if ($rustDeskSetupSignature.Publisher) { $rustDeskSetupSignature.Publisher } else { '<unavailable>' }))
    if ($rustDeskSetupSignature.Error -and $rustDeskSetupSignature.Status -ne 'Valid') {
        Write-SafeLine ('RustDesk setup signature detail: {0}' -f $rustDeskSetupSignature.Error)
    }

    $rustDeskSetupHash = $null
    if ($rustDeskSetupSignature.Exists) {
        try {
            $rustDeskSetupHash = (Get-FileHash -LiteralPath $rustDeskSetupPath -Algorithm SHA256 -ErrorAction Stop).Hash
        }
        catch {
            Write-SafeLine ('RustDesk setup hash query failed: {0}' -f $_.Exception.Message)
        }
    }
    Write-TrustedSha256Line -Hash $rustDeskSetupHash

    $rustDeskServices = @()
    $rustDeskServiceError = ''
    try {
        $rustDeskServices = @(
            Get-CimInstance -ClassName Win32_Service -ErrorAction Stop |
                Where-Object {
                    $_.Name -match '(?i)rustdesk' -or $_.DisplayName -match '(?i)rustdesk'
                }
        )
    }
    catch {
        $rustDeskServiceError = $_.Exception.Message
    }

    Write-SafeLine ''
    Write-SafeLine '[RustDesk installation and service]'
    $rustDeskInstalledCandidates = @(Join-Path $programFiles64 'RustDesk\rustdesk.exe')
    if ($programFiles32) {
        $rustDeskInstalledCandidates += Join-Path $programFiles32 'RustDesk\rustdesk.exe'
    }
    foreach ($installedCandidate in ($rustDeskInstalledCandidates | Select-Object -Unique)) {
        Write-SafeLine ('Installed executable candidate: {0} (exists: {1})' -f $installedCandidate, (Test-Path -LiteralPath $installedCandidate -PathType Leaf))
    }
    if ($rustDeskServices.Count -eq 0) {
        Write-SafeLine 'RustDesk service exists: False'
        if ($rustDeskServiceError) {
            Write-SafeLine ('RustDesk service query detail: {0}' -f $rustDeskServiceError)
        }
    }
    else {
        foreach ($rustDeskService in $rustDeskServices) {
            $rustDeskServicePath = Get-ExecutablePathFromServiceCommandLine -CommandLine $rustDeskService.PathName
            Write-SafeLine 'RustDesk service exists: True'
            Write-SafeLine ('Service name: {0}' -f $rustDeskService.Name)
            Write-SafeLine ('Status: {0}' -f $rustDeskService.State)
            Write-SafeLine ('Start mode: {0}' -f $rustDeskService.StartMode)
            Write-SafeLine ('Executable path: {0}' -f $(if ($rustDeskServicePath) { $rustDeskServicePath } else { '<unparseable>' }))
        }
    }

    Write-SafeLine ''
    Write-SafeLine '[Portal connectivity]'
    Write-SafeLine ('Target: {0}:443' -f $PortalHostName)
    $portalConnectivity = Test-TcpEndpoint -HostName $PortalHostName -Port 443
    Write-SafeLine ('TCP 443 connected: {0}' -f $portalConnectivity.Succeeded)
    if ($portalConnectivity.Error) {
        Write-SafeLine ('Connectivity detail: {0}' -f $portalConnectivity.Error)
    }

    Write-SafeLine ''
    Write-SafeLine '[Installed antivirus products]'
    $antivirusProducts = @()
    $antivirusQueryError = ''
    try {
        $antivirusProducts = @(
            Get-CimInstance -Namespace 'root\SecurityCenter2' -ClassName AntiVirusProduct -ErrorAction Stop |
                Sort-Object -Property displayName
        )
    }
    catch {
        $antivirusQueryError = $_.Exception.Message
    }
    if ($antivirusProducts.Count -eq 0) {
        Write-SafeLine 'SecurityCenter2 antivirus products: none reported'
        if ($antivirusQueryError) {
            Write-SafeLine ('SecurityCenter2 query detail: {0}' -f $antivirusQueryError)
        }
    }
    else {
        foreach ($antivirusProduct in $antivirusProducts) {
            $productState = '<unavailable>'
            if ($null -ne $antivirusProduct.productState) {
                $productState = '0x{0:X6}' -f [int]$antivirusProduct.productState
            }
            Write-SafeLine ('AV product: {0} (productState: {1})' -f $antivirusProduct.displayName, $productState)
        }
    }

    $avastUninstallEntries = @(
        $allUninstallEntries |
            Where-Object { $_.DisplayName -match '(?i)avast|cloudcare' }
    )
    $avastServices = @()
    try {
        $avastServices = @(
            Get-CimInstance -ClassName Win32_Service -ErrorAction Stop |
                Where-Object {
                    $_.Name -match '(?i)avast|cloudcare' -or $_.DisplayName -match '(?i)avast|cloudcare'
                }
        )
    }
    catch {
        # SecurityCenter2 and uninstall evidence remain available when service enumeration fails.
    }
    $avastSecurityCenterProducts = @(
        $antivirusProducts |
            Where-Object { $_.displayName -match '(?i)avast|cloudcare' }
    )
    $avastDetected = (
        $avastUninstallEntries.Count -gt 0 -or
        $avastServices.Count -gt 0 -or
        $avastSecurityCenterProducts.Count -gt 0
    )
    Write-SafeLine ('Avast/CloudCare appears installed: {0}' -f $avastDetected)
    foreach ($entry in $avastUninstallEntries) {
        Write-SafeLine ('Avast evidence (installed product): {0}' -f $entry.DisplayName)
    }
    foreach ($service in $avastServices) {
        Write-SafeLine ('Avast evidence (service): {0} / {1}' -f $service.Name, $service.DisplayName)
    }

    Write-SafeLine ''
    Write-SafeLine '[Legacy x86 installation]'
    $legacyProductEntries = @($milepostProducts | Where-Object { $_.RegistryView -eq 'Registry32' })
    $legacyDirectoryPresent = $false
    $legacyAgentPresent = $false
    $legacyRustDeskSetupPresent = $false
    if ($legacyInstallDirectory) {
        $legacyDirectoryPresent = Test-Path -LiteralPath $legacyInstallDirectory -PathType Container
    }
    if ($legacyAgentPath) {
        $legacyAgentPresent = Test-Path -LiteralPath $legacyAgentPath -PathType Leaf
    }
    if ($legacyRustDeskSetupPath) {
        $legacyRustDeskSetupPresent = Test-Path -LiteralPath $legacyRustDeskSetupPath -PathType Leaf
    }
    Write-SafeLine ('Legacy 32-bit product registration present: {0}' -f ($legacyProductEntries.Count -gt 0))
    Write-SafeLine ('Legacy x86 install directory: {0}' -f $(if ($legacyInstallDirectory) { $legacyInstallDirectory } else { '<not applicable>' }))
    Write-SafeLine ('Legacy x86 install directory exists: {0}' -f $legacyDirectoryPresent)
    Write-SafeLine ('Legacy x86 agent executable path: {0}' -f $(if ($legacyAgentPath) { $legacyAgentPath } else { '<not applicable>' }))
    Write-SafeLine ('Legacy x86 agent executable exists: {0}' -f $legacyAgentPresent)
    Write-SafeLine ('Legacy x86 RustDesk setup path: {0}' -f $(if ($legacyRustDeskSetupPath) { $legacyRustDeskSetupPath } else { '<not applicable>' }))
    Write-SafeLine ('Legacy x86 RustDesk setup exists: {0}' -f $legacyRustDeskSetupPresent)

    $startTime = (Get-Date).AddHours(-1 * $LookbackHours)
    Write-SafeLine ''
    Write-SafeLine ('[Recent Service Control Manager events, last {0} hours]' -f $LookbackHours)
    $systemEvents = @(Get-RecentMilepostEvents -LogName System -StartTime $startTime)
    if ($systemEvents.Count -eq 0) {
        Write-SafeLine 'No matching events found.'
    }
    elseif ($systemEvents.Count -eq 1 -and $systemEvents[0].PSObject.Properties.Name -contains 'QueryError') {
        Write-SafeLine ('Event query failed: {0}' -f $systemEvents[0].QueryError)
    }
    else {
        foreach ($eventRecord in $systemEvents) {
            $message = ([string]$eventRecord.Message) -replace '[\r\n]+', ' | '
            Write-SafeLine ('{0:o} | ID {1} | {2} | {3}' -f $eventRecord.TimeCreated, $eventRecord.Id, $eventRecord.ProviderName, $message)
        }
    }

    Write-SafeLine ''
    Write-SafeLine ('[Recent Application/.NET crashes, last {0} hours]' -f $LookbackHours)
    $applicationEvents = @(Get-RecentMilepostEvents -LogName Application -StartTime $startTime)
    if ($applicationEvents.Count -eq 0) {
        Write-SafeLine 'No matching events found.'
    }
    elseif ($applicationEvents.Count -eq 1 -and $applicationEvents[0].PSObject.Properties.Name -contains 'QueryError') {
        Write-SafeLine ('Event query failed: {0}' -f $applicationEvents[0].QueryError)
    }
    else {
        foreach ($eventRecord in $applicationEvents) {
            $message = ([string]$eventRecord.Message) -replace '[\r\n]+', ' | '
            Write-SafeLine ('{0:o} | ID {1} | {2} | {3}' -f $eventRecord.TimeCreated, $eventRecord.Id, $eventRecord.ProviderName, $message)
        }
    }

    $agentLogPath = Join-Path ([Environment]::GetFolderPath([Environment+SpecialFolder]::CommonApplicationData)) '8WestIT\Agent\agent.log'
    Write-SafeLine ''
    Write-SafeLine ('[agent.log tail, last {0} lines]' -f $TailLines)
    Write-SafeLine ('Log path: {0}' -f $agentLogPath)
    if (Test-Path -LiteralPath $agentLogPath -PathType Leaf) {
        try {
            foreach ($line in (Get-Content -LiteralPath $agentLogPath -Tail $TailLines -ErrorAction Stop)) {
                Write-SafeLine $line
            }
        }
        catch {
            Write-SafeLine ('Log read failed: {0}' -f $_.Exception.Message)
        }
    }
    else {
        Write-SafeLine 'agent.log does not exist.'
    }
}

if ($MyInvocation.InvocationName -ne '.') {
    Invoke-MilepostEndpointDiagnostics `
        -PortalHostName $PortalHost `
        -LookbackHours $EventLookbackHours `
        -TailLines $LogTailLines
}
