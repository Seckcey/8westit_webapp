[CmdletBinding()]
param([Parameter(Mandatory)][string]$CatalogPath,[Parameter(Mandatory)][string]$MsiPath,
      [Parameter(Mandatory)][string]$PredecessorExe, [Parameter(Mandatory)][string]$DirectivePath,
      [Parameter(Mandatory)][string]$Portal)
$ErrorActionPreference = 'Stop'
. "$PSScriptRoot/../../Test-MilepostMsi.ps1" -MsiPath $MsiPath
$text = [IO.File]::ReadAllText((Resolve-Path -LiteralPath $DirectivePath).Path)
$directive = $text | ConvertFrom-Json
$catalogHash = (Get-FileHash -LiteralPath $CatalogPath).Hash.ToLowerInvariant()
$msiHash = (Get-FileHash -LiteralPath $MsiPath).Hash.ToLowerInvariant()
if ($directive.package.catalog_sha256 -cne $catalogHash -or $directive.sha256 -cne $msiHash) {
    throw "PHP offered catalog [$($directive.package.catalog_sha256)] MSI [$($directive.sha256)], expected [$catalogHash] [$msiHash]."
}
Add-Type -AssemblyName System.Web.Extensions
$json = [Web.Script.Serialization.JavaScriptSerializer]::new()
$wire = $json.DeserializeObject($text)
$assembly = [Reflection.Assembly]::LoadFrom((Resolve-Path -LiteralPath $PredecessorExe).Path)
if ($assembly.GetName().Version -ne [version]'1.28.0.0') { throw "Expected frozen 1.28.0.0, observed [$($assembly.GetName().Version)]." }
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
    try { $null = $type.GetMethod('Validate',$flags).Invoke($null,$parameters) }
    catch { throw "Frozen Validate refused PHP target [$($directive.target_version)], bytes [$($directive.package.bytes)]: $($_.Exception.GetBaseException().Message)" }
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
