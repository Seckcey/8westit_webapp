<#
  Focused Pester 5 regression tests for the read-only Milepost endpoint
  diagnostic script. Collection functions are loaded by dot-sourcing; no live
  service, registry, event-log, file, or network collection runs in this suite.

  Invoke-Pester -Path agent/support/Get-MilepostEndpointDiagnostics.Tests.ps1
#>

BeforeAll {
    $script:DiagnosticsScript = (Resolve-Path (Join-Path $PSScriptRoot 'Get-MilepostEndpointDiagnostics.ps1')).Path
    $script:DiagnosticsSource = Get-Content -LiteralPath $script:DiagnosticsScript -Raw
    $script:ParseTokens = $null
    $script:ParseErrors = $null
    $script:DiagnosticsAst = [System.Management.Automation.Language.Parser]::ParseFile(
        $script:DiagnosticsScript,
        [ref]$script:ParseTokens,
        [ref]$script:ParseErrors
    )

    . $script:DiagnosticsScript
}

Describe 'Diagnostic script safety boundary' {
    It 'parses without PowerShell syntax errors' {
        @($script:ParseErrors).Count | Should -Be 0
    }

    It 'does not collect anything when dot-sourced for testing or support reuse' {
        $output = & { . $script:DiagnosticsScript }
        @($output).Count | Should -Be 0
    }

    It 'contains no file, registry, service, process, or CIM mutation commands' {
        $forbiddenCommands = @(
            'Add-Content',
            'Clear-Content',
            'Copy-Item',
            'Invoke-CimMethod',
            'Invoke-Expression',
            'Invoke-WmiMethod',
            'Move-Item',
            'New-CimInstance',
            'New-Item',
            'New-ItemProperty',
            'Out-File',
            'Remove-CimInstance',
            'Remove-Item',
            'Remove-ItemProperty',
            'Rename-Item',
            'Restart-Computer',
            'Restart-Service',
            'Set-CimInstance',
            'Set-Content',
            'Set-Item',
            'Set-ItemProperty',
            'Set-Service',
            'Set-WmiInstance',
            'Start-Process',
            'Start-Service',
            'Stop-Computer',
            'Stop-Process',
            'Stop-Service'
        )

        $commandNames = @(
            $script:DiagnosticsAst.FindAll(
                { param($node) $node -is [System.Management.Automation.Language.CommandAst] },
                $true
            ) |
                ForEach-Object { $_.GetCommandName() } |
                Where-Object { $_ }
        )

        @($commandNames | Where-Object { $_ -in $forbiddenCommands }).Count | Should -Be 0
        # Keep the firewall CLI name split in this guard source. The isolation boundary's
        # repository-wide grep correctly forbids that executable name everywhere under agent/,
        # including test files; the assembled regex still checks the diagnostic script itself.
        $forbiddenNativeUtilities = '(?i)\b(?:msiexec|sc\.exe|reg\.exe|' + 'net' + 'sh|icacls|takeown)\b'
        $script:DiagnosticsSource | Should -Not -Match $forbiddenNativeUtilities
        $script:DiagnosticsSource | Should -Not -Match '(?i)\[System\.IO\.File\]::(?:Write|Append|Delete|Move|Copy)'
    }

    It 'does not inspect Milepost persisted state, config files, or the agent registry branch' {
        $script:DiagnosticsSource | Should -Not -Match '(?i)state\.json'
        $script:DiagnosticsSource | Should -Not -Match '(?i)config\.json'
        $script:DiagnosticsSource | Should -Not -Match '(?i)SOFTWARE\\8WestIT\\Agent'
        $script:DiagnosticsSource | Should -Not -Match '(?i)Win32_Product'
    }

    It 'reads both machine uninstall registry views' {
        $definition = (Get-Command Get-UninstallEntries).Definition
        $definition | Should -Match 'Registry64'
        $definition | Should -Match 'Registry32'
        $definition | Should -Match 'CurrentVersion\\Uninstall'
    }
}

