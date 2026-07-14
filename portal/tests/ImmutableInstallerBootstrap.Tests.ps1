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

Describe 'End-to-end install flow (all seams mocked)' {
    BeforeEach {
        Mock New-Item { }
        Mock Invoke-MpManifestRequest { New-Manifest }
        Mock Invoke-MpArtifactDownload { }
        Mock Get-MpFileLength { 2048 }
        Mock Get-MpFileSha256 { $script:Sha }
        Mock Get-MpAuthenticode { [pscustomobject]@{ Status = 'Valid'; SignerCertificate = [pscustomobject]@{ Subject = 'CN=8 West IT, LLC'; Thumbprint = ('C' * 40) } } }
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
        Should -Invoke -Exactly -CommandName Invoke-MpInstaller -Times 1 -ParameterFilter { $EnrollKey -eq $script:Key -and $PortalUrl -eq $script:Portal }
        Should -Invoke -Exactly -CommandName Remove-MpPath -Times 1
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
