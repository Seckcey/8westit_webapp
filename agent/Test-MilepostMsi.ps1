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

function Write-MpMsiStream {
    param($Database, [string]$Query, [string]$Destination)
    $view = $Database.OpenView($Query)
    $record = $null
    $output = $null
    try {
        $null = $view.Execute()
        $record = $view.Fetch()
        if ($null -eq $record -or $record.FieldCount() -ne 1) { throw 'REFUSED: expected one MSI stream.' }
        $output = [IO.File]::Open($Destination, [IO.FileMode]::CreateNew, [IO.FileAccess]::Write, [IO.FileShare]::None)
        do {
            # msiReadStreamBytes: one byte per BSTR character. Latin1 preserves
            # exactly those byte values; ANSI translation would corrupt the PE.
            $chunk = [string]$record.ReadStream(1, 65536, 1)
            if ($chunk.Length -gt 0) {
                $bytes = [Text.Encoding]::GetEncoding(28591).GetBytes($chunk)
                $output.Write($bytes, 0, $bytes.Length)
            }
        } while ($chunk.Length -gt 0)
        if ($null -ne $view.Fetch()) { throw 'REFUSED: MSI stream is ambiguous.' }
    }
    finally {
        if ($output) { $output.Dispose() }
        try { $null = $view.Close() } catch { }
        foreach ($item in @($record,$view)) {
            if ($null -ne $item -and [Runtime.InteropServices.Marshal]::IsComObject($item)) {
                [void][Runtime.InteropServices.Marshal]::FinalReleaseComObject($item)
            }
        }
    }
}

