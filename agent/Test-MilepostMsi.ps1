<#
  Fail-closed validation for a produced Milepost MSI.

  This intentionally inspects the MSI database itself. Source strings such as
  ProgramFiles64Folder or Bitness="always64" are not proof that WiX emitted an
  x64 package; WiX defaults to x86 unless the build selects an architecture.
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory)][string]$MsiPath,
    [string]$ExpectedVersion = ''
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

function Get-MpMsiRows {
    param(
        [Parameter(Mandatory)]$Database,
        [Parameter(Mandatory)][string]$Query
    )

    $rows = @()
    $view = $Database.OpenView($Query)
    try {
        $null = $view.Execute()
        while ($null -ne ($record = $view.Fetch())) {
            try {
                $values = @()
                for ($i = 1; $i -le $record.FieldCount(); $i++) {
                    $values += [string]$record.StringData($i)
                }
                # Wrap each record so PowerShell never unrolls a one-row/two-column
                # result into two unrelated pipeline strings.
                $rows += [pscustomobject]@{ Values = $values }
            }
            finally {
                if ([Runtime.InteropServices.Marshal]::IsComObject($record)) {
                    [void][Runtime.InteropServices.Marshal]::FinalReleaseComObject($record)
                }
            }
        }
    }
    finally {
        try { $null = $view.Close() } catch { }
        if ([Runtime.InteropServices.Marshal]::IsComObject($view)) {
            [void][Runtime.InteropServices.Marshal]::FinalReleaseComObject($view)
        }
    }
    return $rows
}

function Get-MpMsiScalar {
    param(
        [Parameter(Mandatory)]$Database,
        [Parameter(Mandatory)][string]$Query
    )
    $rows = @(Get-MpMsiRows -Database $Database -Query $Query)
    if ($rows.Count -ne 1 -or $rows[0].Values.Count -ne 1) {
        throw "Expected exactly one MSI value for query: $Query"
    }
    return [string]$rows[0].Values[0]
}

