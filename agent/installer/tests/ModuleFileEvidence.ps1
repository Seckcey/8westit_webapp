# Read-only NTFS and Restart Manager evidence for the disposable installer fixtures.
function Resolve-FixtureFile([string]$Path, [string]$Purpose) {
    if (!(Test-Path -LiteralPath $Path -PathType Leaf)) { throw "${Purpose}: expected an existing file at [$Path]." }
    (Get-Item -LiteralPath $Path -ErrorAction Stop).FullName
}

function Get-FixtureMsiProperty([string]$Path,[ValidateSet('ProductCode','ProductVersion','MP_PACKAGE_PAYLOADS')][string]$Name) {
    $Path = Resolve-FixtureFile $Path "$Scenario MSI property $Name"
    . "$PSScriptRoot/../../Test-MilepostMsi.ps1" -MsiPath $Path
    $installer = New-Object -ComObject WindowsInstaller.Installer
    $db = $installer.OpenDatabase($Path,0)
    try { Get-MpMsiScalar $db "SELECT ``Value`` FROM ``Property`` WHERE ``Property``='$Name'" }
    finally { foreach ($o in $db,$installer) { [void][Runtime.InteropServices.Marshal]::FinalReleaseComObject($o) } }
}

function Get-ModuleFileIdentity([string]$Path) {
    $result = (& fsutil file queryfileid $Path | Out-String).Trim()
    if ($LASTEXITCODE -ne 0 -or $result -notmatch '0x[0-9a-fA-F]+') {
        throw "Expected an NTFS file ID for $Path. Observed fsutil exit $LASTEXITCODE, response [$result]."
    }
    [IO.Path]::GetPathRoot([IO.Path]::GetFullPath($Path)) + $Matches[0]
}

function Initialize-ModuleFileDiagnostics {
    if (-not ('MilepostModuleFileUsers' -as [type])) {
        Add-Type -TypeDefinition @'
using System;
using System.ComponentModel;
using System.Runtime.InteropServices;
using System.Text;

public static class MilepostModuleFileUsers {
    [StructLayout(LayoutKind.Sequential, CharSet=CharSet.Unicode)]
    private struct Owner {
        public int Pid;
        public System.Runtime.InteropServices.ComTypes.FILETIME Started;
        [MarshalAs(UnmanagedType.ByValTStr, SizeConst=256)] public string App;
        [MarshalAs(UnmanagedType.ByValTStr, SizeConst=64)] public string Service;
        public int Type;
        public uint Status, Session;
        public int Restartable;
    }
    [DllImport("rstrtmgr.dll", CharSet=CharSet.Unicode)]
    private static extern int RmStartSession(out uint session, int flags, StringBuilder key);
    [DllImport("rstrtmgr.dll", CharSet=CharSet.Unicode)]
    private static extern int RmRegisterResources(uint session, uint count,
        [MarshalAs(UnmanagedType.LPArray, ArraySubType=UnmanagedType.LPWStr, SizeParamIndex=1)] string[] files,
        uint apps, IntPtr appList, uint services, IntPtr serviceList);
    [DllImport("rstrtmgr.dll")]
    private static extern int RmGetList(uint session, out uint needed, ref uint count, [In, Out] Owner[] owners, out uint reasons);
    [DllImport("rstrtmgr.dll")] private static extern int RmEndSession(uint session);

    public static string[] Find(string path) {
        uint session;
        int rc = RmStartSession(out session, 0, new StringBuilder(33));
        if (rc != 0) throw new Win32Exception(rc);
        try {
            rc = RmRegisterResources(session, 1, new[] { path }, 0, IntPtr.Zero, 0, IntPtr.Zero);
            if (rc != 0) throw new Win32Exception(rc);
            uint count = 0, needed, reasons;
            Owner[] owners = null;
            while ((rc = RmGetList(session, out needed, ref count, owners, out reasons)) == 234) {
                count = needed;
                owners = new Owner[count];
            }
            if (rc != 0) throw new Win32Exception(rc);
            var result = new string[count];
            for (int i = 0; i < count; i++)
                result[i] = "PID " + owners[i].Pid + " app=" + owners[i].App + " service=" + owners[i].Service;
            return result;
        } finally { RmEndSession(session); }
    }
}
'@
    }
}

