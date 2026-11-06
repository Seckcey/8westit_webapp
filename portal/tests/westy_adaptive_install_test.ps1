# Executes the generated server template with synthetic WUA objects only. No endpoint or COM activation.
param([string]$Scenario = '')
$ErrorActionPreference = 'Stop'

if ($Scenario) {
    $script:Scenario = $Scenario
    $script:InstallCalls = 0
    function New-Collection {
        $value = [pscustomobject]@{ Items = [Collections.ArrayList]::new() }
        $value | Add-Member ScriptProperty Count { $this.Items.Count }
        $value | Add-Member ScriptMethod Add { param($item) $this.Items.Add($item) }
        $value | Add-Member ScriptMethod Item { param($index) $this.Items[$index] }
        return $value
    }
    function Fail-Com([int]$code) {
        throw [Runtime.InteropServices.COMException]::new('Synthetic WUA failure', $code)
    }
    $script:Updates = @(
        [pscustomobject]@{ Type=2; EulaAccepted=$true; IsDownloaded=$true },
        [pscustomobject]@{ Type=1; EulaAccepted=$true; IsDownloaded=$true }
    )
    $script:Searcher = [pscustomobject]@{}
    $script:Searcher | Add-Member ScriptMethod Search {
        param($query)
        $index = if ($query -eq "UpdateID='12345678-1234-1234-1234-123456789abc' and RevisionNumber=2 and IsInstalled=0 and IsHidden=0") { 0 }
            elseif ($query -eq "UpdateID='abcdefab-1234-1234-1234-123456789abc' and RevisionNumber=7 and IsInstalled=0 and IsHidden=0") { 1 }
            else { throw 'Unexpected identity query' }
        $collection = New-Collection
        if ($script:Scenario -ne 'not_applicable') { [void]$collection.Add($script:Updates[$index]) }
        [pscustomobject]@{ ResultCode=2; Updates=$collection }
    }
    $script:DownloadResult = [pscustomobject]@{ ResultCode=2; HResult=0 }
    $script:DownloadResult | Add-Member ScriptMethod GetUpdateResult {
        param($index)
        if ($script:Scenario -eq 'download_result_exception') {
            if ($index -eq 1) { Fail-Com 0x80240007 }
            return [pscustomobject]@{ ResultCode=4; HResult=[int]0x80240034 }
        }
        [pscustomobject]@{ ResultCode=2; HResult=2359304 }
    }
    $script:Downloader = [pscustomobject]@{ Updates=$null }
    $script:Downloader | Add-Member ScriptMethod Download {
        if ($script:Scenario -eq 'download_exception') { Fail-Com 0x80240020 }
        $script:DownloadResult
    }
    $script:InstallResult = [pscustomobject]@{ ResultCode=3; HResult=2359299; RebootRequired=$true }
    $script:InstallResult | Add-Member ScriptMethod GetUpdateResult {
        param($index)
        if ($script:Scenario -eq 'result_exception' -and $index -eq 1) { Fail-Com 0x80240007 }
        if ($index -eq 1) {
            if ($script:Scenario -eq 'unsupported') { return [pscustomobject]@{ ResultCode=4; HResult=[int]0x80242004; RebootRequired=$false } }
            if ($script:Scenario -eq 'interaction') { return [pscustomobject]@{ ResultCode=4; HResult=[int]0x8024200a; RebootRequired=$false } }
            if ($script:Scenario -eq 'nonterminal') { return [pscustomobject]@{ ResultCode=1; HResult=2359302; RebootRequired=$false } }
        }
        [pscustomobject]@{ ResultCode=2; HResult=2359301; RebootRequired=$true }
    }
    $script:Installer = [pscustomobject]@{
        Updates=$null; AllowSourcePrompts=$true; Quiet=$false
        IsBusy=($Scenario -eq 'busy'); RebootRequiredBeforeInstallation=($Scenario -eq 'reboot')
    }
    $script:Installer | Add-Member ScriptProperty ForceQuiet { $this.Quiet } {
        param($value)
        if ($script:Scenario -eq 'quiet_property_exception') { Fail-Com 0x80242004 }
        $this.Quiet = $value
    }
    $script:Installer | Add-Member ScriptMethod Install {
        $script:InstallCalls++
        if (-not $this.ForceQuiet -or $this.AllowSourcePrompts -or $script:InstallCalls -ne 1) {
            throw 'Installer must request quiet operation without source prompts exactly once'
        }
        if ($script:Scenario -eq 'install_exception') { Fail-Com 0x80240020 }
        if ($script:Scenario -eq 'non_com_exception') { throw [InvalidOperationException]::new('Synthetic non-COM failure') }
        $script:InstallResult
    }
    $script:Session = [pscustomobject]@{ ClientApplicationID='' }
    $script:Session | Add-Member ScriptMethod CreateUpdateSearcher { $script:Searcher }
    $script:Session | Add-Member ScriptMethod CreateUpdateInstaller { $script:Installer }
    $script:Session | Add-Member ScriptMethod CreateUpdateDownloader { $script:Downloader }
    # This shadows every COM creation in the generated template. Unexpected classes fail closed in the test.
    function New-Object {
        param([string]$ComObject)
        switch ($ComObject) {
            'Microsoft.Update.Session' { return $script:Session }
            'Microsoft.Update.UpdateColl' { return New-Collection }
            default { throw 'Unexpected synthetic COM class' }
        }
    }
    $template = & php (Join-Path $PSScriptRoot 'westy_adaptive_test.php') --export-install-script
    if ($LASTEXITCODE -ne 0) { throw 'Template export failed' }
    & ([scriptblock]::Create(($template -join "`n")))
    exit 0
}

