<#
  immutable_installer_bootstrap.ps1 - Milepost immutable enrollment bootstrap (Phase 1D).

  Downloads the EXACT, UNMODIFIED agent MSI over ticket-authenticated portal endpoints, verifies it
  (size + SHA-256, and Authenticode when policy requires), then installs it with the real enrollment
  key passed through the Windows Installer API. No MSI byte is changed; the key lives only in process
  memory and transiently as a hidden MSI property, never in an elevated process command line.

  It NEVER prints the enrollment key, the ticket, the Authorization header, the manifest body, or a
  secret-bearing command line. Windows PowerShell 5.1 compatible; ASCII only; no ternaries.

  Testability: every network, hashing, signature, process-launch, and cleanup operation is a named
  function (Invoke-Mp*/Get-Mp*/Remove-Mp*) so Pester can mock and verify it. When dot-sourced the file
  only DEFINES functions; the main flow runs only when the script is executed directly.
#>
[CmdletBinding()]
param(
    [string]$PortalBaseUrl,
    [string]$Ticket
)

Set-StrictMode -Version Latest

$Script:AUTH_SCHEME = 'Milepost-Install'
$Script:MANIFEST_PATH = '/installer_manifest.php?packages=1'
$Script:CACHE_VENDOR = '8WestIT'
$Script:CACHE_NAME = 'InstallerCache'
$Script:RESULT_LOG_NAME = 'MilepostInstallerResult.log'
$Script:AGENT_UPGRADE_CODE = '{7B3F2A14-9C6E-4D2B-AE51-8F0C2D6A1E90}'
$Script:SYSTEM_SID = 'S-1-5-18'
$Script:ADMINISTRATORS_SID = 'S-1-5-32-544'
$Script:CREATOR_OWNER_SID = 'S-1-3-0'
$Script:LAST_INSTALL_STAGE = 'administrator_check'
$Script:LAST_CACHE_PREP_STAGE = 'not_started'
$Script:LAST_INSTALLER_EXIT_CODE = 1
$Script:LAST_RESULT_LOG = $null
$Script:LAST_HTTP_STATUS = 0
$Script:InstallClock = $null

function Test-MpIsAdministrator {
    $identity = [System.Security.Principal.WindowsIdentity]::GetCurrent()
    $principal = New-Object System.Security.Principal.WindowsPrincipal($identity)
    return $principal.IsInRole([System.Security.Principal.WindowsBuiltInRole]::Administrator)
}

function Assert-MpAdministrator {
    if (-not (Test-MpIsAdministrator)) {
        throw 'Administrator approval is required before Milepost can prepare protected installer storage.'
    }
}

function Assert-MpHttpsUrl([string]$Url) {
    if ([string]::IsNullOrWhiteSpace($Url)) { throw 'URL is empty.' }
    $u = $null
    if (-not [System.Uri]::TryCreate($Url, [System.UriKind]::Absolute, [ref]$u)) { throw 'URL is not absolute.' }
    if ($u.Scheme -ne 'https') { throw 'URL is not HTTPS.' }
    return $u
}

function Test-MpTicketShape([string]$Ticket) {
    return [bool]($Ticket -match '^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$')
}

function Get-MpAuthHeaders([string]$Ticket) {
    return @{ Authorization = "$Script:AUTH_SCHEME $Ticket" }
}

# --- Network seams (mocked by Pester) ---------------------------------------------------------------
function Get-MpInstallerTlsProtocols([Net.SecurityProtocolType]$Current) {
    $tls12 = [Net.SecurityProtocolType]::Tls12
    if ([int]$Current -ne 0 -and ($Current -band $tls12) -eq 0) { return ($Current -bor $tls12) }
    return $Current
}

function Send-MpStageBeacon {
    param($PortalBaseUrl, $Ticket, $Stage, $Status, $ExitCode, $Detail, $DurationMs, $Bytes, $HttpStatus, $OsBuild, $SecurityProducts)
    try {
        $ProgressPreference = 'SilentlyContinue'
        $body = @{v=1;stage=$Stage;status=$Status;exit_code=[long]$ExitCode}
        if ($null -ne $Script:InstallClock) { $body.elapsed_ms = [Math]::Min(86400000L,$Script:InstallClock.ElapsedMilliseconds) }
        if ($null -ne $Detail) { $body.detail = $Detail }
        if ($null -ne $DurationMs) { $body.duration_ms = [Math]::Min(86400000L,[long]$DurationMs) }
        if ($null -ne $Bytes -and $Bytes -le 2000000000) { $body.bytes = [long]$Bytes }
        if ($null -ne $HttpStatus) { $body.http_status = [int]$HttpStatus }
        if ($null -ne $OsBuild) { $body.os_build = [int]$OsBuild }
        if ($PSBoundParameters.ContainsKey('SecurityProducts')) {
            $body.av = @(foreach ($name in @($SecurityProducts | Select-Object -First 8)) {
                if ($name -is [string]) { $name.Substring(0,[Math]::Min(64,$name.Length)) }
            })
        }
        $encoded = [Text.Encoding]::UTF8.GetBytes((ConvertTo-Json -InputObject $body -Compress))
        while ($encoded.Length -gt 2048 -and $body.ContainsKey('av') -and $body.av.Count -gt 0) {
            $body.av = @($body.av | Select-Object -First ($body.av.Count - 1))
            $encoded = [Text.Encoding]::UTF8.GetBytes((ConvertTo-Json -InputObject $body -Compress))
        }
        $request = @{Uri=($PortalBaseUrl.TrimEnd('/')+'/installer_stage.php'); Headers=(Get-MpAuthHeaders $Ticket)
            ContentType='application/json; charset=utf-8'; Body=$encoded}
        $null = Invoke-RestMethod -Method Post @request -MaximumRedirection 0 -TimeoutSec 5 -ErrorAction Stop -WarningAction SilentlyContinue -Verbose:$false -Debug:$false
    } catch { }
}

# The caller's result and output also survive a failing transport adapter.
function Write-MpStageProgress {
    param([hashtable]$Connection, [string]$Stage, [string]$Status, [long]$ExitCode=0, [hashtable]$Measurements=@{})
    try { $null = Send-MpStageBeacon @Connection -Stage $Stage -Status $Status -ExitCode $ExitCode @Measurements } catch { }
}

