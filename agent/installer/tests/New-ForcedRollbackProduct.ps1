<#
  Writes a CI-only derivative of the current production Product.wxs with one
  Type-19 custom action sequenced immediately after RemoveExistingProducts.
  The production source is never modified, and the derived MSI is never a
  release artifact; it exists solely to exercise transactional rollback.
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory)][string]$InputWxs,
    [Parameter(Mandatory)][string]$OutputWxs
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

$inputPath = (Resolve-Path -LiteralPath $InputWxs -ErrorAction Stop).Path
$outputPath = [IO.Path]::GetFullPath($OutputWxs)
if ([string]::Equals($inputPath, $outputPath, [StringComparison]::OrdinalIgnoreCase)) {
    throw 'The forced-rollback seam refuses to overwrite Product.wxs.'
}

$document = New-Object Xml.XmlDocument
$document.PreserveWhitespace = $true
$document.Load($inputPath)

$namespace = $document.DocumentElement.NamespaceURI
$manager = New-Object Xml.XmlNamespaceManager($document.NameTable)
$manager.AddNamespace('w', $namespace)
$package = $document.SelectSingleNode('/w:Wix/w:Package', $manager)
$sequence = $document.SelectSingleNode('/w:Wix/w:Package/w:InstallExecuteSequence', $manager)
if ($null -eq $package -or $null -eq $sequence) {
    throw 'Production Product.wxs no longer contains the expected Package/InstallExecuteSequence structure.'
}
if ($null -ne $document.SelectSingleNode("//*[@Id='ForceRollbackAfterRemove']", $manager)) {
    throw 'Production Product.wxs unexpectedly already contains the CI rollback action.'
}

$customAction = $document.CreateElement('CustomAction', $namespace)
$customAction.SetAttribute('Id', 'ForceRollbackAfterRemove')
$customAction.SetAttribute('Error', 'CI rollback proof: failure after RemoveExistingProducts.')
[void]$package.InsertBefore($customAction, $sequence)

$sequenceAction = $document.CreateElement('Custom', $namespace)
$sequenceAction.SetAttribute('Action', 'ForceRollbackAfterRemove')
$sequenceAction.SetAttribute('After', 'RemoveExistingProducts')
$sequenceAction.SetAttribute('Condition', 'WIX_UPGRADE_DETECTED')
[void]$sequence.AppendChild($sequenceAction)

$outputDirectory = Split-Path -Parent $outputPath
if (-not (Test-Path -LiteralPath $outputDirectory -PathType Container)) {
    New-Item -ItemType Directory -Path $outputDirectory -Force | Out-Null
}
# The derived source resides in a temporary folder. Resolve the original upstream notice paths before moving it.
foreach ($file in $document.SelectNodes('//w:File[@Source]', $manager)) {
    $file.SetAttribute('Source', $file.GetAttribute('Source').Replace('$(sys.SOURCEFILEDIR)', ((Split-Path $inputPath) + '\')))
}
$document.Save($outputPath)
Write-Host "Created CI-only forced-rollback Product source: $outputPath"