function Write-ModuleFileUsers([string]$Path) {
    try {
        $owners = @([MilepostModuleFileUsers]::Find($Path))
        if ($owners.Count -eq 0) { Write-Host "Restart Manager found no current holder for $Path." }
        foreach ($owner in $owners) { Write-Host "File holder for $Path | $owner" }
    } catch { Write-Warning "Restart Manager could not identify file users: $($_.Exception.Message)" }
    try {
        Write-Host "Refused entry attributes | $([IO.File]::GetAttributes($Path))"
        Get-CimInstance Win32_Process -Filter "Name='cua-driver.exe' OR Name='codex.exe' OR Name='EightWestAgent.exe' OR Name='WestyDesktop.exe'" |
            ForEach-Object { Write-Host "Process snapshot | $($_.Name) PID $($_.ProcessId) parent $($_.ParentProcessId) image=$($_.ExecutablePath)" }
    } catch { Write-Warning "Process snapshot unavailable: $($_.Exception.Message)" }
}

# Enumerate the remaining installation by name. A reparse point is itself an
# entry in the evidence, and must never become a directory to inspect.
function Get-ModuleFixtureTree([string]$Path) {
    if (!(Test-Path -LiteralPath $Path)) { return }
    $item = Get-Item -Force -LiteralPath $Path -ErrorAction Stop
    $item
    if ($item.PSIsContainer -and !($item.Attributes -band [IO.FileAttributes]::ReparsePoint)) {
        foreach ($child in [IO.Directory]::EnumerateFileSystemEntries($item.FullName)) {
            Get-ModuleFixtureTree $child
        }
    }
}

