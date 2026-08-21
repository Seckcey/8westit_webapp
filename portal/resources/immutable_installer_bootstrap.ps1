<#
  immutable_installer_bootstrap.ps1 - Milepost immutable enrollment bootstrap (Phase 1D).

  Downloads the EXACT, UNMODIFIED agent MSI over ticket-authenticated portal endpoints, verifies it
  (size + SHA-256, and Authenticode when policy requires), then installs it with the real enrollment
  key passed as an msiexec property. No MSI byte is changed; the key lives only in process memory and
  transiently as the msiexec property.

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
$Script:MANIFEST_PATH = '/installer_manifest.php'
$Script:CACHE_VENDOR = '8WestIT'
$Script:CACHE_NAME = 'InstallerCache'
$Script:SYSTEM_SID = 'S-1-5-18'
$Script:ADMINISTRATORS_SID = 'S-1-5-32-544'
$Script:CREATOR_OWNER_SID = 'S-1-3-0'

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
function Invoke-MpManifestRequest {
    param([Parameter(Mandatory)][string]$Url, [Parameter(Mandatory)][string]$Ticket)
    # No redirects, no credentials in the URL, Authorization header only.
    return Invoke-RestMethod -Method Get -Uri $Url -Headers (Get-MpAuthHeaders $Ticket) `
        -MaximumRedirection 0 -TimeoutSec 60 -ErrorAction Stop
}

function Invoke-MpArtifactDownload {
    param([Parameter(Mandatory)][string]$Url, [Parameter(Mandatory)][string]$Ticket, [Parameter(Mandatory)][string]$OutFile)
    Invoke-WebRequest -Method Get -Uri $Url -Headers (Get-MpAuthHeaders $Ticket) `
        -MaximumRedirection 0 -OutFile $OutFile -UseBasicParsing -TimeoutSec 600 -ErrorAction Stop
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

function Assert-MpTrustedInstallerOwner {
    param([Parameter(Mandatory)][string]$Path)

    $acl = Get-Acl -LiteralPath $Path -ErrorAction Stop
    $ownerSid = $acl.GetOwner([System.Security.Principal.SecurityIdentifier]).Value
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

function Set-MpInstallerCacheAcl {
    param([Parameter(Mandatory)][string]$Path)

    # Fail closed. The retained MSI is a privileged repair source and must not be replaceable by
    # ordinary users. SID-based rules avoid localized account-name failures.
    Assert-MpRegularPath -Path $Path -ExpectedType Directory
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
    Set-Acl -LiteralPath $Path -AclObject $acl -ErrorAction Stop
    Assert-MpRegularPath -Path $Path -ExpectedType Directory
    Assert-MpProtectedAcl -Path $Path -ExpectedType Directory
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
    $paths = Get-MpInstallerCachePaths

    # Never rewrite ProgramData itself. It must already be an ordinary directory owned by a trusted
    # Windows principal before any privileged vendor/cache creation occurs beneath it.
    Assert-MpRegularPath -Path $paths.ProgramData -ExpectedType Directory
    Assert-MpTrustedInstallerOwner -Path $paths.ProgramData
    Assert-MpSafeProgramDataParentAcl -Path $paths.ProgramData

    # A pre-existing vendor directory may contain live Agent state/logs. Preserve every child, but
    # refuse to seize an attacker-owned directory. Securing this ancestor first closes the window in
    # which an ordinary user could swap InstallerCache while it is being created or protected.
    if (Test-Path -LiteralPath $paths.Vendor) {
        Assert-MpRegularPath -Path $paths.Vendor -ExpectedType Directory
        Assert-MpTrustedInstallerOwner -Path $paths.Vendor
        Assert-MpSafeExistingVendorAcl -Path $paths.Vendor
    } else {
        New-Item -ItemType Directory -Path $paths.Vendor -ErrorAction Stop | Out-Null
        Assert-MpRegularPath -Path $paths.Vendor -ExpectedType Directory
    }
    Set-MpInstallerCacheAcl -Path $paths.Vendor
    Assert-MpRegularPath -Path $paths.ProgramData -ExpectedType Directory
    Assert-MpTrustedInstallerOwner -Path $paths.ProgramData
    Assert-MpSafeProgramDataParentAcl -Path $paths.ProgramData
    Assert-MpRegularPath -Path $paths.Vendor -ExpectedType Directory
    Assert-MpProtectedAcl -Path $paths.Vendor -ExpectedType Directory

    if (Test-Path -LiteralPath $paths.Cache) {
        Assert-MpRegularPath -Path $paths.Cache -ExpectedType Directory
        Assert-MpTrustedInstallerOwner -Path $paths.Cache
        Assert-MpSafeExistingInstallerCacheAcl -Path $paths.Cache
    } else {
        New-Item -ItemType Directory -Path $paths.Cache -ErrorAction Stop | Out-Null
        Assert-MpRegularPath -Path $paths.Cache -ExpectedType Directory
    }
    Set-MpInstallerCacheAcl -Path $paths.Cache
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
    if ((Get-MpFileLength -Path $final) -ne $Bytes -or
        (Get-MpFileSha256 -Path $final) -ne $Sha256) {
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
function Invoke-MpInstaller {
    param(
        [Parameter(Mandatory)][string]$MsiPath,
        [Parameter(Mandatory)][string]$EnrollKey,
        [Parameter(Mandatory)][string]$PortalUrl
    )
    # Exact immutable install. The MSI path is QUOTED (it may contain spaces, e.g. a temp path under a
    # user profile with spaces); ENROLLKEY (64-hex) and PORTAL (validated URL) contain no spaces. The key
    # is an msiexec property - not written to disk, not echoed. A single argument STRING is used so the
    # quoting is explicit and Start-Process cannot re-quote array elements.
    $argString = '/i "' + $MsiPath + '" ENROLLKEY=' + $EnrollKey + ' PORTAL=' + $PortalUrl + ' /qn /norestart'
    $p = Start-Process -FilePath 'msiexec.exe' -ArgumentList $argString -Wait -PassThru
    return [int]$p.ExitCode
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

    # Trust anchor: the base the CMD supplied. The manifest cannot redirect us to another origin/path.
    $trustedBase = ([string]$PortalBaseUrl).TrimEnd('/')
    $baseUri = $null
    try { $baseUri = Assert-MpHttpsUrl $trustedBase } catch { return $false }
    $expectedArtifactUrl = $trustedBase + '/installer_artifact.php'
    if (([string]$Manifest.portal_url) -ne $trustedBase) { return $false }
    if (([string]$Manifest.artifact_url) -ne $expectedArtifactUrl) { return $false }
    # Defensive re-parse of the artifact URL: https, no userinfo/query/fragment, exact host/port.
    $au = $null
    try { $au = Assert-MpHttpsUrl ([string]$Manifest.artifact_url) } catch { return $false }
    if (($au.UserInfo) -ne '') { return $false }
    if (($au.Query) -ne '') { return $false }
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

function ConvertTo-MpThumb([string]$Value) {
    return ((($Value -replace '[^0-9A-Fa-f]', '')).ToUpperInvariant())
}

# --- Authenticode policy check (pure over a signature object) ---------------------------------------
function Test-MpSignaturePolicy {
    param([AllowNull()]$Signature, [Parameter(Mandatory)]$Authenticode)
    # Genuinely fail closed: this is only reached when Authenticode is REQUIRED, so it demands a Valid
    # status, a certificate, a non-blank matching publisher, AND membership in a non-empty allow-list.
    if ($null -eq $Signature) { return $false }
    if ([string]$Signature.Status -ne 'Valid') { return $false }
    $cert = $Signature.SignerCertificate
    if ($null -eq $cert) { return $false }
    $pub = [string]$Authenticode.expected_publisher
    if ([string]::IsNullOrWhiteSpace($pub)) { return $false }                # required policy must name a publisher
    $subject = [string]$cert.Subject
    if ($subject.ToLowerInvariant().IndexOf($pub.ToLowerInvariant()) -lt 0) { return $false }
    $allowed = @()
    foreach ($t in @($Authenticode.allowed_thumbprints)) {
        $n = ConvertTo-MpThumb ([string]$t)
        if ($n -match '^[0-9A-F]{40}$') { $allowed += $n }
    }
    if ($allowed.Count -lt 1) { return $false }                             # empty / all-malformed allow-list
    $thumb = ConvertTo-MpThumb ([string]$cert.Thumbprint)
    if ($allowed -notcontains $thumb) { return $false }
    return $true
}

# --- Main flow --------------------------------------------------------------------------------------
function Invoke-MilepostImmutableInstall {
    [CmdletBinding()]
    param([Parameter(Mandatory)][string]$PortalBaseUrl, [Parameter(Mandatory)][string]$Ticket)

    $null = Assert-MpHttpsUrl $PortalBaseUrl                 # validate (throws on non-https)
    if (-not (Test-MpTicketShape $Ticket)) { throw 'Install ticket is malformed.' }

    $base = ($PortalBaseUrl.TrimEnd('/'))
    $manifestUrl = $base + $Script:MANIFEST_PATH

    Write-Host 'Milepost: requesting installation manifest...'
    $manifest = Invoke-MpManifestRequest -Url $manifestUrl -Ticket $Ticket
    if (-not (Test-MpManifest -Manifest $manifest -PortalBaseUrl $base)) {
        throw 'Installation manifest failed validation.'
    }

    $securityProducts = @(Get-MpSecurityProductNames)
    if (Test-MpAvastPresent -Names $securityProducts) {
        Write-Warning 'Avast/CloudCare was detected. Milepost will not disable or modify it. If installation is blocked, use the local Avast client to add only the Milepost Agent and RustDesk executable/folder exceptions (including Behavior Shield where applicable), then retry. Managed policy may require the CloudCare administrator.'
    }

    # Download directly into a protected staging directory on the same volume as the retained
    # repair source. The final hash-plus-random filename contains no client identity or secret.
    $cacheRoot = Initialize-MpInstallerCache
    $work = Join-Path $cacheRoot ('.staging-' + [guid]::NewGuid().ToString('N'))
    $null = Assert-MpInstallerCacheChain -CacheRoot $cacheRoot
    New-Item -ItemType Directory -Path $work -ErrorAction Stop | Out-Null
    Assert-MpRegularPath -Path $work -ExpectedType Directory
    $null = Assert-MpInstallerCacheChain -CacheRoot $cacheRoot
    $downloadedMsi = Join-Path $work 'download.msi'
    $cachedMsi = $null

    try {
        Write-Host 'Milepost: downloading the signed installer...'
        Invoke-MpArtifactDownload -Url ([string]$manifest.artifact_url) -Ticket $Ticket -OutFile $downloadedMsi

        # Verify EXACT size and SHA-256 before doing anything with the file.
        $len = Get-MpFileLength -Path $downloadedMsi
        if ($len -ne [int64]$manifest.bytes) { throw 'Downloaded installer size does not match the manifest.' }
        $sha = Get-MpFileSha256 -Path $downloadedMsi
        if ($sha -ne ([string]$manifest.sha256).ToLowerInvariant()) { throw 'Downloaded installer SHA-256 does not match the manifest.' }

        # 'required' is a validated [bool] (Test-MpManifest rejects a "false" string), so no coercion.
        if ($manifest.authenticode.required) {
            $sig = Get-MpAuthenticode -Path $downloadedMsi
            if (-not (Test-MpSignaturePolicy -Signature $sig -Authenticode $manifest.authenticode)) {
                throw 'Installer failed the required Authenticode policy check.'
            }
        }

        $cachedMsi = Publish-MpVerifiedInstaller -StagingPath $downloadedMsi -CacheRoot $cacheRoot `
            -Sha256 $sha -Bytes $len

        Write-Host 'Milepost: installing the agent...'
        # This is intentionally adjacent to Start-Process: re-read every protected ancestor plus the
        # final file ACL, size, hash, and (when required) Authenticode policy after cache promotion.
        Assert-MpCachedInstallerReady -MsiPath $cachedMsi -CacheRoot $cacheRoot -Sha256 $sha `
            -Bytes $len -Authenticode $manifest.authenticode
        $code = Invoke-MpInstaller -MsiPath $cachedMsi -EnrollKey ([string]$manifest.enrollment_key) -PortalUrl ([string]$manifest.portal_url)
        if ($code -eq 0) {
            Write-Host 'Milepost: installation completed.'
        } elseif ($code -eq 3010) {
            Write-Host 'Milepost: installation completed; a restart is required to finish.'
        } else {
            throw ('Windows Installer returned exit code ' + $code + '.')
        }
    }
    finally {
        # Remove only unverified/transient staging. The exact verified MSI remains in the ACL-restricted,
        # protected cache so Windows Installer repair/reconfiguration has a stable source later.
        # Every promoted hash-plus-random source is deliberately retained: deleting one without first
        # proving no registered ProductCode SourceList references it would recreate Error 1706. A future
        # bounded pruner must be registration-aware; this hotfix never deletes agent state, logs, or any
        # verified repair source.
        Remove-MpPath -Path $work
    }
}

# Run the main flow only when executed directly (dot-sourcing, e.g. by Pester, just defines functions).
if ($MyInvocation.InvocationName -ne '.') {
    Invoke-MilepostImmutableInstall -PortalBaseUrl $PortalBaseUrl -Ticket $Ticket
}