function Invoke-MpManifestRequest {
    param([Parameter(Mandatory)][string]$Url, [Parameter(Mandatory)][string]$Ticket)
    $ProgressPreference = 'SilentlyContinue'
    # No redirects, no credentials in the URL, Authorization header only.
    try {
        return Invoke-RestMethod -Method Get -Uri $Url -Headers (Get-MpAuthHeaders $Ticket) `
            -MaximumRedirection 0 -TimeoutSec 60 -ErrorAction Stop
    } catch {
        # Record only the numeric HTTP status for safe public guidance. Never retain or print the
        # response body, request headers, ticket, or exception text.
        $Script:LAST_HTTP_STATUS = 0
        try {
            if ($null -ne $_.Exception.Response -and $null -ne $_.Exception.Response.StatusCode) {
                $Script:LAST_HTTP_STATUS = [int]$_.Exception.Response.StatusCode
            }
        } catch { $Script:LAST_HTTP_STATUS = 0 }
        throw
    }
}

function Invoke-MpArtifactDownload {
    param([Parameter(Mandatory)][string]$Url, [Parameter(Mandatory)][string]$Ticket, [Parameter(Mandatory)][string]$OutFile)
    $ProgressPreference = 'SilentlyContinue'
    Invoke-WebRequest -Method Get -Uri $Url -Headers (Get-MpAuthHeaders $Ticket) `
        -MaximumRedirection 0 -OutFile $OutFile -UseBasicParsing -TimeoutSec 600 -ErrorAction Stop
}

# Customer setup checks never modify state.json, its backup, registry identity, or the service.
function Get-MpCustomerLocalIdentity {
    $paths = Get-MpInstallerCachePaths
    $null = Assert-MpInstallerCacheChain -CacheRoot $paths.Cache
    $directory = Join-Path $paths.Vendor 'Agent'
    if (-not (Test-Path -LiteralPath $directory)) { return @{ agent_uid = ''; auth_token = '' } }
    Assert-MpRegularPath -Path $directory -ExpectedType Directory
    Assert-MpTrustedInstallerOwner -Path $directory
    Assert-MpSafeExistingInstallerCacheAcl -Path $directory
    $found = $false
    foreach ($name in @('state.json', 'state.json.bak')) {
        $path = Join-Path $directory $name
        if (-not (Test-Path -LiteralPath $path)) { continue }
        $found = $true
        Assert-MpRegularPath -Path $path -ExpectedType File
        Assert-MpTrustedInstallerOwner -Path $path
        Assert-MpNoUnsafeUntrustedDirectoryAce -Path $path -RelevantChildInheritance None `
            -DangerousRights (Get-MpMutationRightsMask) -Description 'Agent identity'
        if ((Get-MpFileLength -Path $path) -gt 2097152) { throw 'Existing agent identity could not be verified.' }
        $text = [IO.File]::ReadAllText($path)
        try { $state = ConvertFrom-Json -InputObject $text -ErrorAction Stop } catch { continue }
        if ($null -eq $state -or $state -isnot [pscustomobject]) { continue }
        $uid = ''; $token = ''
        if ($state.PSObject.Properties.Name -contains 'AgentUid') { $uid = $state.AgentUid }
        if ($state.PSObject.Properties.Name -contains 'AuthToken') { $token = $state.AuthToken }
        if ($null -eq $uid) { $uid = '' }; if ($null -eq $token) { $token = '' }
        if ($uid -isnot [string] -or $token -isnot [string]) { throw 'Existing agent identity could not be verified.' }
        if ($uid -eq '' -and $token -eq '') { return @{ agent_uid = ''; auth_token = '' } }
        if ($uid -notmatch '^[0-9a-fA-F-]{36}$' -or $token -cnotmatch '^[a-f0-9]{64}$') {
            throw 'Existing agent identity could not be verified.'
        }
        return @{ agent_uid = $uid; auth_token = $token }
    }
    if ($found) { throw 'Existing agent identity could not be verified.' }
    return @{ agent_uid = ''; auth_token = '' }
}

function Invoke-MpEnrollmentCheck {
    param([string]$PortalBaseUrl, [string]$Ticket, [hashtable]$Identity,
        [ValidateSet('preflight','verify')][string]$Phase, [string]$Proof = '')
    $ProgressPreference = 'SilentlyContinue'
    $body = @{ phase = $Phase; agent_uid = $Identity.agent_uid; auth_token = $Identity.auth_token; proof = $Proof } | ConvertTo-Json -Compress
    try {
        $response = Invoke-RestMethod -Method Post -Uri ($PortalBaseUrl.TrimEnd('/') + '/installer_enrollment.php') `
            -Headers (Get-MpAuthHeaders $Ticket) -ContentType 'application/json' -Body $body `
            -MaximumRedirection 0 -TimeoutSec 10 -ErrorAction Stop
    } catch {
        $Script:LAST_HTTP_STATUS = 0
        try { $Script:LAST_HTTP_STATUS = [int]$_.Exception.Response.StatusCode } catch { }
        throw 'Customer enrollment verification was refused or unavailable.'
    } finally { $body = $null }
    if ($null -eq $response -or $response.PSObject.Properties.Name -notcontains 'ok' -or
        $response.ok -isnot [bool] -or -not $response.ok -or
        $response.PSObject.Properties.Name -notcontains 'contract' -or
        $response.contract -cne 'customer-installer-ownership-v1' -or
        $response.PSObject.Properties.Name -notcontains 'state') { throw 'Invalid enrollment verification response.' }
    if ($Phase -eq 'preflight') {
        if (@($response.PSObject.Properties).Count -ne 4 -or @('fresh','existing') -cnotcontains $response.state -or
            $response.PSObject.Properties.Name -notcontains 'proof' -or $response.proof -isnot [string] -or
            $response.proof -cnotmatch '^[A-Za-z0-9_-]{1,1024}\.[a-f0-9]{64}$') { throw 'Invalid enrollment verification response.' }
    } elseif (@($response.PSObject.Properties).Count -ne 3 -or
        @('pending','connected_new','connected_existing') -cnotcontains $response.state) { throw 'Invalid enrollment verification response.' }
    return $response
}

function Wait-MpCustomerEnrollment {
    param([string]$PortalBaseUrl, [string]$Ticket, [string]$Proof)
    $timer = [Diagnostics.Stopwatch]::StartNew()
    do {
        $identity = Get-MpCustomerLocalIdentity
        $response = Invoke-MpEnrollmentCheck -PortalBaseUrl $PortalBaseUrl -Ticket $Ticket -Identity $identity -Phase verify -Proof $Proof
        if ($response.state -ne 'pending') { return [string]$response.state }
        if ($timer.Elapsed.TotalSeconds -ge 117) { break }
        Start-Sleep -Seconds 3
    } while ($timer.Elapsed.TotalSeconds -lt 120)
    return 'pending'
}

# --- Verification seams (mocked by Pester) ----------------------------------------------------------
function Get-MpFileSha256 {
    param([Parameter(Mandatory)][string]$Path)
    return (Get-FileHash -Path $Path -Algorithm SHA256).Hash.ToLowerInvariant()
}

function Get-MpFileLength {
    param([Parameter(Mandatory)][string]$Path)
    return [int64](Get-Item -LiteralPath $Path).Length
}

function Get-MpAuthenticode {
    param([Parameter(Mandatory)][string]$Path)
    return Get-AuthenticodeSignature -LiteralPath $Path
}

# --- Protected repair-source cache -----------------------------------------------------------------
function Get-MpInstallerCacheRoot {
    $programData = [Environment]::GetFolderPath([Environment+SpecialFolder]::CommonApplicationData)
    if ([string]::IsNullOrWhiteSpace($programData)) { throw 'ProgramData could not be resolved.' }
    return Join-Path (Join-Path $programData $Script:CACHE_VENDOR) $Script:CACHE_NAME
}

function Get-MpInstallerCachePaths {
    $programDataValue = [Environment]::GetFolderPath([Environment+SpecialFolder]::CommonApplicationData)
    if ([string]::IsNullOrWhiteSpace($programDataValue)) { throw 'ProgramData could not be resolved.' }

    $programData = [IO.Path]::GetFullPath($programDataValue).TrimEnd('\')
    $vendor = [IO.Path]::GetFullPath((Join-Path $programData $Script:CACHE_VENDOR)).TrimEnd('\')
    $cache = [IO.Path]::GetFullPath((Join-Path $vendor $Script:CACHE_NAME)).TrimEnd('\')
    $reportedCache = [IO.Path]::GetFullPath((Get-MpInstallerCacheRoot)).TrimEnd('\')
    if ($vendor -eq $programData -or $cache -eq $programData -or
        -not [string]::Equals($cache, $reportedCache, [StringComparison]::OrdinalIgnoreCase)) {
        throw 'Installer cache path failed its scope check.'
    }

    return [pscustomobject]@{
        ProgramData = $programData
        Vendor = $vendor
        Cache = $cache
    }
}

function Assert-MpRegularPath {
    param(
        [Parameter(Mandatory)][string]$Path,
        [Parameter(Mandatory)][ValidateSet('Directory', 'File')][string]$ExpectedType,
        [switch]$AllowMissing
    )

    if (-not (Test-Path -LiteralPath $Path)) {
        if ($AllowMissing) { return }
        throw ('Protected installer path is missing: ' + $Path)
    }

    $item = Get-Item -LiteralPath $Path -Force -ErrorAction Stop
    if (($item.Attributes -band [IO.FileAttributes]::ReparsePoint) -ne 0) {
        throw ('Protected installer path is a reparse point; refusing it: ' + $Path)
    }
    if ($ExpectedType -eq 'Directory' -and -not $item.PSIsContainer) {
        throw ('Protected installer directory is not a directory: ' + $Path)
    }
    if ($ExpectedType -eq 'File' -and $item.PSIsContainer) {
        throw ('Protected installer file is not a regular file: ' + $Path)
    }
}

function Get-MpInstallerOwnerSid {
    param([Parameter(Mandatory)][string]$Path)

    $acl = Get-Acl -LiteralPath $Path -ErrorAction Stop
    return $acl.GetOwner([System.Security.Principal.SecurityIdentifier]).Value
}

function Assert-MpTrustedInstallerOwner {
    param([Parameter(Mandatory)][string]$Path)

    $ownerSid = Get-MpInstallerOwnerSid -Path $Path
    if (@($Script:SYSTEM_SID, $Script:ADMINISTRATORS_SID) -notcontains $ownerSid) {
        throw ('Protected installer ancestor is not owned by SYSTEM or Builtin Administrators: ' + $Path)
    }
}

function Get-MpTakeoverRightsMask {
    [int64]$rights =
        [int64][System.Security.AccessControl.FileSystemRights]::DeleteSubdirectoriesAndFiles -bor
        [int64][System.Security.AccessControl.FileSystemRights]::Delete -bor
        [int64][System.Security.AccessControl.FileSystemRights]::ChangePermissions -bor
        [int64][System.Security.AccessControl.FileSystemRights]::TakeOwnership -bor
        [int64]0x10000000 # GENERIC_ALL
    return $rights
}

function Get-MpMutationRightsMask {
    # WriteData/CreateFiles and AppendData/CreateDirectories are enum aliases. Include every write
    # metadata right plus raw GENERIC_WRITE; takeover and FullControl are covered by the base mask.
    [int64]$rights = (Get-MpTakeoverRightsMask) -bor
        [int64][System.Security.AccessControl.FileSystemRights]::WriteData -bor
        [int64][System.Security.AccessControl.FileSystemRights]::AppendData -bor
        [int64][System.Security.AccessControl.FileSystemRights]::WriteExtendedAttributes -bor
        [int64][System.Security.AccessControl.FileSystemRights]::WriteAttributes -bor
        [int64]0x40000000 # GENERIC_WRITE
    return $rights
}

function Assert-MpNoUnsafeUntrustedDirectoryAce {
    param(
        [Parameter(Mandatory)][string]$Path,
        [Parameter(Mandatory)][System.Security.AccessControl.InheritanceFlags]$RelevantChildInheritance,
        [Parameter(Mandatory)][int64]$DangerousRights,
        [Parameter(Mandatory)][string]$Description
    )

    $acl = Get-Acl -LiteralPath $Path -ErrorAction Stop
    $rules = @($acl.GetAccessRules($true, $true,
        [System.Security.Principal.SecurityIdentifier]))
    foreach ($rule in $rules) {
        if ($rule.AccessControlType -ne [System.Security.AccessControl.AccessControlType]::Allow) { continue }

        $identitySid = $rule.IdentityReference.Value
        if (@($Script:SYSTEM_SID, $Script:ADMINISTRATORS_SID, $Script:CREATOR_OWNER_SID) -contains $identitySid) {
            # CREATOR OWNER is not a fixed untrusted principal. Windows substitutes the child's
            # owner when this standard inherit-only ACE propagates. Exact vendor/cache ownership is
            # checked independently before an existing directory is trusted or rewritten.
            continue
        }

        $inheritOnly = (($rule.PropagationFlags -band
            [System.Security.AccessControl.PropagationFlags]::InheritOnly) -ne 0)
        $appliesToPath = -not $inheritOnly
        $propagatesToRelevantChild = (([int]$rule.InheritanceFlags -band
            [int]$RelevantChildInheritance) -ne 0)
        if (-not $appliesToPath -and -not $propagatesToRelevantChild) { continue }

        if (([int64]$rule.FileSystemRights -band $DangerousRights) -ne 0) {
            throw ($Description + ' grants unsafe mutation/takeover rights to an untrusted principal: ' + $Path)
        }
    }
}

function Assert-MpSafeProgramDataParentAcl {
    param([Parameter(Mandatory)][string]$Path)

    # ProgramData legitimately grants Users read and child-creation rights. Those remain allowed.
    # A ContainerInherit ACE can affect the direct 8WestIT directory even when it is InheritOnly on
    # ProgramData, so dangerous fixed-principal rights must be rejected in either case.
    Assert-MpNoUnsafeUntrustedDirectoryAce -Path $Path `
        -RelevantChildInheritance ([System.Security.AccessControl.InheritanceFlags]::ContainerInherit) `
        -DangerousRights (Get-MpTakeoverRightsMask) `
        -Description 'ProgramData'
}

function Assert-MpSafeExistingVendorAcl {
    param([Parameter(Mandatory)][string]$Path)

    # The legacy vendor directory contains live Agent state/logs and may legitimately retain ordinary
    # Users create/write grants. Refuse takeover rights before Set-Acl, but do not reject benign writes.
    $childInheritance = [System.Security.AccessControl.InheritanceFlags]::ContainerInherit -bor
        [System.Security.AccessControl.InheritanceFlags]::ObjectInherit
    Assert-MpNoUnsafeUntrustedDirectoryAce -Path $Path `
        -RelevantChildInheritance $childInheritance -DangerousRights (Get-MpTakeoverRightsMask) `
        -Description 'Legacy vendor directory'
}

function Assert-MpSafeExistingInstallerCacheAcl {
    param([Parameter(Mandatory)][string]$Path)

    # Never adopt a repair-source cache that granted an untrusted principal any mutation right.
    # Revoking a DACL cannot revoke a handle opened earlier, so both applicable and child-propagating
    # grants must be rejected before this process calls Set-Acl.
    $childInheritance = [System.Security.AccessControl.InheritanceFlags]::ContainerInherit -bor
        [System.Security.AccessControl.InheritanceFlags]::ObjectInherit
    Assert-MpNoUnsafeUntrustedDirectoryAce -Path $Path `
        -RelevantChildInheritance $childInheritance -DangerousRights (Get-MpMutationRightsMask) `
        -Description 'Installer cache directory'
}

function Assert-MpProtectedAcl {
    param(
        [Parameter(Mandatory)][string]$Path,
        [Parameter(Mandatory)][ValidateSet('Directory', 'File')][string]$ExpectedType
    )

    # Set-Acl returning successfully is not proof that the intended descriptor reached disk.
    # Read it back and require exactly two explicit allow rules: SYSTEM + Builtin Administrators.
    $acl = Get-Acl -LiteralPath $Path -ErrorAction Stop
    if (-not $acl.AreAccessRulesProtected) {
        throw ('Protected installer ACL still inherits access rules: ' + $Path)
    }

    $adminsSid = $Script:ADMINISTRATORS_SID
    $systemSid = $Script:SYSTEM_SID
    $ownerSid = $acl.GetOwner([System.Security.Principal.SecurityIdentifier]).Value
    if ($ownerSid -ne $adminsSid) {
        throw ('Protected installer ACL has an unexpected owner: ' + $Path)
    }

    $rules = @($acl.GetAccessRules($true, $false,
        [System.Security.Principal.SecurityIdentifier]))
    if ($rules.Count -ne 2) {
        throw ('Protected installer ACL does not contain exactly two explicit rules: ' + $Path)
    }

    $expectedInheritance = if ($ExpectedType -eq 'Directory') {
        [System.Security.AccessControl.InheritanceFlags]::ContainerInherit -bor
        [System.Security.AccessControl.InheritanceFlags]::ObjectInherit
    } else {
        [System.Security.AccessControl.InheritanceFlags]::None
    }
    foreach ($sid in @($systemSid, $adminsSid)) {
        $matching = @($rules | Where-Object {
            $_.IdentityReference.Value -eq $sid
        })
        if ($matching.Count -ne 1) {
            throw ('Protected installer ACL is missing an exact required identity: ' + $Path)
        }
        $rule = $matching[0]
        if ($rule.IsInherited -or
            $rule.AccessControlType -ne [System.Security.AccessControl.AccessControlType]::Allow -or
            $rule.FileSystemRights -ne [System.Security.AccessControl.FileSystemRights]::FullControl -or
            $rule.InheritanceFlags -ne $expectedInheritance -or
            $rule.PropagationFlags -ne [System.Security.AccessControl.PropagationFlags]::None) {
            throw ('Protected installer ACL contains an unexpected access rule: ' + $Path)
        }
    }
}

function New-MpInstallerDirectorySecurity {
    # SID-based rules avoid localized account-name failures. This descriptor is used both when a
    # directory is created and when a previously trusted legacy directory is tightened.
    $admins = New-Object System.Security.Principal.SecurityIdentifier($Script:ADMINISTRATORS_SID)
    $system = New-Object System.Security.Principal.SecurityIdentifier($Script:SYSTEM_SID)
    $inherit = [System.Security.AccessControl.InheritanceFlags]'ContainerInherit, ObjectInherit'
    $propagate = [System.Security.AccessControl.PropagationFlags]::None
    $allow = [System.Security.AccessControl.AccessControlType]::Allow
    $rights = [System.Security.AccessControl.FileSystemRights]::FullControl
    $acl = New-Object System.Security.AccessControl.DirectorySecurity
    $acl.SetAccessRuleProtection($true, $false)
    $acl.SetOwner($admins)
    $acl.AddAccessRule((New-Object System.Security.AccessControl.FileSystemAccessRule($system, $rights, $inherit, $propagate, $allow)))
    $acl.AddAccessRule((New-Object System.Security.AccessControl.FileSystemAccessRule($admins, $rights, $inherit, $propagate, $allow)))
    return $acl
}

function Set-MpInstallerCacheAcl {
    param([Parameter(Mandatory)][string]$Path)

    # Fail closed. The retained MSI is a privileged repair source and must not be replaceable by
    # ordinary users.
    Assert-MpRegularPath -Path $Path -ExpectedType Directory
    $acl = New-MpInstallerDirectorySecurity
    Set-Acl -LiteralPath $Path -AclObject $acl -ErrorAction Stop
    Assert-MpRegularPath -Path $Path -ExpectedType Directory
    Assert-MpProtectedAcl -Path $Path -ExpectedType Directory
}

function New-MpProtectedInstallerDirectory {
    param([Parameter(Mandatory)][string]$Path)

    # Directory.CreateDirectory(path, DirectorySecurity) supplies the protected descriptor to the
    # create operation itself on Windows PowerShell 5.1. There is no user-writable create-then-fix
    # interval. A pre-existing path, including one planted in a race, is never adopted here.
    if (Test-Path -LiteralPath $Path) {
        throw ('Protected installer directory appeared before atomic creation: ' + $Path)
    }
    $acl = New-MpInstallerDirectorySecurity
    try {
        $null = [IO.Directory]::CreateDirectory($Path, $acl)
    } catch {
        throw ('Protected installer directory could not be created atomically: ' + $Path)
    }
    Assert-MpRegularPath -Path $Path -ExpectedType Directory
    Assert-MpProtectedAcl -Path $Path -ExpectedType Directory
}

function Get-MpDirectoryChildren {
    param([Parameter(Mandatory)][string]$Path)
    return @(Get-ChildItem -LiteralPath $Path -Force -ErrorAction Stop)
}

function Remove-MpExactEmptyDirectory {
    param([Parameter(Mandatory)][string]$Path)

    # Never recurse. Directory.Delete(path, false) fails if a child appears after the force-inclusive
    # proof, which closes the check/delete race without risking any state or log file.
    Assert-MpRegularPath -Path $Path -ExpectedType Directory
    if (@(Get-MpDirectoryChildren -Path $Path).Count -ne 0) {
        throw ('Fresh-bootstrap residue is no longer empty; refusing to remove it: ' + $Path)
    }
    try {
        [IO.Directory]::Delete($Path, $false)
    } catch {
        throw ('Fresh-bootstrap residue could not be removed safely: ' + $Path)
    }
    if (Test-Path -LiteralPath $Path) {
        throw ('Fresh-bootstrap residue still exists after the bounded removal: ' + $Path)
    }
}

function Test-MpAgentServiceExists {
    # Service Control Manager registrations are backed by this exact machine registry key. A failed
    # read is terminating, so inability to prove absence refuses recovery rather than looking absent.
    return Test-Path -LiteralPath `
        'Registry::HKEY_LOCAL_MACHINE\SYSTEM\CurrentControlSet\Services\EightWestAgent' `
        -ErrorAction Stop
}

function Get-MpRelatedAgentProductCodes {
    param([Parameter(Mandatory)][string]$UpgradeCode)

    # Query only the committed Milepost UpgradeCode through the read-only Windows Installer API.
    # Enumerating every OEM/application uninstall key made fresh-bootstrap recovery depend on every
    # unrelated registry ACL on the laptop. Win32_Product remains deliberately avoided because it can
    # trigger MSI consistency checks and repairs.
    $installer = $null
    try {
        $installer = New-Object -ComObject WindowsInstaller.Installer -ErrorAction Stop
        return @($installer.RelatedProducts($UpgradeCode))
    }
    finally {
        if ($null -ne $installer) {
            $null = [Runtime.InteropServices.Marshal]::FinalReleaseComObject($installer)
        }
    }
}

function Test-MpAgentProductRegistered {
    return @(Get-MpRelatedAgentProductCodes -UpgradeCode $Script:AGENT_UPGRADE_CODE).Count -gt 0
}

function Test-MpAgentRegistryStateExists {
    foreach ($path in @(
        'Registry::HKEY_LOCAL_MACHINE\SOFTWARE\8WestIT\Agent',
        'Registry::HKEY_LOCAL_MACHINE\SOFTWARE\WOW6432Node\8WestIT\Agent'
    )) {
        if (Test-Path -LiteralPath $path -ErrorAction Stop) { return $true }
    }
    return $false
}

function Test-MpAgentInstallDirectoryExists {
    foreach ($root in @(
        [Environment]::GetFolderPath([Environment+SpecialFolder]::ProgramFiles),
        [Environment]::GetFolderPath([Environment+SpecialFolder]::ProgramFilesX86)
    ) | Where-Object { -not [string]::IsNullOrWhiteSpace($_) } | Select-Object -Unique) {
        if (Test-Path -LiteralPath (Join-Path $root '8 West IT\Agent') -ErrorAction Stop) { return $true }
    }
    return $false
}

function Assert-MpNoExistingAgentEvidenceForResidueRecovery {
    if (Test-MpAgentServiceExists) {
        throw 'EightWestAgent service exists; refusing fresh-bootstrap residue recovery.'
    }
    if (Test-MpAgentProductRegistered) {
        throw 'Milepost Agent product registration exists; refusing fresh-bootstrap residue recovery.'
    }
    if (Test-MpAgentRegistryStateExists) {
        throw 'Milepost Agent registry state exists; refusing fresh-bootstrap residue recovery.'
    }
    if (Test-MpAgentInstallDirectoryExists) {
        throw 'Milepost Agent installation files exist; refusing fresh-bootstrap residue recovery.'
    }
}

function Repair-MpPoisonedFreshBootstrapResidue {
    param([Parameter(Mandatory)]$Paths)

    $Script:LAST_CACHE_PREP_STAGE = 'residue_inspection'
    if (-not (Test-Path -LiteralPath $Paths.Vendor)) { return $false }
    Assert-MpRegularPath -Path $Paths.Vendor -ExpectedType Directory

    $vendorOwnerSid = Get-MpInstallerOwnerSid -Path $Paths.Vendor
    $vendorTrusted = @($Script:SYSTEM_SID, $Script:ADMINISTRATORS_SID) -contains $vendorOwnerSid
    $vendorChildren = @(Get-MpDirectoryChildren -Path $Paths.Vendor)

    if ($vendorChildren.Count -eq 0) {
        # A canonical protected directory is already safe and does not need recovery. Any other exact
        # empty shape can be removed non-recursively and atomically recreated, including a trusted-owner
        # directory whose incomplete prior run left a noncanonical DACL.
        if ($vendorTrusted) {
            try {
                Assert-MpProtectedAcl -Path $Paths.Vendor -ExpectedType Directory
                return $false
            } catch { }
        }
        $Script:LAST_CACHE_PREP_STAGE = 'residue_evidence'
        try {
            Assert-MpNoExistingAgentEvidenceForResidueRecovery
        } catch {
            # Existing installations may legitimately retain a trusted, noncanonical legacy vendor
            # directory. Preserve it and let the normal owner/DACL adoption gates decide whether it is
            # safe to tighten. An untrusted owner is never adopted.
            if ($vendorTrusted) { return $false }
            throw
        }
        $Script:LAST_CACHE_PREP_STAGE = 'residue_removal'
        Remove-MpExactEmptyDirectory -Path $Paths.Vendor
        return $true
    }

    # The only non-empty vendor shape eligible for recovery is one exact, empty InstallerCache
    # directory left by the same interrupted fresh bootstrap. Agent, state, log, update, or any other
    # child makes this a hard refusal.
    if ($vendorChildren.Count -ne 1 -or
        -not [string]::Equals([string]$vendorChildren[0].Name, $Script:CACHE_NAME,
            [StringComparison]::OrdinalIgnoreCase)) {
        if (-not $vendorTrusted) {
            throw 'Untrusted Milepost data directory is not exact empty fresh-bootstrap residue; existing data was left untouched.'
        }
        return $false
    }

    Assert-MpRegularPath -Path $Paths.Cache -ExpectedType Directory
    $cacheChildren = @(Get-MpDirectoryChildren -Path $Paths.Cache)
    if ($cacheChildren.Count -ne 0) {
        if (-not $vendorTrusted) {
            throw 'Untrusted installer cache is not empty fresh-bootstrap residue; existing data was left untouched.'
        }
        return $false
    }

    $cacheOwnerSid = Get-MpInstallerOwnerSid -Path $Paths.Cache
    $cacheTrusted = @($Script:SYSTEM_SID, $Script:ADMINISTRATORS_SID) -contains $cacheOwnerSid
    if ($vendorTrusted -and $cacheTrusted) {
        try {
            Assert-MpProtectedAcl -Path $Paths.Vendor -ExpectedType Directory
            Assert-MpProtectedAcl -Path $Paths.Cache -ExpectedType Directory
            return $false
        } catch { }
    }

    $Script:LAST_CACHE_PREP_STAGE = 'residue_evidence'
    try {
        Assert-MpNoExistingAgentEvidenceForResidueRecovery
    } catch {
        if ($vendorTrusted -and $cacheTrusted) { return $false }
        throw
    }
    $Script:LAST_CACHE_PREP_STAGE = 'residue_removal'
    Remove-MpExactEmptyDirectory -Path $Paths.Cache
    Remove-MpExactEmptyDirectory -Path $Paths.Vendor
    return $true
}

function Assert-MpInstallerCacheChain {
    param([Parameter(Mandatory)][string]$CacheRoot)

    $paths = Get-MpInstallerCachePaths
    $providedCache = [IO.Path]::GetFullPath($CacheRoot).TrimEnd('\')
    if (-not [string]::Equals($providedCache, $paths.Cache, [StringComparison]::OrdinalIgnoreCase)) {
        throw 'Installer cache root does not match the protected ProgramData cache path.'
    }

    # ProgramData itself is not modified, but it must be an ordinary, trusted system directory.
    Assert-MpRegularPath -Path $paths.ProgramData -ExpectedType Directory
    Assert-MpTrustedInstallerOwner -Path $paths.ProgramData
    Assert-MpSafeProgramDataParentAcl -Path $paths.ProgramData
    foreach ($path in @($paths.Vendor, $paths.Cache)) {
        Assert-MpRegularPath -Path $path -ExpectedType Directory
        Assert-MpProtectedAcl -Path $path -ExpectedType Directory
    }
    return $paths
}

function Set-MpInstallerFileAcl {
    param([Parameter(Mandatory)][string]$Path)

    # Give the retained source an explicit protected ACL too. This closes the case where the
    # cache directory predated this hotfix or an existing file carried non-inherited access rules.
    Assert-MpRegularPath -Path $Path -ExpectedType File
    $admins = New-Object System.Security.Principal.SecurityIdentifier($Script:ADMINISTRATORS_SID)
    $system = New-Object System.Security.Principal.SecurityIdentifier($Script:SYSTEM_SID)
    $allow = [System.Security.AccessControl.AccessControlType]::Allow
    $rights = [System.Security.AccessControl.FileSystemRights]::FullControl
    $acl = New-Object System.Security.AccessControl.FileSecurity
    $acl.SetAccessRuleProtection($true, $false)
    $acl.SetOwner($admins)
    $acl.AddAccessRule((New-Object System.Security.AccessControl.FileSystemAccessRule($system, $rights, $allow)))
    $acl.AddAccessRule((New-Object System.Security.AccessControl.FileSystemAccessRule($admins, $rights, $allow)))
    Set-Acl -LiteralPath $Path -AclObject $acl -ErrorAction Stop
    Assert-MpRegularPath -Path $Path -ExpectedType File
    Assert-MpProtectedAcl -Path $Path -ExpectedType File
}

function Initialize-MpInstallerCache {
    $Script:LAST_CACHE_PREP_STAGE = 'paths_resolution'
    $paths = Get-MpInstallerCachePaths

    # Never rewrite ProgramData itself. It must already be an ordinary directory owned by a trusted
    # Windows principal before any privileged vendor/cache creation occurs beneath it.
    $Script:LAST_CACHE_PREP_STAGE = 'programdata_path'
    Assert-MpRegularPath -Path $paths.ProgramData -ExpectedType Directory
    $Script:LAST_CACHE_PREP_STAGE = 'programdata_owner'
    Assert-MpTrustedInstallerOwner -Path $paths.ProgramData
    $Script:LAST_CACHE_PREP_STAGE = 'programdata_acl'
    Assert-MpSafeProgramDataParentAcl -Path $paths.ProgramData

    # The previous bootstrap could create the fixed vendor directory as a standard user and then
    # fail while applying its administrator-only ACL. Recover only that exact empty residue. Every
    # service, product, registry state, installed-file, log, state, or unknown-child signal refuses
    # recovery, and the bounded remover never recurses.
    $null = Repair-MpPoisonedFreshBootstrapResidue -Paths $paths

    # A pre-existing vendor directory may contain live Agent state/logs. Preserve every child, but
    # refuse to seize an attacker-owned directory. Securing this ancestor first closes the window in
    # which an ordinary user could swap InstallerCache while it is being created or protected.
    if (Test-Path -LiteralPath $paths.Vendor) {
        $Script:LAST_CACHE_PREP_STAGE = 'vendor_validation'
        Assert-MpRegularPath -Path $paths.Vendor -ExpectedType Directory
        Assert-MpTrustedInstallerOwner -Path $paths.Vendor
        Assert-MpSafeExistingVendorAcl -Path $paths.Vendor
        $Script:LAST_CACHE_PREP_STAGE = 'vendor_security'
        Set-MpInstallerCacheAcl -Path $paths.Vendor
    } else {
        $Script:LAST_CACHE_PREP_STAGE = 'vendor_creation'
        New-MpProtectedInstallerDirectory -Path $paths.Vendor
    }
    $Script:LAST_CACHE_PREP_STAGE = 'vendor_verification'
    Assert-MpRegularPath -Path $paths.ProgramData -ExpectedType Directory
    Assert-MpTrustedInstallerOwner -Path $paths.ProgramData
    Assert-MpSafeProgramDataParentAcl -Path $paths.ProgramData
    Assert-MpRegularPath -Path $paths.Vendor -ExpectedType Directory
    Assert-MpProtectedAcl -Path $paths.Vendor -ExpectedType Directory

    if (Test-Path -LiteralPath $paths.Cache) {
        $Script:LAST_CACHE_PREP_STAGE = 'cache_validation'
        Assert-MpRegularPath -Path $paths.Cache -ExpectedType Directory
        Assert-MpTrustedInstallerOwner -Path $paths.Cache
        Assert-MpSafeExistingInstallerCacheAcl -Path $paths.Cache
        $Script:LAST_CACHE_PREP_STAGE = 'cache_security'
        Set-MpInstallerCacheAcl -Path $paths.Cache
    } else {
        $Script:LAST_CACHE_PREP_STAGE = 'cache_creation'
        New-MpProtectedInstallerDirectory -Path $paths.Cache
    }
    $Script:LAST_CACHE_PREP_STAGE = 'cache_verification'
    $null = Assert-MpInstallerCacheChain -CacheRoot $paths.Cache
    return $paths.Cache
}

function Move-MpFileNoReplace {
    param(
        [Parameter(Mandatory)][string]$Source,
        [Parameter(Mandatory)][string]$Destination
    )

    # File.Move on .NET Framework fails when Destination already exists. This is the only collision
    # boundary: callers deliberately do not probe/adopt a final path before the atomic move.
    try {
        [IO.File]::Move($Source, $Destination)
    } catch {
        throw 'Installer cache promotion collided or failed; refusing to replace any existing entry.'
    }
}

function Get-MpRandomInstallerCacheSuffix {
    # A dedicated CSPRNG yields a secret-free, unpredictable 128-bit suffix. This prevents an
    # attacker with an old directory handle from preplanting the future repair-source filename.
    $bytes = New-Object byte[] 16
    $rng = [Security.Cryptography.RandomNumberGenerator]::Create()
    try {
        $rng.GetBytes($bytes)
    } finally {
        $rng.Dispose()
    }
    return -join @($bytes | ForEach-Object { $_.ToString('x2') })
}

function Publish-MpVerifiedInstaller {
    param(
        [Parameter(Mandatory)][string]$StagingPath,
        [Parameter(Mandatory)][string]$CacheRoot,
        [Parameter(Mandatory)][string]$Sha256,
        [Parameter(Mandatory)][long]$Bytes
    )
    if ($Sha256 -notmatch '^[a-f0-9]{64}$') { throw 'Verified installer hash has an invalid shape.' }
    $paths = Assert-MpInstallerCacheChain -CacheRoot $CacheRoot
    $fullStaging = [IO.Path]::GetFullPath($StagingPath)
    $cachePrefix = $paths.Cache.TrimEnd('\') + '\'
    if (-not $fullStaging.StartsWith($cachePrefix, [StringComparison]::OrdinalIgnoreCase)) {
        throw 'Verified installer staging path is outside the protected installer cache.'
    }

    # Never adopt or reuse any pre-existing final path: its current owner/DACL cannot disprove an old
    # open write handle. Protect staging inside the strictly adopted cache, choose a fresh unpredictable
    # hash-bound name, then use the atomic no-replace move. A collision is fatal and is never retried.
    Assert-MpRegularPath -Path $fullStaging -ExpectedType File
    Set-MpInstallerFileAcl -Path $fullStaging
    Assert-MpProtectedAcl -Path $fullStaging -ExpectedType File
    $suffix = Get-MpRandomInstallerCacheSuffix
    if ($suffix -cnotmatch '^[a-f0-9]{32}$') {
        throw 'Installer cache random suffix failed validation.'
    }
    $final = Join-Path $paths.Cache ('milepost-agent-' + $Sha256 + '-' + $suffix + '.msi')
    Move-MpFileNoReplace -Source $fullStaging -Destination $final
    Assert-MpRegularPath -Path $final -ExpectedType File
    Assert-MpProtectedAcl -Path $final -ExpectedType File
    if ((Get-MpFileLength -Path $final) -ne $Bytes) {
        throw 'Installer cache promotion verification failed.'
    }
    $null = Assert-MpInstallerCacheChain -CacheRoot $paths.Cache
    return $final
}

function Assert-MpCachedInstallerReady {
    param(
        [Parameter(Mandatory)][string]$MsiPath,
        [Parameter(Mandatory)][string]$CacheRoot,
        [Parameter(Mandatory)][string]$Sha256,
        [Parameter(Mandatory)][long]$Bytes,
        [Parameter(Mandatory)]$Authenticode
    )

    if ($Sha256 -notmatch '^[a-f0-9]{64}$') { throw 'Cached installer hash has an invalid shape.' }
    $paths = Assert-MpInstallerCacheChain -CacheRoot $CacheRoot
    $providedMsi = [IO.Path]::GetFullPath($MsiPath)
    $providedParent = [IO.Path]::GetDirectoryName($providedMsi).TrimEnd('\')
    $providedName = [IO.Path]::GetFileName($providedMsi)
    $expectedNamePattern = '^milepost-agent-' + [regex]::Escape($Sha256) + '-[a-f0-9]{32}\.msi$'
    if (-not [string]::Equals($providedParent, $paths.Cache, [StringComparison]::OrdinalIgnoreCase) -or
        $providedName -cnotmatch $expectedNamePattern) {
        throw 'Cached installer path is not an exact promoted direct child of the protected cache.'
    }

    Assert-MpRegularPath -Path $providedMsi -ExpectedType File
    Assert-MpProtectedAcl -Path $providedMsi -ExpectedType File
    if ((Get-MpFileLength -Path $providedMsi) -ne $Bytes -or
        (Get-MpFileSha256 -Path $providedMsi) -ne $Sha256) {
        throw 'Cached installer changed after verification; refusing to execute it.'
    }
    if ($Authenticode.required) {
        $signature = Get-MpAuthenticode -Path $providedMsi
        if (-not (Test-MpSignaturePolicy -Signature $signature -Authenticode $Authenticode)) {
            throw 'Cached installer failed the required Authenticode revalidation.'
        }
    }

    # Re-read the protected ancestors after the file checks. Once this succeeds, only SYSTEM or an
    # administrator can replace any path component in the short interval before Start-Process.
    $null = Assert-MpInstallerCacheChain -CacheRoot $CacheRoot
}

# --- Read-only security-product preflight -----------------------------------------------------------
function Get-MpSecurityProductNames {
    $names = @()
    try {
        $names += @(Get-CimInstance -Namespace 'root/SecurityCenter2' -ClassName AntiVirusProduct `
            -ErrorAction Stop | ForEach-Object { [string]$_.displayName })
    } catch { }
    try {
        $names += @(Get-CimInstance -ClassName Win32_Service -ErrorAction Stop | Where-Object {
            ([string]$_.Name -match '(?i)avast|cloudcare') -or ([string]$_.DisplayName -match '(?i)avast|cloudcare')
        } | ForEach-Object { [string]$_.DisplayName })
    } catch { }
    return @($names | Where-Object { -not [string]::IsNullOrWhiteSpace($_) } | Sort-Object -Unique)
}

function Test-MpAvastPresent {
    param([string[]]$Names)
    return [bool](@($Names | Where-Object { $_ -match '(?i)avast|cloudcare' }).Count -gt 0)
}

# --- Install + cleanup seams (mocked by Pester) -----------------------------------------------------
function Invoke-MpNativeInstaller {
    param(
        [Parameter(Mandatory)][string]$MsiPath,
        [Parameter(Mandatory)][string]$PropertyValues
    )

    # MsiInstallProduct receives the enrollment property through an in-memory API argument. It never
    # appears in an elevated msiexec.exe command line. INSTALLUILEVEL_NONE is the API equivalent of
    # a quiet install; REBOOT=ReallySuppress is supplied by the caller. No MSI log is enabled here.
    if (-not ('Milepost.NativeMsi' -as [type])) {
        $null = Add-Type -TypeDefinition @'
using System;
using System.Runtime.InteropServices;
namespace Milepost {
    public static class NativeMsi {
        [DllImport("msi.dll", CharSet = CharSet.Unicode)]
        public static extern uint MsiInstallProduct(string packagePath, string commandLine);

        [DllImport("msi.dll")]
        public static extern int MsiSetInternalUI(int level, IntPtr windowHandle);
    }
}
'@ -ErrorAction Stop
    }
    $null = [Milepost.NativeMsi]::MsiSetInternalUI(2, [IntPtr]::Zero)
    return [int][Milepost.NativeMsi]::MsiInstallProduct($MsiPath, $PropertyValues)
}

function Invoke-MpInstaller {
    param(
        [Parameter(Mandatory)][string]$MsiPath,
        [Parameter(Mandatory)][string]$EnrollKey,
        [Parameter(Mandatory)][string]$PortalUrl
    )
    if ($EnrollKey -notmatch '^[a-f0-9]{64}$') { throw 'Enrollment property has an invalid shape.' }
    $null = Assert-MpHttpsUrl $PortalUrl
    $properties = 'ENROLLKEY=' + $EnrollKey + ' PORTAL=' + $PortalUrl + ' REBOOT=ReallySuppress MSIFASTINSTALL=7'
    return Invoke-MpNativeInstaller -MsiPath $MsiPath -PropertyValues $properties
}

function Set-MpTextFile {
    param(
        [Parameter(Mandatory)][string]$Path,
        [Parameter(Mandatory)][AllowEmptyString()][string]$Text
    )
    [IO.File]::WriteAllText($Path, $Text, [Text.Encoding]::ASCII)
}

function Add-MpTextFile {
    param([Parameter(Mandatory)][string]$Path, [Parameter(Mandatory)][string]$Text)
    [IO.File]::AppendAllText($Path, $Text, [Text.Encoding]::ASCII)
}

function Initialize-MpInstallerResultLog {
    param([Parameter(Mandatory)][string]$CacheRoot)

    $Script:LAST_CACHE_PREP_STAGE = 'result_log_validation'
    $paths = Assert-MpInstallerCacheChain -CacheRoot $CacheRoot
    $resultPath = Join-Path $paths.Cache $Script:RESULT_LOG_NAME
    if (Test-Path -LiteralPath $resultPath) {
        Assert-MpRegularPath -Path $resultPath -ExpectedType File
        Assert-MpProtectedAcl -Path $resultPath -ExpectedType File
    } else {
        $Script:LAST_CACHE_PREP_STAGE = 'result_log_create'
        Set-MpTextFile -Path $resultPath -Text ''
        Assert-MpRegularPath -Path $resultPath -ExpectedType File
        $Script:LAST_CACHE_PREP_STAGE = 'result_log_security'
        Set-MpInstallerFileAcl -Path $resultPath
    }
    # Truncate only the exact protected result file. It never receives exception text, request data,
    # a ticket, an Authorization header, a manifest body, an enrollment key, or an MSI property list.
    $Script:LAST_CACHE_PREP_STAGE = 'result_log_verification'
    Set-MpTextFile -Path $resultPath -Text ''
    Assert-MpRegularPath -Path $resultPath -ExpectedType File
    Assert-MpProtectedAcl -Path $resultPath -ExpectedType File
    return $resultPath
}

function Write-MpInstallerResult {
    param(
        [Parameter(Mandatory)][string]$Path,
        [Parameter(Mandatory)][ValidateSet(
            'protected_cache', 'security_preflight', 'manifest_request', 'manifest_validation',
            'artifact_download', 'artifact_verification', 'cache_promotion', 'installer_launch',
            'artifact_size', 'artifact_hash', 'artifact_signature', 'artifact_publisher', 'artifact_signer_pin',
            'customer_scope', 'enrollment_verification', 'complete')][string]$Stage,
        [Parameter(Mandatory)][ValidateSet('started', 'completed', 'failed', 'restart_required', 'pending')][string]$Status,
        [Parameter(Mandatory)][int]$ExitCode
    )
    Assert-MpRegularPath -Path $Path -ExpectedType File
    Assert-MpProtectedAcl -Path $Path -ExpectedType File
    $line = [DateTime]::UtcNow.ToString('o') + ' stage=' + $Stage + ' status=' + $Status +
        ' exit_code=' + $ExitCode + [Environment]::NewLine
    Add-MpTextFile -Path $Path -Text $line
}

function Remove-MpPath {
    param([Parameter(Mandatory)][string]$Path)
    Remove-Item -LiteralPath $Path -Recurse -Force -ErrorAction SilentlyContinue
}

# --- Manifest validation (pure) ---------------------------------------------------------------------
function Test-MpManifest {
    param([Parameter(Mandatory)]$Manifest, [Parameter(Mandatory)][string]$PortalBaseUrl)
    # Returns $true only when every field is well-formed AND the manifest URLs are bound to the ORIGINAL
    # trusted portal base supplied by the generated CMD - portal_url must equal that base and artifact_url
    # must equal exactly <base>/installer_artifact.php. Strict JSON types. Prints no field.
    foreach ($f in @('enrollment_key', 'artifact_url', 'sha256', 'bytes', 'variant', 'portal_url', 'authenticode')) {
        if (-not ($Manifest.PSObject.Properties.Name -contains $f)) { return $false }
    }
    if ([string]$Manifest.enrollment_key -notmatch '^[a-f0-9]{64}$') { return $false }
    if ([string]$Manifest.sha256 -notmatch '^[a-f0-9]{64}$') { return $false }
    if (-not ($Manifest.bytes -is [int] -or $Manifest.bytes -is [long])) { return $false }  # strict integer type
    if ([int64]$Manifest.bytes -le 0) { return $false }
    if (@('lite', 'full') -notcontains [string]$Manifest.variant) { return $false }
    if ($Manifest.PSObject.Properties.Name -contains 'customer_enrollment_verification') {
        if ($Manifest.customer_enrollment_verification -isnot [bool] -or -not $Manifest.customer_enrollment_verification) { return $false }
    }

    # Trust anchor: the base the CMD supplied. The manifest cannot redirect us to another origin/path.
    $trustedBase = ([string]$PortalBaseUrl).TrimEnd('/')
    $baseUri = $null
    try { $baseUri = Assert-MpHttpsUrl $trustedBase } catch { return $false }
    $expectedArtifactUrl = $trustedBase + '/installer_artifact.php'
    $modular = $false
    if ($Manifest.PSObject.Properties.Name -contains 'package') {
        if (-not (Test-MpPackageManifest -Manifest $Manifest -PortalBaseUrl $trustedBase)) { return $false }
        $modular = $Manifest.package.layout -ceq 'modular'
        if ($modular) { $expectedArtifactUrl = Get-MpPackageUrl -Base $trustedBase -Package $Manifest.package -Module core }
    }
    if (([string]$Manifest.portal_url) -ne $trustedBase) { return $false }
    if (([string]$Manifest.artifact_url) -ne $expectedArtifactUrl) { return $false }
    # Only the exact validated catalog/module query is allowed; no userinfo/fragment or other origin.
    $au = $null
    try { $au = Assert-MpHttpsUrl ([string]$Manifest.artifact_url) } catch { return $false }
    if (($au.UserInfo) -ne '') { return $false }
    if (-not $modular -and ($au.Query) -ne '') { return $false }
    if (($au.Fragment) -ne '') { return $false }
    if (($au.Host) -ne ($baseUri.Host)) { return $false }
    if (($au.Port) -ne ($baseUri.Port)) { return $false }

    # Strict JSON types for the Authenticode policy (do NOT accept a "false" string as truthy).
    $ac = $Manifest.authenticode
    foreach ($f in @('required', 'expected_publisher', 'allowed_thumbprints')) {
        if (-not ($ac.PSObject.Properties.Name -contains $f)) { return $false }
    }
    if ($ac.required -isnot [bool]) { return $false }
    if ($ac.expected_publisher -isnot [string]) { return $false }
    if ($ac.allowed_thumbprints -is [string]) { return $false }  # must be a JSON array, not a string
    if ($ac.required) {
        # Required policy must be COMPLETE: non-blank publisher + at least one valid 40-hex thumbprint.
        if ([string]::IsNullOrWhiteSpace([string]$ac.expected_publisher)) { return $false }
        $valid = @($ac.allowed_thumbprints | Where-Object { (ConvertTo-MpThumb ([string]$_)) -match '^[0-9A-F]{40}$' })
        if ($valid.Count -lt 1) { return $false }
    }
    return $true
}

function Get-MpPackageUrl {
    param([string]$Base, $Package, [string]$Module)
    return $Base.TrimEnd('/') + '/installer_artifact.php?catalog=' + $Package.catalog_sha256 +
        '&layout=' + $Package.layout + '&variant=' + $Package.variant + '&module=' + $Module
}

function Test-MpPackageManifest {
    param($Manifest, [string]$PortalBaseUrl)
    try {
        $p = $Manifest.package
        if ($p.schema -cne 'milepost.windows-packages.v1' -or @('modular','embedded') -cnotcontains $p.layout -or
            $p.variant -cne $Manifest.variant -or $p.catalog_sha256 -cnotmatch '^[a-f0-9]{64}$' -or
            $p.source_commit -cnotmatch '^[a-f0-9]{40}$' -or $p.bytes -ne $Manifest.bytes -or
            $Manifest.authenticode.required -isnot [bool] -or -not $Manifest.authenticode.required) { return $false }
        foreach ($name in @('agent','companion','executor')) {
            if ($p.versions.$name -isnot [string] -or $p.versions.$name -cnotmatch '^\d+\.\d+\.\d+$') { return $false }
        }
        if ($p.versions.msi -cne ($p.versions.agent + '.0') -or [version]$p.versions.agent -lt [version]'1.26.19') { return $false }
        if (($p.features.included -join ',') -cne 'agent,westy,execution') { return $false }
        foreach ($name in @('agent_exe_sha256','companion_exe_sha256','executor_sha256','source_inventory_sha256')) {
            if ($p.features.$name -isnot [string] -or $p.features.$name -cnotmatch '^[a-f0-9]{64}$') { return $false }
        }
        $names = @()
        if ($p.layout -ceq 'modular') {
            if ($Manifest.bytes -ge 25000000) { return $false }
            $names = @('execution'); if ($p.variant -ceq 'full') { $names += 'remote' }
        }
        if ($p.payloads -isnot [array] -or $p.payloads.Count -ne $names.Count) { return $false }
        for ($i=0; $i -lt $names.Count; $i++) {
            $a = $p.payloads[$i]; $name = $names[$i]
            if ($a.module -cne $name -or $a.filename -cne ('milepost-' + $name + '.cab') -or
                ($a.bytes -isnot [int] -and $a.bytes -isnot [long]) -or $a.bytes -le 0 -or $a.bytes -gt 536870912 -or
                $a.sha256 -isnot [string] -or $a.sha256 -cnotmatch '^[a-f0-9]{64}$' -or
                $a.url -cne (Get-MpPackageUrl -Base $PortalBaseUrl -Package $p -Module $name)) { return $false }
        }
        return $true
    } catch { return $false }
}

# Reading an MSI property does not execute its actions. Signed MSI bytes bind every external media
# digest and the native feature receipt; the transport catalog cannot silently change either.
function Get-MpPackageProperty {
    param([string]$MsiPath, [ValidateSet('MP_PACKAGE_PAYLOADS','MP_PACKAGE_SOURCE','MP_PACKAGE_FEATURES','MP_PACKAGE_VERSIONS','MP_PACKAGE_LAYOUT','ProductVersion')][string]$Name)
    $installer = $null; $db = $null; $view = $null; $record = $null
    try {
        $installer = New-Object -ComObject WindowsInstaller.Installer
        $db = $installer.OpenDatabase($MsiPath, 0)
        $view = $db.OpenView("SELECT ``Value`` FROM ``Property`` WHERE ``Property``='$Name'")
        $null = $view.Execute(); $record = $view.Fetch()
        if ($null -eq $record) { throw 'Package metadata missing.' }
        return [string]$record.StringData(1)
    } finally {
        if ($view) { $null = $view.Close() }
        foreach ($item in @($record,$view,$db,$installer)) {
            if ($item) { [void][Runtime.InteropServices.Marshal]::FinalReleaseComObject($item) }
        }
    }
}

function Assert-MpPackageSeal {
    param([string]$MsiPath, $Package)
    if ((Get-MpPackageProperty -MsiPath $MsiPath -Name MP_PACKAGE_SOURCE) -cne $Package.source_commit) { throw 'Package source mismatch.' }
    $versions = ConvertFrom-Json -InputObject (Get-MpPackageProperty -MsiPath $MsiPath -Name MP_PACKAGE_VERSIONS)
    foreach ($name in @('agent','msi','companion','executor')) {
        if ($versions.$name -cne $Package.versions.$name) { throw 'Package version mismatch.' }
    }
    $layout = if ($Package.layout -ceq 'modular') { 'modular-v1' } else { 'embedded' }
    if ((Get-MpPackageProperty -MsiPath $MsiPath -Name ProductVersion) -cne $versions.msi -or
        (Get-MpPackageProperty -MsiPath $MsiPath -Name MP_PACKAGE_LAYOUT) -cne $layout) { throw 'Package identity mismatch.' }
    # Windows PowerShell 5.1 emits a JSON array as one pipeline item. Parse before normalizing
    # the array so Full's execution and remote cabinets remain two independently checked entries.
    $sealed = ConvertFrom-Json -InputObject (Get-MpPackageProperty -MsiPath $MsiPath -Name MP_PACKAGE_PAYLOADS)
    if ($null -eq $sealed) { $sealed = @() } else { $sealed = @($sealed) }
    if ($sealed.Count -ne $Package.payloads.Count) { throw 'Package modules mismatch.' }
    for ($i=0; $i -lt $sealed.Count; $i++) {
        foreach ($name in @('module','filename','bytes','sha256')) {
            if ($sealed[$i].$name -cne $Package.payloads[$i].$name) { throw 'Package payload mismatch.' }
        }
    }
    $features = ConvertFrom-Json -InputObject (Get-MpPackageProperty -MsiPath $MsiPath -Name MP_PACKAGE_FEATURES)
    if (($features.included -join ',') -cne 'agent,westy,execution') { throw 'Package features mismatch.' }
    foreach ($name in @('agent_exe_sha256','companion_exe_sha256','executor_sha256','source_inventory_sha256')) {
        if ($features.$name -cne $Package.features.$name) { throw 'Package features mismatch.' }
    }
}

function Assert-MpPackageFiles {
    param([string]$Directory, $Manifest, [switch]$DuringPromotion)
    Assert-MpRegularPath -Path $Directory -ExpectedType Directory
    Assert-MpProtectedAcl -Path $Directory -ExpectedType Directory
    $core = [pscustomobject]@{ filename='download.msi'; bytes=$Manifest.bytes; sha256=$Manifest.sha256 }
    foreach ($a in (@($core) + @($Manifest.package.payloads))) {
        $path = Join-Path $Directory $a.filename
        Assert-MpRegularPath -Path $path -ExpectedType File
        Assert-MpProtectedAcl -Path $path -ExpectedType File
        if ((Get-MpFileLength -Path $path) -ne $a.bytes -or
            (-not $DuringPromotion -and (Get-MpFileSha256 -Path $path) -cne $a.sha256)) { throw 'Package media changed.' }
    }
    $msi = Join-Path $Directory 'download.msi'
    if (-not (Test-MpSignaturePolicy -Signature (Get-MpAuthenticode -Path $msi) -Authenticode $Manifest.authenticode)) { throw 'Package signature changed.' }
    Assert-MpPackageSeal -MsiPath $msi -Package $Manifest.package
}

function Publish-MpVerifiedPackage {
    param([string]$StagingDirectory, [string]$CacheRoot, $Manifest)
    $paths = Assert-MpInstallerCacheChain -CacheRoot $CacheRoot
    if ([IO.Path]::GetDirectoryName([IO.Path]::GetFullPath($StagingDirectory)) -ine $paths.Cache -or
        [IO.Path]::GetFileName($StagingDirectory) -cnotmatch '^\.staging-[a-f0-9]{32}$') { throw 'Invalid package staging path.' }
    Assert-MpPackageFiles -Directory $StagingDirectory -Manifest $Manifest -DuringPromotion
    $suffix = Get-MpRandomInstallerCacheSuffix
    if ($suffix -cnotmatch '^[a-f0-9]{32}$') { throw 'Invalid package cache suffix.' }
    $destination = Join-Path $CacheRoot ('milepost-package-' + $Manifest.package.catalog_sha256 + '-' + $suffix)
    [IO.Directory]::Move($StagingDirectory, $destination) # atomic, fails on collision; no source replacement
    Assert-MpPackageFiles -Directory $destination -Manifest $Manifest -DuringPromotion
    return Join-Path $destination 'download.msi'
}

function ConvertTo-MpThumb([string]$Value) {
    return ((($Value -replace '[^0-9A-Fa-f]', '')).ToUpperInvariant())
}

# --- Authenticode policy check (pure over a signature object) ---------------------------------------
function Get-MpSignaturePolicyFailure {
    param([AllowNull()]$Signature, [Parameter(Mandatory)]$Authenticode)
    # Genuinely fail closed: this is only reached when Authenticode is REQUIRED, so it demands a Valid
    # status, a certificate, a non-blank matching publisher, AND membership in a non-empty allow-list.
    if ($null -eq $Signature) { return 'artifact_signature' }
    if ([string]$Signature.Status -ne 'Valid') { return 'artifact_signature' }
    $cert = $Signature.SignerCertificate
    if ($null -eq $cert) { return 'artifact_signature' }
    $pub = [string]$Authenticode.expected_publisher
    if ([string]::IsNullOrWhiteSpace($pub)) { return 'artifact_publisher' }
    $subject = [string]$cert.Subject
    if ($subject.ToLowerInvariant().IndexOf($pub.ToLowerInvariant()) -lt 0) { return 'artifact_publisher' }
    $allowed = @()
    foreach ($t in @($Authenticode.allowed_thumbprints)) {
        $n = ConvertTo-MpThumb ([string]$t)
        if ($n -match '^[0-9A-F]{40}$') { $allowed += $n }
    }
    if ($allowed.Count -lt 1) { return 'artifact_signer_pin' }
    $thumb = ConvertTo-MpThumb ([string]$cert.Thumbprint)
    if ($allowed -notcontains $thumb) { return 'artifact_signer_pin' }
    return ''
}

function Test-MpSignaturePolicy {
    param([AllowNull()]$Signature, [Parameter(Mandatory)]$Authenticode)
    return [string]::IsNullOrEmpty((Get-MpSignaturePolicyFailure -Signature $Signature -Authenticode $Authenticode))
}

# --- Main flow --------------------------------------------------------------------------------------
function Invoke-MilepostImmutableInstall {
    [CmdletBinding()]
    param([Parameter(Mandatory)][string]$PortalBaseUrl, [Parameter(Mandatory)][string]$Ticket)

    $Script:InstallClock = [Diagnostics.Stopwatch]::StartNew()
    $ProgressPreference = 'SilentlyContinue'
    $Script:LAST_INSTALL_STAGE = 'administrator_check'
    $Script:LAST_CACHE_PREP_STAGE = 'not_started'
    $Script:LAST_INSTALLER_EXIT_CODE = 1
    $Script:LAST_RESULT_LOG = $null
    $Script:LAST_HTTP_STATUS = 0

    # This is the first operational gate. The generated CMD performs UAC elevation before it creates
    # even a temp directory; this second check prevents direct/non-elevated PS1 execution from reaching
    # the network or ProgramData.
    Assert-MpAdministrator
    $Script:LAST_INSTALL_STAGE = 'input_validation'
    $null = Assert-MpHttpsUrl $PortalBaseUrl                 # validate (throws on non-https)
    if (-not (Test-MpTicketShape $Ticket)) { throw 'Install ticket is malformed.' }

    $base = ($PortalBaseUrl.TrimEnd('/'))
    $beacon = @{PortalBaseUrl=$base; Ticket=$Ticket}
    $manifestUrl = $base + $Script:MANIFEST_PATH
    $work = $null
    $cachedMsi = $null
    $resultLog = $null
    $stage = 'protected_cache'
    $failureCode = 1
    $customerVerification = $false
    $ownership = $null
    $initialIdentity = $null

    try {
        $Script:LAST_INSTALL_STAGE = $stage
        try {
            $protocols = [Net.ServicePointManager]::SecurityProtocol
            $withTls12 = Get-MpInstallerTlsProtocols $protocols
            if ($withTls12 -ne $protocols) { [Net.ServicePointManager]::SecurityProtocol = $withTls12 }
        } catch { } # If the host fixes its protocol policy, use its existing negotiation.
        Write-MpStageProgress $beacon bootstrap_start started -Measurements @{OsBuild=[Environment]::OSVersion.Version.Build}
        $cacheRoot = Initialize-MpInstallerCache
        $resultLog = Initialize-MpInstallerResultLog -CacheRoot $cacheRoot
        $Script:LAST_RESULT_LOG = $resultLog
        Write-MpInstallerResult -Path $resultLog -Stage $stage -Status completed -ExitCode 0

        $stage = 'security_preflight'
        $Script:LAST_INSTALL_STAGE = $stage
        Write-MpInstallerResult -Path $resultLog -Stage $stage -Status started -ExitCode 0
        $securityProducts = @(Get-MpSecurityProductNames)
        if (Test-MpAvastPresent -Names $securityProducts) {
            Write-Warning 'Avast/CloudCare was detected. Milepost will not disable or modify it. If installation is blocked, use the local Avast client to add only the Milepost Agent and RustDesk executable/folder exceptions (including Behavior Shield where applicable), then retry. Managed policy may require the CloudCare administrator.'
        }
        Write-MpInstallerResult -Path $resultLog -Stage $stage -Status completed -ExitCode 0

        $stage = 'manifest_request'
        Write-MpStageProgress $beacon security_preflight completed -Measurements @{SecurityProducts=$securityProducts}
        $Script:LAST_INSTALL_STAGE = $stage
        Write-MpInstallerResult -Path $resultLog -Stage $stage -Status started -ExitCode 0
        Write-Host 'Milepost: requesting installation manifest...'
        $manifest = Invoke-MpManifestRequest -Url $manifestUrl -Ticket $Ticket
        Write-MpInstallerResult -Path $resultLog -Stage $stage -Status completed -ExitCode 0

        $stage = 'manifest_validation'
        $Script:LAST_INSTALL_STAGE = $stage
        Write-MpInstallerResult -Path $resultLog -Stage $stage -Status started -ExitCode 0
        if (-not (Test-MpManifest -Manifest $manifest -PortalBaseUrl $base)) {
            throw 'Installation manifest failed validation.'
        }
        Write-MpInstallerResult -Path $resultLog -Stage $stage -Status completed -ExitCode 0

        $customerVerification = $manifest.PSObject.Properties.Name -contains 'customer_enrollment_verification'
        if ($customerVerification) {
            $stage = 'customer_scope'
            $Script:LAST_INSTALL_STAGE = $stage
            Write-MpInstallerResult -Path $resultLog -Stage $stage -Status started -ExitCode 0
            $initialIdentity = Get-MpCustomerLocalIdentity
            $ownership = Invoke-MpEnrollmentCheck -PortalBaseUrl $base -Ticket $Ticket -Identity $initialIdentity -Phase preflight
            Write-MpInstallerResult -Path $resultLog -Stage $stage -Status completed -ExitCode 0
        }

        # Download directly into an atomically protected staging directory on the same volume as the
        # retained repair source. The final hash-plus-random filename contains no identity or secret.
        $work = Join-Path $cacheRoot ('.staging-' + [guid]::NewGuid().ToString('N'))
        $null = Assert-MpInstallerCacheChain -CacheRoot $cacheRoot
        New-MpProtectedInstallerDirectory -Path $work
        $null = Assert-MpInstallerCacheChain -CacheRoot $cacheRoot
        $downloadedMsi = Join-Path $work 'download.msi'

        $stage = 'artifact_download'
        $Script:LAST_INSTALL_STAGE = $stage
        Write-MpInstallerResult -Path $resultLog -Stage $stage -Status started -ExitCode 0
        Write-Host 'Milepost: downloading the signed installer...'
        $modular = $manifest.PSObject.Properties.Name -contains 'package' -and $manifest.package.layout -ceq 'modular'
        $downloadClock = [Diagnostics.Stopwatch]::StartNew()
        $null = Invoke-MpArtifactDownload -Url ([string]$manifest.artifact_url) -Ticket $Ticket -OutFile $downloadedMsi
        $downloadClock.Stop()
        # Customer setup retains the ticket only in this process for scope/evidence checks.
        $env:MP_TICKET = ''
        Write-MpInstallerResult -Path $resultLog -Stage $stage -Status completed -ExitCode 0

        # Verify EXACT size and SHA-256 before doing anything with the file.
        $stage = 'artifact_verification'
        $Script:LAST_INSTALL_STAGE = $stage
        Write-MpInstallerResult -Path $resultLog -Stage $stage -Status started -ExitCode 0
        $stage = 'artifact_size'
        $len = Get-MpFileLength -Path $downloadedMsi
        if ($len -ne [int64]$manifest.bytes) { throw 'Downloaded installer size does not match the manifest.' }
        $downloadBytes = [long]$len
        if (-not $modular) {
            Write-MpStageProgress $beacon artifact_download completed -Measurements @{Bytes=$downloadBytes; DurationMs=$downloadClock.ElapsedMilliseconds}
        }
        $stage = 'artifact_hash'
        $sha = Get-MpFileSha256 -Path $downloadedMsi
        if ($sha -ne ([string]$manifest.sha256).ToLowerInvariant()) { throw 'Downloaded installer SHA-256 does not match the manifest.' }

        # 'required' is a validated [bool] (Test-MpManifest rejects a "false" string), so no coercion.
        if ($manifest.authenticode.required) {
            $stage = 'artifact_signature'
            $sig = Get-MpAuthenticode -Path $downloadedMsi
            $signatureFailure = Get-MpSignaturePolicyFailure -Signature $sig -Authenticode $manifest.authenticode
            if (-not [string]::IsNullOrEmpty($signatureFailure)) {
                $stage = $signatureFailure
                throw 'Installer failed the required Authenticode policy check.'
            }
        }
        $stage = 'artifact_verification'
        Write-MpInstallerResult -Path $resultLog -Stage $stage -Status completed -ExitCode 0

        if ($modular) {
            Assert-MpPackageSeal -MsiPath $downloadedMsi -Package $manifest.package
            Set-MpInstallerFileAcl -Path $downloadedMsi
            foreach ($payload in $manifest.package.payloads) {
                $stage = 'artifact_download'
                $payloadPath = Join-Path $work $payload.filename
                $downloadClock.Start()
                $null = Invoke-MpArtifactDownload -Url $payload.url -Ticket $Ticket -OutFile $payloadPath
                $downloadClock.Stop()
                Set-MpInstallerFileAcl -Path $payloadPath
                $stage = 'artifact_size'
                $payloadBytes = Get-MpFileLength -Path $payloadPath
                if ($payloadBytes -ne $payload.bytes) { throw 'Module download size mismatch.' }
                $downloadBytes += $payloadBytes
                if ($payload.module -ceq $manifest.package.payloads[-1].module) {
                    Write-MpStageProgress $beacon artifact_download completed -Measurements @{Bytes=$downloadBytes; DurationMs=$downloadClock.ElapsedMilliseconds}
                }
                $stage = 'artifact_hash'
                if ((Get-MpFileSha256 -Path $payloadPath) -cne $payload.sha256) { throw 'Module download hash mismatch.' }
            }
        }
        if (-not $customerVerification) { $Ticket = $null }

        $stage = 'cache_promotion'
        $Script:LAST_INSTALL_STAGE = $stage
        Write-MpInstallerResult -Path $resultLog -Stage $stage -Status started -ExitCode 0
        if ($modular) {
            $cachedMsi = Publish-MpVerifiedPackage -StagingDirectory $work -CacheRoot $cacheRoot -Manifest $manifest
            $work = $null # retain MSI AND every cabinet as the exact repair source
        } else {
            $cachedMsi = Publish-MpVerifiedInstaller -StagingPath $downloadedMsi -CacheRoot $cacheRoot `
                -Sha256 $sha -Bytes $len
        }
        Write-MpInstallerResult -Path $resultLog -Stage $stage -Status completed -ExitCode 0

        if ($customerVerification) {
            $stage = 'customer_scope'
            $Script:LAST_INSTALL_STAGE = $stage
            $currentIdentity = Get-MpCustomerLocalIdentity
            if ($currentIdentity.agent_uid -cne $initialIdentity.agent_uid) { throw 'Local enrollment identity changed during setup.' }
            $ownership = Invoke-MpEnrollmentCheck -PortalBaseUrl $base -Ticket $Ticket -Identity $currentIdentity -Phase preflight
        }
        $stage = 'installer_launch'
        $Script:LAST_INSTALL_STAGE = $stage
        Write-MpInstallerResult -Path $resultLog -Stage $stage -Status started -ExitCode 0
        Write-Host 'Milepost: installing the agent...'
        Write-MpStageProgress $beacon installer_launch started
        # This is intentionally adjacent to the Windows Installer API call: re-read every protected
        # ancestor plus the file ACL, size, hash, and signing policy after cache promotion.
        if ($modular) {
            $null = Assert-MpInstallerCacheChain -CacheRoot $cacheRoot
            Assert-MpPackageFiles -Directory (Split-Path -Parent $cachedMsi) -Manifest $manifest
        } else {
            Assert-MpCachedInstallerReady -MsiPath $cachedMsi -CacheRoot $cacheRoot -Sha256 $sha `
                -Bytes $len -Authenticode $manifest.authenticode
        }
        $installClock = [Diagnostics.Stopwatch]::StartNew()
        $code = Invoke-MpInstaller -MsiPath $cachedMsi -EnrollKey ([string]$manifest.enrollment_key) -PortalUrl ([string]$manifest.portal_url)
        $installClock.Stop()
        $manifest.enrollment_key = $null
        $failureCode = [int]$code
        $Script:LAST_INSTALLER_EXIT_CODE = [int]$code
        if ($code -eq 0) {
            Write-Host 'Milepost: Windows Installer completed.'
            Write-MpInstallerResult -Path $resultLog -Stage $stage -Status completed -ExitCode 0
        } elseif ($code -eq 3010) {
            Write-Host 'Milepost: Windows Installer completed; a restart is required to finish.'
            Write-MpInstallerResult -Path $resultLog -Stage $stage -Status restart_required -ExitCode 3010
        } else {
            throw ('Windows Installer returned exit code ' + $code + '.')
        }

        $completeStatus = 'completed'
        if ($code -eq 3010) { $completeStatus = 'restart_required' }
        Write-MpStageProgress $beacon installer_launch $completeStatus $code @{DurationMs=$installClock.ElapsedMilliseconds}
        if ($customerVerification) {
            $stage = 'enrollment_verification'
            $Script:LAST_INSTALL_STAGE = $stage
            $connection = 'pending'
            if ($code -eq 0) { $connection = Wait-MpCustomerEnrollment -PortalBaseUrl $base -Ticket $Ticket -Proof $ownership.proof }
            if ($connection -eq 'connected_new') { Write-Host 'Milepost: this computer enrolled in the selected business and checked in.' }
            elseif ($connection -eq 'connected_existing') { Write-Host 'Milepost: the existing computer identity belongs to the selected business and checked in. Its history was preserved.' }
            else {
                $completeStatus = 'pending'
                Write-Host 'Milepost: installation finished, but business enrollment and check-in are not yet verified. Restart if requested, then check Your devices in the customer portal or contact support.'
            }
            Write-MpInstallerResult -Path $resultLog -Stage $stage -Status $completeStatus -ExitCode ([int]$code)
        }
        $stage = 'complete'
        $Script:LAST_INSTALL_STAGE = $stage
        Write-MpInstallerResult -Path $resultLog -Stage $stage -Status $completeStatus -ExitCode ([int]$code)
        Write-MpStageProgress $beacon complete $completeStatus $code
        return [int]$code
    }
    catch {
        $failure = $_
        $Script:LAST_INSTALL_STAGE = $stage
        if ($failureCode -eq 0 -or $failureCode -eq 3010) { $failureCode = 1 }
        $Script:LAST_INSTALLER_EXIT_CODE = [int]$failureCode
        if (-not [string]::IsNullOrWhiteSpace([string]$resultLog)) {
            try {
                Write-MpInstallerResult -Path $resultLog -Stage $stage -Status failed -ExitCode ([int]$failureCode)
            } catch { }
        }
        throw $failure
    }
    finally {
        $beacon.Clear()
        $Ticket = $null; $env:MP_TICKET = ''; $ownership = $null; $initialIdentity = $null; $currentIdentity = $null
        # Remove only unverified/transient staging. The exact verified MSI remains in the ACL-restricted,
        # protected cache so Windows Installer repair/reconfiguration has a stable source later.
        # Every promoted hash-plus-random source is deliberately retained: deleting one without first
        # proving no registered ProductCode SourceList references it would recreate Error 1706. A future
        # bounded pruner must be registration-aware; this hotfix never deletes agent state, logs, or any
        # verified repair source.
        if (-not [string]::IsNullOrWhiteSpace([string]$work)) {
            Remove-MpPath -Path $work
        }
    }
}

function Get-MpSafeFailureGuidance {
    param([Parameter(Mandatory)][string]$Stage)
    switch ($Stage) {
        'administrator_check' { return 'Windows administrator approval was not established.' }
        'input_validation' { return 'The generated Milepost install inputs did not pass validation.' }
        'protected_cache' { return 'Protected installer storage could not be prepared. Existing Milepost data was left untouched.' }
        'security_preflight' { return 'The local security-product check could not be completed.' }
        'manifest_request' {
            if ($Script:LAST_HTTP_STATUS -eq 401) {
                return 'This downloaded installer is expired or invalid. Download a fresh Milepost installer and run it within four hours.'
            }
            return 'The laptop could not retrieve the Milepost install instructions. Check its internet connection, then download a fresh installer and retry.'
        }
        'manifest_validation' { return 'The Milepost install instructions did not pass validation.' }
        'customer_scope' { return 'Existing Milepost identity could not be verified for the selected business. No identity or history was reset. Contact 8 West IT to review the business assignment before reinstalling.' }
        'enrollment_verification' { return 'Windows Installer completed, but enrollment in the selected business could not be verified. Check Your devices or contact 8 West IT. Do not reset or delete existing agent data.' }
        'artifact_download' { return 'The signed Milepost installer could not be downloaded.' }
        'artifact_verification' { return 'The downloaded installer did not pass integrity or signing checks.' }
        'artifact_size' { return 'The installer download has the wrong size or could not be read. Download a fresh installer and retry.' }
        'artifact_hash' { return 'The installer download failed its SHA-256 integrity check or could not be read. Download a fresh installer; contact 8 West IT if this repeats.' }
        'artifact_signature' { return 'Windows could not validate the installer signature. Contact 8 West IT with this failure stage; keep signature verification enabled.' }
        'artifact_publisher' { return 'The installer publisher does not match the approved Milepost publisher. Contact 8 West IT to verify the release.' }
        'artifact_signer_pin' { return 'The installer signing certificate is not in the Milepost approved list. Contact 8 West IT to correct the release signing policy.' }
        'cache_promotion' { return 'The verified installer could not be retained in protected storage.' }
        'installer_launch' { return 'Windows Installer did not complete the Milepost Agent installation.' }
        default { return 'The Milepost Agent installation did not complete.' }
    }
}

function Get-MpPrecacheProcessExitCode {
    param([Parameter(Mandatory)][string]$Stage)
    # These wrapper-only codes are used only when no protected result log exists. They let the
    # unelevated parent identify the otherwise invisible pre-cache stage across the UAC boundary.
    switch ($Stage) {
        'administrator_check' { return 211 }
        'input_validation' { return 212 }
        'protected_cache' { return 213 }
        default { return 1 }
    }
}

function Get-MpProtectedCacheProcessExitCode {
    param([Parameter(Mandatory)][string]$Stage)
    # Exact, secret-free operation codes for failures before the protected result log exists. These
    # remain wrapper-only codes and never contain an exception message, path from input, identity, or ACL.
    switch ($Stage) {
        'paths_resolution' { return 221 }
        'programdata_path' { return 222 }
        'programdata_owner' { return 223 }
        'programdata_acl' { return 224 }
        'residue_inspection' { return 225 }
        'residue_evidence' { return 226 }
        'residue_removal' { return 227 }
        'vendor_validation' { return 228 }
        'vendor_security' { return 229 }
        'vendor_creation' { return 230 }
        'vendor_verification' { return 231 }
        'cache_validation' { return 232 }
        'cache_security' { return 233 }
        'cache_creation' { return 234 }
        'cache_verification' { return 235 }
        'result_log_validation' { return 236 }
        'result_log_create' { return 237 }
        'result_log_security' { return 238 }
        'result_log_verification' { return 239 }
        default { return 213 }
    }
}

# Use the wrapper's final process code for the failure report as well as the caller.
function Complete-MpInstallFailure {
    param($PortalBaseUrl, $Ticket)
    $exitCode = [int]$Script:LAST_INSTALLER_EXIT_CODE
    $stage = $Script:LAST_INSTALL_STAGE
    if ([string]::IsNullOrWhiteSpace([string]$Script:LAST_RESULT_LOG)) {
        if ($stage -eq 'protected_cache') {
            $exitCode = [int](Get-MpProtectedCacheProcessExitCode -Stage $Script:LAST_CACHE_PREP_STAGE)
        } else {
            $exitCode = [int](Get-MpPrecacheProcessExitCode -Stage $stage)
        }
    }
    if ($stage -notin @('administrator_check','input_validation')) {
        $data = @{}
        if ($stage -eq 'protected_cache') { $data.Detail = $Script:LAST_CACHE_PREP_STAGE }
        if ($stage -eq 'manifest_request' -and $Script:LAST_HTTP_STATUS -gt 0) { $data.HttpStatus = $Script:LAST_HTTP_STATUS }
        Write-MpStageProgress @{PortalBaseUrl=$PortalBaseUrl;Ticket=$Ticket} $stage failed $exitCode $data
    }
    return $exitCode
}

# Dot-sourcing only defines the seams.
if ($MyInvocation.InvocationName -ne '.') {
    $exitCode = 1
    try {
        $exitCode = [int](Invoke-MilepostImmutableInstall -PortalBaseUrl $PortalBaseUrl -Ticket $Ticket)
    } catch {
        $exitCode = Complete-MpInstallFailure -PortalBaseUrl $PortalBaseUrl -Ticket $Ticket
        Write-Host ('Milepost: ' + (Get-MpSafeFailureGuidance -Stage $Script:LAST_INSTALL_STAGE)) -ForegroundColor Red
        Write-Host ('Milepost: failure stage=' + $Script:LAST_INSTALL_STAGE + ' exit code=' + $exitCode + '.') -ForegroundColor Red
        if ($Script:LAST_INSTALL_STAGE -eq 'protected_cache') {
            Write-Host ('Milepost: protected-cache step=' + $Script:LAST_CACHE_PREP_STAGE + '.') -ForegroundColor Yellow
        }
        if (-not [string]::IsNullOrWhiteSpace([string]$Script:LAST_RESULT_LOG)) {
            Write-Host ('Milepost: safe result log: ' + $Script:LAST_RESULT_LOG) -ForegroundColor Yellow
        } else {
            Write-Host 'Milepost: no result log was written because protected storage was not established.' -ForegroundColor Yellow
        }
    } finally { $Ticket = $null }
    exit $exitCode
}