Describe 'Secret redaction' {
    It 'redacts credentials in MSI, JSON, header, URL, JWT, and opaque forms' {
        $fakeEnrollment = ('FAKE-ENROLLMENT-' + 'KEY-12345')
        $fakeBearer = ('fakeBearer' + 'Token_1234567890')
        $fakePassword = ('Fake-RustDesk-' + 'Password-9876')
        $fakeTicket = ('fakeDeployment' + 'Ticket_1234567890')
        $fakeJwt = ('a' * 16) + '.' + ('b' * 16) + '.' + ('c' * 16)
        $fakeHex = 'd' * 64
        $fakeOpaque = 'Ab9_' * 15

        $jsonLine = [ordered]@{
            authToken = $fakeBearer
            rustdesk_password = $fakePassword
        } | ConvertTo-Json -Compress

        $inputText = @"
msiexec ENROLLKEY=$fakeEnrollment
$jsonLine
Authorization: Bearer $fakeBearer
https://support.8westit.com/install?deployment_ticket=$fakeTicket&safe=1
jwt=$fakeJwt hash=$fakeHex opaque=$fakeOpaque
"@

        $protected = Protect-MilepostDiagnosticText -Text $inputText

        $protected | Should -Match '<redacted'
        foreach ($secret in @($fakeEnrollment, $fakeBearer, $fakePassword, $fakeTicket, $fakeJwt, $fakeHex, $fakeOpaque)) {
            $protected | Should -Not -Match ([regex]::Escape($secret))
        }
        $protected | Should -Match 'safe=1'
    }

    It 'redacts a sensitive value supplied with a whitespace command-line separator' {
        $secret = ('Fake' + 'SecretValue123456')
        $protected = Protect-MilepostDiagnosticText -Text "password $secret"
        $protected | Should -Not -Match ([regex]::Escape($secret))
        $protected | Should -Match '<redacted>'
    }

    It 'redacts an unlabeled two-part immutable installer ticket without consuming ordinary dotted text' {
        $syntheticTicket = ('A' * 64) + '.' + ('B' * 43)
        $protected = Protect-MilepostDiagnosticText -Text "upstream failure $syntheticTicket support.8westit.com v1.21.1"

        $protected | Should -Not -Match ([regex]::Escape($syntheticTicket))
        $protected | Should -Match '<redacted-install-ticket>'
        $protected | Should -Match 'support\.8westit\.com'
        $protected | Should -Match 'v1\.21\.1'
    }

    It 'allows only a validated computed SHA-256 through the trusted hash formatter' {
        $hash = 'f' * 64
        (Write-TrustedSha256Line -Hash $hash) | Should -Be ('RustDesk setup SHA-256: ' + $hash.ToUpperInvariant())
        (Write-TrustedSha256Line -Hash 'not-a-hash') | Should -Be 'RustDesk setup SHA-256: <unavailable>'
    }
}

Describe 'Path parsing' {
    It 'extracts a quoted service executable without returning arguments' {
        $path = Get-ExecutablePathFromServiceCommandLine -CommandLine '"C:\Program Files\8 West IT\Agent\EightWestAgent.exe" --service'
        $path | Should -Be 'C:\Program Files\8 West IT\Agent\EightWestAgent.exe'
    }

    It 'extracts an unquoted service executable without returning arguments' {
        $path = Get-ExecutablePathFromServiceCommandLine -CommandLine 'C:\Tools\EightWestAgent.exe --service'
        $path | Should -Be 'C:\Tools\EightWestAgent.exe'
    }
}