function Test-MpCompanionHelperBytes {
    param($Database, [string]$MsiPath)
    $sequence = [int](Get-MpMsiScalar -Database $Database -Query "SELECT ``Sequence`` FROM ``File`` WHERE ``File``='EightWestAgentExe'")
    $media = @(Get-MpMsiRows -Database $Database -Query 'SELECT `LastSequence`,`Cabinet` FROM `Media` ORDER BY `DiskId`')
    $cabinet = $null
    foreach ($row in $media) { if ([int]$row.Values[0] -ge $sequence) { $cabinet = [string]$row.Values[1]; break } }
    if ([string]::IsNullOrEmpty($cabinet) -or $cabinet -notmatch '^#?[A-Za-z0-9_.-]+\.cab$') { throw 'REFUSED: Agent cabinet selection is invalid.' }
    $taskRoot = Join-Path ([IO.Path]::GetTempPath()) ('MilepostHelperProof-' + [Guid]::NewGuid().ToString('N'))
    $null = New-Item -ItemType Directory -Path $taskRoot
    $helper = Join-Path $taskRoot 'helper.exe'
    $cab = Join-Path $taskRoot 'payload.cab'
    $agent = Join-Path $taskRoot 'EightWestAgentExe'
    try {
        Write-MpMsiStream -Database $Database -Query "SELECT ``Data`` FROM ``Binary`` WHERE ``Name``='CompanionUpdateHelper'" -Destination $helper
        if ($cabinet.StartsWith('#')) {
            $stream = $cabinet.Substring(1)
            Write-MpMsiStream -Database $Database -Query "SELECT ``Data`` FROM ``_Streams`` WHERE ``Name``='$stream'" -Destination $cab
        } else {
            Copy-Item -LiteralPath (Join-Path (Split-Path -Parent $MsiPath) $cabinet) -Destination $cab
        }
        & (Join-Path $env:SystemRoot 'System32\expand.exe') '-F:EightWestAgentExe' $cab $taskRoot | Out-Null
        if ($LASTEXITCODE -ne 0 -or -not (Test-Path -LiteralPath $agent -PathType Leaf)) { throw 'REFUSED: cannot extract exact Agent cabinet member for helper provenance.' }
        if ((Get-FileHash -LiteralPath $helper -Algorithm SHA256).Hash -cne (Get-FileHash -LiteralPath $agent -Algorithm SHA256).Hash) {
            throw 'REFUSED: lifecycle Binary helper differs from the packaged Agent executable.'
        }
    }
    finally {
        # Three exact proof files; never install the MSI or recursively remove a
        # computed folder. Unexpected contents remain visible as a failure.
        foreach ($file in @($helper,$cab,$agent)) { if (Test-Path -LiteralPath $file -PathType Leaf) { Remove-Item -LiteralPath $file } }
        [IO.Directory]::Delete($taskRoot, $false)
    }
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

        # A same-release embedded/modular transition is a major upgrade, inside the transaction.
        # MSI ignores the fourth version component. Reject lower first-three versions as before.
        $upgrade = @(Get-MpMsiRows -Database $database -Query 'SELECT `VersionMin`,`VersionMax`,`Attributes`,`ActionProperty` FROM `Upgrade`')
        $replace = @($upgrade | Where-Object { $_.Values[3] -ceq 'WIX_UPGRADE_DETECTED' })
        $newer = @($upgrade | Where-Object { $_.Values[3] -ceq 'WIX_DOWNGRADE_DETECTED' })
        if ($replace.Count -ne 1 -or $replace[0].Values[1] -cne $productVersion -or
            ([int]$replace[0].Values[2] -band 512) -eq 0 -or ([int]$replace[0].Values[2] -band 2) -ne 0 -or
            $newer.Count -ne 1 -or $newer[0].Values[0] -cne $productVersion -or
            ([int]$newer[0].Values[2] -band 256) -ne 0 -or ([int]$newer[0].Values[2] -band 2) -eq 0) {
            throw 'REFUSED: MSI must replace same-version media and detect strictly newer products.'
        }
        $initialize = [int](Get-MpMsiScalar -Database $database -Query "SELECT ``Sequence`` FROM ``InstallExecuteSequence`` WHERE ``Action``='InstallInitialize'")
        $remove = [int](Get-MpMsiScalar -Database $database -Query "SELECT ``Sequence`` FROM ``InstallExecuteSequence`` WHERE ``Action``='RemoveExistingProducts'")
        $process = [int](Get-MpMsiScalar -Database $database -Query "SELECT ``Sequence`` FROM ``InstallExecuteSequence`` WHERE ``Action``='ProcessComponents'")
        if ($remove -le $initialize -or $remove -ge $process) { throw 'REFUSED: old-product removal must remain inside the new install transaction before component changes.' }
        $sequenceRows = @(Get-MpMsiRows -Database $database -Query 'SELECT `Action`,`Condition`,`Sequence` FROM `InstallExecuteSequence`')
        $sequenceByName = @{}
        foreach ($row in $sequenceRows) {
            if ($sequenceByName.ContainsKey($row.Values[0])) { throw 'REFUSED: duplicate installer action.' }
            $sequenceByName[$row.Values[0]] = $row
        }
        $orderedActions = @('CloseCompanionBeforeCost','CostInitialize','FileCost','CostFinalize','InstallValidate',
            'InstallInitialize','CloseCompanionBeforeMaintenance','InstallExecute','RemoveExistingProducts',
            'ProcessComponents','StopServices','DeleteServices','RemoveFiles','InstallFiles','InstallFinalize')
        $previousSequence = -1
        $uninstallOnly = 'REMOVE="ALL" AND NOT UPGRADINGPRODUCTCODE'
        $propertyAction = 'SetMpModuleStorePath'
        $removeAction = 'Wix4RemoveFoldersEx_X64'
        if (-not $sequenceByName.ContainsKey($propertyAction) -or -not $sequenceByName.ContainsKey($removeAction) -or
            $sequenceByName[$propertyAction].Values[1] -cne $uninstallOnly -or
            [int]$sequenceByName[$propertyAction].Values[2] -ge [int]$sequenceByName[$removeAction].Values[2] -or
            [int]$sequenceByName[$removeAction].Values[2] -ge [int]$sequenceByName['CostInitialize'].Values[2]) {
            throw 'REFUSED: fixed module store removal must be prepared only for uninstall, before costing.'
        }
        $setter = @(Get-MpMsiRows -Database $database -Query "SELECT ``Type``,``Source``,``Target`` FROM ``CustomAction`` WHERE ``Action``='SetMpModuleStorePath'")
        if ($setter.Count -ne 1 -or [int]$setter[0].Values[0] -ne 51 -or $setter[0].Values[1] -cne 'MpModuleStorePath' -or
            $setter[0].Values[2] -cne '[ProgramFiles64Folder]8 West IT\Agent\modules\') {
            throw 'REFUSED: module removal needs the private property and exact Program Files path.'
        }
        $removals = @(Get-MpMsiRows -Database $database -Query 'SELECT * FROM `Wix4RemoveFolderEx`')
        if ($removals.Count -ne 1 -or $removals[0].Values[1] -cne 'cmpAgentExe' -or
            $removals[0].Values[2] -cne 'MpModuleStorePath' -or [int]$removals[0].Values[3] -ne 2 -or
            $removals[0].Values[4] -cne $uninstallOnly) { throw 'REFUSED: expected exactly one uninstall-only module store row.' }
        $emptyFolders = @(Get-MpMsiRows -Database $database -Query 'SELECT `Directory_` FROM `CreateFolder` WHERE `Component_`=''cmpAgentExe''')
        if ($emptyFolders.Count -ne 2 -or (Compare-Object @('INSTALLFOLDER','CompanyDir') @($emptyFolders | ForEach-Object { $_.Values[0] })) -or
            [int]$sequenceByName['RemoveFolders'].Values[2] -le [int]$sequenceByName['RemoveFiles'].Values[2]) {
            throw 'REFUSED: expected empty install and vendor folder removal after file removal.'
        }
        foreach ($action in $orderedActions) {
            if (-not $sequenceByName.ContainsKey($action)) { throw "REFUSED: missing lifecycle sequence action $action." }
            $number = [int]$sequenceByName[$action].Values[2]
            if ($number -le $previousSequence) { throw 'REFUSED: Companion exit must actually execute before old-product/service/file changes.' }
            $previousSequence = $number
        }
        if ($sequenceByName.CloseCompanionBeforeMaintenance.Values[1] -cne 'NOT UPGRADINGPRODUCTCODE' -or
            $sequenceByName.CloseCompanionBeforeCost.Values[1] -cne 'NOT UPGRADINGPRODUCTCODE') {
            throw 'REFUSED: nested old-product uninstall must skip the lifecycle close action.'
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
        $westyFiles = [ordered]@{
            cmpWestyDesktop = @('WestyDesktopExe', 'WestyDesktop.exe')
            cmpWestyConfig = @('WestyDesktopConfig', 'WestyDesktop.exe.config')
            cmpWestyWebViewCore = @('WestyWebViewCore', 'Microsoft.Web.WebView2.Core.dll')
            cmpWestyWebViewForms = @('WestyWebViewForms', 'Microsoft.Web.WebView2.WinForms.dll')
            cmpWestyWebViewLoader = @('WestyWebViewLoader', 'WebView2Loader.dll')
            cmpCodexRuntime = @('CodexRuntimeExe', 'codex.exe')
            cmpCodexLicense = @('CodexRuntimeLicense', 'LICENSE')
            cmpCodexNotice = @('CodexRuntimeNotice', 'NOTICE')
            cmpCuaRuntime = @('CuaRuntimeExe', 'cua-driver.exe')
            cmpCuaLicense = @('CuaRuntimeLicense', 'CUA-LICENSE.txt')
            cmpCuaNotice = @('CuaRuntimeNotice', 'CUA-NOTICE.txt')
        }
        if ($parents['RUNTIMEFOLDER'] -cne 'INSTALLFOLDER') { throw 'REFUSED: execution runtime must use the protected agent directory.' }
        $runtimeComponents = @(Get-MpMsiRows -Database $database -Query "SELECT ``Component``,``Attributes`` FROM ``Component`` WHERE ``Directory_``='RUNTIMEFOLDER'")
        if ($runtimeComponents.Count -ne 3) { throw 'REFUSED: incomplete pinned execution runtime or license files.' }
        if (Compare-Object @($runtimeComponents | ForEach-Object { $_.Values[0] } | Sort-Object) @('cmpCodexLicense','cmpCodexNotice','cmpCodexRuntime')) {
            throw 'REFUSED: unexpected execution runtime components.'
        }
        $runtimeDirectory = Get-MpMsiScalar -Database $database -Query "SELECT ``DefaultDir`` FROM ``Directory`` WHERE ``Directory``='RUNTIMEFOLDER'"
        if (($runtimeDirectory -split '\|')[-1] -cne 'Runtime') { throw 'REFUSED: execution runtime folder name changed.' }
        foreach ($row in $runtimeComponents) {
            if (([int]$row.Values[1] -band 256) -eq 0) { throw 'REFUSED: runtime component is not x64.' }
        }
        $runtimeSize = Get-MpMsiScalar -Database $database -Query "SELECT ``FileSize`` FROM ``File`` WHERE ``File``='CodexRuntimeExe'"
        if ($runtimeSize -cne '326875440') { throw 'REFUSED: bundled execution runtime has an unexpected size.' }
        if ($parents['CUAFOLDER'] -cne 'INSTALLFOLDER') { throw 'REFUSED: Cua must use the protected agent directory.' }
        $cuaComponents = @(Get-MpMsiRows -Database $database -Query "SELECT ``Component``,``Attributes`` FROM ``Component`` WHERE ``Directory_``='CUAFOLDER'")
        if ($cuaComponents.Count -ne 3 -or (Compare-Object @($cuaComponents | ForEach-Object { $_.Values[0] } | Sort-Object) @('cmpCuaLicense','cmpCuaNotice','cmpCuaRuntime'))) { throw 'REFUSED: Cua payload or license inventory changed.' }
        $cuaDirectory = Get-MpMsiScalar -Database $database -Query "SELECT ``DefaultDir`` FROM ``Directory`` WHERE ``Directory``='CUAFOLDER'"
        if (($cuaDirectory -split '\|')[-1] -cne 'Cua') { throw 'REFUSED: Cua folder name changed.' }
        foreach ($row in $cuaComponents) { if (([int]$row.Values[1] -band 256) -eq 0) { throw 'REFUSED: Cua component is not x64.' } }
        $cuaSize = Get-MpMsiScalar -Database $database -Query "SELECT ``FileSize`` FROM ``File`` WHERE ``File``='CuaRuntimeExe'"
        if ($cuaSize -cne '35312976') { throw 'REFUSED: bundled Cua runtime has an unexpected size.' }
        # Component count alone does not prove that the installable feature owns
        # each file. Check the real keypaths, conditions and feature membership.
        $feature = @(Get-MpMsiRows -Database $database `
            -Query "SELECT ``Level``,``Attributes`` FROM ``Feature`` WHERE ``Feature``='MainFeature'")
        if ($feature.Count -ne 1 -or $feature[0].Values[0] -ne '1' -or $feature[0].Values[1] -ne '0') {
            throw 'REFUSED: the Agent and Westy feature must be selected for a local default install.'
        }
        foreach ($component in $westyFiles.Keys) {
            $expected = $westyFiles[$component]
            $file = @(Get-MpMsiRows -Database $database `
                -Query "SELECT ``File``,``FileName`` FROM ``File`` WHERE ``Component_``='$component'")
            $member = @(Get-MpMsiRows -Database $database `
                -Query "SELECT ``Feature_`` FROM ``FeatureComponents`` WHERE ``Component_``='$component'")
            $keypath = @(Get-MpMsiRows -Database $database `
                -Query "SELECT ``Condition``,``KeyPath`` FROM ``Component`` WHERE ``Component``='$component'")
            if ($file.Count -ne 1 -or $file[0].Values[0] -cne $expected[0] -or
                ($file[0].Values[1] -split '\|')[-1] -cne $expected[1] -or
                $member.Count -ne 1 -or $member[0].Values[0] -cne 'MainFeature' -or
                $keypath.Count -ne 1 -or $keypath[0].Values[0] -ne '' -or $keypath[0].Values[1] -cne $expected[0]) {
                throw "REFUSED: Westy payload $component must have its exact file, unconditional keypath and MainFeature membership."
            }
        }
        $run = @(Get-MpMsiRows -Database $database `
            -Query "SELECT ``Root``,``Key``,``Name``,``Value`` FROM ``Registry`` WHERE ``Component_``='cmpWestyDesktop'")
        if ($run.Count -ne 1 -or $run[0].Values[0] -ne '2' -or
            $run[0].Values[1] -ne 'Software\Microsoft\Windows\CurrentVersion\Run' -or
            $run[0].Values[2] -ne '8WestWesty' -or $run[0].Values[3] -ne '"[#WestyDesktopExe]" --background') {
            throw 'REFUSED: Westy logon startup must use the ordinary Explorer Run entry.'
        }
        $shortcut = @(Get-MpMsiRows -Database $database `
            -Query "SELECT ``Directory_``,``Component_``,``Target``,``Arguments``,``WkDir`` FROM ``Shortcut`` WHERE ``Shortcut``='WestyStartMenu'")
        if ($shortcut.Count -ne 1 -or ($shortcut[0].Values -join '|') -cne
            'ProgramMenuFolder|cmpWestyDesktop|MainFeature|--show|WESTYFOLDER') {
            throw 'REFUSED: the Westy Start menu shortcut must visibly open the packaged companion.'
        }
        $westyServices = @(Get-MpMsiRows -Database $database `
            -Query "SELECT ``Name`` FROM ``ServiceInstall`` WHERE ``Component_``='cmpWestyDesktop'")
        if ($westyServices.Count -ne 0) { throw 'REFUSED: Westy must not be a Windows service.' }

        $customActions = @(Get-MpMsiRows -Database $database `
            -Query 'SELECT `Action`,`Source`,`Target` FROM `CustomAction`')
        $closeAction = @(Get-MpMsiRows -Database $database -Query "SELECT ``Type``,``Source``,``Target`` FROM ``CustomAction`` WHERE ``Action``='CloseCompanionBeforeMaintenance'")
        $preCostAction = @(Get-MpMsiRows -Database $database -Query "SELECT ``Type``,``Source``,``Target`` FROM ``CustomAction`` WHERE ``Action``='CloseCompanionBeforeCost'")
        if ($preCostAction.Count -ne 1 -or ($preCostAction[0].Values -join '|') -cne '2|CompanionUpdateHelper|--close-companion-before-cost') {
            throw 'REFUSED: pre-cost exit must be a checked synchronous immediate Binary EXE using the actual caller.'
        }
        if ($closeAction.Count -ne 1 -or ($closeAction[0].Values -join '|') -cne '3074|CompanionUpdateHelper|--close-companion-for-update') {
            throw 'REFUSED: lifecycle close must be a checked synchronous deferred non-impersonating incoming Binary EXE.'
        }
        $flatActions = (($customActions | ForEach-Object { $_.Values -join '|' }) -join "`n")
        if ($flatActions -match '_X86') {
            throw 'REFUSED: MSI contains an x86 WiX custom action/helper.'
        }
        if ($flatActions -match 'CodexRuntime|codex\.exe|exec-server|CuaRuntime|cua-driver\.exe') { throw 'REFUSED: installer cannot launch or modify the execution runtime.' }
        if ($flatActions -notmatch 'Wix4ExecServiceConfig_X64') {
            throw 'REFUSED: MSI does not contain the expected x64 WiX service-config action.'
        }

        # Detached media retains exactly the same installed components. Verify the real Media/File
        # mapping plus pre-sign hashes, not just the source XML or the small MSI's size.
        $layoutRows = @(Get-MpMsiRows -Database $database -Query "SELECT ``Value`` FROM ``Property`` WHERE ``Property``='MP_PACKAGE_LAYOUT'")
        $layout = if ($layoutRows.Count -eq 1) { $layoutRows[0].Values[0] } else { 'embedded' }
        if ($layout -eq 'modular-v1') {
            if ((Get-Item -LiteralPath $resolved).Length -ge 25000000) { throw 'REFUSED: modular starter exceeds 25,000,000 bytes.' }
            $sealed = @(ConvertFrom-Json -InputObject (Get-MpMsiScalar -Database $database -Query "SELECT ``Value`` FROM ``Property`` WHERE ``Property``='MP_PACKAGE_PAYLOADS'"))
            $media = @(Get-MpMsiRows -Database $database -Query 'SELECT `DiskId`,`LastSequence`,`Cabinet` FROM `Media` ORDER BY `DiskId`')
            if ($media.Count -ne ($sealed.Count + 1) -or $media[0].Values[2] -cne '#core.cab' -or $sealed.Count -lt 1 -or $sealed.Count -gt 2) { throw 'REFUSED: unexpected modular media.' }
            for ($i=0; $i -lt $sealed.Count; $i++) {
                $p = $sealed[$i]; $name = if ($i -eq 0) { 'execution' } else { 'remote' }
                if ($p.module -cne $name -or $p.filename -cne ('milepost-' + $name + '.cab') -or $media[$i+1].Values[2] -cne $p.filename) { throw 'REFUSED: module cabinet selection changed.' }
                $cab = Join-Path (Split-Path -Parent $resolved) $p.filename
                if ((Get-Item -LiteralPath $cab).Length -ne $p.bytes -or (Get-FileHash -LiteralPath $cab -Algorithm SHA256).Hash.ToLowerInvariant() -cne $p.sha256) { throw 'REFUSED: cabinet does not match its sealed hash.' }
            }
            $executionFirst = [int]$media[0].Values[1]; $executionLast = [int]$media[1].Values[1]
            foreach ($id in @('CodexRuntimeExe','CodexRuntimeLicense','CodexRuntimeNotice','CuaRuntimeExe','CuaRuntimeLicense','CuaRuntimeNotice')) {
                $seq = [int](Get-MpMsiScalar -Database $database -Query "SELECT ``Sequence`` FROM ``File`` WHERE ``File``='$id'")
                if ($seq -le $executionFirst -or $seq -gt $executionLast) { throw 'REFUSED: execution file is not in its selected cabinet.' }
            }
            foreach ($id in @('EightWestAgentExe','WestyDesktopExe')) {
                if ([int](Get-MpMsiScalar -Database $database -Query "SELECT ``Sequence`` FROM ``File`` WHERE ``File``='$id'") -gt $executionFirst) { throw 'REFUSED: Agent and Westy must remain in the starter.' }
            }
        } elseif ($layout -ne 'embedded') { throw 'REFUSED: unknown package layout.' }

        Test-MpCompanionHelperBytes -Database $database -MsiPath $resolved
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
