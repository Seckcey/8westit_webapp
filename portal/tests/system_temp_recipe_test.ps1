param([switch]$PrestateOnly)
$ErrorActionPreference = 'Stop'
$source = [IO.File]::ReadAllText((Join-Path $PSScriptRoot '../lib/script_catalog.php'))
$match = [regex]::Match($source, "(?s)'key'\s*=>\s*'maint_clear_temp'(?:(?!'key'\s*=>).)*?'body'\s*=>\s*<<<'PS'\r?\n(?<body>.*?)\r?\nPS,")
if (!$match.Success) { Write-Output 'FAIL expected one maint_clear_temp catalog body'; exit 1 }
$body = $match.Groups['body'].Value
$failures = [Collections.Generic.List[string]]::new()
function Expect([string]$name, [bool]$ok) {
    if ($ok) { Write-Output "PASS $name" } else { $failures.Add($name); Write-Output "FAIL $name" }
}

# FileBasicInfo can set change time too. Setting just LastWriteTime leaves a freshly created file young.
Add-Type -TypeDefinition @'
using System;
using System.ComponentModel;
using System.Runtime.InteropServices;
using Microsoft.Win32.SafeHandles;
public static class TempFixtureTimes {
    [StructLayout(LayoutKind.Sequential)]
    struct Basic { public long Creation, Access, Write, Change; public uint Attributes; }
    [DllImport("kernel32.dll", CharSet=CharSet.Unicode, SetLastError=true)]
    static extern SafeFileHandle CreateFileW(string name, uint access, uint share, IntPtr sa, uint mode, uint flags, IntPtr template);
    [DllImport("kernel32.dll", SetLastError=true)]
    static extern bool SetFileInformationByHandle(SafeFileHandle handle, int kind, ref Basic info, uint size);
    [DllImport("kernel32.dll", CharSet=CharSet.Unicode, SetLastError=true)]
    [return: MarshalAs(UnmanagedType.U1)]
    static extern bool CreateSymbolicLinkW(string link, string target, uint flags);
    [DllImport("kernel32.dll", SetLastError=true)]
    static extern bool DeviceIoControl(SafeFileHandle h, uint code, IntPtr input, uint inputSize, IntPtr output, uint outputSize, out uint used, IntPtr overlapped);
    public static void Sparse(SafeFileHandle file) {
        uint used;
        if (!DeviceIoControl(file,0x900c4,IntPtr.Zero,0,IntPtr.Zero,0,out used,IntPtr.Zero)) throw new Win32Exception();
    }
    public static int FileLink(string link, string target) {
        // Developer Mode permits unprivileged file symlinks. Older Windows accepts flags=0 only.
        if (CreateSymbolicLinkW(link, target, 2) || CreateSymbolicLinkW(link, target, 0)) return 0;
        return Marshal.GetLastWin32Error();
    }
    public static void Set(string path, long age, long change) {
        using (var h = CreateFileW(path, 0x100, 7, IntPtr.Zero, 3, 0x02200000, IntPtr.Zero)) {
            if (h.IsInvalid) throw new Win32Exception();
            var v = new Basic { Creation=age, Access=age, Write=age, Change=change };
            if (!SetFileInformationByHandle(h, 0, ref v, (uint)Marshal.SizeOf(typeof(Basic)))) throw new Win32Exception();
        }
    }
}
'@
$old = [DateTime]::UtcNow.AddDays(-10).ToFileTimeUtc()
function Age([string]$path) { [TempFixtureTimes]::Set($path, $old, $old) }
function Make-File([string]$path, [long]$bytes = 16) {
    $file = [IO.File]::Create($path)
    try { $file.SetLength($bytes) } finally { $file.Dispose() }
    Age $path
    return $path
}
function Make-Dir([string]$path) { return [IO.Directory]::CreateDirectory($path).FullName }

