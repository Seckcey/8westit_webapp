[CmdletBinding()]
param([Parameter(Mandatory)][string]$CatalogPath,[Parameter(Mandatory)][string]$MsiPath,
      [Parameter(Mandatory)][string]$PredecessorExe)
$ErrorActionPreference = 'Stop'
. "$PSScriptRoot/Invoke-CoreUpgradeScenario.ps1"
. "$PSScriptRoot/../../Test-MilepostMsi.ps1" -MsiPath $MsiPath
$portal = 'https://127.0.0.1:18443'
# Tests the historical metadata reader only. Signature trust and installation run in the installed A7 fixture.
$directive = New-CoreTestDirective $CatalogPath $portal 'CN=Milepost Core Upgrade Fixture' ('A' * 40)
Add-Type -AssemblyName System.Web.Extensions
$json = [Web.Script.Serialization.JavaScriptSerializer]::new()
$wire = $json.DeserializeObject((ConvertTo-Json $directive -Depth 10))
$assembly = [Reflection.Assembly]::LoadFrom((Resolve-Path -LiteralPath $PredecessorExe).Path)
if ($assembly.GetName().Version -ne [version]'1.28.0.0') { throw 'Expected the frozen 1.28.0 assembly.' }
$type = $assembly.GetType('EightWest.Agent.WindowsPackageUpdate',$true)
$flags = [Reflection.BindingFlags]'NonPublic,Static'
$installer = New-Object -ComObject WindowsInstaller.Installer
$db = $installer.OpenDatabase((Resolve-Path -LiteralPath $MsiPath).Path,0)
try {
    $properties = @{}
    foreach ($row in @(Get-MpMsiRows $db 'SELECT `Property`,`Value` FROM `Property`')) { $properties[$row.Values[0]] = [string]$row.Values[1] }
    $reader = [Func[string,string]]{ param($name) $properties[$name] }
    $parameters = [object[]]::new(2)
    $parameters[0] = $wire.PSObject.BaseObject; $parameters[1] = $portal
    $null = $type.GetMethod('Validate',$flags).Invoke($null,$parameters)
    $parameters[0] = $wire['package'].PSObject.BaseObject; $parameters[1] = $reader
    $null = $type.GetMethod('VerifyCoreSeal',$flags).Invoke($null,$parameters)
    Write-Host 'Frozen 1.28.0 Validate and VerifyCoreSeal accepted the actual catalog directive and MSI properties.'
    $original = $properties['MP_PACKAGE_MODULES']
    $changed = @($original | ConvertFrom-Json | ForEach-Object { $_ })
    $changed[0].bytes++
    $properties['MP_PACKAGE_MODULES'] = ConvertTo-Json -InputObject $changed -Compress
    try {
        $null = $type.GetMethod('VerifyCoreSeal',$flags).Invoke($null,$parameters)
        throw 'Frozen N accepted an incorrect seal size.'
    } catch {
        if ($_.Exception.GetBaseException().Message -cne 'package_own_pin') { throw }
        Write-Host 'Frozen 1.28.0 rejected a one-byte sealed module mismatch: package_own_pin.'
    } finally { $properties['MP_PACKAGE_MODULES'] = $original }
    foreach ($row in @(Get-MpMsiRows $db 'SELECT `Action`,`Sequence` FROM `InstallExecuteSequence` ORDER BY `Sequence`')) {
        if ($row.Values[0] -in 'CloseCompanionBeforeCost','CloseCompanionBeforeMaintenance','InstallExecute','RemoveExistingProducts','StopServices','RemoveFiles','InstallFiles','StartServices','InstallFinalize') {
            Write-Host ($row.Values -join ' ')
        }
    }
    Write-Host ($directive | ConvertTo-Json -Depth 8 -Compress)
} finally {
    foreach ($o in $db,$installer) { [void][Runtime.InteropServices.Marshal]::FinalReleaseComObject($o) }
}