$checks = 0
function Assert($condition, [string]$message) {
    if (-not $condition) { throw $message }
    $script:checks++
    Write-Host "PASS $message"
}
function Run-Scenario([string]$name, [int]$exitCode = 0) {
    $shell = (Get-Process -Id $PID).Path
    $output = & $shell -NoProfile -NonInteractive -File $PSCommandPath -Scenario $name
    Assert ($LASTEXITCODE -eq $exitCode) "$name preserves the command exit status"
    $value = ($output -join "`n") | ConvertFrom-Json
    Assert ($value.schema -eq 1 -and $value.stage -eq 'install_updates' -and $value.results.Count -eq 2) "$name retains both exact identities"
    Assert ($value.results[0].id -eq '12345678-1234-1234-1234-123456789abc' -and $value.results[0].revision -eq 2 -and $value.results[0].type -eq 'Driver' -and $value.results[1].revision -eq 7) "$name retains driver and software revisions"
    return $value
}
function Check($condition, [string]$message) { Assert $condition $message }

$ok = Run-Scenario 'success'
Check ($ok.state -eq 'complete' -and $ok.results[0].state -eq 'installed' -and $ok.results[1].state -eq 'installed') 'quiet Install returns actual successes'
Check ($ok.download_operation.result_code -eq 2 -and $ok.download_operation.hresult -eq 0 -and $ok.install_operation.result_code -eq 3 -and $ok.install_operation.hresult -eq 2359299) 'operation codes remain distinct from per-update outcomes'
Check ($ok.results[0].download_hresult -eq 2359304 -and $ok.results[0].hresult -eq 2359301 -and $ok.reboot_pending) 'actual successful HRESULTs and reboot evidence survive'
foreach ($case in @(@('unsupported', [int]0x80242004), @('interaction', [int]0x8024200a))) {
    $mixed = Run-Scenario $case[0]
    Check ($mixed.results[0].state -eq 'installed' -and $mixed.results[1].state -eq 'install_failed' -and $mixed.results[1].hresult -eq $case[1] -and $mixed.results[1].install_code -eq 4) "$($case[0]) preserves mixed per-item outcomes without retry"
}
$pending = Run-Scenario 'nonterminal'
Check ($pending.results[1].state -eq 'install_unknown' -and $pending.results[1].install_code -eq 1) 'in-progress installation is neither success nor failure'
$uncertain = Run-Scenario 'install_exception' 1
Check ($uncertain.state -eq 'unknown' -and $uncertain.error.phase -eq 'install' -and $uncertain.error.hresult -eq [int]0x80240020 -and $null -eq $uncertain.install_operation) 'wrapped COM install exception retains its actual HRESULT'
Check ($uncertain.results[0].download_code -eq 2 -and $uncertain.results[0].download_hresult -eq 2359304 -and $uncertain.results[0].state -eq 'install_unknown' -and $null -eq $uncertain.results[0].install_code -and $null -eq $uncertain.results[0].hresult -and $null -eq $uncertain.reboot_pending) 'install exception preserves downloads and does not fabricate per-item installation or reboot outcomes'
$generic = Run-Scenario 'non_com_exception' 1
Check ($generic.error.phase -eq 'install' -and $null -eq $generic.error.hresult -and $generic.results[0].state -eq 'install_unknown') 'a generic PowerShell exception is never labeled as a WUA HRESULT'
$partial = Run-Scenario 'result_exception' 1
Check ($partial.install_operation.result_code -eq 3 -and $partial.install_operation.hresult -eq 2359299 -and $partial.results[0].state -eq 'installed' -and $partial.results[1].state -eq 'install_unknown' -and $null -eq $partial.results[1].install_code) 'partial result-read exception preserves known success and unknown remainder'
Check ($partial.error.phase -eq 'install_results' -and $partial.error.hresult -eq [int]0x80240007) 'result-read exception is not substituted for an operation or item HRESULT'
$download = Run-Scenario 'download_result_exception' 1
Check ($download.results[0].state -eq 'download_failed' -and $download.results[0].download_hresult -eq [int]0x80240034 -and $null -eq $download.results[0].install_code -and $null -eq $download.results[1].download_code -and $null -eq $download.install_operation) 'partial download evidence survives without fabricating missing download results or installing'
$missing = Run-Scenario 'download_exception' 1
Check ($missing.error.phase -eq 'download' -and $missing.error.hresult -eq [int]0x80240020 -and $null -eq $missing.results[0].download_code -and $null -eq $missing.results[1].download_code) 'download operation exception leaves unobserved items unknown'
$quiet = Run-Scenario 'quiet_property_exception' 1
Check ($quiet.error.phase -eq 'quiet' -and $quiet.error.hresult -eq [int]0x80242004 -and $null -eq $quiet.install_operation -and $quiet.results[0].state -eq 'downloaded') 'unsupported quiet property never falls back to interactive installation'
foreach ($name in @('busy', 'reboot', 'not_applicable')) {
    $value = Run-Scenario $name
    Check ($null -eq $value.download_operation -and $null -eq $value.install_operation) "$name does not download or install"
}
Write-Output "Westy synthetic quiet installation: $checks checks passed."
