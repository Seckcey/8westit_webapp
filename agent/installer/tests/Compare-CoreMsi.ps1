[CmdletBinding()]
param([Parameter(Mandatory)][string]$Predecessor, [Parameter(Mandatory)][string]$Core)
$ErrorActionPreference = 'Stop'
. "$PSScriptRoot/../../Test-MilepostMsi.ps1" -MsiPath $Core
function Read-Tables([string]$Path, [string]$Version, [bool]$IsPredecessor) {
    $installer = New-Object -ComObject WindowsInstaller.Installer
    $db = $installer.OpenDatabase((Resolve-Path $Path).Path,0)
    try {
        $actual = Get-MpMsiScalar $db "SELECT ``Value`` FROM ``Property`` WHERE ``Property``='ProductVersion'"
        if ($actual -cne $Version) { throw "A2: expected version $Version, found $actual." }
        foreach ($table in 'Component','Directory','ServiceInstall','ServiceControl','Registry','Upgrade') {
            $removed = @()
            foreach ($row in @(Get-MpMsiRows $db "SELECT * FROM ``$table``")) {
                $v = $row.Values
                if ($IsPredecessor -and $table -ceq 'Component' -and $v[0] -cin 'cmpCodexRuntime','cmpCuaRuntime') { $removed += $v[0]; continue }
                if ($table -ceq 'Upgrade') {
                    # WiX generates these bounds from ProductVersion. Check their precise column and actual value.
                    $index = if ($v[6] -ceq 'WIX_UPGRADE_DETECTED') { 2 } elseif ($v[6] -ceq 'WIX_DOWNGRADE_DETECTED') { 1 } else { throw "A2: unexpected Upgrade action $($v[6])." }
                    if ($v[$index] -cne $Version) { throw "A2: $table $($v[6]) version bound is $($v[$index])." }
                    $v[$index] = '<ProductVersion>'
                }
                "$table $(ConvertTo-Json -InputObject $v -Compress)"
            }
            if ($IsPredecessor -and $table -ceq 'Component' -and (Compare-Object -CaseSensitive @('cmpCodexRuntime','cmpCuaRuntime') $removed)) { throw 'A2: missing runtime components in N.' }
        }
    } finally { foreach ($o in $db,$installer) { [void][Runtime.InteropServices.Marshal]::FinalReleaseComObject($o) } }
}
$expected = @(Read-Tables $Predecessor '1.28.0.0' $true)
$actual = @(Read-Tables $Core '1.29.0.0' $false)
$diff = @(Compare-Object -CaseSensitive $expected $actual)
if ($diff.Count) { throw "A2: unexpected MSI table differences: $($diff | Out-String)" }
Write-Host "A2 passed: $($actual.Count) rows across six tables; only the two N runtime components were removed."
