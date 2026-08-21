<#
  Pester tests for portal/resources/immutable_installer_bootstrap.ps1 (Phase 1D).

  The bootstrap is dot-sourced so only its functions load (the main flow does not run). Every network,
  hashing, signature, process-launch, and cleanup seam is mocked and verified. No real network, file,
  certificate, or msiexec is touched. Pester 5.

    Invoke-Pester -Path portal/tests/ImmutableInstallerBootstrap.Tests.ps1
#>

BeforeAll {
    $script:Bootstrap = (Resolve-Path "$PSScriptRoot/../resources/immutable_installer_bootstrap.ps1").Path
    . $script:Bootstrap   # dot-source: defines functions; the run-guard keeps the main flow from firing
    $script:Portal = 'https://support.8westit.com'
    $script:Ticket = 'AAAAAAAAAAAAAAAA.BBBBBBBBBBBBBBBB'   # b64url.b64url shape, not a real ticket
    $script:Key    = ('a' * 64)                              # fake 64-hex enrollment key (built, not a literal)
    $script:Sha    = ('b' * 64)
    $script:CachePaths = Get-MpInstallerCachePaths
    $script:StagingPath = Join-Path (Join-Path $script:CachePaths.Cache '.staging-test') 'download.msi'
    $script:PromotedPath = Join-Path $script:CachePaths.Cache `
        ('milepost-agent-' + $script:Sha + '-' + ('c' * 32) + '.msi')

    function New-TestOwnerAcl {
        param(
            [string]$OwnerSid = 'S-1-5-18',
            [switch]$BroadUsersWrite,
            [System.Security.AccessControl.FileSystemRights]$UsersRights = 0,
            [System.Security.AccessControl.InheritanceFlags]$InheritanceFlags =
                [System.Security.AccessControl.InheritanceFlags]::None,
            [System.Security.AccessControl.PropagationFlags]$PropagationFlags =
                [System.Security.AccessControl.PropagationFlags]::None
        )
        $acl = New-Object System.Security.AccessControl.DirectorySecurity
        $acl.SetOwner((New-Object System.Security.Principal.SecurityIdentifier($OwnerSid)))
        if ($BroadUsersWrite -and [int64]$UsersRights -eq 0) {
            $UsersRights = [System.Security.AccessControl.FileSystemRights]::Write
        }
        if ([int64]$UsersRights -ne 0) {
            $users = New-Object System.Security.Principal.SecurityIdentifier('S-1-5-32-545')
            $rule = New-Object System.Security.AccessControl.FileSystemAccessRule(
                $users,
                $UsersRights,
                $InheritanceFlags,
                $PropagationFlags,
                [System.Security.AccessControl.AccessControlType]::Allow
            )
            $acl.AddAccessRule($rule)
        }
        return $acl
    }

    function New-Manifest {
        param([hashtable]$Override = @{})
        $m = @{
            enrollment_key = $script:Key
            artifact_url   = "$script:Portal/installer_artifact.php"
            sha256         = $script:Sha
            bytes          = 2048
            variant        = 'lite'
            portal_url     = $script:Portal
            authenticode   = [pscustomobject]@{ required = $false; expected_publisher = '8 West IT, LLC'; allowed_thumbprints = @() }
        }
        foreach ($k in $Override.Keys) { $m[$k] = $Override[$k] }
        return [pscustomobject]$m
    }
}

Describe 'Ticket + URL shape validation' {
    It 'accepts a well-formed https portal URL' { { Assert-MpHttpsUrl $script:Portal } | Should -Not -Throw }
    It 'rejects a non-https portal URL' { { Assert-MpHttpsUrl 'http://x' } | Should -Throw }
    It 'accepts a two-part b64url ticket' { Test-MpTicketShape $script:Ticket | Should -BeTrue }
    It 'rejects a malformed ticket' { Test-MpTicketShape 'no-dot' | Should -BeFalse }
    It 'builds the Milepost-Install Authorization header' {
        (Get-MpAuthHeaders $script:Ticket).Authorization | Should -Be "Milepost-Install $script:Ticket"
    }
}

Describe 'Manifest validation (Test-MpManifest) - trusted-base binding + strict JSON types' {
    It 'accepts a well-formed manifest bound to the trusted base' { Test-MpManifest -Manifest (New-Manifest) -PortalBaseUrl $script:Portal | Should -BeTrue }
    It 'rejects a missing field' {
        $m = New-Manifest; $m.PSObject.Properties.Remove('sha256')
        Test-MpManifest -Manifest $m -PortalBaseUrl $script:Portal | Should -BeFalse
    }
    It 'rejects a non-64hex enrollment key' { Test-MpManifest -Manifest (New-Manifest @{ enrollment_key = 'short' }) -PortalBaseUrl $script:Portal | Should -BeFalse }
    It 'rejects a bad sha256' { Test-MpManifest -Manifest (New-Manifest @{ sha256 = 'nothex' }) -PortalBaseUrl $script:Portal | Should -BeFalse }
    It 'rejects a non-integer bytes (strict type)' { Test-MpManifest -Manifest (New-Manifest @{ bytes = '2048' }) -PortalBaseUrl $script:Portal | Should -BeFalse }
    It 'rejects non-positive bytes' { Test-MpManifest -Manifest (New-Manifest @{ bytes = 0 }) -PortalBaseUrl $script:Portal | Should -BeFalse }
    It 'rejects an unknown variant' { Test-MpManifest -Manifest (New-Manifest @{ variant = 'server' }) -PortalBaseUrl $script:Portal | Should -BeFalse }
    # Trusted-base binding
    It 'rejects portal_url that is not the CMD-supplied base' { Test-MpManifest -Manifest (New-Manifest @{ portal_url = "$($script:Portal)/x" }) -PortalBaseUrl $script:Portal | Should -BeFalse }
    It 'rejects an artifact_url that is not exactly the trusted-base installer_artifact.php' { Test-MpManifest -Manifest (New-Manifest @{ artifact_url = "$($script:Portal)/installer_manifest.php" }) -PortalBaseUrl $script:Portal | Should -BeFalse }
    It 'rejects both URLs pointing at an attacker host' { Test-MpManifest -Manifest (New-Manifest @{ portal_url = 'https://evil.example'; artifact_url = 'https://evil.example/installer_artifact.php' }) -PortalBaseUrl $script:Portal | Should -BeFalse }
    It 'rejects a cross-host artifact URL' { Test-MpManifest -Manifest (New-Manifest @{ artifact_url = 'https://evil.example/installer_artifact.php' }) -PortalBaseUrl $script:Portal | Should -BeFalse }
    It 'rejects an artifact URL with userinfo' { Test-MpManifest -Manifest (New-Manifest @{ artifact_url = 'https://u:p@support.8westit.com/installer_artifact.php' }) -PortalBaseUrl $script:Portal | Should -BeFalse }
    It 'rejects an artifact URL with a query' { Test-MpManifest -Manifest (New-Manifest @{ artifact_url = "$($script:Portal)/installer_artifact.php?x=1" }) -PortalBaseUrl $script:Portal | Should -BeFalse }
    It 'rejects an artifact URL with a fragment' { Test-MpManifest -Manifest (New-Manifest @{ artifact_url = "$($script:Portal)/installer_artifact.php#f" }) -PortalBaseUrl $script:Portal | Should -BeFalse }
    It 'rejects a non-https artifact URL' { Test-MpManifest -Manifest (New-Manifest @{ artifact_url = 'http://support.8westit.com/installer_artifact.php' }) -PortalBaseUrl $script:Portal | Should -BeFalse }
    It 'rejects when the manifest differs from the CMD-supplied base' { Test-MpManifest -Manifest (New-Manifest) -PortalBaseUrl 'https://other.example' | Should -BeFalse }
    # Strict JSON types on the Authenticode policy
    It 'rejects required as a "false" string (strict bool type)' { Test-MpManifest -Manifest (New-Manifest @{ authenticode = [pscustomobject]@{ required = 'false'; expected_publisher = 'x'; allowed_thumbprints = @(('C' * 40)) } }) -PortalBaseUrl $script:Portal | Should -BeFalse }
    It 'rejects required with an empty allow-list' { Test-MpManifest -Manifest (New-Manifest @{ authenticode = [pscustomobject]@{ required = $true; expected_publisher = '8 West IT, LLC'; allowed_thumbprints = @() } }) -PortalBaseUrl $script:Portal | Should -BeFalse }
    It 'rejects required with a blank publisher' { Test-MpManifest -Manifest (New-Manifest @{ authenticode = [pscustomobject]@{ required = $true; expected_publisher = '  '; allowed_thumbprints = @(('C' * 40)) } }) -PortalBaseUrl $script:Portal | Should -BeFalse }
    It 'accepts required with a complete policy' { Test-MpManifest -Manifest (New-Manifest @{ authenticode = [pscustomobject]@{ required = $true; expected_publisher = '8 West IT, LLC'; allowed_thumbprints = @(('C' * 40)) } }) -PortalBaseUrl $script:Portal | Should -BeTrue }
}

Describe 'Bootstrap network seams reject redirects' {
    It 'both request seams use -MaximumRedirection 0' {
        $src = Get-Content $script:Bootstrap -Raw
        ([regex]::Matches($src, '-MaximumRedirection 0')).Count | Should -BeGreaterOrEqual 2
    }
}

Describe 'Authenticode policy (Test-MpSignaturePolicy)' {
    BeforeAll {
        function New-Sig {
            param([string]$Status = 'Valid', [string]$Subject = 'CN=8 West IT, LLC', [string]$Thumb = ('C' * 40))
            [pscustomobject]@{ Status = $Status; SignerCertificate = [pscustomobject]@{ Subject = $Subject; Thumbprint = $Thumb } }
        }
    }
    It 'passes a valid signature with matching publisher and allowed thumbprint' {
        $ac = [pscustomobject]@{ required = $true; expected_publisher = '8 West IT, LLC'; allowed_thumbprints = @(('C' * 40)) }
        Test-MpSignaturePolicy -Signature (New-Sig) -Authenticode $ac | Should -BeTrue
    }
    It 'fails a null signature' {
        $ac = [pscustomobject]@{ required = $true; expected_publisher = ''; allowed_thumbprints = @() }
        Test-MpSignaturePolicy -Signature $null -Authenticode $ac | Should -BeFalse
    }
    It 'fails a non-Valid status' {
        $ac = [pscustomobject]@{ required = $true; expected_publisher = ''; allowed_thumbprints = @() }
        Test-MpSignaturePolicy -Signature (New-Sig -Status 'HashMismatch') -Authenticode $ac | Should -BeFalse
    }
    It 'fails a publisher mismatch' {
        $ac = [pscustomobject]@{ required = $true; expected_publisher = '8 West IT, LLC'; allowed_thumbprints = @() }
        Test-MpSignaturePolicy -Signature (New-Sig -Subject 'CN=Someone Else') -Authenticode $ac | Should -BeFalse
    }
    It 'fails a thumbprint not in the allow-list' {
        $ac = [pscustomobject]@{ required = $true; expected_publisher = '8 West IT, LLC'; allowed_thumbprints = @(('D' * 40)) }
        Test-MpSignaturePolicy -Signature (New-Sig) -Authenticode $ac | Should -BeFalse
    }
    It 'fails an EMPTY allow-list (genuine fail-closed)' {
        $ac = [pscustomobject]@{ required = $true; expected_publisher = '8 West IT, LLC'; allowed_thumbprints = @() }
        Test-MpSignaturePolicy -Signature (New-Sig) -Authenticode $ac | Should -BeFalse
    }
    It 'fails a blank publisher' {
        $ac = [pscustomobject]@{ required = $true; expected_publisher = '   '; allowed_thumbprints = @(('C' * 40)) }
        Test-MpSignaturePolicy -Signature (New-Sig) -Authenticode $ac | Should -BeFalse
    }
}

Describe 'msiexec invocation (exact properties + switches, quoted path with spaces)' {
    It 'invokes msiexec with the exact properties/switches and a QUOTED msi path that contains spaces' {
        Mock Start-Process { $script:capturedArg = $ArgumentList; [pscustomobject]@{ ExitCode = 0 } }
        $msi = 'C:\Temp Dir\has space\a.msi'
        $code = Invoke-MpInstaller -MsiPath $msi -EnrollKey $script:Key -PortalUrl $script:Portal
        $code | Should -Be 0
        # Exact command line: /i "<quoted path>" ENROLLKEY=<key> PORTAL=<url> /qn /norestart
        $script:capturedArg | Should -Be ('/i "' + $msi + '" ENROLLKEY=' + $script:Key + ' PORTAL=' + $script:Portal + ' /qn /norestart')
    }
    It 'returns the installer exit code verbatim' {
        Mock Start-Process { [pscustomobject]@{ ExitCode = 1603 } }
        Invoke-MpInstaller -MsiPath 'C:\tmp\a.msi' -EnrollKey $script:Key -PortalUrl $script:Portal | Should -Be 1603
    }
}

Describe 'Protected hash-plus-random repair source' {
    It 'rejects a reparse point before using a protected installer path' {
        Mock Test-Path { $true }
        Mock Get-Item {
            [pscustomobject]@{
                Attributes = ([IO.FileAttributes]::Directory -bor [IO.FileAttributes]::ReparsePoint)
                PSIsContainer = $true
            }
        }
        { Assert-MpRegularPath -Path 'C:\ProgramData\8WestIT' -ExpectedType Directory } |
            Should -Throw '*reparse point*'
    }

    It 'rejects a pre-existing vendor reparse point before securing the cache' {
        Mock Test-Path { $true }
        Mock Assert-MpRegularPath {
            if ($Path -match '8WestIT$') { throw 'test vendor reparse point' }
        }
        Mock Assert-MpTrustedInstallerOwner { }
        Mock Assert-MpSafeProgramDataParentAcl { }
        Mock Set-MpInstallerCacheAcl { }
        { Initialize-MpInstallerCache } | Should -Throw '*vendor reparse point*'
        Should -Invoke -Exactly Set-MpInstallerCacheAcl -Times 0
    }

    It 'accepts ordinary Users child creation inherited by direct directories' {
        $programDataAcl = New-TestOwnerAcl -OwnerSid 'S-1-5-18' `
            -UsersRights ([System.Security.AccessControl.FileSystemRights]::CreateDirectories) `
            -InheritanceFlags ([System.Security.AccessControl.InheritanceFlags]::ContainerInherit)
        Mock Get-Acl { $programDataAcl }
        { Assert-MpTrustedInstallerOwner -Path $script:CachePaths.ProgramData } | Should -Not -Throw
        { Assert-MpSafeProgramDataParentAcl -Path $script:CachePaths.ProgramData } | Should -Not -Throw
    }

    It 'accepts ordinary Users read access inherited by directories and files' {
        $programDataAcl = New-TestOwnerAcl `
            -UsersRights ([System.Security.AccessControl.FileSystemRights]::ReadAndExecute) `
            -InheritanceFlags ([System.Security.AccessControl.InheritanceFlags]'ContainerInherit, ObjectInherit')
        Mock Get-Acl { $programDataAcl }
        { Assert-MpSafeProgramDataParentAcl -Path $script:CachePaths.ProgramData } | Should -Not -Throw
    }

    It 'refuses an existing installer ancestor owned by an untrusted user' {
        $userOwnedAcl = New-TestOwnerAcl -OwnerSid 'S-1-5-32-545'
        Mock Get-Acl { $userOwnedAcl }
        { Assert-MpTrustedInstallerOwner -Path $script:CachePaths.Vendor } | Should -Throw '*not owned*'
    }

    It 'rejects an applicable Users DeleteChild allow ACE on ProgramData' {
        $acl = New-TestOwnerAcl -UsersRights `
            ([System.Security.AccessControl.FileSystemRights]::DeleteSubdirectoriesAndFiles)
        Mock Get-Acl { $acl }
        { Assert-MpSafeProgramDataParentAcl -Path $script:CachePaths.ProgramData } | Should -Throw '*unsafe*'
    }

    It 'rejects an applicable Users FullControl allow ACE on ProgramData' {
        $acl = New-TestOwnerAcl -UsersRights ([System.Security.AccessControl.FileSystemRights]::FullControl)
        Mock Get-Acl { $acl }
        { Assert-MpSafeProgramDataParentAcl -Path $script:CachePaths.ProgramData } | Should -Throw '*unsafe*'
    }

    It 'rejects an applicable Users WRITE_DAC allow ACE on ProgramData' {
        $acl = New-TestOwnerAcl -UsersRights ([System.Security.AccessControl.FileSystemRights]::ChangePermissions)
        Mock Get-Acl { $acl }
        { Assert-MpSafeProgramDataParentAcl -Path $script:CachePaths.ProgramData } | Should -Throw '*unsafe*'
    }

    It 'rejects untrusted inherit-only ContainerInherit FullControl on ProgramData' {
        $acl = New-TestOwnerAcl -UsersRights ([System.Security.AccessControl.FileSystemRights]::FullControl) `
            -InheritanceFlags ([System.Security.AccessControl.InheritanceFlags]::ContainerInherit) `
            -PropagationFlags ([System.Security.AccessControl.PropagationFlags]::InheritOnly)
        Mock Get-Acl { $acl }
        { Assert-MpSafeProgramDataParentAcl -Path $script:CachePaths.ProgramData } | Should -Throw '*unsafe*'
    }

    It 'accepts the standard inherit-only CREATOR OWNER GenericAll ACE and trusted FullControl' {
        $acl = New-Object System.Security.AccessControl.DirectorySecurity
        # Match the relevant stock ProgramData SDDL shape: CREATOR OWNER OI/CI/IO GenericAll plus
        # an applicable trusted Administrators FullControl ACE.
        $acl.SetSecurityDescriptorSddlForm('O:SYD:(A;OICIIO;GA;;;CO)(A;;FA;;;BA)')
        Mock Get-Acl { $acl }
        { Assert-MpSafeProgramDataParentAcl -Path $script:CachePaths.ProgramData } | Should -Not -Throw
    }

    It 'rejects Users DeleteChild on an existing vendor before its DACL is rewritten' {
        $acl = New-TestOwnerAcl -OwnerSid 'S-1-5-32-544' `
            -UsersRights ([System.Security.AccessControl.FileSystemRights]::DeleteSubdirectoriesAndFiles)
        Mock Test-Path { $true }
        Mock Get-Acl { $acl }
        Mock Assert-MpRegularPath { }
        Mock Assert-MpSafeProgramDataParentAcl { }
        Mock Assert-MpProtectedAcl { }
        Mock Set-Acl { }

        { Initialize-MpInstallerCache } | Should -Throw '*unsafe*'
        Should -Invoke Set-Acl -Times 0 -Exactly
    }

    It 'rejects child-propagating Users FullControl on an existing cache before its DACL is rewritten' {
        $safeVendorAcl = New-TestOwnerAcl -OwnerSid 'S-1-5-32-544' -BroadUsersWrite
        $hostileCacheAcl = New-TestOwnerAcl -OwnerSid 'S-1-5-32-544' `
            -UsersRights ([System.Security.AccessControl.FileSystemRights]::FullControl) `
            -InheritanceFlags ([System.Security.AccessControl.InheritanceFlags]::ObjectInherit) `
            -PropagationFlags ([System.Security.AccessControl.PropagationFlags]::InheritOnly)
        Mock Test-Path { $true }
        Mock Get-Acl {
            if ($LiteralPath -eq $script:CachePaths.Cache) { return $hostileCacheAcl }
            return $safeVendorAcl
        }
        Mock Assert-MpRegularPath { }
        Mock Assert-MpSafeProgramDataParentAcl { }
        Mock Assert-MpProtectedAcl { }
        Mock Set-Acl { }

        { Initialize-MpInstallerCache } | Should -Throw '*unsafe*'
        Should -Invoke Set-Acl -Times 1 -Exactly -ParameterFilter {
            $LiteralPath -eq $script:CachePaths.Vendor
        }
        Should -Invoke Set-Acl -Times 0 -Exactly -ParameterFilter {
            $LiteralPath -eq $script:CachePaths.Cache
        }
    }

    It 'rejects ordinary Users Write on an existing cache before its DACL is rewritten' {
        $safeVendorAcl = New-TestOwnerAcl -OwnerSid 'S-1-5-32-544' -BroadUsersWrite
        $hostileCacheAcl = New-TestOwnerAcl -OwnerSid 'S-1-5-32-544' -BroadUsersWrite
        Mock Test-Path { $true }
        Mock Get-Acl {
            if ($LiteralPath -eq $script:CachePaths.Cache) { return $hostileCacheAcl }
            return $safeVendorAcl
        }
        Mock Assert-MpRegularPath { }
        Mock Assert-MpSafeProgramDataParentAcl { }
        Mock Assert-MpProtectedAcl { }
        Mock Set-Acl { }

        { Initialize-MpInstallerCache } | Should -Throw '*unsafe*'
        Should -Invoke Set-Acl -Times 1 -Exactly -ParameterFilter {
            $LiteralPath -eq $script:CachePaths.Vendor
        }
        Should -Invoke Set-Acl -Times 0 -Exactly -ParameterFilter {
            $LiteralPath -eq $script:CachePaths.Cache
        }
    }

    It 'rejects raw inherit-only GENERIC_WRITE propagation on an existing cache' {
        $acl = New-Object System.Security.AccessControl.DirectorySecurity
        $acl.SetSecurityDescriptorSddlForm('O:BAD:(A;OICIIO;GW;;;BU)')
        Mock Get-Acl { $acl }
        { Assert-MpSafeExistingInstallerCacheAcl -Path $script:CachePaths.Cache } |
            Should -Throw '*unsafe mutation*'
    }

    It 'runs the ProgramData DACL guard in every full cache-chain recheck' {
        Mock Assert-MpRegularPath { }
        Mock Assert-MpTrustedInstallerOwner { }
        Mock Assert-MpSafeProgramDataParentAcl { }
        Mock Assert-MpProtectedAcl { }
        Assert-MpInstallerCacheChain -CacheRoot $script:CachePaths.Cache | Should -Not -BeNullOrEmpty
        Should -Invoke Assert-MpSafeProgramDataParentAcl -Times 1 -Exactly -ParameterFilter {
            $Path -eq $script:CachePaths.ProgramData
        }
    }

    It 'builds an exact protected directory ACL containing only SYSTEM and Builtin Administrators' {
        Mock Assert-MpRegularPath { }
        Mock Set-Acl { $script:cacheAcl = $AclObject }
        Mock Get-Acl { $script:cacheAcl }
        Set-MpInstallerCacheAcl -Path $script:CachePaths.Vendor
        $script:cacheAcl.AreAccessRulesProtected | Should -BeTrue
        $sids = @($script:cacheAcl.Access | ForEach-Object {
            $_.IdentityReference.Translate([System.Security.Principal.SecurityIdentifier]).Value
        } | Sort-Object -Unique)
        $sids | Should -Be @('S-1-5-18', 'S-1-5-32-544')
        @($script:cacheAcl.Access | Where-Object { $_.FileSystemRights -notmatch 'FullControl' }).Count | Should -Be 0
        Should -Invoke -Exactly Get-Acl -Times 1
    }

    It 'secures a trusted-owner but broadly writable vendor before inspecting or creating its cache child' {
        $script:cacheOrder = New-Object System.Collections.Generic.List[string]
        $trustedBroadAcl = New-TestOwnerAcl -OwnerSid 'S-1-5-32-544' -BroadUsersWrite
        $safeCacheAcl = New-TestOwnerAcl -OwnerSid 'S-1-5-32-544' `
            -UsersRights ([System.Security.AccessControl.FileSystemRights]::ReadAndExecute) `
            -InheritanceFlags ([System.Security.AccessControl.InheritanceFlags]'ContainerInherit, ObjectInherit')
        Mock Test-Path {
            $script:cacheOrder.Add(('inspect:' + $LiteralPath))
            return $true
        }
        Mock Get-Acl {
            if ($LiteralPath -eq $script:CachePaths.Cache) { return $safeCacheAcl }
            return $trustedBroadAcl
        }
        Mock Assert-MpRegularPath { }
        Mock Assert-MpProtectedAcl { }
        Mock Assert-MpInstallerCacheChain {
            $script:cacheOrder.Add('full-chain-recheck')
            return $script:CachePaths
        }
        Mock Set-MpInstallerCacheAcl {
            $script:cacheOrder.Add(('protect:' + $Path))
        }

        Initialize-MpInstallerCache | Should -Be $script:CachePaths.Cache

        $vendorProtect = $script:cacheOrder.IndexOf(('protect:' + $script:CachePaths.Vendor))
        $cacheInspect = $script:cacheOrder.IndexOf(('inspect:' + $script:CachePaths.Cache))
        $vendorProtect | Should -BeGreaterThan -1
        $cacheInspect | Should -BeGreaterThan $vendorProtect
        $script:cacheOrder[$script:cacheOrder.Count - 1] | Should -Be 'full-chain-recheck'
    }

    It 'refuses a preplanted user-owned cache after securing the trusted vendor and never takes its ACL' {
        Mock Test-Path { $true }
        Mock Assert-MpRegularPath { }
        Mock Assert-MpProtectedAcl { }
        Mock Assert-MpInstallerCacheChain { return $script:CachePaths }
        Mock Assert-MpSafeProgramDataParentAcl { }
        Mock Assert-MpSafeExistingVendorAcl { }
        Mock Assert-MpSafeExistingInstallerCacheAcl { }
        Mock Assert-MpTrustedInstallerOwner {
            if ($Path -eq $script:CachePaths.Cache) { throw 'test user-owned cache' }
        }
        Mock Set-MpInstallerCacheAcl { }

        { Initialize-MpInstallerCache } | Should -Throw '*user-owned cache*'
        Should -Invoke Set-MpInstallerCacheAcl -Times 1 -Exactly -ParameterFilter {
            $Path -eq $script:CachePaths.Vendor
        }
        Should -Invoke Set-MpInstallerCacheAcl -Times 0 -Exactly -ParameterFilter {
            $Path -eq $script:CachePaths.Cache
        }
    }

    It 'protects both newly created directories and passes the post-protection full-chain recheck' {
        $script:protectedDirectories = @{}
        Mock Test-Path { $false }
        Mock New-Item { }
        Mock Assert-MpRegularPath { }
        Mock Assert-MpTrustedInstallerOwner { }
        Mock Assert-MpSafeProgramDataParentAcl { }
        Mock Set-MpInstallerCacheAcl { $script:protectedDirectories[$Path] = $true }
        Mock Assert-MpProtectedAcl {
            if (-not $script:protectedDirectories.ContainsKey($Path)) {
                throw ('directory was not protected: ' + $Path)
            }
        }

        Initialize-MpInstallerCache | Should -Be $script:CachePaths.Cache
        $script:protectedDirectories.ContainsKey($script:CachePaths.Vendor) | Should -BeTrue
        $script:protectedDirectories.ContainsKey($script:CachePaths.Cache) | Should -BeTrue
        Should -Invoke Assert-MpProtectedAcl -ParameterFilter {
            $Path -eq $script:CachePaths.Vendor
        }
        Should -Invoke Assert-MpProtectedAcl -ParameterFilter {
            $Path -eq $script:CachePaths.Cache
        }
    }

    It 'protects a retained MSI with only SYSTEM and Builtin Administrators' {
        Mock Assert-MpRegularPath { }
        Mock Set-Acl { $script:fileAcl = $AclObject }
        Mock Get-Acl { $script:fileAcl }
        Set-MpInstallerFileAcl -Path 'C:\ProgramData\8WestIT\InstallerCache\milepost-agent-test.msi'
        $script:fileAcl.AreAccessRulesProtected | Should -BeTrue
        $sids = @($script:fileAcl.Access | ForEach-Object {
            $_.IdentityReference.Translate([System.Security.Principal.SecurityIdentifier]).Value
        } | Sort-Object -Unique)
        $sids | Should -Be @('S-1-5-18', 'S-1-5-32-544')
        @($script:fileAcl.Access | Where-Object { $_.FileSystemRights -notmatch 'FullControl' }).Count | Should -Be 0
        Should -Invoke -Exactly Get-Acl -Times 1
    }

    It 'fails closed when ACL read-back does not match the protected descriptor' {
        $badAcl = New-Object System.Security.AccessControl.DirectorySecurity
        $badAcl.SetAccessRuleProtection($false, $false)
        Mock Assert-MpRegularPath { }
        Mock Set-Acl { }
        Mock Get-Acl { $badAcl }
        { Set-MpInstallerCacheAcl -Path 'C:\ProgramData\8WestIT\InstallerCache' } |
            Should -Throw '*still inherits*'
    }

    It 'uses a fresh secret-free hash-plus-random MSI filename and protected ACL on both sides of promotion' {
        $suffix = ('c' * 32)
        Mock Assert-MpInstallerCacheChain { return $script:CachePaths }
        Mock Assert-MpRegularPath { }
        Mock Get-MpRandomInstallerCacheSuffix { $suffix }
        Mock Move-MpFileNoReplace { }
        Mock Set-MpInstallerFileAcl { }
        Mock Assert-MpProtectedAcl { }
        Mock Get-MpFileLength { 2048 }
        Mock Get-MpFileSha256 { $script:Sha }
        $path = Publish-MpVerifiedInstaller -StagingPath $script:StagingPath `
            -CacheRoot $script:CachePaths.Cache -Sha256 $script:Sha -Bytes 2048
        $script:ExpectedFinalPath = $path
        $path | Should -Be (Join-Path $script:CachePaths.Cache `
            ('milepost-agent-' + $script:Sha + '-' + $suffix + '.msi'))
        $path | Should -Not -Match ([regex]::Escape($script:Key))
        $path | Should -Not -Match ([regex]::Escape($script:Ticket))
        Should -Invoke Assert-MpInstallerCacheChain -Times 2 -Exactly
        Should -Invoke Move-MpFileNoReplace -Times 1 -Exactly -ParameterFilter {
            $Source -eq $script:StagingPath -and $Destination -eq $script:ExpectedFinalPath
        }
        Should -Invoke Set-MpInstallerFileAcl -Times 1 -Exactly -ParameterFilter {
            $Path -eq $script:StagingPath
        }
        Should -Invoke Assert-MpProtectedAcl -Times 1 -Exactly -ParameterFilter {
            $Path -eq $script:StagingPath -and $ExpectedType -eq 'File'
        }
        Should -Invoke Assert-MpProtectedAcl -Times 1 -Exactly -ParameterFilter {
            $Path -eq $script:ExpectedFinalPath -and $ExpectedType -eq 'File'
        }
    }

    It 'never probes or adopts a pre-existing deterministic hash filename' {
        $suffix = ('d' * 32)
        $legacyPath = Join-Path $script:CachePaths.Cache ('milepost-agent-' + $script:Sha + '.msi')
        Mock Test-Path { throw ('must not probe old final: ' + $LiteralPath) }
        Mock Assert-MpInstallerCacheChain { return $script:CachePaths }
        Mock Assert-MpRegularPath { }
        Mock Get-MpRandomInstallerCacheSuffix { $suffix }
        Mock Move-MpFileNoReplace { }
        Mock Set-MpInstallerFileAcl { }
        Mock Assert-MpProtectedAcl { }
        Mock Get-MpFileLength { 2048 }
        Mock Get-MpFileSha256 { $script:Sha }

        $path = Publish-MpVerifiedInstaller -StagingPath $script:StagingPath `
            -CacheRoot $script:CachePaths.Cache -Sha256 $script:Sha -Bytes 2048
        $path | Should -Not -Be $legacyPath
        $path | Should -Match ('-' + $suffix + '\.msi$')
        Should -Invoke Test-Path -Times 0 -Exactly
        Should -Invoke Move-MpFileNoReplace -Times 1 -Exactly
    }

    It 'creates a different retained source name on every publish' {
        $script:suffixes = [System.Collections.Generic.Queue[string]]::new()
        $script:suffixes.Enqueue(('c' * 32))
        $script:suffixes.Enqueue(('d' * 32))
        Mock Assert-MpInstallerCacheChain { return $script:CachePaths }
        Mock Assert-MpRegularPath { }
        Mock Get-MpRandomInstallerCacheSuffix { $script:suffixes.Dequeue() }
        Mock Move-MpFileNoReplace { }
        Mock Set-MpInstallerFileAcl { }
        Mock Assert-MpProtectedAcl { }
        Mock Get-MpFileLength { 2048 }
        Mock Get-MpFileSha256 { $script:Sha }

        $first = Publish-MpVerifiedInstaller -StagingPath $script:StagingPath `
            -CacheRoot $script:CachePaths.Cache -Sha256 $script:Sha -Bytes 2048
        $second = Publish-MpVerifiedInstaller -StagingPath $script:StagingPath `
            -CacheRoot $script:CachePaths.Cache -Sha256 $script:Sha -Bytes 2048
        $first | Should -Not -Be $second
        Should -Invoke Move-MpFileNoReplace -Times 2 -Exactly
    }

    It 'protects staging first and fails closed when no-replace promotion collides' {
        Mock Assert-MpInstallerCacheChain { return $script:CachePaths }
        Mock Assert-MpRegularPath { }
        Mock Get-MpRandomInstallerCacheSuffix { ('c' * 32) }
        Mock Set-MpInstallerFileAcl { }
        Mock Assert-MpProtectedAcl { }
        Mock Move-MpFileNoReplace { throw 'simulated destination collision' }
        Mock Get-MpFileLength { 2048 }

        { Publish-MpVerifiedInstaller -StagingPath $script:StagingPath `
            -CacheRoot $script:CachePaths.Cache -Sha256 $script:Sha -Bytes 2048 } |
            Should -Throw '*collision*'
        Should -Invoke Set-MpInstallerFileAcl -Times 1 -Exactly -ParameterFilter {
            $Path -eq $script:StagingPath
        }
        Should -Invoke Assert-MpProtectedAcl -Times 1 -Exactly -ParameterFilter {
            $Path -eq $script:StagingPath
        }
        Should -Invoke Move-MpFileNoReplace -Times 1 -Exactly
        Should -Invoke Get-MpFileLength -Times 0 -Exactly
    }

    It 'uses the framework no-replace file move and a cryptographically strong random suffix' {
        $moveSource = (Get-Command Move-MpFileNoReplace).ScriptBlock.ToString()
        $suffixSource = (Get-Command Get-MpRandomInstallerCacheSuffix).ScriptBlock.ToString()
        $moveSource | Should -Match '\[IO\.File\]::Move'
        $moveSource | Should -Not -Match '(?i)-Force|File\.Replace'
        $suffixSource | Should -Match 'RandomNumberGenerator'
        $suffixSource | Should -Match 'GetBytes'
        $firstSuffix = Get-MpRandomInstallerCacheSuffix
        $secondSuffix = Get-MpRandomInstallerCacheSuffix
        $firstSuffix | Should -Match '^[a-f0-9]{32}$'
        $secondSuffix | Should -Match '^[a-f0-9]{32}$'
        $firstSuffix | Should -Not -Be $secondSuffix
    }

    It 'fails closed when promoted bytes do not match after the no-replace move' {
        Mock Assert-MpInstallerCacheChain { return $script:CachePaths }
        Mock Assert-MpRegularPath { }
        Mock Get-MpRandomInstallerCacheSuffix { ('c' * 32) }
        Mock Move-MpFileNoReplace { }
        Mock Set-MpInstallerFileAcl { }
        Mock Assert-MpProtectedAcl { }
        Mock Get-MpFileLength { 99 }
        Mock Get-MpFileSha256 { ('e' * 64) }
        { Publish-MpVerifiedInstaller -StagingPath $script:StagingPath `
            -CacheRoot $script:CachePaths.Cache -Sha256 $script:Sha -Bytes 2048 } |
            Should -Throw '*promotion verification failed*'
        Should -Invoke Move-MpFileNoReplace -Times 1 -Exactly
    }

    It 'revalidates the full chain, exact final file ACL, hash, and required signature before install' {
        $authenticode = [pscustomobject]@{
            required = $true
            expected_publisher = '8 West IT, LLC'
            allowed_thumbprints = @(('C' * 40))
        }
        $msi = Join-Path $script:CachePaths.Cache `
            ('milepost-agent-' + $script:Sha + '-' + ('c' * 32) + '.msi')
        Mock Assert-MpInstallerCacheChain { return $script:CachePaths }
        Mock Assert-MpRegularPath { }
        Mock Assert-MpProtectedAcl { }
        Mock Get-MpFileLength { 2048 }
        Mock Get-MpFileSha256 { $script:Sha }
        Mock Get-MpAuthenticode {
            [pscustomobject]@{
                Status = 'Valid'
                SignerCertificate = [pscustomobject]@{ Subject = 'CN=8 West IT, LLC'; Thumbprint = ('C' * 40) }
            }
        }

        { Assert-MpCachedInstallerReady -MsiPath $msi -CacheRoot $script:CachePaths.Cache `
            -Sha256 $script:Sha -Bytes 2048 -Authenticode $authenticode } | Should -Not -Throw
        Should -Invoke Assert-MpInstallerCacheChain -Times 2 -Exactly
        Should -Invoke Assert-MpProtectedAcl -Times 1 -Exactly -ParameterFilter {
            $Path -eq $msi -and $ExpectedType -eq 'File'
        }
        Should -Invoke Get-MpFileLength -Times 1 -Exactly
        Should -Invoke Get-MpFileSha256 -Times 1 -Exactly
        Should -Invoke Get-MpAuthenticode -Times 1 -Exactly
    }

    It 'rejects deterministic, wrong-hash, and nested paths before pre-execution file access' {
        $authenticode = [pscustomobject]@{ required = $false; expected_publisher = ''; allowed_thumbprints = @() }
        $invalidPaths = @(
            (Join-Path $script:CachePaths.Cache ('milepost-agent-' + $script:Sha + '.msi')),
            (Join-Path $script:CachePaths.Cache ('milepost-agent-' + ('e' * 64) + '-' + ('c' * 32) + '.msi')),
            (Join-Path (Join-Path $script:CachePaths.Cache 'nested') `
                ('milepost-agent-' + $script:Sha + '-' + ('c' * 32) + '.msi'))
        )
        Mock Assert-MpInstallerCacheChain { return $script:CachePaths }
        Mock Assert-MpRegularPath { }
        Mock Assert-MpProtectedAcl { }

        foreach ($invalid in $invalidPaths) {
            { Assert-MpCachedInstallerReady -MsiPath $invalid -CacheRoot $script:CachePaths.Cache `
                -Sha256 $script:Sha -Bytes 2048 -Authenticode $authenticode } |
                Should -Throw '*exact promoted direct child*'
        }
        Should -Invoke Assert-MpRegularPath -Times 0 -Exactly
        Should -Invoke Assert-MpProtectedAcl -Times 0 -Exactly
    }

    It 'fails final pre-execution validation if cached bytes changed' {
        $authenticode = [pscustomobject]@{ required = $false; expected_publisher = ''; allowed_thumbprints = @() }
        $msi = Join-Path $script:CachePaths.Cache `
            ('milepost-agent-' + $script:Sha + '-' + ('c' * 32) + '.msi')
        Mock Assert-MpInstallerCacheChain { return $script:CachePaths }
        Mock Assert-MpRegularPath { }
        Mock Assert-MpProtectedAcl { }
        Mock Get-MpFileLength { 2048 }
        Mock Get-MpFileSha256 { ('e' * 64) }

        { Assert-MpCachedInstallerReady -MsiPath $msi -CacheRoot $script:CachePaths.Cache `
            -Sha256 $script:Sha -Bytes 2048 -Authenticode $authenticode } | Should -Throw '*changed*'
        Should -Invoke Assert-MpInstallerCacheChain -Times 1 -Exactly
    }
}

Describe 'Read-only Avast preflight' {
    It 'classifies Avast and CloudCare names without changing security settings' {
        Test-MpAvastPresent -Names @('Microsoft Defender Antivirus', 'Avast Business Antivirus') | Should -BeTrue
        Test-MpAvastPresent -Names @('CloudCare Agent') | Should -BeTrue
        Test-MpAvastPresent -Names @('Microsoft Defender Antivirus') | Should -BeFalse
    }
}

Describe 'End-to-end install flow (all seams mocked)' {
    BeforeEach {
        Mock New-Item { }
        Mock Assert-MpRegularPath { }
        Mock Assert-MpInstallerCacheChain { return $script:CachePaths }
        Mock Get-MpSecurityProductNames { @() }
        Mock Initialize-MpInstallerCache { 'C:\ProgramData\8WestIT\InstallerCache' }
        Mock Invoke-MpManifestRequest { New-Manifest }
        Mock Invoke-MpArtifactDownload { }
        Mock Get-MpFileLength { 2048 }
        Mock Get-MpFileSha256 { $script:Sha }
        Mock Get-MpAuthenticode { [pscustomobject]@{ Status = 'Valid'; SignerCertificate = [pscustomobject]@{ Subject = 'CN=8 West IT, LLC'; Thumbprint = ('C' * 40) } } }
        Mock Publish-MpVerifiedInstaller { $script:PromotedPath }
        Mock Assert-MpCachedInstallerReady { }
        Mock Invoke-MpInstaller { 0 }
        Mock Remove-MpPath { }
    }

    It 'requests the manifest with the ticket and downloads via the Authorization header (no query creds)' {
        Invoke-MilepostImmutableInstall -PortalBaseUrl $script:Portal -Ticket $script:Ticket
        Should -Invoke -Exactly -CommandName Invoke-MpManifestRequest -Times 1 -ParameterFilter { $Ticket -eq $script:Ticket -and $Url -eq "$script:Portal/installer_manifest.php" }
        Should -Invoke -Exactly -CommandName Invoke-MpArtifactDownload -Times 1 -ParameterFilter { $Ticket -eq $script:Ticket -and $Url -eq "$script:Portal/installer_artifact.php" -and $Url -notmatch '\?' }
    }

    It 'installs and cleans up on the happy path' {
        Invoke-MilepostImmutableInstall -PortalBaseUrl $script:Portal -Ticket $script:Ticket
        Should -Invoke -Exactly -CommandName Publish-MpVerifiedInstaller -Times 1 -ParameterFilter {
            $Sha256 -eq $script:Sha -and $Bytes -eq 2048
        }
        Should -Invoke -Exactly -CommandName Invoke-MpInstaller -Times 1 -ParameterFilter {
            $MsiPath -like 'C:\ProgramData\8WestIT\InstallerCache\*.msi' -and
            $EnrollKey -eq $script:Key -and $PortalUrl -eq $script:Portal
        }
        Should -Invoke -Exactly -CommandName Assert-MpCachedInstallerReady -Times 1 -ParameterFilter {
            $MsiPath -like 'C:\ProgramData\8WestIT\InstallerCache\*.msi' -and
            $CacheRoot -eq 'C:\ProgramData\8WestIT\InstallerCache' -and
            $Sha256 -eq $script:Sha -and $Bytes -eq 2048
        }
        Should -Invoke -Exactly -CommandName Remove-MpPath -Times 1
    }

    It 'runs final cache revalidation immediately before launching msiexec' {
        $script:preInstallOrder = New-Object System.Collections.Generic.List[string]
        Mock Assert-MpCachedInstallerReady { $script:preInstallOrder.Add('revalidate') }
        Mock Invoke-MpInstaller { $script:preInstallOrder.Add('msiexec'); return 0 }

        Invoke-MilepostImmutableInstall -PortalBaseUrl $script:Portal -Ticket $script:Ticket

        $script:preInstallOrder | Should -Be @('revalidate', 'msiexec')
    }

    It 'does not launch msiexec when final cache revalidation fails' {
        Mock Assert-MpCachedInstallerReady { throw 'test final cache revalidation failure' }
        { Invoke-MilepostImmutableInstall -PortalBaseUrl $script:Portal -Ticket $script:Ticket } |
            Should -Throw '*final cache revalidation failure*'
        Should -Invoke -Exactly -CommandName Invoke-MpInstaller -Times 0
        Should -Invoke -Exactly -CommandName Remove-MpPath -Times 1
    }

    It 'stops hostile cache adoption before ACL rewrite, publish, or installer launch' {
        Mock Initialize-MpInstallerCache { throw 'test hostile installer cache ACL' }
        Mock Set-Acl { }

        { Invoke-MilepostImmutableInstall -PortalBaseUrl $script:Portal -Ticket $script:Ticket } |
            Should -Throw '*hostile installer cache*'
        Should -Invoke -Exactly -CommandName Set-Acl -Times 0
        Should -Invoke -Exactly -CommandName Publish-MpVerifiedInstaller -Times 0
        Should -Invoke -Exactly -CommandName Assert-MpCachedInstallerReady -Times 0
        Should -Invoke -Exactly -CommandName Invoke-MpInstaller -Times 0
    }

    It 'does not validate or launch when existing hash-entry adoption fails' {
        Mock Publish-MpVerifiedInstaller { throw 'test unsafe existing hash entry' }

        { Invoke-MilepostImmutableInstall -PortalBaseUrl $script:Portal -Ticket $script:Ticket } |
            Should -Throw '*unsafe existing hash entry*'
        Should -Invoke -Exactly -CommandName Assert-MpCachedInstallerReady -Times 0
        Should -Invoke -Exactly -CommandName Invoke-MpInstaller -Times 0
        Should -Invoke -Exactly -CommandName Remove-MpPath -Times 1
    }

    It 'warns when Avast is detected but never attempts to modify it' {
        Mock Get-MpSecurityProductNames { @('Avast Business Antivirus') }
        $out = Invoke-MilepostImmutableInstall -PortalBaseUrl $script:Portal -Ticket $script:Ticket 3>&1 | Out-String
        $out | Should -Match 'Avast/CloudCare was detected'
        Should -Invoke -Exactly -CommandName Invoke-MpInstaller -Times 1
    }

    It 'treats exit code 3010 (reboot required) as success' {
        Mock Invoke-MpInstaller { 3010 }
        { Invoke-MilepostImmutableInstall -PortalBaseUrl $script:Portal -Ticket $script:Ticket } | Should -Not -Throw
        Should -Invoke -Exactly -CommandName Remove-MpPath -Times 1
    }

    It 'fails on a non-zero, non-3010 installer exit code and still cleans up' {
        Mock Invoke-MpInstaller { 1603 }
        { Invoke-MilepostImmutableInstall -PortalBaseUrl $script:Portal -Ticket $script:Ticket } | Should -Throw
        Should -Invoke -Exactly -CommandName Remove-MpPath -Times 1
    }

    It 'fails closed on a size mismatch and cleans up' {
        Mock Get-MpFileLength { 999 }
        { Invoke-MilepostImmutableInstall -PortalBaseUrl $script:Portal -Ticket $script:Ticket } | Should -Throw
        Should -Invoke -Exactly -CommandName Invoke-MpInstaller -Times 0
        Should -Invoke -Exactly -CommandName Remove-MpPath -Times 1
    }

    It 'fails closed on a SHA-256 mismatch and cleans up' {
        Mock Get-MpFileSha256 { ('e' * 64) }
        { Invoke-MilepostImmutableInstall -PortalBaseUrl $script:Portal -Ticket $script:Ticket } | Should -Throw
        Should -Invoke -Exactly -CommandName Invoke-MpInstaller -Times 0
        Should -Invoke -Exactly -CommandName Remove-MpPath -Times 1
    }

    It 'skips Authenticode when policy does not require it' {
        Mock Invoke-MpManifestRequest { New-Manifest @{ authenticode = [pscustomobject]@{ required = $false; expected_publisher = ''; allowed_thumbprints = @() } } }
        Invoke-MilepostImmutableInstall -PortalBaseUrl $script:Portal -Ticket $script:Ticket
        Should -Invoke -Exactly -CommandName Get-MpAuthenticode -Times 0
        Should -Invoke -Exactly -CommandName Invoke-MpInstaller -Times 1
    }

    It 'enforces Authenticode when required and installs on a valid signature' {
        Mock Invoke-MpManifestRequest { New-Manifest @{ authenticode = [pscustomobject]@{ required = $true; expected_publisher = '8 West IT, LLC'; allowed_thumbprints = @(('C' * 40)) } } }
        Invoke-MilepostImmutableInstall -PortalBaseUrl $script:Portal -Ticket $script:Ticket
        Should -Invoke -Exactly -CommandName Get-MpAuthenticode -Times 1
        Should -Invoke -Exactly -CommandName Invoke-MpInstaller -Times 1
    }

    It 'fails closed when required Authenticode is invalid and does not install (but still cleans up)' {
        # Complete policy (valid allow-list) so the manifest PASSES validation and we reach the download +
        # signature check; the signature is then invalid, so we throw INSIDE the try and still clean up.
        Mock Invoke-MpManifestRequest { New-Manifest @{ authenticode = [pscustomobject]@{ required = $true; expected_publisher = '8 West IT, LLC'; allowed_thumbprints = @(('C' * 40)) } } }
        Mock Get-MpAuthenticode { [pscustomobject]@{ Status = 'HashMismatch'; SignerCertificate = $null } }
        { Invoke-MilepostImmutableInstall -PortalBaseUrl $script:Portal -Ticket $script:Ticket } | Should -Throw
        Should -Invoke -Exactly -CommandName Invoke-MpInstaller -Times 0
        Should -Invoke -Exactly -CommandName Remove-MpPath -Times 1
    }

    It 'fails closed on a manifest that does not validate' {
        Mock Invoke-MpManifestRequest { New-Manifest @{ artifact_url = 'https://evil.example/installer_artifact.php' } }
        { Invoke-MilepostImmutableInstall -PortalBaseUrl $script:Portal -Ticket $script:Ticket } | Should -Throw
        Should -Invoke -Exactly -CommandName Invoke-MpArtifactDownload -Times 0
    }

    It 'never prints the enrollment key or the ticket' {
        $out = Invoke-MilepostImmutableInstall -PortalBaseUrl $script:Portal -Ticket $script:Ticket *>&1 | Out-String
        $out | Should -Not -Match ([regex]::Escape($script:Key))
        $out | Should -Not -Match ([regex]::Escape($script:Ticket))
    }
}