function Test-MilepostMsi {
    [CmdletBinding()]
    param(
        [Parameter(Mandatory)][string]$Path,
        [string]$Version = ''
    )

    $resolved = (Resolve-Path -LiteralPath $Path -ErrorAction Stop).Path
    if ([IO.Path]::GetExtension($resolved) -ine '.msi') {
        throw "Milepost package validation requires an .msi file: $resolved"
    }

    $installer = $null
    $database = $null
    $summary = $null
    try {
        $installer = New-Object -ComObject WindowsInstaller.Installer
        $database = $installer.OpenDatabase($resolved, 0)
        $summary = $database.SummaryInformation(0)
        $template = [string]$summary.Property(7)
        if ($template -notmatch '^x64(?:;|$)') {
            throw "REFUSED: $resolved is not an x64 MSI (SummaryInformation Template='$template')."
        }

        $productVersion = Get-MpMsiScalar -Database $database `
            -Query "SELECT ``Value`` FROM ``Property`` WHERE ``Property``='ProductVersion'"
        if (-not [string]::IsNullOrWhiteSpace($Version)) {
            $want = $Version.Trim()
            if (($want -split '\.').Count -eq 3) { $want += '.0' }
            if ($productVersion -cne $want) {
                throw "REFUSED: MSI ProductVersion '$productVersion' does not equal expected '$want'."
            }
        }

        $directories = @(Get-MpMsiRows -Database $database `
            -Query 'SELECT `Directory`,`Directory_Parent`,`DefaultDir` FROM `Directory`')
        $parents = @{}
        foreach ($row in $directories) {
            $parents[[string]$row.Values[0]] = [string]$row.Values[1]
        }
        if (-not $parents.ContainsKey('INSTALLFOLDER')) {
            throw 'REFUSED: MSI has no INSTALLFOLDER directory.'
        }
        $cursor = 'INSTALLFOLDER'
        $seen = @{}
        $usesProgramFiles64 = $false
        while (-not [string]::IsNullOrWhiteSpace($cursor) -and -not $seen.ContainsKey($cursor)) {
            $seen[$cursor] = $true
            if ($cursor -eq 'ProgramFilesFolder' -or $cursor -eq 'ProgramFiles6432Folder') {
                throw "REFUSED: INSTALLFOLDER resolves through non-canonical $cursor."
            }
            if ($cursor -eq 'ProgramFiles64Folder') { $usesProgramFiles64 = $true; break }
            if (-not $parents.ContainsKey($cursor)) { break }
            $cursor = [string]$parents[$cursor]
        }
        if (-not $usesProgramFiles64) {
            throw 'REFUSED: INSTALLFOLDER does not resolve through ProgramFiles64Folder.'
        }

        $components = @(Get-MpMsiRows -Database $database `
            -Query "SELECT ``Component``,``Attributes`` FROM ``Component`` WHERE ``Directory_``='INSTALLFOLDER'")
        if ($components.Count -lt 1) { throw 'REFUSED: MSI has no INSTALLFOLDER components.' }
        foreach ($row in $components) {
            $attributes = [int]$row.Values[1]
            if (($attributes -band 256) -eq 0) {
                throw "REFUSED: component '$($row.Values[0])' is not marked 64-bit (Attributes=$attributes)."
            }
        }

        if ($parents['WESTYFOLDER'] -ne 'INSTALLFOLDER') {
            throw 'REFUSED: Westy must be installed below the protected agent directory.'
        }
        $westyComponents = @(Get-MpMsiRows -Database $database `
            -Query "SELECT ``Component``,``Attributes`` FROM ``Component`` WHERE ``Directory_``='WESTYFOLDER'")
        if ($westyComponents.Count -ne 5) { throw 'REFUSED: incomplete Westy executable/runtime components.' }
        foreach ($row in $westyComponents) {
            if (([int]$row.Values[1] -band 256) -eq 0) { throw 'REFUSED: a Westy component is not 64-bit.' }
        }
        $run = @(Get-MpMsiRows -Database $database `
            -Query "SELECT ``Root``,``Key``,``Name``,``Value`` FROM ``Registry`` WHERE ``Component_``='cmpWestyDesktop'")
        if ($run.Count -ne 1 -or $run[0].Values[0] -ne '2' -or
            $run[0].Values[1] -ne 'Software\Microsoft\Windows\CurrentVersion\Run' -or
            $run[0].Values[2] -ne '8WestWesty' -or $run[0].Values[3] -ne '"[#WestyDesktopExe]"') {
            throw 'REFUSED: Westy logon startup must use the ordinary Explorer Run entry.'
        }
        $westyServices = @(Get-MpMsiRows -Database $database `
            -Query "SELECT ``Name`` FROM ``ServiceInstall`` WHERE ``Component_``='cmpWestyDesktop'")
        if ($westyServices.Count -ne 0) { throw 'REFUSED: Westy must not be a Windows service.' }

        $customActions = @(Get-MpMsiRows -Database $database `
            -Query 'SELECT `Action`,`Source`,`Target` FROM `CustomAction`')
        $flatActions = (($customActions | ForEach-Object { $_.Values -join '|' }) -join "`n")
        if ($flatActions -match '_X86') {
            throw 'REFUSED: MSI contains an x86 WiX custom action/helper.'
        }
        if ($flatActions -notmatch 'Wix4ExecServiceConfig_X64') {
            throw 'REFUSED: MSI does not contain the expected x64 WiX service-config action.'
        }

        return [pscustomobject]@{
            Path = $resolved
            Architecture = 'x64'
            Template = $template
            ProductVersion = $productVersion
            InstallRoot = 'ProgramFiles64Folder'
            ComponentsChecked = $components.Count
        }
    }
    finally {
        foreach ($comObject in @($summary, $database, $installer)) {
            if ($null -ne $comObject -and [Runtime.InteropServices.Marshal]::IsComObject($comObject)) {
                [void][Runtime.InteropServices.Marshal]::FinalReleaseComObject($comObject)
            }
        }
    }
}

if ($MyInvocation.InvocationName -ne '.') {
    $result = Test-MilepostMsi -Path $MsiPath -Version $ExpectedVersion
    Write-Host ("Milepost MSI validated: {0} architecture={1} version={2} root={3} components={4}" -f `
        $result.Path, $result.Architecture, $result.ProductVersion, $result.InstallRoot, $result.ComponentsChecked) `
        -ForegroundColor Green
}