$base = [IO.Path]::GetFullPath([IO.Path]::GetTempPath()).TrimEnd('\')
$fixture = Join-Path $base ('mp-system-temp-test-' + [guid]::NewGuid().ToString('N'))
$windows = Make-Dir (Join-Path $fixture 'Windows')
$root = Make-Dir (Join-Path $windows 'Temp')
$users = Make-Dir (Join-Path $fixture 'Users')
$outside = Make-Dir (Join-Path $fixture 'Unrelated')
$file = Join-Path $fixture 'recipe.ps1'
$fixtureState = @{ ProductType=1; Profiles=@(); LoadBeforeUnit=$null; DuringMeasure=$false }
function Get-CimInstance($ClassName, $Filter, $Property, $OperationTimeoutSec, $ErrorAction) {
    switch ($ClassName) {
        'Win32_LogicalDisk' {
            if ($fixtureState.BadDisk) { return [pscustomobject]@{DeviceID='C:'; FileSystem='NTFS'; DriveType=3; Size=16GB} }
            if ($PrestateOnly) { return [pscustomobject]@{DeviceID='C:'; FileSystem='NTFS'; DriveType=3; Size=16GB; FreeSpace=4GB} }
            return [pscustomobject]@{ DeviceID='C:'; FreeSpace=2GB; Size=100GB; FileSystem='NTFS'; DriveType=3 } }
        'Win32_OperatingSystem' { return [pscustomobject]@{ ProductType=$fixtureState.ProductType; SystemDrive='C:' } }
        'Win32_UserProfile' {
            if ($Filter -match "SID\s*=\s*'([^']+)'") {
                $sid = $Matches[1]
                $profile = $fixtureState.Profiles | Where-Object SID -eq $sid
                if ($sid -eq $fixtureState.LoadBeforeUnit) { $profile.Loaded = $true }
                return $profile
            }
            return $fixtureState.Profiles
        }
        default { throw "Unexpected fixture CIM class $ClassName" }
    }
}
function Root-Literal([string]$value) { return "'" + $value.Replace("'", "''") + "'" }
function Add-Profile([string]$name, [string]$sid, [bool]$special=$false, [bool]$roaming=$false) {
    $homePath = Make-Dir (Join-Path $users $name)
    $fixtureState.Profiles += [pscustomobject]@{ SID=$sid; LocalPath=$homePath; Loaded=$false; Special=$special; RoamingConfigured=$roaming }
    $tempPath = Make-Dir (Join-Path $homePath 'AppData\Local\Temp')
    return (Make-File (Join-Path $tempPath 'old.tmp'))
}
function ConvertTo-FixtureRecipe([string]$body, [string]$fixture, [string]$windows, [string]$targetRoot, [string]$users) {
    $fixturePrefix = [IO.Path]::GetFullPath($fixture).TrimEnd('\') + '\'
    $roots = @{ WindowsTemp = $targetRoot; SystemRoot = $windows; UsersRoot = $users }
    foreach ($path in $roots.Values) {
        if (![IO.Path]::GetFullPath($path).StartsWith($fixturePrefix, [StringComparison]::OrdinalIgnoreCase)) {
            throw 'Redirected root is outside this fixture'
        }
    }
    $roots.ProfileTempTail = 'AppData\Local\Temp'
    $redirected = $body
    if ($body.Contains('__MP_FIXTURE_')) { throw 'Unexpected fixture token in recipe' }
    if ($body.Contains('$root = ''C:\Windows\Temp''')) {
        # Exercise the legacy catalog bytes against the same new fixtures until R1 replaces them.
        $parents = 'foreach ($parent in @(''C:\'', ''C:\Windows'', $root)) {'
        if (!$body.Contains($parents)) { throw 'Unknown legacy root block' }
        $redirected = $redirected.Replace($parents, 'foreach ($parent in @($root)) {')
        $redirected = $redirected.Replace('$root = ''C:\Windows\Temp''', '$root = __MP_FIXTURE_WindowsTemp__')
    } else {
        foreach ($entry in $roots.GetEnumerator()) {
            $pattern = '(?im)^(\s*\$' + $entry.Key + '\s*=\s*)[''"][^''"\r\n]*[''"]'
            if ([regex]::Matches($redirected, $pattern).Count -ne 1) { throw "Missing literal root $($entry.Key)" }
            $redirected = [regex]::Replace($redirected, $pattern, { param($m) $m.Groups[1].Value + '__MP_FIXTURE_' + $entry.Key + '__' })
        }
    }
    # Never run an unredirected filesystem root on the CI host.
    if ($redirected -match '(?i)[''"]C:\\(?:Windows\\Temp|Users)(?:\\|[''"])') { throw 'Fixture root substitution incomplete' }
    foreach ($entry in $roots.GetEnumerator()) {
        $redirected = $redirected.Replace(('__MP_FIXTURE_' + $entry.Key + '__'), (Root-Literal $entry.Value))
    }
    return $redirected
}
function Write-FixtureRecipe([string]$targetRoot) {
    $redirected = ConvertTo-FixtureRecipe $body $fixture $windows $targetRoot $users
    [IO.File]::WriteAllText($file, $redirected)
}
function Run-Fixture([scriptblock]$afterMeasure) {
    $lines = @(& $file | ForEach-Object {
        $_
        if ($afterMeasure -and $_ -like 'MP-PRESTATE-V1 *') { & $afterMeasure }
    })
    return @{ Lines=$lines; Exit=$LASTEXITCODE }
}

$links = [Collections.Generic.List[string]]::new()
$fileLinks = [Collections.Generic.List[string]]::new()
$held = [Collections.Generic.List[IDisposable]]::new()
try {
    # Exercise the hosted runner path in memory even on a developer's other drive.
    $runnerFixture = 'C:\Users\RUNNER~1\AppData\Local\Temp\mp-system-temp-synthetic'
    $runnerRoots = @($runnerFixture, "$runnerFixture\Windows", "$runnerFixture\Windows\Temp", "$runnerFixture\Users")
    $rendered = ConvertTo-FixtureRecipe $body @runnerRoots
    Expect 'a redirected Windows runner profile path passes validation' ($rendered.Contains((Root-Literal $runnerRoots[2])))
    $unredirectedRejected = $false
    try { $null = ConvertTo-FixtureRecipe ($body + "`n" + "'C:\Windows\Temp'") @runnerRoots }
    catch { $unredirectedRejected = $_.Exception.Message -eq 'Fixture root substitution incomplete' }
    Expect 'a leftover live root still refuses before execution' $unredirectedRejected
    Write-FixtureRecipe $root
    if ($PrestateOnly) {
        $empty = Run-Fixture
        Expect 'current empty prestate has exact integer fields and order' ($empty.Exit -eq 0 -and $empty.Lines[0] -ceq
            'MP-PRESTATE-V1 {"free_bytes":4294967296,"size_bytes":17179869184,"candidate_files":0,"candidate_bytes":0}')
        $sparse = Join-Path $root 'sparse.tmp'
        $f = [IO.File]::Create($sparse)
        try { [TempFixtureTimes]::Sparse($f.SafeFileHandle); $f.SetLength(4294967297L) } finally { $f.Dispose() }
        Age $sparse
        $null = Make-File (Join-Path $root 'seven.tmp') 7
        $fixtureState.BadDisk = $true
        $invalid = Run-Fixture
        Expect 'missing disk reading refuses before prestate or deletion' ($invalid.Exit -ne 0 -and
            !($invalid.Lines -like 'MP-PRESTATE-V1 *') -and [IO.File]::Exists($sparse))
        $fixtureState.BadDisk = $false
        $large = Run-Fixture
        Expect 'current prestate preserves candidate bytes above UInt32' ($large.Exit -eq 0 -and $large.Lines[0] -ceq
            'MP-PRESTATE-V1 {"free_bytes":4294967296,"size_bytes":17179869184,"candidate_files":2,"candidate_bytes":4294967304}')
        if ($failures.Count) { exit 1 }
        exit 0
    }
    $small = Make-File (Join-Path $root 'small.tmp')
    $result = Run-Fixture
    Expect 'below floor leaves the old file and exits zero with the fixed sentence' ($result.Exit -eq 0 -and
        [IO.File]::Exists($small) -and $result.Lines -ccontains 'Temporary files older than 7 days total less than 100 MB. Nothing was changed.')

    $eligible = Make-Dir (Join-Path $root 'old-unit')
    $large = Make-File (Join-Path $eligible 'old[1].tmp') 110MB
    $levelTwo = Make-Dir (Join-Path $eligible 'second')
    $levelThree = Make-Dir (Join-Path $levelTwo 'third')
    $deepOld = Make-File (Join-Path $levelThree 'old.tmp')
    Age $levelThree; Age $levelTwo; Age $eligible
    $twoDays = Make-File (Join-Path $root 'two-days.tmp')
    $twoDaysAgo = [DateTime]::UtcNow.AddDays(-2).ToFileTimeUtc()
    [TempFixtureTimes]::Set($twoDays, $twoDaysAgo, $twoDaysAgo)
    $young = Make-Dir (Join-Path $root 'young-sibling')
    $keep = Make-File (Join-Path $young 'old.tmp')
    [IO.File]::WriteAllText((Join-Path $young 'young.tmp'), 'new')
    Age $young
    $changed = Make-Dir (Join-Path $root 'young-change-time')
    $changedFile = Make-File (Join-Path $changed 'changed.tmp')
    [TempFixtureTimes]::Set($changedFile, $old, [DateTime]::UtcNow.ToFileTimeUtc())
    Age $changed
    $freshDirectory = Make-Dir (Join-Path $root 'young-directory')
    $freshChild = Make-File (Join-Path $freshDirectory 'old.tmp')
    $protected = @{}
    foreach ($mode in 'exclusive','read-share-delete','mapped') {
        $unit = Make-Dir (Join-Path $root $mode)
        $protected[$mode] = @(Make-File (Join-Path $unit 'sibling.tmp'); Make-File (Join-Path $unit 'held.tmp'))
        Age $unit
        $name = $protected[$mode][1]
        if ($mode -eq 'mapped') {
            $mapping = [IO.MemoryMappedFiles.MemoryMappedFile]::CreateFromFile($name, [IO.FileMode]::Open)
            $held.Add($mapping.CreateViewAccessor())
            $held.Add($mapping)
        } else {
            $share = if ($mode -eq 'exclusive') { [IO.FileShare]::None } else { [IO.FileShare]::Read -bor [IO.FileShare]::Delete }
            $held.Add([IO.File]::Open($name, [IO.FileMode]::Open, [IO.FileAccess]::Read, $share))
        }
    }
    $untouched = Make-File (Join-Path $outside 'other.tmp')
    $junction = Join-Path $root 'linked'
    New-Item -ItemType Junction -Path $junction -Target $outside | Out-Null
    $links.Add($junction)
    $hard = Join-Path $root 'hard.tmp'
    New-Item -ItemType HardLink -Path $hard -Target $untouched | Out-Null
    Age $hard
    $later = Make-Dir (Join-Path $root 'new-after-measure')
    $initial = Make-File (Join-Path $later 'original.tmp')
    Age $later
    $resizeUnit = Make-Dir (Join-Path $root 'resize-after-measure')
    $resized = Make-File (Join-Path $resizeUnit 'length.tmp') 16
    $resizeSibling = Make-File (Join-Path $resizeUnit 'sibling.tmp')
    Age $resizeUnit
    $swap = Make-Dir (Join-Path $root 'swap')
    $child = Make-Dir (Join-Path $swap 'child')
    $swapSibling = Make-File (Join-Path $swap 'sibling.tmp')
    $null = Make-File (Join-Path $child 'old.tmp')
    Age $child; Age $swap
    $offlineUnit = Make-Dir (Join-Path $root 'offline-unit')
    $offlineSibling = Make-File (Join-Path $offlineUnit 'keep.tmp')
    $offlineFile = Make-File (Join-Path $offlineUnit 'offline.tmp')
    [IO.File]::SetAttributes($offlineFile, [IO.File]::GetAttributes($offlineFile) -bor [IO.FileAttributes]::Offline)
    Age $offlineFile; Age $offlineUnit
    $linkFile = Join-Path $root 'file-link.tmp'
    $linkError = [TempFixtureTimes]::FileLink($linkFile, $untouched)
    if ($linkError -eq 0) {
        $fileLinks.Add($linkFile)
        Age $linkFile
    } elseif ($linkError -eq 1314 -and !$env:GITHUB_ACTIONS) {
        Write-Output 'SKIP file symlink fixture needs Windows symlink privilege or Developer Mode'
    } else {
        Expect "file symlink fixture created (Windows error $linkError)" $false
    }
    $sid = 'S-1-5-21-111-222-333-'
    $signedOut = Add-Profile 'SignedOut' ($sid+'1001')
    $login = Add-Profile 'MidLogin' ($sid+'1002')
    $unitLogin = Add-Profile 'BeforeUnit' ($sid+'1003')
    $roaming = Add-Profile 'Roaming' ($sid+'1004') $false $true
    $special = Add-Profile 'Special' ($sid+'1005') $true
    $odd = Add-Profile 'OtherSid' 'S-1-5-18'
    foreach ($part in 'AppData','Local') {
        $homePath = Make-Dir (Join-Path $users ('Linked'+$part))
        $ancestor = if ($part -eq 'AppData') { $homePath } else { Make-Dir (Join-Path $homePath 'AppData') }
        $destination = Make-Dir (Join-Path $outside $part)
        $tail = if ($part -eq 'AppData') { 'Local\Temp' } else { 'Temp' }
        $sentinel = Make-File (Join-Path (Make-Dir (Join-Path $destination $tail)) 'keep.tmp')
        $link = Join-Path $ancestor $part
        New-Item -ItemType Junction -Path $link -Target $destination | Out-Null
        $links.Add($link)
        $fixtureState.Profiles += [pscustomobject]@{ SID=$sid+(1100+$links.Count); LocalPath=$homePath; Loaded=$false; Special=$false; RoamingConfigured=$false }
    }
    $profileHome = Make-Dir (Join-Path $users 'LinkedTemp')
    $profileParent = Make-Dir (Join-Path $profileHome 'AppData\Local')
    $profileTarget = Make-Dir (Join-Path $outside 'ProfileTempTarget')
    $behindTemp = Make-File (Join-Path $profileTarget 'old.tmp')
    $profileLink = Join-Path $profileParent 'Temp'
    New-Item -ItemType Junction -Path $profileLink -Target $profileTarget | Out-Null
    $links.Add($profileLink)
    $fixtureState.Profiles += [pscustomobject]@{ SID=$sid+'1400'; LocalPath=$profileHome; Loaded=$false; Special=$false; RoamingConfigured=$false }
    $fixtureState.DuringMeasure = $false
    $result = Run-Fixture {
        $fixtureState.DuringMeasure = [IO.File]::Exists($large)
        [IO.File]::WriteAllText((Join-Path $later 'new.tmp'), 'after measurement')
        $stream = [IO.File]::OpenWrite($resized)
        try { $stream.SetLength(32) } finally { $stream.Dispose() }
        Age $resized; Age $resizeUnit
        ($fixtureState.Profiles | Where-Object SID -eq ($sid+'1002')).Loaded = $true
        $fixtureState.LoadBeforeUnit = $sid+'1003'
        $moved = Join-Path $outside 'moved-child'
        if ([IO.Path]::GetDirectoryName([IO.Path]::GetFullPath($child)) -ne $swap -or
            [IO.Path]::GetDirectoryName([IO.Path]::GetFullPath($moved)) -ne $outside) { throw 'Fixture swap path refused' }
        [IO.Directory]::Move($child, $moved)
        New-Item -ItemType Junction -Path $child -Target $outside | Out-Null
        $links.Add($child)
    }
    Expect 'prestate is the first line and precedes any delete' ($result.Lines[0] -like 'MP-PRESTATE-V1 *' -and $fixtureState.DuringMeasure)
    Expect 'old nested unit removed' ($result.Exit -eq 0 -and ![IO.File]::Exists($large))
    Expect 'a two-day-old root file is kept for seven days' ([IO.File]::Exists($twoDays))
    Expect 'three-level unit removes the nested file and keeps all folders' ($result.Exit -eq 0 -and ![IO.File]::Exists($deepOld) -and
        [IO.Directory]::Exists($eligible) -and [IO.Directory]::Exists($levelTwo) -and [IO.Directory]::Exists($levelThree))
    Expect 'directories kept' ([IO.Directory]::Exists($eligible))
    Expect 'one young file keeps the unit' ([IO.File]::Exists($keep) -and [IO.File]::Exists((Join-Path $young 'young.tmp')))
    Expect 'old write and creation with young change time keeps the unit' ([IO.File]::Exists($changedFile))
    Expect 'young folder keeps the unit' ([IO.File]::Exists($freshChild))
    foreach ($mode in $protected.Keys) {
        Expect "held $mode keeps the whole unit" ([IO.File]::Exists($protected[$mode][0]) -and [IO.File]::Exists($protected[$mode][1]))
    }
    Expect 'junction not followed' ([IO.Directory]::Exists($junction) -and [IO.File]::Exists($untouched))
    if ($fileLinks.Count) { Expect 'file symlink not followed' ([IO.File]::Exists($linkFile) -and [IO.File]::Exists($untouched)) }
    Expect 'swap after measurement does not follow the junction or delete its sibling' ([IO.File]::Exists($untouched) -and [IO.File]::Exists($swapSibling))
    Expect 'offline attribute drops the whole unit' ([IO.File]::Exists($offlineFile) -and [IO.File]::Exists($offlineSibling))
    Expect 'hard link loses only the temp name' (![IO.File]::Exists($hard) -and [IO.File]::Exists($untouched))
    Expect 'file written after measure keeps the unit' ([IO.File]::Exists($initial) -and [IO.File]::Exists((Join-Path $later 'new.tmp')))
    Expect 'file size changing with identical timestamps keeps the whole unit' ([IO.File]::Exists($resized) -and
        [IO.FileInfo]::new($resized).Length -eq 32 -and [IO.File]::Exists($resizeSibling))
    Expect 'signed-out profile can release old temp files' (![IO.File]::Exists($signedOut))
    Expect 'profile loaded after measure deletes nothing' ([IO.File]::Exists($login))
    Expect 'Loaded flips before a unit' ([IO.File]::Exists($unitLogin))
    Expect 'roaming, special and odd-SID profiles skipped' ([IO.File]::Exists($roaming) -and [IO.File]::Exists($special) -and [IO.File]::Exists($odd))
    Expect 'AppData or Local junction refuses the profile' ([IO.File]::Exists((Join-Path $outside 'AppData\Local\Temp\keep.tmp')) -and
        [IO.File]::Exists((Join-Path $outside 'Local\Temp\keep.tmp')))

    Expect 'profile Temp junction preserves its target' ([IO.Directory]::Exists($profileLink) -and [IO.File]::Exists($behindTemp))

    $server = Make-Dir (Join-Path $windows 'ServerTemp')
    Write-FixtureRecipe $server
    $fixtureState.ProductType = 3
    $direct = Make-File (Join-Path $server 'root.tmp') 110MB
    $subdir = Make-Dir (Join-Path $server 'program')
    $subfile = Make-File (Join-Path $subdir 'needed.tmp')
    Age $subdir
    $result = Run-Fixture
    Expect 'server mode touches only root files' ($result.Exit -eq 0 -and ![IO.File]::Exists($direct) -and [IO.File]::Exists($subfile) -and [IO.File]::Exists($unitLogin))

    $busyRoot = Make-Dir (Join-Path $windows 'BusyTemp')
    Write-FixtureRecipe $busyRoot
    $locked = Make-File (Join-Path $busyRoot 'locked.tmp') 110MB
    $held.Add([IO.File]::Open($locked, [IO.FileMode]::Open, [IO.FileAccess]::Read, [IO.FileShare]::None))
    $result = Run-Fixture
    $measured = if ($result.Lines[0] -like 'MP-PRESTATE-V1 *') { $result.Lines[0].Substring(15) | ConvertFrom-Json }
    Expect 'measure counts a share-zero candidate without opening it' ($null -ne $measured -and $measured.candidate_bytes -eq 110MB)
    Expect 'nothing removed exits one with the fixed sentence' ($result.Exit -eq 1 -and [IO.File]::Exists($locked) -and $result.Lines -ccontains 'No temporary file could be removed.')
    $measuresUnits = $body -match '(?im)^\s*function\s+Measure-Unit\b'
    Expect 'caps apply to measured units' $measuresUnits
    if ($measuresUnits) {
        $fixtureState.ProductType = 1
        $fixtureState.Profiles = @()
        $manyRoot = Make-Dir (Join-Path $windows 'ManyTemp')
        $files = @(Make-File (Join-Path $manyRoot '000-big.tmp') 110MB
            foreach ($n in 1..300) { Make-File (Join-Path $manyRoot ("old-{0:D3}.tmp" -f $n)) })
        Write-FixtureRecipe $manyRoot
        $result = Run-Fixture
        Expect '301 separate units are removed in one run' ($result.Exit -eq 0 -and $result.Lines -ccontains 'Temporary files removed: 301.' -and
            @($files | Where-Object { [IO.File]::Exists($_) }).Count -eq 0)

        $folderRoot = Make-Dir (Join-Path $windows 'FolderTemp')
        $ordinary = Make-Dir (Join-Path $folderRoot 'installer')
        $null = Make-File (Join-Path $ordinary '0.tmp') 110MB
        foreach ($i in 1..7) { $null = Make-File (Join-Path $ordinary "$i.tmp") 0 }
        foreach ($i in 1..5) {
            $name = '00000000-0000-0000-0000-{0:D12}.tmp' -f $i
            $null = Make-File (Join-Path $ordinary $name) 0
        }
        Age $ordinary
        Write-FixtureRecipe $folderRoot
        $result = Run-Fixture
        Expect 'folder with eight short and five long file names is completely emptied and kept' ($result.Exit -eq 0 -and
            $result.Lines -ccontains 'Temporary files removed: 13.' -and [IO.Directory]::Exists($ordinary) -and
            [IO.Directory]::GetFileSystemEntries($ordinary).Count -eq 0)

        $thousand = Make-Dir (Join-Path $folderRoot 'large-unit')
        $null = Make-File (Join-Path $thousand '000-big.tmp') 110MB
        for ($i = 1; $i -lt 1000; $i++) { $null = Make-File (Join-Path $thousand "$i.tmp") 0 }
        Age $thousand
        $result = Run-Fixture
        $measured = if ($result.Lines[0] -like 'MP-PRESTATE-V1 *') { $result.Lines[0].Substring(15) | ConvertFrom-Json }
        Expect '1000-file 110 MiB unit is measured and removed whole with its folder kept' ($result.Exit -eq 0 -and
            $measured.candidate_files -eq 1000 -and $measured.candidate_bytes -eq 110MB -and
            $result.Lines -ccontains 'Temporary files removed: 1000.' -and [IO.Directory]::Exists($thousand) -and
            [IO.Directory]::GetFileSystemEntries($thousand).Count -eq 0)

        $limited = Make-Dir (Join-Path $windows 'LimitedTemp')
        $big = Make-File (Join-Path $limited '000-big.tmp') 110MB
        foreach ($n in 1..64) { [IO.File]::WriteAllText((Join-Path $limited ("recent-{0:D3}.tmp" -f $n)), 'fresh') }
        $lateOld = Make-File (Join-Path $limited 'zzz-eligible.tmp') 1MB
        # The last old file must be beyond the measured prefix, even though it qualifies for deletion.
        # Add-Type caches the native helper for the process. Compile the smaller limit under its own fixture namespace.
        $testBody = (ConvertTo-FixtureRecipe $body $fixture $windows $limited $users).Replace('200000','32').Replace('MilepostTemp','MilepostTempCapFixture')
        [IO.File]::WriteAllText($file,$testBody)
        $result = Run-Fixture
        $measured = if ($result.Lines[0] -like 'MP-PRESTATE-V1 *') { $result.Lines[0].Substring(15) | ConvertFrom-Json }
        Expect 'measure entry cap leaves a delete budget for listed units' ($result.Exit -eq 0 -and $measured.candidate_bytes -eq 110MB -and
            $measured.candidate_files -eq 1 -and ![IO.File]::Exists($big) -and [IO.File]::Exists($lateOld) -and
            [IO.Directory]::GetFiles($limited).Count -eq 65)

        $capRoot = Make-Dir (Join-Path $windows 'CapTemp')
        Write-FixtureRecipe $capRoot
        $boundary = Make-Dir (Join-Path $capRoot 'file-count-boundary')
        for ($i = 0; $i -lt 2000; $i++) { $null = Make-File (Join-Path $boundary "$i.tmp") 0 }
        Age $boundary
        $result = Run-Fixture
        $measured = if ($result.Lines[0] -like 'MP-PRESTATE-V1 *') { $result.Lines[0].Substring(15) | ConvertFrom-Json }
        Expect 'a 2000-file unit is listed in full' ($result.Exit -eq 0 -and $measured.candidate_files -eq 2000)
        $null = Make-File (Join-Path $boundary '2000.tmp') 0
        Age $boundary
        $levels = @(Make-Dir (Join-Path $capRoot 'overdepth'))
        for ($i = 0; $i -lt 17; $i++) { $levels += Make-Dir (Join-Path $levels[-1] 'd') }
        $deep = Make-File (Join-Path $levels[-1] 'deep.tmp') 0
        for ($i = $levels.Count-1; $i -ge 0; $i--) { Age $levels[$i] }
        $result = Run-Fixture
        $measured = if ($result.Lines[0] -like 'MP-PRESTATE-V1 *') { $result.Lines[0].Substring(15) | ConvertFrom-Json }
        Expect '2001-file and depth-17 units drop as a whole' ($result.Exit -eq 0 -and $null -ne $measured -and
            $measured.candidate_files -eq 0 -and [IO.Directory]::GetFiles($boundary).Count -eq 2001 -and [IO.File]::Exists($deep))

        $fileCapRoot = Make-Dir (Join-Path $windows 'FileCapTemp')
        Write-FixtureRecipe $fileCapRoot
        for ($i = 0; $i -lt 51; $i++) {
            $unit = Make-Dir (Join-Path $fileCapRoot ("unit-{0:D2}" -f $i))
            $count = if ($i -lt 50) { 1000 } else { 1 }
            for ($j = 0; $j -lt $count; $j++) { $null = Make-File (Join-Path $unit "$j.tmp") 0 }
            Age $unit
        }
        # For the lab deletion run, name the large file 000-big.tmp. Here it comes after the tiny files.
        $lateBig = Make-File (Join-Path $fileCapRoot 'zzz-big.tmp') 110MB
        $result = Run-Fixture
        $measured = if ($result.Lines[0] -like 'MP-PRESTATE-V1 *') { $result.Lines[0].Substring(15) | ConvertFrom-Json }
        Expect '50001 nested candidates stop at exactly 50000 files' ($result.Exit -eq 0 -and $measured.candidate_files -eq 50000)
        $belowFloor = $measured.candidate_bytes -eq 0 -and [IO.File]::Exists($lateBig) -and
            $result.Lines -ccontains 'Temporary files older than 7 days total less than 100 MB. Nothing was changed.'
        if (!$belowFloor) { Write-Output ("File cap fixture: " + ($result.Lines -join ' | ')) }
        Expect 'small files before a large unit can exhaust the cap below the floor' $belowFloor
    }
    Write-FixtureRecipe $junction
    $refused = $false
    try { $result = Run-Fixture; $refused = $result.Exit -ne 0 } catch { $refused = $true }
    Expect 'root junction refuses' ($refused -and [IO.File]::Exists($untouched))
} finally {
    foreach ($handle in $held) { $handle.Dispose() }
    $resolved = (Resolve-Path -LiteralPath $fixture).Path
    if ([IO.Path]::GetDirectoryName($resolved) -ne $base -or [IO.Path]::GetFileName($resolved) -cnotmatch '^mp-system-temp-test-[a-f0-9]{32}$') { throw 'Unexpected fixture cleanup path' }
    foreach ($link in $fileLinks) { [IO.File]::Delete($link) }
    foreach ($link in $links) { if ([IO.Directory]::Exists($link)) { [IO.Directory]::Delete($link) } }
    Remove-Item -LiteralPath $resolved -Recurse -Force
}
if ($failures.Count) { exit 1 }
exit 0