function Assert-ModuleRemovalPlan([string]$LogPath, [string[]]$Directories, [string]$JunctionPath) {
    # Each pair of temporary RemoveFile rows uses one numbered directory
    # property. Check the entire set, including the case where no rows were made.
    $planned = @()
    $skipped = @()
    $processed = $false
    foreach ($line in [IO.File]::ReadAllLines($LogPath)) {
        if ($line -match '^MSI .* PROPERTY CHANGE: \w+ _MpModuleStorePath_\d+ property\.') {
            if ($line -notmatch "^MSI .* PROPERTY CHANGE: Adding _MpModuleStorePath_\d+ property\. Its value is '([^']+)'\.\s*$") {
                throw 'Expected each MSI removal directory to be assigned once. Observed a changed or unrecognized directory property.'
            }
            $planned += $Matches[1].TrimEnd('\')
        } elseif ($line -match '^WixRemoveFoldersEx:\s+Path is a junction; skipping: (.+)$') {
            $skipped += $Matches[1].TrimEnd('\')
        } elseif ($line -match '^WixRemoveFoldersEx:\s+True condition for row RemoveModuleStore:') {
            $processed = $true
        }
    }
    $expectedSkips = @()
    if ($JunctionPath) { $expectedSkips += $JunctionPath }
    if (!$processed -or (Compare-Object @($Directories) @($planned)) -or
        (Compare-Object @($expectedSkips) @($skipped))) {
        throw ("Expected removal directories [{0}] and skipped links [{1}]. Observed condition={2}, directories [{3}], skipped links [{4}]." -f
            ($Directories -join ', '), ($expectedSkips -join ', '), $processed, ($planned -join ', '), ($skipped -join ', '))
    }
    Write-Host "MSI planned removal in $($planned.Count) ordinary store directories and skipped $($skipped.Count) junction(s)."
}

function Assert-ModuleUninstallOrder([string]$LogPath, [string]$InstallDir) {
    $vendor = Split-Path -Parent $InstallDir
    $storeRoot = Join-Path $InstallDir 'modules'
    $removed = @{}
    $lineNumber = 0
    foreach ($line in [IO.File]::ReadLines($LogPath)) {
        $lineNumber++
        if ($line -match '^MSI .*?: Executing op: FolderRemove\(Folder=([^,)]*)[,)]') {
            $folder = $Matches[1].TrimEnd('\')
            if ($folder -in @($storeRoot,$InstallDir,$vendor)) {
                $removed[$folder] = $lineNumber
                Write-Host "Uninstall script line $lineNumber | FolderRemove | $folder"
            }
        }
    }
    if (!$removed[$storeRoot] -or $removed[$InstallDir] -le $removed[$storeRoot] -or $removed[$vendor] -le $removed[$storeRoot]) {
        throw "Expected store removal before both empty-parent removals. Observed script lines for modules=$($removed[$storeRoot]), Agent=$($removed[$InstallDir]), vendor=$($removed[$vendor])."
    }
}

function Protect-ModuleMsiLine([string]$Line, [string[]]$SensitiveValues) {
    foreach ($value in $SensitiveValues) {
        if ($value) { $Line = [regex]::Replace($Line, [regex]::Escape($value), '[redacted]', 'IgnoreCase') }
    }
    # Property dumps and custom-action data are never useful context for an exit code.
    if ($Line -match '(?i)Property\([CS]\):|Command Line:|CustomActionData|ENROLLKEY|AUTH_TOKEN|AuthToken|Authorization:|Password' -or
        ($Line -match 'PROPERTY CHANGE:' -and $Line -notmatch 'PROPERTY CHANGE: (?:Adding|Modifying) (?:_?MpModuleStorePath(?:_\d+)?|ReplacedInUseFiles|MsiSystemRebootPending) property\.')) {
        return '[property or credential-bearing line withheld]'
    }
    # The loopback portal generates a 64-hex bearer even if the service failed before saving state.
    $Line -replace '(?i)(?<![a-f0-9])[a-f0-9]{64}(?![a-f0-9])', '[redacted]'
}

function Test-ModuleMsiLogClean([string]$LogPath, [string[]]$SensitiveValues) {
    if ($SensitiveValues.Count -lt 2 -or @($SensitiveValues | Where-Object { !$_ }).Count) { return $false }
    # MSI's Unicode log has a BOM. Check the complete file before selecting any lines.
    $raw = [IO.File]::ReadAllText($LogPath)
    if ($raw.IndexOf([char]0) -ge 0) { $raw = $raw.Replace([string][char]0,'') } # also recognize ASCII fixture values in BOM-less UTF-16
    foreach ($value in $SensitiveValues) {
        if ($raw.IndexOf($value,[StringComparison]::OrdinalIgnoreCase) -ge 0) { return $false }
    }
    return $true
}
function Get-ModuleMsiFailureExcerpt([string]$LogPath, [string[]]$SensitiveValues) {
    if (![IO.File]::Exists($LogPath)) { return 'No private MSI log was created.' }
    $clean = Test-ModuleMsiLogClean $LogPath $SensitiveValues
    $failures = @(Select-String -LiteralPath $LogPath -Pattern '^Action ended .*?: (?<action>[\w.]+)\. Return value 3\.\s*$' -Context 4,2 | Select-Object -First 4)
    if (!$clean) {
        # No raw lines from a log containing a credential, even if the value occurs outside the excerpt.
        $summary = @('Raw MSI lines withheld by the credential check.')
        foreach ($failure in $failures) {
            $action = Protect-ModuleMsiLine $failure.Matches[0].Groups['action'].Value $SensitiveValues
            $summary += "Action $action returned 3 (line $($failure.LineNumber))."
        }
        $ending = Select-String -LiteralPath $LogPath -Pattern 'MainEngineThread is returning (\d+)\s*$' | Select-Object -Last 1
        if ($ending) { $summary += "MainEngineThread exit=$($ending.Matches[0].Groups[1].Value)." }
        return $summary -join [Environment]::NewLine
    }
    if (!$failures.Count) {
        # 3010 can be a completed transaction with no failed action.
        $ending = @(Select-String -LiteralPath $LogPath -Pattern 'MainEngineThread is returning|^Action ended .*: InstallFinalize\. Return value' | Select-Object -Last 3)
        return (@('MSI log has no action with Return value 3.') + @($ending | ForEach-Object { Protect-ModuleMsiLine $_.Line $SensitiveValues })) -join [Environment]::NewLine
    }
    $excerpt = foreach ($failure in $failures) {
        "MSI failure at line $($failure.LineNumber):"
        foreach ($line in @($failure.Context.PreContext) + $failure.Line + @($failure.Context.PostContext)) {
            Protect-ModuleMsiLine $line $SensitiveValues
        }
    }
    $excerpt -join [Environment]::NewLine
}

function Invoke-FixtureMsiProcess([string[]]$Arguments, [string]$LogPath, [int[]]$ExpectedExit,
                                  [string]$Operation, [string]$InstallDir, [string[]]$SensitiveValues,
                                  [Diagnostics.Process]$LiveRuntime) {
    $argumentsWithLog = $Arguments + @('/l*v!', ('"{0}"' -f $LogPath))
    $process = Start-Process (Join-Path $env:SystemRoot 'System32\msiexec.exe') -ArgumentList $argumentsWithLog -Wait -PassThru -WindowStyle Hidden
    try {
        $code = $process.ExitCode
        if ($LiveRuntime) {
            $began = $process.StartTime.ToUniversalTime()
            $runtimeWasLive = !$LiveRuntime.HasExited -or $LiveRuntime.ExitTime.ToUniversalTime() -gt $began
            Write-Host "A9 Manual: store runtime PID $($LiveRuntime.Id) live=$runtimeWasLive at msiexec PID $($process.Id) start $($began.ToString('o')); installer exit=$code."
        }
    } finally { $process.Dispose() }
    if ($code -ne 0 -or $code -notin $ExpectedExit) {
        $excerpt = Get-ModuleMsiFailureExcerpt $LogPath $SensitiveValues
        $message = "$Operation returned $code, expected $($ExpectedExit -join ' or '). $excerpt"
        if ($code -notin $ExpectedExit) {
            Write-ModuleMsiEvidence $InstallDir $LogPath $SensitiveValues
            throw $message
        }
        Write-Host $message
    }
    if ($LiveRuntime -and !$runtimeWasLive) { throw 'A9 Manual: the initialized store runtime exited before msiexec started.' }
}

function Write-ModuleMsiEvidence([string]$InstallDir, [string]$LogPath, [string[]]$SensitiveValues = @()) {
    try {
        $tree = @(Get-ModuleFixtureTree $InstallDir)
        [Console]::Error.WriteLine("Remaining installation entries: $($tree.Count)")
        foreach ($entry in $tree) { [Console]::Error.WriteLine("  $($entry.Attributes) | $($entry.FullName)") }
    } catch { [Console]::Error.WriteLine("Could not inspect the remaining installation: $($_.Exception.Message)") }
    if (!$LogPath -or ![IO.File]::Exists($LogPath)) {
        [Console]::Error.WriteLine('No MSI log was created for this operation.')
        return
    }
    if (!(Test-ModuleMsiLogClean $LogPath $SensitiveValues)) {
        [Console]::Error.WriteLine('MSI evidence withheld by the raw-log credential check.')
        return
    }
    # Full MSI logs can include enrollment properties. Publish only removal
    # properties, WiX decisions, file operations and fixed lifecycle results.
    $reader = $null
    try {
        $actions = 'SetMpModuleStorePath|Wix4RemoveFoldersEx_X64|CostInitialize|InstallValidate|RemoveExistingProducts|StopServices|RemoveFiles|RemoveFolders|InstallFinalize'
        $stream = [IO.File]::Open($LogPath, 'Open', 'Read', 'ReadWrite, Delete')
        $reader = [IO.StreamReader]::new($stream)
        while ($null -ne ($line = $reader.ReadLine())) {
            if ($line -match "^Action (?:start|ended) [\d:]+: (?:$actions)\.(?: Return value \d+\.)?\s*$" -or
                $line -match '^WixRemoveFoldersEx:\s+(?:(?:True|False or invalid) condition for row RemoveModuleStore|Recursing path:|Path is a junction; skipping:|Search path not found:|Error 0x)' -or
                $line -match '^MSI .*?: PROPERTY CHANGE: (?:Adding|Modifying) (?:_?MpModuleStorePath(?:_\d+)?|ReplacedInUseFiles|MsiSystemRebootPending) property\.' -or
                $line -match '^MSI .*?: Executing op: (?:FileRemove|FolderRemove|SetTargetFolder)\(' -or
                $line -match '^MSI .*?: (?:MainEngineThread is returning \d+|RESTART MANAGER: (?:Detected that application|Session (?:opened|closed)))') {
                [Console]::Error.WriteLine((Protect-ModuleMsiLine $line $SensitiveValues))
            }
        }
    } catch { [Console]::Error.WriteLine("Could not read the MSI evidence: $($_.Exception.Message)") }
    finally { if ($reader) { $reader.Dispose() } }
}
