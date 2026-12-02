[CmdletBinding()]
param([Parameter(Mandatory)][string]$Predecessor, [Parameter(Mandatory)][string]$Core)
$ErrorActionPreference = 'Stop'
. "$PSScriptRoot/../../Test-MilepostMsi.ps1" -MsiPath $Core
. "$PSScriptRoot/ModuleFileEvidence.ps1"
$predecessorVersion = [version]'1.28.0.0'
function Read-Tables([string]$Path, [bool]$IsPredecessor) {
    $Path = Resolve-FixtureFile $Path 'A2 table comparison'
    $installer = New-Object -ComObject WindowsInstaller.Installer
    $db = $installer.OpenDatabase($Path,0)
    try {
        $version = Get-MpMsiScalar $db "SELECT ``Value`` FROM ``Property`` WHERE ``Property``='ProductVersion'"
        if ($IsPredecessor -and $version -cne $predecessorVersion.ToString()) { throw "A2: predecessor [$Path] has ProductVersion [$version], expected $predecessorVersion." }
        $parsed = $null
        if (!$IsPredecessor -and (!([version]::TryParse($version,[ref]$parsed)) -or $parsed -le $predecessorVersion)) {
            throw "A2: core [$Path] has ProductVersion [$version], expected a version above $predecessorVersion."
        }
        foreach ($table in 'Component','Directory','ServiceInstall','ServiceControl','Registry','Upgrade') {
            $removed = @()
            foreach ($row in @(Get-MpMsiRows $db "SELECT * FROM ``$table``")) {
                $v = $row.Values
                if ($IsPredecessor -and $table -ceq 'Component' -and $v[0] -cin 'cmpCodexRuntime','cmpCuaRuntime') { $removed += $v[0]; continue }
                if ($table -ceq 'Upgrade') {
                    # WiX generates these bounds from ProductVersion. Check their precise column and actual value.
                    $index = if ($v[6] -ceq 'WIX_UPGRADE_DETECTED') { 2 } elseif ($v[6] -ceq 'WIX_DOWNGRADE_DETECTED') { 1 } else { throw "A2: unexpected Upgrade action $($v[6])." }
                    if ($v[$index] -cne $version) { throw "A2: [$Path] $table $($v[6]) version bound is [$($v[$index])], expected [$version]." }
                    $v[$index] = '<ProductVersion>'
                }
                "$table $(ConvertTo-Json -InputObject $v -Compress)"
            }
            if ($IsPredecessor -and $table -ceq 'Component' -and (Compare-Object -CaseSensitive @('cmpCodexRuntime','cmpCuaRuntime') $removed)) { throw 'A2: missing runtime components in N.' }
        }
    } finally { foreach ($o in $db,$installer) { [void][Runtime.InteropServices.Marshal]::FinalReleaseComObject($o) } }
}
$expected = @(Read-Tables $Predecessor $true)
foreach ($row in @(
    @('regEnrollToken','2','SOFTWARE\8WestIT\Agent','EnrollToken','[ENROLLTOKEN]','cmpRegConfig'),
    @('regInstallSource','2','SOFTWARE\8WestIT\Agent','InstallSource','[OriginalDatabase]','cmpRegConfig')
)) {
    $expected += "Registry $(ConvertTo-Json -InputObject $row -Compress)"
}
$actual = @(Read-Tables $Core $false)
$diff = @(Compare-Object -CaseSensitive $expected $actual)
if ($diff.Count) { throw "A2: unexpected MSI table differences: $($diff | Out-String)" }
Write-Host "A2 passed: $($actual.Count) rows across six tables, with two runtime components removed and two intake values added."
