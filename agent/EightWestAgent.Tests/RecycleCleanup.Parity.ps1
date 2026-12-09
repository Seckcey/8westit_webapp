# Run the unchanged catalog bytes and the native job against two copies of each NTFS fixture.
$ErrorActionPreference = 'Stop'
if ($PSVersionTable.PSVersion.Major -ne 5 -or $PSVersionTable.PSVersion.Minor -ne 1) {
    throw 'Use Windows PowerShell 5.1.'
}
$bin = Join-Path $PSScriptRoot 'bin/Release/net48'
[void][Reflection.Assembly]::LoadFrom((Join-Path $bin 'EightWestAgent.exe'))
[void][Reflection.Assembly]::LoadFrom((Join-Path $bin 'EightWestAgent.Tests.exe'))
$used = [IO.Directory]::GetLogicalDrives()
$letter = 'H','G','F','E','D' | Where-Object { ($_ + ':\') -notin $used } | Select-Object -First 1
if (!$letter) { throw 'Parity needs a free D through H drive letter for a temporary fixture.' }
$fixtureDrive = $letter + ':'
$catalog = Join-Path $PSScriptRoot '../../tests/repo/repair_data_drive_catalog.js'
$entry = node $catalog $letter | ConvertFrom-Json
if ($LASTEXITCODE -ne 0 -or $entry.letter -cne $letter -or !$entry.body) { throw 'Missing catalog body.' }
$sha = [Security.Cryptography.SHA256]::Create()
try { $hash = [BitConverter]::ToString($sha.ComputeHash([Text.Encoding]::UTF8.GetBytes($entry.body))).Replace('-','').ToLowerInvariant() }
finally { $sha.Dispose() }
$pins = [IO.File]::ReadAllText((Join-Path $PSScriptRoot '../../portal/lib/script_catalog_pins.php'))
if (!$pins.Contains("'$($entry.key)' => '$hash'")) { throw 'Catalog body differs from its reviewed pin.' }

$scratch = [IO.Directory]::CreateDirectory((Join-Path ([IO.Path]::GetTempPath()) ('recycle-parity-' + [guid]::NewGuid().ToString('N'))))
$recipe = Join-Path $scratch.FullName 'catalog.ps1'
try {
    [IO.File]::WriteAllText($recipe, $entry.body)
    $openInfo = @(Select-String -LiteralPath $recipe -SimpleMatch '$info = Open-Entry $folder $pair.Info.Name 0x10001')
    if ($openInfo.Count -ne 1) { throw 'Cannot locate the shared-SID race in the reviewed body.' }
    $runCatalog = [Func[EightWest.Agent.Tests.RecycleCleanupFixtures,EightWest.Agent.JobResult]] {
        param($fixtureCase)
        function Get-Date { $fixtureCase.UtcNow() }
        function Get-CimInstance($ClassName,$Filter,$Property,$OperationTimeoutSec,$ErrorAction) {
            if ($OperationTimeoutSec -ne 8 -or $ErrorAction -cne 'Stop') { throw 'Unexpected reading options.' }
            if ($ClassName -ceq 'Win32_OperatingSystem' -and $Property -ceq 'ProductType') {
                return [pscustomobject]@{ProductType=$fixtureCase.ProductType}
            }
            if ($ClassName -cne 'Win32_LogicalDisk' -or $Filter -cne "DeviceID='$fixtureDrive'") { throw 'Unexpected drive query.' }
            $fixtureCase.ReadDisk()
        }
        $originalSystemDrive = $env:SystemDrive
        $breakpoint = $null
        & subst.exe $fixtureDrive $fixtureCase.Volume
        if ($LASTEXITCODE -ne 0) { throw 'Could not map the synthetic volume.' }
        try {
            if ([IO.File]::ReadAllText(($fixtureDrive + '\fixture-id')) -cne $fixtureCase.VolumeToken) { throw 'Wrong fixture mapping.' }
            $env:SystemDrive = $fixtureCase.SystemDrive
            if ($fixtureCase.HasMetadataRace) {
                $breakpoint = Set-PSBreakpoint -Script $recipe -Line $openInfo[0].LineNumber -Action { $fixtureCase.BeforeMetadataReopen() }
            }
            $lines = @(& $recipe 2>&1 | ForEach-Object {
                if ($_ -isnot [string]) { throw 'Unexpected catalog output stream.' }
                if ($_.StartsWith('MP-PRESTATE-V1 ')) { $fixtureCase.ObserveMarker($_) }
                $_
            })
            $result = [EightWest.Agent.JobResult]::new()
            $result.ExitCode = $LASTEXITCODE
            $result.Success = $result.ExitCode -eq 0
            $result.Output = ($lines -join [Environment]::NewLine) + [Environment]::NewLine
            return $result
        } finally {
            $env:SystemDrive = $originalSystemDrive
            if ($breakpoint) { Remove-PSBreakpoint -Breakpoint $breakpoint }
            & subst.exe $fixtureDrive /D
            if ($LASTEXITCODE -ne 0) { throw 'Could not release the synthetic volume.' }
        }
    }
    $compared = [EightWest.Agent.Tests.RecycleCleanupFixtures]::CompareWithCatalog([char]$letter, $runCatalog)
    "PASS $compared catalog/native Recycle Bin fixtures matched output, exit codes and surviving NTFS entries."
} finally {
    [IO.File]::Delete($recipe)
    [IO.Directory]::Delete($scratch.FullName, $false)
}
