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

    function New-PackageManifest {
        $m = New-Manifest @{ authenticode=[pscustomobject]@{ required=$true; expected_publisher='8 West IT, LLC'; allowed_thumbprints=@(('C'*40)) } }
        $p = [pscustomobject]@{ schema='milepost.windows-packages.v1'; layout='modular'; variant='lite'; catalog_sha256=('a'*64); source_commit=('f'*40); bytes=2048
            versions=[pscustomobject]@{ agent='1.26.19'; msi='1.26.19.0'; companion='0.1.14'; executor='0.160.1' }
            features=[pscustomobject]@{ included=@('agent','westy','execution');agent_exe_sha256=('b'*64);companion_exe_sha256=('c'*64);executor_sha256=('d'*64);source_inventory_sha256=('e'*64) }
            payloads=@([pscustomobject]@{module='execution';filename='milepost-execution.cab';bytes=2048;sha256=$script:Sha;url=''}) }
        $p.payloads[0].url = Get-MpPackageUrl -Base $script:Portal -Package $p -Module execution
        $m | Add-Member -NotePropertyName package -NotePropertyValue $p
        $m.artifact_url = Get-MpPackageUrl -Base $script:Portal -Package $p -Module core
        return $m
    }
}

Describe 'Modular package manifest and signed media binding' {
    It 'accepts exactly the included runtime and a same-origin pinned candidate' {
        Test-MpManifest -Manifest (New-PackageManifest) -PortalBaseUrl $script:Portal | Should -BeTrue
    }
    It 'rejects a module from another origin, variant or release' {
        foreach ($url in @('https://other.example/cab', ($script:Portal+'/installer_artifact.php?catalog='+('f'*64)+'&layout=modular&variant=lite&module=execution'))) {
            $m=New-PackageManifest; $m.package.payloads[0].url=$url
            Test-MpManifest -Manifest $m -PortalBaseUrl $script:Portal | Should -BeFalse
        }
    }
    It 'rejects path traversal, duplicate modules, version skew and omitted Westy' {
        $m=New-PackageManifest; $m.package.payloads[0].filename='../execution.cab'
        Test-MpManifest -Manifest $m -PortalBaseUrl $script:Portal | Should -BeFalse
        $m=New-PackageManifest; $m.package.payloads+=@($m.package.payloads[0])
        Test-MpManifest -Manifest $m -PortalBaseUrl $script:Portal | Should -BeFalse
        $m=New-PackageManifest; $m.package.versions.msi='1.26.18.0'
        Test-MpManifest -Manifest $m -PortalBaseUrl $script:Portal | Should -BeFalse
        $m=New-PackageManifest; $m.package.features.included=@('agent')
        Test-MpManifest -Manifest $m -PortalBaseUrl $script:Portal | Should -BeFalse
    }
    It 'requires Authenticode for every modular plan' {
        $m=New-PackageManifest; $m.authenticode.required=$false
        Test-MpManifest -Manifest $m -PortalBaseUrl $script:Portal | Should -BeFalse
    }
    It 'compares cabinet and feature hashes to metadata sealed in the MSI' {
        $script:SealedManifest=New-PackageManifest
        Mock Get-MpPackageProperty {
            switch($Name) {
                MP_PACKAGE_SOURCE { $script:SealedManifest.package.source_commit }
                MP_PACKAGE_FEATURES { $script:SealedManifest.package.features | ConvertTo-Json -Depth 5 -Compress }
                MP_PACKAGE_VERSIONS { $script:SealedManifest.package.versions | ConvertTo-Json -Depth 5 -Compress }
                MP_PACKAGE_LAYOUT { 'modular-v1' }
                ProductVersion { $script:SealedManifest.package.versions.msi }
                MP_PACKAGE_PAYLOADS { ConvertTo-Json -InputObject @($script:SealedManifest.package.payloads) -Depth 5 -Compress }
            }
        }
        { Assert-MpPackageSeal -MsiPath 'C:\synthetic\core.msi' -Package $script:SealedManifest.package } | Should -Not -Throw
        $different=New-PackageManifest; $different.package.payloads[0].sha256=('f'*64)
        { Assert-MpPackageSeal -MsiPath 'C:\synthetic\core.msi' -Package $different.package } | Should -Throw '*payload mismatch*'
        $different=New-PackageManifest; $different.package.versions.companion='0.1.99'
        { Assert-MpPackageSeal -MsiPath 'C:\synthetic\core.msi' -Package $different.package } | Should -Throw '*version mismatch*'
    }
    It 'verifies both Full cabinets from signed JSON and rejects a changed second cabinet' {
        $script:SealedManifest = New-PackageManifest
        $script:SealedManifest.variant = 'full'
        $script:SealedManifest.package.variant = 'full'
        $script:SealedManifest.package.payloads += [pscustomobject]@{
            module = 'remote'; filename = 'milepost-remote.cab'; bytes = 4096
            sha256 = ('2' * 64); url = ''
        }
        $script:SealedManifest.package.payloads[1].url = Get-MpPackageUrl -Base $script:Portal `
            -Package $script:SealedManifest.package -Module remote
        Mock Get-MpPackageProperty {
            switch ($Name) {
                MP_PACKAGE_SOURCE { $script:SealedManifest.package.source_commit }
                MP_PACKAGE_FEATURES { $script:SealedManifest.package.features | ConvertTo-Json -Depth 5 -Compress }
                MP_PACKAGE_VERSIONS { $script:SealedManifest.package.versions | ConvertTo-Json -Depth 5 -Compress }
                MP_PACKAGE_LAYOUT { 'modular-v1' }
                ProductVersion { $script:SealedManifest.package.versions.msi }
                MP_PACKAGE_PAYLOADS { ConvertTo-Json -InputObject @($script:SealedManifest.package.payloads) -Depth 5 -Compress }
            }
        }

        { Assert-MpPackageSeal -MsiPath 'C:\synthetic\full.msi' -Package $script:SealedManifest.package } |
            Should -Not -Throw
        $different = $script:SealedManifest | ConvertTo-Json -Depth 10 | ConvertFrom-Json
        $different.package.payloads[1].sha256 = ('3' * 64)
        { Assert-MpPackageSeal -MsiPath 'C:\synthetic\full.msi' -Package $different.package } |
            Should -Throw '*payload mismatch*'
        $different.package.payloads = @($different.package.payloads[0])
        { Assert-MpPackageSeal -MsiPath 'C:\synthetic\full.msi' -Package $different.package } |
            Should -Throw '*modules mismatch*'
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

Describe 'Safe manifest failure guidance' {
    It 'tells the operator to replace an expired or invalid downloaded installer after a 401' {
        $prior = $script:LAST_HTTP_STATUS
        try {
            $script:LAST_HTTP_STATUS = 401
            $text = Get-MpSafeFailureGuidance -Stage 'manifest_request'
            $text | Should -Match 'expired or invalid'
            $text | Should -Match 'within four hours'
            $text | Should -Not -Match ([regex]::Escape($script:Ticket))
        } finally {
            $script:LAST_HTTP_STATUS = $prior
        }
    }

    It 'uses connection guidance for a manifest failure without an HTTP refusal' {
        $prior = $script:LAST_HTTP_STATUS
        try {
            $script:LAST_HTTP_STATUS = 0
            Get-MpSafeFailureGuidance -Stage 'manifest_request' | Should -Match 'internet connection'
        } finally {
            $script:LAST_HTTP_STATUS = $prior
        }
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

Describe 'Windows Installer API invocation (no secret-bearing process command line)' {
    It 'passes exact in-memory properties to the MSI API and supports a path with spaces' {
        Mock Invoke-MpNativeInstaller {
            $script:capturedMsiPath = $MsiPath
            $script:capturedProperties = $PropertyValues
            return 0
        }
        $msi = 'C:\Temp Dir\has space\a.msi'
        $code = Invoke-MpInstaller -MsiPath $msi -EnrollKey $script:Key -PortalUrl $script:Portal
        $code | Should -Be 0
        $script:capturedMsiPath | Should -Be $msi
        $script:capturedProperties | Should -Be ('ENROLLKEY=' + $script:Key +
            ' PORTAL=' + $script:Portal + ' REBOOT=ReallySuppress MSIFASTINSTALL=7')
        Should -Invoke Invoke-MpNativeInstaller -Times 1 -Exactly
    }
    It 'returns the installer exit code verbatim' {
        Mock Invoke-MpNativeInstaller { 1603 }
        Invoke-MpInstaller -MsiPath 'C:\tmp\a.msi' -EnrollKey $script:Key -PortalUrl $script:Portal | Should -Be 1603
    }
    It 'contains no msiexec Start-Process path or verbose MSI logging switch' {
        $source = Get-Content $script:Bootstrap -Raw
        $source | Should -Not -Match "Start-Process -FilePath 'msiexec.exe'"
        $source | Should -Not -Match '/l\*v'
        $source | Should -Match 'MsiInstallProduct'
    }
}

Describe 'Generated CMD renderer-pinned elevated handoff compatibility' {
    It 'executes the exact elevated source from one verified snapshot and rejects a post-hash replacement' {
        $deliverySource = Get-Content (Resolve-Path "$PSScriptRoot/../lib/installer_delivery.php") -Raw
        $deliverySource | Should -Not -Match '-ExecutionPolicy'
        $deliverySource | Should -Match 'Start-Process -FilePath \$trustedPs'
        $deliverySource | Should -Not -Match 'Start-Process -FilePath \$env:MP_CMD'
        $deliverySource | Should -Not -Match '--mp-elevated|:mp_elevated'

        $sourceMatch = [regex]::Match($deliverySource,
            "(?s)return <<<'MP_ELEVATED_POWERSHELL'\r?\n(?<body>.*?)\r?\nMP_ELEVATED_POWERSHELL;")
        $sourceMatch.Success | Should -BeTrue
        $elevatedSource = $sourceMatch.Groups['body'].Value
        $elevatedSource | Should -Match '\[IO\.FileShare\]::Read'
        $elevatedSource | Should -Match 'ComputeHash\(\$bytes\)'
        $elevatedSource | Should -Match 'ComputeHash\(\$bytes,\$payloadOffset,\$payloadLength\)'
        $elevatedSource | Should -Match '\$payloadText=\[Text\.Encoding\]::UTF8\.GetString\(\$bytes,\$payloadOffset,\$payloadLength\)'

        $benignScript = "param([string]`$PortalBaseUrl,[string]`$Ticket)`nexit 37`n"
        $script64 = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($benignScript))
        $portal64 = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes('https://support.example.test'))
        $ticket64 = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes('benign.test-ticket'))
        $cmdPath = Join-Path ([IO.Path]::GetTempPath()) ('mp-handoff-' + [guid]::NewGuid().ToString('N') + '.cmd')
        $cmdText = @(
            '@echo off',
            'exit /b 0',
            ('::MP_PORTAL_B64:' + $portal64),
            ('::MP_TICKET_B64:' + $ticket64),
            ('::MP_SCRIPT_B64:' + $script64)
        ) -join "`r`n"

        try {
            [IO.File]::WriteAllText($cmdPath, $cmdText + "`r`n", [Text.Encoding]::ASCII)
            $snapshot = [IO.File]::ReadAllBytes($cmdPath)
            $hasher = [Security.Cryptography.SHA256]::Create()
            try {
                $expectFile = ([BitConverter]::ToString($hasher.ComputeHash($snapshot))).Replace('-', '').ToLowerInvariant()
            } finally {
                $hasher.Dispose()
            }
            $lineEnd = [Array]::IndexOf($snapshot, [byte]10)
            $payloadOffset = $lineEnd + 1
            $hasher = [Security.Cryptography.SHA256]::Create()
            try {
                $expectPayload = ([BitConverter]::ToString(
                    $hasher.ComputeHash($snapshot, $payloadOffset, $snapshot.Length - $payloadOffset))).Replace('-', '').ToLowerInvariant()
            } finally {
                $hasher.Dispose()
            }
            $path64 = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($cmdPath))
            $child = $elevatedSource.Replace('__MP_SELF_B64__', $path64).
                Replace('__MP_EXPECT_FILE_SHA__', $expectFile).
                Replace('__MP_EXPECT_PAYLOAD_SHA__', $expectPayload)
            $child | Should -Not -Match '__MP_'
            $encodedChild = [Convert]::ToBase64String([Text.Encoding]::Unicode.GetBytes($child))
            $trustedPs = Join-Path ([Environment]::SystemDirectory) 'WindowsPowerShell\v1.0\powershell.exe'

            & $trustedPs -NoProfile -EncodedCommand $encodedChild
            $LASTEXITCODE | Should -Be 37

            # Model a same-user racer replacing the downloaded CMD after the unelevated snapshot/hash
            # but before the elevated process opens it. The old digest must reject the new bytes.
            [IO.File]::AppendAllText($cmdPath, "::MP_SCRIPT_B64:QQ==`r`n", [Text.Encoding]::ASCII)
            & $trustedPs -NoProfile -EncodedCommand $encodedChild
            $LASTEXITCODE | Should -Be 203
        } finally {
            Remove-Item -LiteralPath $cmdPath -Force -ErrorAction SilentlyContinue
        }
    }

    It 'runs the complete generated CMD through plain-command child handoff on an elevated disposable runner' -Skip:(-not $env:GITHUB_ACTIONS) {
        $identity = [Security.Principal.WindowsIdentity]::GetCurrent()
        $principal = New-Object Security.Principal.WindowsPrincipal($identity)
        $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator) |
            Should -BeTrue

        $deliverySource = Get-Content (Resolve-Path "$PSScriptRoot/../lib/installer_delivery.php") -Raw
        $elevatedMatch = [regex]::Match($deliverySource,
            "(?s)return <<<'MP_ELEVATED_POWERSHELL'\r?\n(?<body>.*?)\r?\nMP_ELEVATED_POWERSHELL;")
        $outerMatch = [regex]::Match($deliverySource,
            '(?s)\$source = <<<''MP_OUTER_POWERSHELL''\r?\n(?<body>.*?)\r?\nMP_OUTER_POWERSHELL;')
        $elevatedMatch.Success | Should -BeTrue
        $outerMatch.Success | Should -BeTrue
        $elevatedSource = $elevatedMatch.Groups['body'].Value
        $outerSource = (($outerMatch.Groups['body'].Value.Trim() -split '\r?\n') |
            ForEach-Object { $_.Trim() }) -join ''

        $cmdPath = Join-Path $env:RUNNER_TEMP ('mp-complete-handoff-' + [guid]::NewGuid().ToString('N') + '.cmd')
        $sentinelPath = $cmdPath + '.started'
        $oldSentinel = $env:MP_COMPLETE_HANDOFF_SENTINEL
        try {
            $env:MP_COMPLETE_HANDOFF_SENTINEL = $sentinelPath
            $bootstrap = @'
param([string]$PortalBaseUrl,[string]$Ticket)
if ($PortalBaseUrl -cne 'https://support.example.test' -or $Ticket -cne 'benign.test-ticket') { exit 91 }
[IO.File]::WriteAllText($env:MP_COMPLETE_HANDOFF_SENTINEL, 'started')
exit 0
'@
            $records = New-Object System.Collections.Generic.List[string]
            $encodedItems = @(
                [pscustomobject]@{ Prefix = '::MP_HANDOFF_B64:'; Value = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($elevatedSource)) }
                [pscustomobject]@{ Prefix = '::MP_PORTAL_B64:'; Value = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes('https://support.example.test')) }
                [pscustomobject]@{ Prefix = '::MP_TICKET_B64:'; Value = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes('benign.test-ticket')) }
                [pscustomobject]@{ Prefix = '::MP_SCRIPT_B64:'; Value = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($bootstrap)) }
            )
            foreach ($encodedItem in $encodedItems) {
                $prefix = $encodedItem.Prefix
                $value = $encodedItem.Value
                for ($offset = 0; $offset -lt $value.Length; $offset += 4000) {
                    $length = [Math]::Min(4000, $value.Length - $offset)
                    $records.Add($prefix + $value.Substring($offset, $length))
                }
            }
            $payload = ($records -join "`r`n") + "`r`n"
            $hasher = [Security.Cryptography.SHA256]::Create()
            try {
                $payloadDigest = ([BitConverter]::ToString(
                    $hasher.ComputeHash([Text.Encoding]::ASCII.GetBytes($payload)))).Replace('-', '').ToLowerInvariant()
            } finally {
                $hasher.Dispose()
            }
            $handoff = $outerSource.Replace('__MP_RENDERED_PAYLOAD_SHA__', $payloadDigest)
            $handoff | Should -Not -Match '"|%|__MP_RENDERED_PAYLOAD_SHA__'
            $firstLine = '@setlocal EnableExtensions DisableDelayedExpansion' +
                ' & set "MP_SELF=%~f0"' +
                ' & set "__APPDIR__="' +
                ' & call "%%__APPDIR__%%WindowsPowerShell\v1.0\powershell.exe" -NoProfile -Command "' +
                $handoff + '" & call exit /b %%ERRORLEVEL%%'
            [IO.File]::WriteAllText($cmdPath, $firstLine + "`r`n" + $payload, [Text.Encoding]::ASCII)

            $trustedCmd = Join-Path ([Environment]::SystemDirectory) 'cmd.exe'
            & $trustedCmd /d /c $cmdPath
            $LASTEXITCODE | Should -Be 0
            [IO.File]::ReadAllText($sentinelPath) | Should -Be 'started'
        } finally {
            $env:MP_COMPLETE_HANDOFF_SENTINEL = $oldSentinel
            Remove-Item -LiteralPath $sentinelPath -Force -ErrorAction SilentlyContinue
            Remove-Item -LiteralPath $cmdPath -Force -ErrorAction SilentlyContinue
        }
    }

    It 'automatically requests RunAs from a normal launch and handles <Outcome>' -ForEach @(
        @{ Outcome = 'approval'; ExpectedExit = 0 }
        @{ Outcome = 'cancellation'; ExpectedExit = 1223 }
    ) {
        $deliverySource = Get-Content (Resolve-Path "$PSScriptRoot/../lib/installer_delivery.php") -Raw
        $outerMatch = [regex]::Match($deliverySource,
            '(?s)\$source = <<<''MP_OUTER_POWERSHELL''\r?\n(?<body>.*?)\r?\nMP_OUTER_POWERSHELL;')
        $outerMatch.Success | Should -BeTrue
        $outerSource = (($outerMatch.Groups['body'].Value -split '\r?\n') |
            ForEach-Object { $_.Trim() }) -join ''
        $roleCheck = '$principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)'
        $outerSource.Contains($roleCheck) | Should -BeTrue
        $helper64 = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes('benign test helper'))
        $payload = '::MP_HANDOFF_B64:' + $helper64 + "`r`n"
        $hasher = [Security.Cryptography.SHA256]::Create()
        try {
            $digest = ([BitConverter]::ToString($hasher.ComputeHash([Text.Encoding]::ASCII.GetBytes($payload)))).Replace('-', '').ToLowerInvariant()
        } finally { $hasher.Dispose() }
        $cmdPath = Join-Path $TestDrive ('uac-' + $Outcome + '.cmd')
        $sentinelPath = $cmdPath + '.verb'
        [IO.File]::WriteAllText($cmdPath, "@echo off`r`n" + $payload, [Text.Encoding]::ASCII)
        # Exercise the real outer source in Windows PowerShell 5.1 with an unelevated-role seam and
        # a process seam: no real UAC prompt, installation, network, or administrator token is used.
        $instrumented = $outerSource.Replace('__MP_RENDERED_PAYLOAD_SHA__', $digest).
            Replace($roleCheck, '$false').Replace('Start-Process', 'Test-MpStartProcess').
            Replace('Read-Host', 'Write-Host')
        $sentinelLiteral = $sentinelPath.Replace("'", "''")
        $resultCode = if ($Outcome -eq 'cancellation') {
            'throw (New-Object ComponentModel.Win32Exception(1223))'
        } else { '[pscustomobject]@{ ExitCode = 0 }' }
        $probe = "function Test-MpStartProcess { [CmdletBinding()] param([string]`$FilePath,[string]`$ArgumentList,[switch]`$NoNewWindow,[switch]`$Wait,[switch]`$PassThru,[string]`$Verb) [IO.File]::WriteAllText('$sentinelLiteral',`$Verb); $resultCode }`n" + $instrumented
        $encoded = [Convert]::ToBase64String([Text.Encoding]::Unicode.GetBytes($probe))
        $oldSelf = $env:MP_SELF
        try {
            $env:MP_SELF = $cmdPath
            $trustedPs = Join-Path ([Environment]::SystemDirectory) 'WindowsPowerShell\v1.0\powershell.exe'
            $output = & $trustedPs -NoProfile -EncodedCommand $encoded 2>&1
            $LASTEXITCODE | Should -Be $ExpectedExit
            [IO.File]::ReadAllText($sentinelPath) | Should -Be 'RunAs'
            if ($Outcome -eq 'cancellation') {
                ($output | Out-String) | Should -Match 'installation was canceled'
            }
        } finally { $env:MP_SELF = $oldSelf }
    }

    It 'refuses a payload rewrite before the outer snapshot without starting an elevated child' {
        $deliverySource = Get-Content (Resolve-Path "$PSScriptRoot/../lib/installer_delivery.php") -Raw
        $outerMatch = [regex]::Match($deliverySource,
            '(?s)\$source = <<<''MP_OUTER_POWERSHELL''\r?\n(?<body>.*?)\r?\nMP_OUTER_POWERSHELL;')
        $outerMatch.Success | Should -BeTrue
        $outerSource = (($outerMatch.Groups['body'].Value -split '\r?\n') |
            ForEach-Object { $_.Trim() }) -join ''
        $outerSource | Should -Match '\$payloadExpect=''__MP_RENDERED_PAYLOAD_SHA__'''
        $outerSource | Should -Match '\[IO\.FileShare\]::Read'
        $outerSource.IndexOf('Equals($payloadActual,$payloadExpect') |
            Should -BeLessThan $outerSource.IndexOf('Start-Process -FilePath $trustedPs')

        $template64 = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes('unused pinned helper'))
        $originalPayload = @(
            ('::MP_HANDOFF_B64:' + $template64),
            '::MP_PORTAL_B64:aHR0cHM6Ly9zdXBwb3J0LmV4YW1wbGUudGVzdA==',
            '::MP_TICKET_B64:YmVuaWduLnRlc3QtdGlja2V0',
            '::MP_SCRIPT_B64:QQ=='
        ) -join "`r`n"
        $originalPayload += "`r`n"
        $payloadBytes = [Text.Encoding]::ASCII.GetBytes($originalPayload)
        $hasher = [Security.Cryptography.SHA256]::Create()
        try {
            $payloadDigest = ([BitConverter]::ToString($hasher.ComputeHash($payloadBytes))).Replace('-', '').ToLowerInvariant()
        } finally {
            $hasher.Dispose()
        }

        $cmdPath = Join-Path ([IO.Path]::GetTempPath()) ('mp-outer-' + [guid]::NewGuid().ToString('N') + '.cmd')
        $sentinelPath = $cmdPath + '.started'
        $oldSelf = $env:MP_SELF
        try {
            [IO.File]::WriteAllText($cmdPath, "@echo off`r`n" + $originalPayload, [Text.Encoding]::ASCII)
            # The attacker rewrites the suffix before trusted outer PowerShell opens its snapshot.
            [IO.File]::AppendAllText($cmdPath, "::MP_SCRIPT_B64:Qg==`r`n", [Text.Encoding]::ASCII)

            $instrumented = $outerSource.Replace('__MP_RENDERED_PAYLOAD_SHA__', $payloadDigest).
                Replace('Start-Process', 'Test-MpStartProcess').
                Replace('Read-Host', 'Write-Host')
            $sentinelLiteral = $sentinelPath.Replace("'", "''")
            $probe = "function Test-MpStartProcess { [CmdletBinding()] param([string]`$FilePath,[string]`$ArgumentList,[switch]`$NoNewWindow,[switch]`$Wait,[switch]`$PassThru,[string]`$Verb) [IO.File]::WriteAllText('$sentinelLiteral','started'); [pscustomobject]@{ ExitCode = 0 } }`n" + $instrumented
            $encodedProbe = [Convert]::ToBase64String([Text.Encoding]::Unicode.GetBytes($probe))
            $trustedPs = Join-Path ([Environment]::SystemDirectory) 'WindowsPowerShell\v1.0\powershell.exe'
            $env:MP_SELF = $cmdPath

            & $trustedPs -NoProfile -EncodedCommand $encodedProbe
            $LASTEXITCODE | Should -Be 1
            Test-Path -LiteralPath $sentinelPath | Should -BeFalse
        } finally {
            $env:MP_SELF = $oldSelf
            Remove-Item -LiteralPath $sentinelPath -Force -ErrorAction SilentlyContinue
            Remove-Item -LiteralPath $cmdPath -Force -ErrorAction SilentlyContinue
        }
    }
}

