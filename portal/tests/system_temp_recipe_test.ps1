$ErrorActionPreference = 'Stop'
# Read the exact PHP nowdoc so the Windows runner does not need a second PHP installation.
# PHP lint and catalog import tests separately validate the surrounding catalog structure.
$source = [IO.File]::ReadAllText((Join-Path $PSScriptRoot '../lib/script_catalog.php'))
$recipes = [regex]::Matches($source, "(?s)'key' => 'maint_clear_temp'.*?'body' => <<<'PS'\r?\n(?<body>.*?)\r?\nPS,")
if ($recipes.Count -ne 1) { throw 'Expected one system temp catalog body' }
$body = $recipes[0].Groups['body'].Value
# Only the redirected temp tree is real. Supply the fixed C: drive read without accessing host CIM.
function Get-CimInstance($ClassName, $Filter, $ErrorAction) {
    if ($ClassName -cne 'Win32_LogicalDisk' -or $Filter -cne "DeviceID='C:'") { throw 'Unexpected disk query' }
    [pscustomobject]@{FreeSpace=4096L; Size=8192L}
}
$tokens = $null; $errors = $null
$null = [System.Management.Automation.Language.Parser]::ParseInput($body, [ref]$tokens, [ref]$errors)
if ($errors.Count) { throw 'Recipe syntax invalid' }
$parent = [IO.Path]::GetFullPath([IO.Path]::GetTempPath()).TrimEnd('\')
$fixture = Join-Path $parent ('mp-system-temp-test-' + [Guid]::NewGuid().ToString('N'))
$target = Join-Path $fixture 'Temp'
$outside = Join-Path $fixture 'Unrelated'
New-Item -ItemType Directory -Path $target,$outside | Out-Null
try {
    $old = Join-Path $target 'old[1].tmp'; $recent = Join-Path $target 'recent.tmp'
    Set-Content -LiteralPath $old -Value 'synthetic'; Set-Content -LiteralPath $recent -Value 'synthetic'
    (Get-Item -LiteralPath $old).LastWriteTime = (Get-Date).AddDays(-2)
    $nested = New-Item -ItemType Directory -Path (Join-Path $target 'nested')
    $nestedFile = Join-Path $nested.FullName 'old.tmp'; $unrelated = Join-Path $outside 'keep.tmp'
    Set-Content -LiteralPath $nestedFile -Value 'synthetic'; Set-Content -LiteralPath $unrelated -Value 'synthetic'
    (Get-Item -LiteralPath $nestedFile).LastWriteTime = (Get-Date).AddDays(-2)
    (Get-Item -LiteralPath $unrelated).LastWriteTime = (Get-Date).AddDays(-2)
    New-Item -ItemType Junction -Path (Join-Path $target 'linked') -Target $outside | Out-Null
    # Execute the exact recipe logic with only the fixed root and ancestry changed to this fixture.
    $rootLine = '$root = ''C:\Windows\Temp'''
    $parentsLine = 'foreach ($parent in @(''C:\'', ''C:\Windows'', $root)) {'
    if (-not $body.Contains($rootLine) -or -not $body.Contains($parentsLine)) { throw 'Fixture substitutions no longer match the recipe' }
    $script = $body.Replace($rootLine, '$root = ''' + $target.Replace("'", "''") + "'")
    $script = $script.Replace($parentsLine, 'foreach ($parent in @($root)) {')
    $script = $script -replace '(?m)^exit 0\r?$', ''
    & ([ScriptBlock]::Create($script)) | Out-Null
    if (Test-Path -LiteralPath $old) { throw 'Old ordinary file was not removed' }
    foreach ($keep in @($recent,$nestedFile,$unrelated)) { if (-not (Test-Path -LiteralPath $keep)) { throw 'Protected fixture file was removed' } }
    $linkedRoot = Join-Path $fixture 'LinkedRoot'
    New-Item -ItemType Junction -Path $linkedRoot -Target $outside | Out-Null
    $linkedScript = $script.Replace($target.Replace("'", "''"), $linkedRoot.Replace("'", "''"))
    $refused = $false
    try { & ([ScriptBlock]::Create($linkedScript)) | Out-Null } catch { $refused = $true }
    if (-not $refused -or -not (Test-Path -LiteralPath $unrelated)) { throw 'Linked root was not safely refused' }
    Write-Output 'PASS system temp recipe: old literal file only; fresh files, subfolders and junction targets retained; linked root refused'
} finally {
    $resolved = (Resolve-Path -LiteralPath $fixture).Path
    if (-not $resolved.StartsWith($parent + '\', [StringComparison]::OrdinalIgnoreCase) -or [IO.Path]::GetFileName($resolved) -notlike 'mp-system-temp-test-*') { throw 'Fixture cleanup path refused' }
    Remove-Item -LiteralPath $resolved -Recurse -Force
}