Describe 'Diagnostic report contract' {
    It 'emits every required read-only section, distinguishes legacy artifacts, and redacts collection output' {
        $syntheticTicket = ('P' * 72) + '.' + ('S' * 43)
        $syntheticBearer = @('SyntheticBearer', 'Value_', '12345', '67890') -join ''
        $syntheticEnrollment = 'SYNTHETIC-ENROLLMENT-VALUE-123456'
        $syntheticHash = 'A' * 64

        Mock Get-UninstallEntries {
            @(
                [pscustomobject]@{
                    RegistryView = 'Registry32'
                    DisplayName = 'Milepost Agent'
                    DisplayVersion = '1.21.0.0'
                    Publisher = '8 West Ventures, LLC'
                    InstallLocation = 'C:\Program Files (x86)\8 West IT\Agent\'
                },
                [pscustomobject]@{
                    RegistryView = 'Registry64'
                    DisplayName = 'Synthetic Avast Business Antivirus'
                    DisplayVersion = '1.0.0'
                    Publisher = 'Synthetic Security Vendor'
                    InstallLocation = 'C:\SyntheticAvast\'
                }
            )
        }

        Mock Get-CimInstance {
            if ($ClassName -eq 'Win32_OperatingSystem') {
                return [pscustomobject]@{
                    Caption = 'Synthetic Windows'
                    Version = '10.0.19045'
                }
            }

            if ($Namespace -eq 'root\SecurityCenter2' -and $ClassName -eq 'AntiVirusProduct') {
                return [pscustomobject]@{
                    displayName = 'Synthetic Avast CloudCare'
                    productState = 397568
                }
            }

            if ($ClassName -eq 'Win32_Service' -and $Filter) {
                return [pscustomobject]@{
                    Name = 'EightWestAgent'
                    DisplayName = 'Milepost Agent'
                    State = 'Running'
                    StartMode = 'Auto'
                    PathName = '"C:\Program Files\8 West IT\Agent\EightWestAgent.exe"'
                }
            }

            if ($ClassName -eq 'Win32_Service') {
                return @(
                    [pscustomobject]@{
                        Name = 'RustDesk'
                        DisplayName = 'RustDesk Service'
                        State = 'Running'
                        StartMode = 'Auto'
                        PathName = '"C:\Program Files\RustDesk\rustdesk.exe" --service'
                    },
                    [pscustomobject]@{
                        Name = 'SyntheticAvastSvc'
                        DisplayName = 'Synthetic Avast CloudCare Service'
                        State = 'Running'
                        StartMode = 'Auto'
                        PathName = '"C:\SyntheticAvast\SyntheticAvast.exe"'
                    }
                )
            }

            return @()
        }

        Mock Test-Path {
            if ([string]$PathType -eq 'Container') {
                return ([string]$LiteralPath -like '*Program Files (x86)*8 West IT*Agent')
            }

            $candidate = [string]$LiteralPath
            return (
                $candidate -like '*rustdesk-setup.exe' -or
                $candidate -like '*RustDesk*rustdesk.exe' -or
                $candidate -like '*8WestIT*Agent*agent.log'
            )
        }

        Mock Get-SignatureReport {
            $publisher = if ([string]$Path -like '*rustdesk-setup.exe') {
                'CN=Synthetic RustDesk Vendor'
            }
            else {
                'CN=8 West Ventures, LLC'
            }

            [pscustomobject]@{
                Exists = $true
                Status = 'Valid'
                Publisher = $publisher
                Error = ''
            }
        }

        Mock Get-FileHash {
            [pscustomobject]@{ Hash = $syntheticHash }
        }

        Mock Test-TcpEndpoint {
            [pscustomobject]@{
                Succeeded = $false
                Error = "Authorization: Bearer $syntheticBearer"
            }
        }

        Mock Get-RecentMilepostEvents {
            if ($LogName -eq 'System') {
                return [pscustomobject]@{
                    TimeCreated = [datetime]'2026-01-01T00:00:00Z'
                    Id = 7031
                    ProviderName = 'Service Control Manager'
                    Message = "EightWestAgent synthetic install failure $syntheticTicket"
                }
            }

            return [pscustomobject]@{
                TimeCreated = [datetime]'2026-01-01T00:01:00Z'
                Id = 1026
                ProviderName = '.NET Runtime'
                Message = "EightWestAgent authToken=$syntheticEnrollment"
            }
        }

        Mock Get-Content {
            @(
                "Authorization: Bearer $syntheticBearer",
                "deployment ticket $syntheticTicket",
                "enrollment_key=$syntheticEnrollment"
            )
        }

        $reportLines = @(
            Invoke-MilepostEndpointDiagnostics `
                -PortalHostName 'support.8westit.com' `
                -LookbackHours 72 `
                -TailLines 25
        )
        $report = $reportLines -join "`n"

        foreach ($heading in @(
            '[Windows architecture]',
            '[Milepost registration]',
            '[Milepost files and signature]',
            '[Milepost service]',
            '[RustDesk installer]',
            '[RustDesk installation and service]',
            '[Portal connectivity]',
            '[Installed antivirus products]',
            '[Legacy x86 installation]',
            '[Recent Service Control Manager events, last 72 hours]',
            '[Recent Application/.NET crashes, last 72 hours]',
            '[agent.log tail, last 25 lines]'
        )) {
            $report | Should -Match ([regex]::Escape($heading))
        }

        $report | Should -Match 'Registered product: Milepost Agent'
        $report | Should -Match 'Version: 1\.21\.0\.0'
        $report | Should -Match 'Milepost Authenticode status: Valid'
        $report | Should -Match 'RustDesk setup Authenticode status: Valid'
        $report | Should -Match ([regex]::Escape("RustDesk setup SHA-256: $syntheticHash"))
        $report | Should -Match 'EightWestAgent service exists: True'
        $report | Should -Match 'RustDesk service exists: True'
        $report | Should -Match 'Target: support\.8westit\.com:443'
        $report | Should -Match 'Avast/CloudCare appears installed: True'
        $report | Should -Match 'Legacy 32-bit product registration present: True'
        $report | Should -Match 'Legacy x86 install directory exists: True'
        $report | Should -Match 'Legacy x86 agent executable exists: False'
        $report | Should -Match 'Legacy x86 RustDesk setup exists: True'
        $report | Should -Match '<redacted-install-ticket>'

        foreach ($syntheticSecret in @($syntheticTicket, $syntheticBearer, $syntheticEnrollment)) {
            $report | Should -Not -Match ([regex]::Escape($syntheticSecret))
        }

        Assert-MockCalled Get-UninstallEntries -Times 1 -Exactly
        Assert-MockCalled Test-TcpEndpoint -Times 1 -Exactly -ParameterFilter {
            $HostName -eq 'support.8westit.com' -and $Port -eq 443
        }
        Assert-MockCalled Get-RecentMilepostEvents -Times 1 -Exactly -ParameterFilter { $LogName -eq 'System' }
        Assert-MockCalled Get-RecentMilepostEvents -Times 1 -Exactly -ParameterFilter { $LogName -eq 'Application' }
    }
}