Describe 'Protected hash-plus-random repair source' {
    BeforeEach {
        Mock Repair-MpPoisonedFreshBootstrapResidue { $false }
    }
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
        Mock Assert-MpRegularPath { }
        Mock Assert-MpTrustedInstallerOwner { }
        Mock Assert-MpSafeProgramDataParentAcl { }
        Mock New-MpProtectedInstallerDirectory { $script:protectedDirectories[$Path] = $true }
        Mock Assert-MpProtectedAcl {
            if (-not $script:protectedDirectories.ContainsKey($Path)) {
                throw ('directory was not protected: ' + $Path)
            }
        }

        Initialize-MpInstallerCache | Should -Be $script:CachePaths.Cache
        $script:protectedDirectories.ContainsKey($script:CachePaths.Vendor) | Should -BeTrue
        $script:protectedDirectories.ContainsKey($script:CachePaths.Cache) | Should -BeTrue
        Should -Invoke New-MpProtectedInstallerDirectory -Times 2 -Exactly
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

Describe 'Exact fresh-bootstrap residue recovery' {
    BeforeEach {
        Mock Assert-MpRegularPath { }
        Mock Test-MpAgentServiceExists { $false }
        Mock Test-MpAgentProductRegistered { $false }
        Mock Test-MpAgentRegistryStateExists { $false }
        Mock Test-MpAgentInstallDirectoryExists { $false }
        Mock Remove-MpExactEmptyDirectory { }
    }

    It 'removes only an untrusted, exactly empty vendor directory from the failed standard-user run' {
        Mock Test-Path { $true }
        Mock Get-MpInstallerOwnerSid { 'S-1-5-21-1000' }
        Mock Get-MpDirectoryChildren { @() }

        Repair-MpPoisonedFreshBootstrapResidue -Paths $script:CachePaths | Should -BeTrue
        Should -Invoke Remove-MpExactEmptyDirectory -Times 1 -Exactly -ParameterFilter {
            $Path -eq $script:CachePaths.Vendor
        }
    }

    It 'recreates a trusted-owner exact empty vendor when an interrupted run left a noncanonical ACL' {
        Mock Test-Path { $true }
        Mock Get-MpInstallerOwnerSid { 'S-1-5-32-544' }
        Mock Get-MpDirectoryChildren { @() }
        Mock Assert-MpProtectedAcl { throw 'test noncanonical inherited ACL' }

        Repair-MpPoisonedFreshBootstrapResidue -Paths $script:CachePaths | Should -BeTrue
        Should -Invoke Test-MpAgentServiceExists -Times 1 -Exactly
        Should -Invoke Remove-MpExactEmptyDirectory -Times 1 -Exactly -ParameterFilter {
            $Path -eq $script:CachePaths.Vendor
        }
    }

    It 'retains an already canonical trusted-owner empty vendor without running recovery probes' {
        Mock Test-Path { $true }
        Mock Get-MpInstallerOwnerSid { 'S-1-5-32-544' }
        Mock Get-MpDirectoryChildren { @() }
        Mock Assert-MpProtectedAcl { }

        Repair-MpPoisonedFreshBootstrapResidue -Paths $script:CachePaths | Should -BeFalse
        Should -Invoke Test-MpAgentServiceExists -Times 0 -Exactly
        Should -Invoke Remove-MpExactEmptyDirectory -Times 0 -Exactly
    }

    It 'removes an exact empty cache residue, then the exact empty untrusted vendor, without recursion' {
        Mock Test-Path { $true }
        Mock Get-MpInstallerOwnerSid { 'S-1-5-21-1000' }
        Mock Get-MpDirectoryChildren {
            if ($Path -eq $script:CachePaths.Vendor) {
                return @([pscustomobject]@{ Name = 'InstallerCache' })
            }
            return @()
        }

        Repair-MpPoisonedFreshBootstrapResidue -Paths $script:CachePaths | Should -BeTrue
        Should -Invoke Remove-MpExactEmptyDirectory -Times 1 -Exactly -ParameterFilter {
            $Path -eq $script:CachePaths.Cache
        }
        Should -Invoke Remove-MpExactEmptyDirectory -Times 1 -Exactly -ParameterFilter {
            $Path -eq $script:CachePaths.Vendor
        }
    }

    It 'refuses an untrusted vendor containing Agent state or logs and removes nothing' {
        Mock Test-Path { $true }
        Mock Get-MpInstallerOwnerSid { 'S-1-5-21-1000' }
        Mock Get-MpDirectoryChildren { @([pscustomobject]@{ Name = 'Agent' }) }

        { Repair-MpPoisonedFreshBootstrapResidue -Paths $script:CachePaths } |
            Should -Throw '*not exact empty fresh-bootstrap residue*'
        Should -Invoke Remove-MpExactEmptyDirectory -Times 0 -Exactly
    }

    It 'refuses even empty residue when an EightWestAgent service exists' {
        Mock Test-Path { $true }
        Mock Get-MpInstallerOwnerSid { 'S-1-5-21-1000' }
        Mock Get-MpDirectoryChildren { @() }
        Mock Test-MpAgentServiceExists { $true }

        { Repair-MpPoisonedFreshBootstrapResidue -Paths $script:CachePaths } |
            Should -Throw '*service exists*'
        Should -Invoke Remove-MpExactEmptyDirectory -Times 0 -Exactly
    }

    It 'uses a non-recursive delete seam that rechecks force-inclusive emptiness' {
        $bootstrapSource = Get-Content $script:Bootstrap -Raw
        $functionStart = $bootstrapSource.IndexOf('function Remove-MpExactEmptyDirectory')
        $functionEnd = $bootstrapSource.IndexOf('function Test-MpAgentServiceExists', $functionStart)
        $source = $bootstrapSource.Substring($functionStart, $functionEnd - $functionStart)
        $source | Should -Match 'Get-MpDirectoryChildren'
        $source | Should -Match '\[IO\.Directory\]::Delete\(\$Path, \$false\)'
        $source | Should -Not -Match 'Remove-Item'
    }
}

Describe 'Exact Windows Installer product evidence' {
    It 'uses only the committed Milepost UpgradeCode for read-only MSI registration evidence' {
        Mock Get-MpRelatedAgentProductCodes { @() }
        Test-MpAgentProductRegistered | Should -BeFalse
        Should -Invoke Get-MpRelatedAgentProductCodes -Times 1 -Exactly -ParameterFilter {
            $UpgradeCode -eq '{7B3F2A14-9C6E-4D2B-AE51-8F0C2D6A1E90}'
        }

        Mock Get-MpRelatedAgentProductCodes { @('{11111111-1111-1111-1111-111111111111}') }
        Test-MpAgentProductRegistered | Should -BeTrue
    }
}

Describe 'Read-only Avast preflight' {
    It 'classifies Avast and CloudCare names without changing security settings' {
        Test-MpAvastPresent -Names @('Microsoft Defender Antivirus', 'Avast Business Antivirus') | Should -BeTrue
        Test-MpAvastPresent -Names @('CloudCare Agent') | Should -BeTrue
        Test-MpAvastPresent -Names @('Microsoft Defender Antivirus') | Should -BeFalse
    }
}

Describe 'Secret-safe durable installer result' {
    It 'maps every no-log pre-cache stage to a distinct process exit code' {
        Get-MpPrecacheProcessExitCode -Stage administrator_check | Should -Be 211
        Get-MpPrecacheProcessExitCode -Stage input_validation | Should -Be 212
        Get-MpPrecacheProcessExitCode -Stage protected_cache | Should -Be 213
        Get-MpPrecacheProcessExitCode -Stage unknown | Should -Be 1
    }

    It 'maps every protected-cache operation to a distinct secret-free process exit code' {
        $stages = @(
            'paths_resolution', 'programdata_path', 'programdata_owner', 'programdata_acl',
            'residue_inspection', 'residue_evidence', 'residue_removal', 'vendor_validation',
            'vendor_security', 'vendor_creation', 'vendor_verification', 'cache_validation',
            'cache_security', 'cache_creation', 'cache_verification', 'result_log_validation',
            'result_log_create', 'result_log_security', 'result_log_verification'
        )
        for ($index = 0; $index -lt $stages.Count; $index++) {
            Get-MpProtectedCacheProcessExitCode -Stage $stages[$index] | Should -Be (221 + $index)
        }
        Get-MpProtectedCacheProcessExitCode -Stage unknown | Should -Be 213
    }

    It 'writes only allow-listed stage, status, UTC time, and numeric exit code' {
        $script:resultText = ''
        Mock Assert-MpRegularPath { }
        Mock Assert-MpProtectedAcl { }
        Mock Add-MpTextFile { $script:resultText += $Text }

        Write-MpInstallerResult `
            -Path 'C:\ProgramData\8WestIT\InstallerCache\MilepostInstallerResult.log' `
            -Stage artifact_download -Status failed -ExitCode 1

        $script:resultText | Should -Match 'stage=artifact_download status=failed exit_code=1'
        $script:resultText | Should -Not -Match ([regex]::Escape($script:Ticket))
        $script:resultText | Should -Not -Match ([regex]::Escape($script:Key))
        $script:resultText | Should -Not -Match 'Authorization|manifest body|ENROLLKEY'
    }

    It 'refuses free-form stage or status text that could carry exception data' {
        Mock Assert-MpRegularPath { }
        Mock Assert-MpProtectedAcl { }
        Mock Add-MpTextFile { }

        { Write-MpInstallerResult -Path 'C:\safe.log' -Stage $script:Ticket -Status failed -ExitCode 1 } |
            Should -Throw
        Should -Invoke Add-MpTextFile -Times 0 -Exactly
    }
}

Describe 'Read-only retained customer identity' {
    BeforeEach {
        $script:StateVendor = Join-Path $TestDrive 'Vendor'
        $script:StateDirectory = Join-Path $script:StateVendor 'Agent'
        $null = New-Item -ItemType Directory -Path $script:StateDirectory -Force
        Mock Get-MpInstallerCachePaths { @{ Vendor=$script:StateVendor; Cache=(Join-Path $script:StateVendor 'Cache') } }
        Mock Assert-MpInstallerCacheChain { }
        Mock Assert-MpRegularPath { }
        Mock Assert-MpTrustedInstallerOwner { }
        Mock Assert-MpSafeExistingInstallerCacheAcl { }
        Mock Assert-MpNoUnsafeUntrustedDirectoryAce { }
        $script:StateUid = '11111111-1111-4111-8111-111111111111'
        $script:StateToken = 'c' * 64
        $script:StateJson = @{ AgentUid=$script:StateUid; AuthToken=$script:StateToken; SeenJobIds=@(4,8); ResultOutbox=@() } | ConvertTo-Json
    }
    It 'treats missing primary and backup as a fresh identity' {
        $identity=Get-MpCustomerLocalIdentity
        $identity.agent_uid | Should -Be ''
        $identity.auth_token | Should -Be ''
    }
    It 'reads primary identity without changing persisted history' {
        $path=Join-Path $script:StateDirectory 'state.json'
        [IO.File]::WriteAllText($path,$script:StateJson)
        $identity=Get-MpCustomerLocalIdentity
        $identity.agent_uid | Should -Be $script:StateUid
        $identity.auth_token | Should -Be $script:StateToken
        [IO.File]::ReadAllText($path) | Should -BeExactly $script:StateJson
    }
    It 'uses backup when primary is missing or unreadable JSON' -ForEach @(@{Primary=$false},@{Primary=$true}) {
        if($Primary){[IO.File]::WriteAllText((Join-Path $script:StateDirectory 'state.json'),'{corrupt')}
        [IO.File]::WriteAllText((Join-Path $script:StateDirectory 'state.json.bak'),$script:StateJson)
        (Get-MpCustomerLocalIdentity).agent_uid | Should -Be $script:StateUid
    }
    It 'refuses two corrupt files without resetting either' {
        foreach($name in @('state.json','state.json.bak')){[IO.File]::WriteAllText((Join-Path $script:StateDirectory $name),'{corrupt')}
        {Get-MpCustomerLocalIdentity} | Should -Throw '*could not be verified*'
        [IO.File]::ReadAllText((Join-Path $script:StateDirectory 'state.json')) | Should -BeExactly '{corrupt'
    }
    It 'refuses partial credentials and unsafe ACLs' {
        [IO.File]::WriteAllText((Join-Path $script:StateDirectory 'state.json'),('{"AgentUid":"'+$script:StateUid+'"}'))
        {Get-MpCustomerLocalIdentity} | Should -Throw '*could not be verified*'
        Mock Assert-MpTrustedInstallerOwner { throw 'unsafe owner' }
        {Get-MpCustomerLocalIdentity} | Should -Throw '*unsafe owner*'
    }
}

Describe 'Customer verification transport' {
    It 'uses only a fixed POST with header ticket and private body' {
        Mock Invoke-RestMethod { [pscustomobject]@{ok=$true;contract='customer-installer-ownership-v1';state='fresh';proof=('A.'+('b'*64))} }
        $identity=@{agent_uid='';auth_token=''}
        $reply=Invoke-MpEnrollmentCheck -PortalBaseUrl $script:Portal -Ticket $script:Ticket -Identity $identity -Phase preflight
        $reply.state | Should -Be 'fresh'
        Should -Invoke Invoke-RestMethod -Times 1 -Exactly -ParameterFilter {
            $Method -eq 'Post' -and $Uri -eq ($script:Portal+'/installer_enrollment.php') -and $MaximumRedirection -eq 0 -and
            $TimeoutSec -eq 10 -and $Headers.Authorization -eq ('Milepost-Install '+$script:Ticket)
        }
    }
    It 'never propagates transport error bodies containing credentials' {
        Mock Invoke-RestMethod { throw ('synthetic leaked body '+$script:Key) }
        {Invoke-MpEnrollmentCheck -PortalBaseUrl $script:Portal -Ticket $script:Ticket -Identity @{agent_uid='';auth_token=''} -Phase preflight} |
            Should -Throw -ExpectedMessage 'Customer enrollment verification was refused or unavailable.'
    }
    It 'refuses extra response fields' {
        Mock Invoke-RestMethod { [pscustomobject]@{ok=$true;contract='customer-installer-ownership-v1';state='pending';customer='unexpected'} }
        {Invoke-MpEnrollmentCheck -PortalBaseUrl $script:Portal -Ticket $script:Ticket -Identity @{agent_uid='';auth_token=''} -Phase verify -Proof 'test'} | Should -Throw '*Invalid enrollment*'
    }
    It 'does not accept a false or string verification marker' -ForEach @(@{Marker=$false},@{Marker='true'}) {
        Test-MpManifest -Manifest (New-Manifest @{customer_enrollment_verification=$Marker}) -PortalBaseUrl $script:Portal | Should -BeFalse
    }
}

Describe 'End-to-end install flow (all seams mocked)' {
    BeforeEach {
        Mock Send-MpStageBeacon { }
        Mock Assert-MpAdministrator { }
        Mock Assert-MpRegularPath { }
        Mock Assert-MpInstallerCacheChain { return $script:CachePaths }
        Mock Get-MpSecurityProductNames { @() }
        Mock Initialize-MpInstallerCache { 'C:\ProgramData\8WestIT\InstallerCache' }
        Mock Initialize-MpInstallerResultLog { 'C:\ProgramData\8WestIT\InstallerCache\MilepostInstallerResult.log' }
        Mock Write-MpInstallerResult { }
        Mock New-MpProtectedInstallerDirectory { }
        Mock Invoke-MpManifestRequest { New-Manifest }
        Mock Invoke-MpArtifactDownload { }
        Mock Get-MpFileLength { 2048 }
        Mock Get-MpFileSha256 { $script:Sha }
        Mock Get-MpAuthenticode { [pscustomobject]@{ Status = 'Valid'; SignerCertificate = [pscustomobject]@{ Subject = 'CN=8 West IT, LLC'; Thumbprint = ('C' * 40) } } }
        Mock Publish-MpVerifiedInstaller { $script:PromotedPath }
        Mock Assert-MpCachedInstallerReady { }
        Mock Invoke-MpInstaller { 0 }
        Mock Remove-MpPath { }
        Mock Get-MpCustomerLocalIdentity { @{agent_uid='';auth_token=''} }
        Mock Invoke-MpEnrollmentCheck { [pscustomobject]@{state='fresh';proof='synthetic-proof'} }
        Mock Wait-MpCustomerEnrollment { 'connected_new' }
    }

    It 'leaves the installer result intact when the entire telemetry seam throws' {
        Mock Send-MpStageBeacon { throw 'synthetic telemetry outage' }
        Invoke-MilepostImmutableInstall -PortalBaseUrl $script:Portal -Ticket $script:Ticket | Should -Be 0
        Should -Invoke Invoke-MpInstaller -Times 1 -Exactly
    }

    It 'reports the same final exit code and stage as the direct-run trailer for <Failure>' -ForEach @(
        @{Failure='cache';Stage='protected_cache';Code=213;Step='not_started';Http=0},
        @{Failure='cache ACL';Stage='protected_cache';Code=224;Step='programdata_acl';Http=0},
        @{Failure='manifest';Stage='manifest_request';Code=1;Step=$null;Http=401},
        @{Failure='hash';Stage='artifact_hash';Code=1;Step=$null;Http=0},
        @{Failure='MSI';Stage='installer_launch';Code=1603;Step=$null;Http=0}
    ) {
        $script:reportedFailure = $null
        Mock Send-MpStageBeacon {
            if ($Status -eq 'failed') { $script:reportedFailure = @($Stage,[int64]$ExitCode,[string]$Detail,[int]$HttpStatus) }
        }
        switch ($Failure) {
            'cache' { Mock Initialize-MpInstallerCache { throw 'cache' } }
            'cache ACL' { Mock Initialize-MpInstallerCache { $script:LAST_CACHE_PREP_STAGE='programdata_acl'; throw 'cache' } }
            'manifest' { Mock Invoke-MpManifestRequest { $script:LAST_HTTP_STATUS=401; throw 'refused' } }
            'hash' { Mock Get-MpFileSha256 { 'e'*64 } }
            'MSI' { Mock Invoke-MpInstaller { 1603 } }
        }
        { Invoke-MilepostImmutableInstall -PortalBaseUrl $script:Portal -Ticket $script:Ticket } | Should -Throw
        Complete-MpInstallFailure -PortalBaseUrl $script:Portal -Ticket $script:Ticket | Should -Be $Code
        ($script:reportedFailure -join '|') | Should -Be (@($Stage,$Code,[string]$Step,$Http) -join '|')
    }

    It 'sends nothing during administrator or input rejection' -ForEach @(@{Admin=$false;Code=211},@{Admin=$true;Code=212}) {
        if (-not $Admin) { Mock Assert-MpAdministrator { throw 'administrator approval required' } }
        { Invoke-MilepostImmutableInstall -PortalBaseUrl $script:Portal -Ticket 'invalid' } | Should -Throw
        Complete-MpInstallFailure -PortalBaseUrl $script:Portal -Ticket 'invalid' | Should -Be $Code
        Should -Invoke Send-MpStageBeacon -Times 0 -Exactly
    }

    It 'fetches only the selected cabinets before one transactional install and retains all repair media' {
        Mock Invoke-MpManifestRequest { New-PackageManifest }
        Mock Set-MpInstallerFileAcl { }
        Mock Assert-MpPackageSeal { }
        Mock Assert-MpPackageFiles { }
        Mock Publish-MpVerifiedPackage { 'C:\ProgramData\8WestIT\InstallerCache\milepost-package-synthetic\download.msi' }
        Mock Invoke-MpInstaller {
            Should -Invoke Invoke-MpArtifactDownload -Times 2 -Exactly
            Should -Invoke Invoke-MpArtifactDownload -Times 1 -Exactly -ParameterFilter { $Url -like '*module=execution' -and $Ticket -eq $script:Ticket }
            0
        }
        Invoke-MilepostImmutableInstall -PortalBaseUrl $script:Portal -Ticket $script:Ticket | Should -Be 0
        Should -Invoke Invoke-MpInstaller -Times 1 -Exactly
        Should -Invoke Publish-MpVerifiedInstaller -Times 0 -Exactly
        Should -Invoke Remove-MpPath -Times 0 -Exactly
    }
    It 'never starts MSI when a selected cabinet is missing or has wrong bytes' {
        Mock Invoke-MpManifestRequest { New-PackageManifest }
        Mock Set-MpInstallerFileAcl { }
        Mock Assert-MpPackageSeal { }
        Mock Get-MpFileSha256 { if ($Path -like '*.cab') { 'f'*64 } else { $script:Sha } }
        { Invoke-MilepostImmutableInstall -PortalBaseUrl $script:Portal -Ticket $script:Ticket } | Should -Throw '*Module download hash mismatch*'
        Should -Invoke Invoke-MpInstaller -Times 0 -Exactly
        Should -Invoke Publish-MpVerifiedInstaller -Times 0 -Exactly
    }

    It 'blocks a mismatched retained customer before downloading or installing' {
        Mock Invoke-MpManifestRequest { New-Manifest @{customer_enrollment_verification=$true} }
        Mock Invoke-MpEnrollmentCheck { throw 'Customer enrollment verification was refused or unavailable.' }
        {Invoke-MilepostImmutableInstall -PortalBaseUrl $script:Portal -Ticket $script:Ticket} | Should -Throw
        Should -Invoke Invoke-MpArtifactDownload -Times 0 -Exactly
        Should -Invoke Invoke-MpInstaller -Times 0 -Exactly
    }
    It 'rechecks current customer authority immediately before installation' {
        Mock Invoke-MpManifestRequest { New-Manifest @{customer_enrollment_verification=$true} }
        $script:ScopeCalls=0
        Mock Invoke-MpEnrollmentCheck { $script:ScopeCalls++; if($script:ScopeCalls -eq 2){throw 'revoked during download'}; [pscustomobject]@{state='fresh';proof='synthetic-proof'} }
        {Invoke-MilepostImmutableInstall -PortalBaseUrl $script:Portal -Ticket $script:Ticket} | Should -Throw '*revoked during download*'
        Should -Invoke Invoke-MpInstaller -Times 0 -Exactly
    }
    It 'reports verified new or existing connection only after checking evidence' -ForEach @(
        @{Connection='connected_new';Message='enrolled in the selected business and checked in'}
        @{Connection='connected_existing';Message='existing computer identity belongs to the selected business and checked in'}
    ) {
        Mock Invoke-MpManifestRequest { New-Manifest @{customer_enrollment_verification=$true} }
        $script:VerifiedConnection=$Connection
        Mock Wait-MpCustomerEnrollment { $script:VerifiedConnection }
        $out=Invoke-MilepostImmutableInstall -PortalBaseUrl $script:Portal -Ticket $script:Ticket *>&1 | Out-String
        $out | Should -Match $Message
        Should -Invoke Invoke-MpEnrollmentCheck -Times 2 -Exactly
        Should -Invoke Wait-MpCustomerEnrollment -Times 1 -Exactly -ParameterFilter { $Ticket -eq $script:Ticket -and $Proof -eq 'synthetic-proof' }
        Should -Invoke Write-MpInstallerResult -ParameterFilter { $Stage -eq 'complete' -and $Status -eq 'completed' }
        $out | Should -Not -Match ([regex]::Escape($script:Ticket))
        $out | Should -Not -Match ([regex]::Escape($script:Key))
    }
    It 'keeps no-check-in installation pending without claiming enrollment' {
        Mock Invoke-MpManifestRequest { New-Manifest @{customer_enrollment_verification=$true} }
        Mock Wait-MpCustomerEnrollment { 'pending' }
        $out=Invoke-MilepostImmutableInstall -PortalBaseUrl $script:Portal -Ticket $script:Ticket *>&1 | Out-String
        $out | Should -Match 'not yet verified'
        $out | Should -Not -Match 'computer enrolled'
        Should -Invoke Write-MpInstallerResult -ParameterFilter { $Stage -eq 'complete' -and $Status -eq 'pending' -and $ExitCode -eq 0 }
    }
    It 'keeps restart-required customer setup pending and preserves MSI 3010' {
        Mock Invoke-MpManifestRequest { New-Manifest @{customer_enrollment_verification=$true} }
        Mock Invoke-MpInstaller { 3010 }
        Invoke-MilepostImmutableInstall -PortalBaseUrl $script:Portal -Ticket $script:Ticket | Should -Be 3010
        Should -Invoke Wait-MpCustomerEnrollment -Times 0 -Exactly
        Should -Invoke Write-MpInstallerResult -ParameterFilter { $Stage -eq 'complete' -and $Status -eq 'pending' -and $ExitCode -eq 3010 }
    }

    It 'stops before ProgramData initialization or network access when administrator access is absent' {
        Mock Assert-MpAdministrator { throw 'test administrator approval absent' }

        { Invoke-MilepostImmutableInstall -PortalBaseUrl $script:Portal -Ticket $script:Ticket } |
            Should -Throw '*administrator approval absent*'
        Should -Invoke Initialize-MpInstallerCache -Times 0 -Exactly
        Should -Invoke Invoke-MpManifestRequest -Times 0 -Exactly
        Should -Invoke Invoke-MpArtifactDownload -Times 0 -Exactly
    }

    It 'prepares protected storage before the first manifest network request' {
        $script:startupOrder = New-Object System.Collections.Generic.List[string]
        Mock Initialize-MpInstallerCache {
            $script:startupOrder.Add('protected-cache')
            return 'C:\ProgramData\8WestIT\InstallerCache'
        }
        Mock Invoke-MpManifestRequest {
            $script:startupOrder.Add('manifest-network')
            return New-Manifest
        }

        $null = Invoke-MilepostImmutableInstall -PortalBaseUrl $script:Portal -Ticket $script:Ticket
        $script:startupOrder[0] | Should -Be 'protected-cache'
        $script:startupOrder[1] | Should -Be 'manifest-network'
    }

    It 'requests the manifest with the ticket and downloads via the Authorization header (no query creds)' {
        Invoke-MilepostImmutableInstall -PortalBaseUrl $script:Portal -Ticket $script:Ticket
        Should -Invoke -Exactly -CommandName Invoke-MpManifestRequest -Times 1 -ParameterFilter { $Ticket -eq $script:Ticket -and $Url -eq "$script:Portal/installer_manifest.php?packages=1" }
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
        Invoke-MilepostImmutableInstall -PortalBaseUrl $script:Portal -Ticket $script:Ticket | Should -Be 3010
        $Script:LAST_INSTALLER_EXIT_CODE | Should -Be 3010
        Should -Invoke -Exactly -CommandName Remove-MpPath -Times 1
    }

    It 'fails on a non-zero, non-3010 installer exit code and still cleans up' {
        Mock Invoke-MpInstaller { 1603 }
        { Invoke-MilepostImmutableInstall -PortalBaseUrl $script:Portal -Ticket $script:Ticket } | Should -Throw
        $Script:LAST_INSTALLER_EXIT_CODE | Should -Be 1603
        Should -Invoke Write-MpInstallerResult -ParameterFilter {
            $Stage -eq 'installer_launch' -and $Status -eq 'failed' -and $ExitCode -eq 1603
        }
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

    It 'reports <Stage> safely and refuses installation for <Failure>' -ForEach @(
        @{ Failure = 'size'; Stage = 'artifact_size' }
        @{ Failure = 'hash'; Stage = 'artifact_hash' }
        @{ Failure = 'signature'; Stage = 'artifact_signature' }
        @{ Failure = 'publisher'; Stage = 'artifact_publisher' }
        @{ Failure = 'stale certificate pin'; Stage = 'artifact_signer_pin' }
    ) {
        Mock Invoke-MpManifestRequest { New-Manifest @{ authenticode = [pscustomobject]@{
            required = $true; expected_publisher = '8 West IT, LLC'; allowed_thumbprints = @(('C' * 40))
        } } }
        switch ($Failure) {
            'size' { Mock Get-MpFileLength { 2047 } }
            'hash' { Mock Get-MpFileSha256 { 'a' * 64 } }
            'signature' { Mock Get-MpAuthenticode { [pscustomobject]@{ Status = 'NotTrusted'; SignerCertificate = $null } } }
            'publisher' { Mock Get-MpAuthenticode { [pscustomobject]@{ Status = 'Valid'; SignerCertificate = [pscustomobject]@{ Subject = 'CN=Different Publisher'; Thumbprint = ('C' * 40) } } } }
            'stale certificate pin' { Mock Get-MpAuthenticode { [pscustomobject]@{ Status = 'Valid'; SignerCertificate = [pscustomobject]@{ Subject = 'CN=8 West IT, LLC'; Thumbprint = ('D' * 40) } } } }
        }
        { Invoke-MilepostImmutableInstall -PortalBaseUrl $script:Portal -Ticket $script:Ticket } | Should -Throw
        $script:LAST_INSTALL_STAGE | Should -Be $Stage
        $script:expectedFailureStage = $Stage
        Should -Invoke Write-MpInstallerResult -Exactly -Times 1 -ParameterFilter {
            $Stage -eq $script:expectedFailureStage -and $Status -eq 'failed' -and $ExitCode -eq 1
        }
        Should -Invoke Invoke-MpInstaller -Exactly -Times 0
        Should -Invoke Remove-MpPath -Exactly -Times 1
        $guidance = Get-MpSafeFailureGuidance -Stage $Stage
        $guidance | Should -Not -Be 'The Milepost Agent installation did not complete.'
        $guidance | Should -Not -Match ([regex]::Escape($script:Key))
        $guidance | Should -Not -Match ([regex]::Escape($script:Ticket))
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

Describe 'Install funnel transport and file checks' {
    It 'uses a bounded header-only POST and absorbs transport errors without output' {
        $script:InstallClock = [Diagnostics.Stopwatch]::StartNew()
        $script:beaconBody = $null
        Mock Invoke-RestMethod {
            $script:beaconBody = [Text.Encoding]::UTF8.GetString($Body) | ConvertFrom-Json
            throw 'synthetic network failure'
        }
        $output = @(Send-MpStageBeacon -PortalBaseUrl $script:Portal -Ticket $script:Ticket -Stage security_preflight -Status completed -ExitCode 0 -SecurityProducts @('Test product') *>&1)
        $output.Count | Should -Be 0
        Should -Invoke Invoke-RestMethod -Times 1 -Exactly -ParameterFilter {
            $Method -eq 'Post' -and $Uri -eq ($script:Portal+'/installer_stage.php') -and $MaximumRedirection -eq 0 -and
            $TimeoutSec -eq 5 -and $Headers.Authorization -eq ('Milepost-Install '+$script:Ticket)
        }
        $script:beaconBody.av[0] | Should -Be 'Test product'
        $script:beaconBody.elapsed_ms | Should -BeGreaterOrEqual 0
        ($script:beaconBody | ConvertTo-Json) | Should -Not -Match ([regex]::Escape($script:Ticket))
    }

    It 'preserves SystemDefault and existing TLS flags' {
        $tls = [Net.SecurityProtocolType]::Tls12
        $older = [Net.SecurityProtocolType]::Tls
        [int](Get-MpInstallerTlsProtocols 0) | Should -Be 0
        (Get-MpInstallerTlsProtocols $older) | Should -Be ($older -bor $tls)
        (Get-MpInstallerTlsProtocols ($older -bor $tls)) | Should -Be ($older -bor $tls)
    }

    It 'reports six ordered stages and hashes each file twice for <Layout>' -ForEach @(
        @{Layout='embedded';Count=1},@{Layout='lite';Count=2},@{Layout='full';Count=3}
    ) {
        $script:funnelCache = [IO.Directory]::CreateDirectory((Join-Path $TestDrive ([guid]::NewGuid().ToString('N')))).FullName
        $script:funnelStages = [Collections.Generic.List[string]]::new()
        $script:downloadBytes = 0
        $script:downloadPreference = ''
        $script:fixtureManifest = New-Manifest
        if ($Layout -ne 'embedded') {
            $script:fixtureManifest = New-PackageManifest
            if ($Layout -eq 'full') {
                $m=$script:fixtureManifest; $m.variant='full'; $m.package.variant='full'
                $m.artifact_url = Get-MpPackageUrl $script:Portal $m.package core
                $m.package.payloads[0].url = Get-MpPackageUrl $script:Portal $m.package execution
                $m.package.payloads += [pscustomobject]@{module='remote';filename='milepost-remote.cab';bytes=2048;sha256=$script:Sha;url=(Get-MpPackageUrl $script:Portal $m.package remote)}
            }
        }
        Mock Assert-MpAdministrator { }
        Mock Send-MpStageBeacon {
            $script:funnelStages.Add("$Stage/$Status")
            if ($Stage -eq 'artifact_download') { $script:downloadBytes=$Bytes }
        }
        Mock Initialize-MpInstallerCache { $script:funnelCache }
        Mock Initialize-MpInstallerResultLog { Join-Path $script:funnelCache 'result.log' }
        Mock Write-MpInstallerResult { }
        Mock Get-MpSecurityProductNames { @() }
        Mock Invoke-MpManifestRequest { $script:fixtureManifest }
        Mock New-MpProtectedInstallerDirectory { [void][IO.Directory]::CreateDirectory($Path) }
        Mock Assert-MpInstallerCacheChain { @{Cache=$script:funnelCache} }
        Mock Assert-MpRegularPath { }
        Mock Assert-MpProtectedAcl { }
        Mock Set-MpInstallerFileAcl { }
        Mock Invoke-MpArtifactDownload { $script:downloadPreference=$ProgressPreference }
        Mock Get-MpFileLength { 2048 }
        Mock Get-MpFileSha256 { $script:Sha }
        Mock Get-MpAuthenticode { [pscustomobject]@{Status='Valid';SignerCertificate=[pscustomobject]@{Subject='CN=8 West IT, LLC';Thumbprint=('C'*40)}} }
        Mock Assert-MpPackageSeal { }
        Mock Move-MpFileNoReplace { }
        Mock Invoke-MpInstaller { 0 }
        Mock Remove-MpPath { }
        Invoke-MilepostImmutableInstall -PortalBaseUrl $script:Portal -Ticket $script:Ticket | Should -Be 0
        ($script:funnelStages -join ' ') | Should -Be 'bootstrap_start/started security_preflight/completed artifact_download/completed installer_launch/started installer_launch/completed complete/completed'
        $script:downloadBytes | Should -Be (2048*$Count)
        $script:downloadPreference | Should -Be 'SilentlyContinue'
        Should -Invoke Get-MpFileSha256 -Times (2*$Count) -Exactly
    }
}

Describe 'Disposable hosted-runner protected-cache integration' -Skip:(-not $env:GITHUB_ACTIONS) {
    It 'recovers an exact empty noncanonical vendor, then verifies and logs to the real cache' {
        $identity = [Security.Principal.WindowsIdentity]::GetCurrent()
        $principal = New-Object Security.Principal.WindowsPrincipal($identity)
        $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator) |
            Should -BeTrue

        $paths = Get-MpInstallerCachePaths
        if (Test-Path -LiteralPath $paths.Vendor) {
            throw 'Disposable runner unexpectedly contains pre-existing Milepost ProgramData; refusing cleanup.'
        }

        $createdVendor = $false
        try {
            $null = [IO.Directory]::CreateDirectory($paths.Vendor)
            $createdVendor = $true
            @(Get-ChildItem -LiteralPath $paths.Vendor -Force).Count | Should -Be 0
            { Assert-MpProtectedAcl -Path $paths.Vendor -ExpectedType Directory } | Should -Throw

            $cache = Initialize-MpInstallerCache
            $cache | Should -Be $paths.Cache
            $resultLog = Initialize-MpInstallerResultLog -CacheRoot $cache
            Write-MpInstallerResult -Path $resultLog -Stage protected_cache -Status completed -ExitCode 0
            Assert-MpInstallerCacheChain -CacheRoot $cache | Should -Not -BeNullOrEmpty
            (Get-Content -LiteralPath $resultLog -Raw) |
                Should -Match 'stage=protected_cache status=completed exit_code=0'
        }
        finally {
            if ($createdVendor) {
                $expectedVendor = [IO.Path]::GetFullPath('C:\ProgramData\8WestIT').TrimEnd('\')
                $expectedCache = [IO.Path]::GetFullPath('C:\ProgramData\8WestIT\InstallerCache').TrimEnd('\')
                if (-not [string]::Equals($paths.Vendor, $expectedVendor,
                        [StringComparison]::OrdinalIgnoreCase) -or
                    -not [string]::Equals($paths.Cache, $expectedCache,
                        [StringComparison]::OrdinalIgnoreCase)) {
                    throw 'Disposable cache cleanup path escaped its exact scope.'
                }
                $resultPath = Join-Path $paths.Cache $Script:RESULT_LOG_NAME
                if (Test-Path -LiteralPath $resultPath -PathType Leaf) {
                    [IO.File]::Delete($resultPath)
                }
                if (@(Get-ChildItem -LiteralPath $paths.Cache -Force).Count -ne 0) {
                    throw 'Disposable cache contains unexpected children; refusing recursive cleanup.'
                }
                [IO.Directory]::Delete($paths.Cache, $false)
                if (@(Get-ChildItem -LiteralPath $paths.Vendor -Force).Count -ne 0) {
                    throw 'Disposable vendor directory contains unexpected children; refusing recursive cleanup.'
                }
                [IO.Directory]::Delete($paths.Vendor, $false)
            }
        }
    }
}
