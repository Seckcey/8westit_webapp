# Run the catalog bytes against real NTFS files. Only CIM and the clock are synthetic.
param([switch]$PrefixOnly)
$ErrorActionPreference = 'Stop'
if ($PSVersionTable.PSVersion.Major -ne 5 -or $PSVersionTable.PSVersion.Minor -ne 1) { throw 'Use Windows PowerShell 5.1.' }
$renderer = Join-Path $PSScriptRoot '../../tests/repo/repair_data_drive_catalog.js'
$shipped = node $renderer | ConvertFrom-Json
if ($LASTEXITCODE -ne 0 -or ($shipped.letter -join '') -cne 'DEFGH') { throw 'Missing shipped bodies.' }
$pins = [IO.File]::ReadAllText((Join-Path $PSScriptRoot '../lib/script_catalog_pins.php'))
$digest = [Security.Cryptography.SHA256]::Create()
try {
    foreach ($entry in $shipped) {
        $hex = [BitConverter]::ToString($digest.ComputeHash([Text.Encoding]::UTF8.GetBytes($entry.body))).Replace('-','').ToLowerInvariant()
        if (!$pins.Contains("'$($entry.key)' => '$hex'")) { throw "Template differs from the shipped pin for $($entry.letter)." }
    }
} finally { $digest.Dispose() }
$cases = foreach ($entry in $shipped) {
    @{label=$entry.key; body=$entry.body; expected=$true}
    @{label=$entry.key + '/early deletion'; body=$entry.body.Replace("'MP-PRESTATE-V1 {0}'","[IO.File]::Delete('x')" + [char]10 + "'MP-PRESTATE-V1 {0}'"); expected=$false}
}
$guard = $cases | ConvertTo-Json -Compress | powershell -NoProfile -NonInteractive -ExecutionPolicy RemoteSigned -File (Join-Path $PSScriptRoot '../../tests/repo/repair_prestate_guard.ps1')
if ($LASTEXITCODE -ne 0 -or $guard -cne 'Checked 10 bodies') { throw 'Pre-state guard did not distinguish the shipped bodies from early deletion.' }

$tempParent = [IO.Path]::GetFullPath([IO.Path]::GetTempPath()).TrimEnd('\')
$fixture = Join-Path $tempParent ('milepost-recycle-' + [guid]::NewGuid().ToString('N'))
$volume = Join-Path $fixture 'volume'
$outside = Join-Path $fixture 'outside'
$bin = Join-Path $volume '$RECYCLE.BIN'
$userFolder = Join-Path $bin 'S-1-5-21-1-2-3-1001'
$otherUser = Join-Path $bin 'S-1-12-1-11-22-33-44'
$clock = [datetime]::SpecifyKind([datetime]'2026-11-15T12:00:00',[DateTimeKind]::Utc)
$beforeFree = 2GB
$diskSize = 32GB
$mapped = $false
$scriptFile = Join-Path $fixture 'recipe.ps1'
$unreadable = 'The drive or its Recycle Bin could not be checked. Nothing was changed.'

function Get-CimInstance($ClassName,$Filter,$Property,$OperationTimeoutSec,$ErrorAction) {
    if ($ErrorAction -cne 'Stop') { throw 'Unexpected CIM call.' }
    if ($ClassName -ceq 'Win32_OperatingSystem') {
        if ($mode -eq 'noOS') { throw 'Synthetic OS read failure.' }
        return [pscustomobject]@{ProductType=$product}
    }
    if ($ClassName -cne 'Win32_LogicalDisk' -or $Filter -cne "DeviceID='$drive'") { throw 'Unexpected drive query.' }
    if ($mode -eq 'missing') { return }
    if ($mode -eq 'diskError') { throw 'Synthetic disk read failure.' }
    $diskReads.Value++
    if ($mode -eq 'finalDiskError' -and $diskReads.Value -gt 1) { throw 'Synthetic final disk read failure.' }
    $free = if ($mode -eq 'badFree') {$diskSize+1} elseif ($diskReads.Value -gt 1) {$afterFree} else {$beforeFree}
    [pscustomobject]@{DeviceID=$drive; DriveType=$(if ($mode -eq 'removable') {2} else {3})
        FileSystem=$(if ($mode -eq 'fat') {'FAT32'} else {'NTFS'}); FreeSpace=$free; Size=$diskSize}
}
function Get-Date {
    if ($mode -eq 'incoming' -and [IO.File]::Exists($arrivals[0].Source) -and [IO.Directory]::GetFiles($sharedTree).Count -eq 1) {
        # One real child is gone and the next child is about to be removed with the SID still open.
        foreach ($arrival in $arrivals) {
            [IO.File]::Move($arrival.Source,$arrival.Target)
            [IO.File]::WriteAllText($arrival.Created,'created during cleanup')
        }
        # The exclusive open on $I pins its ancestors for this pair, independent of directory sharing.
        foreach ($ancestor in $userFolder,$bin) {
            try { [IO.Directory]::Move($ancestor,(Join-Path $outside 'moved-while-removing')) }
            catch {
                if (($_.Exception.GetBaseException().HResult -band 65535) -notin 5,32) { throw }
                $pinnedAncestors.Value++
                continue
            }
            throw 'NTFS allowed an ancestor of the open candidate to move.'
        }
    }
    if ($mode -eq 'deadline' -and (!([IO.File]::Exists((Join-Path $userFolder '$Ione'))) -or !([IO.File]::Exists((Join-Path $userFolder '$Itwo'))))) {
        return $clock.AddSeconds(210)
    }
    $clock
}
function New-Folder([string]$path) { [void][IO.Directory]::CreateDirectory($path) }
function New-Canary([string]$path) { [IO.File]::WriteAllText($path,'outside contents') }
function New-Pair([string]$id,[long]$bytes=1GB,[string]$parent=$userFolder,[int]$age=31,[int]$written=31,
                  [long]$version=2,[int]$length=24,[switch]$Tree) {
    $info = Join-Path $parent ('$I'+$id)
    $data = Join-Path $parent ('$R'+$id)
    $buffer = New-Object byte[] ([Math]::Max(24,$length))
    [BitConverter]::GetBytes($version).CopyTo($buffer,0)
    [BitConverter]::GetBytes($bytes).CopyTo($buffer,8)
    [BitConverter]::GetBytes($clock.AddDays(-$age).ToFileTimeUtc()).CopyTo($buffer,16)
    $fileBytes = [byte[]]::new($length)
    [Array]::Copy($buffer,$fileBytes,$length)
    [IO.File]::WriteAllBytes($info,$fileBytes)
    [IO.File]::SetLastWriteTimeUtc($info,$clock.AddDays(-$written))
    if ($Tree) { New-Folder $data } else { New-Canary $data }
}

# Snapshot link entries as leaves. A locked file must remain visible without opening its contents.
function Get-Tree([string]$folder) {
    foreach ($path in [IO.Directory]::EnumerateFileSystemEntries($folder)) {
        $attrs = [IO.File]::GetAttributes($path)
        $path.Substring($fixture.Length+1)
        if (($attrs -band 16) -and !($attrs -band 1024)) { Get-Tree $path }
    }
}
function Remove-FixtureEntry([string]$path) {
    $full = [IO.Path]::GetFullPath($path)
    if ([IO.Path]::GetDirectoryName($fixture) -ne $tempParent -or ($full -ne $fixture -and !$full.StartsWith($fixture+'\',[StringComparison]::OrdinalIgnoreCase))) {
        throw 'Unexpected fixture location.'
    }
    $attrs = [IO.File]::GetAttributes($full)
    if ($attrs -band 16) {
        if (!($attrs -band 1024)) {
            foreach ($child in [IO.Directory]::GetFileSystemEntries($full)) { Remove-FixtureEntry $child }
        }
        [IO.Directory]::Delete($full,$false)
    } else {
        if (($attrs -band 1) -and !($attrs -band 1024)) { [IO.File]::SetAttributes($full,$attrs -bxor 1) }
        [IO.File]::Delete($full)
    }
}
function Reset-Bin {
    if ([IO.Directory]::Exists($bin) -or [IO.File]::Exists($bin)) { Remove-FixtureEntry $bin }
    New-Folder $userFolder
}
function Move-ScannedFolder {
    [IO.Directory]::Move($originalParent,$relocatedParent)
    New-Folder $userFolder
    New-Pair 'same'
}
function Test-Result([string]$label,[int]$items,[long]$bytes,[string]$outcome,[string[]]$removed=@(),[int]$skipped=0,[string[]]$added=@()) {
    $before = @(Get-Tree $fixture | Sort-Object)
    $diskReads = [ref]0
    $lines = @( & $scriptFile 2>&1 | ForEach-Object {
        if ($_ -isnot [string]) { throw "Unexpected output stream in $label." }
        if ($_.StartsWith('MP-PRESTATE-V1 ') -and ($before -join '|') -cne (@(Get-Tree $fixture | Sort-Object) -join '|')) {
            throw "Filesystem changed before the marker in $label."
        }
        if ($mode -eq 'swapData' -and $_.StartsWith('MP-PRESTATE-V1 ')) {
            # Exchange two existing names between scan and removal. The replacement points outside.
            $data = Join-Path $userFolder '$Rswap'
            $link = Join-Path $userFolder 'replacement'
            $hold = Join-Path $userFolder 'held'
            [IO.Directory]::Move($data,$hold)
            [IO.Directory]::Move($link,$data)
            [IO.Directory]::Move($hold,$link)
        }
        if ($mode -eq 'relocateBin' -and $_.StartsWith('MP-PRESTATE-V1 ')) { Move-ScannedFolder }
        $_
    })
    $code = $LASTEXITCODE
    $after = @(Get-Tree $fixture | Sort-Object)
    if ($mode -eq 'deadline') {
        $gone = @('one','two' | Where-Object { ![IO.File]::Exists((Join-Path $userFolder ('$I'+$_))) })
        if ($gone.Count -ne 1) { throw 'The deadline must leave one whole pair.' }
        $removed = @(Join-Path $userFolder ('$I'+$gone[0]); Join-Path $userFolder ('$R'+$gone[0]))
    }
    $removedRelative = @($removed | ForEach-Object { $_.Substring($fixture.Length+1) })
    $wantTree = @($before | Where-Object { $_ -cnotin $removedRelative })
    if ($added.Count) { $wantTree = @($wantTree + @($added | ForEach-Object { $_.Substring($fixture.Length+1) }) | Sort-Object) }
    if (($wantTree -join '|') -cne ($after -join '|') -or [IO.File]::ReadAllText((Join-Path $outside 'keep.txt')) -cne 'outside contents') {
        throw "Unexpected surviving files in $label."
    }
    $want = @()
    $wantCode = 1
    if ($outcome -eq 'unreadable') { $want = @($unreadable) } else {
        $want += 'MP-PRESTATE-V1 ' + ([ordered]@{drive=$drive;free_bytes=$beforeFree;size_bytes=$diskSize;candidate_items=$items;candidate_bytes=$bytes;workstation=($product -eq 1)} | ConvertTo-Json -Compress)
        switch ($outcome) {
            'prefix' { $wantCode = 0 }
            'small' { $want += "Recycle Bin items older than 30 days on drive $drive total less than 1 GB. Nothing was changed." }
            'server' { $want += 'This computer is a server. Nothing was changed.' }
            'locked' { $want += "No Recycle Bin item on drive $drive could be removed." }
            'success' {
                $wantCode = 0
                $mb = ([Math]::Max(0L,$afterFree-$beforeFree)/1MB).ToString('F1',[Globalization.CultureInfo]::InvariantCulture)
                $want += "Old Recycle Bin items removed from drive $drive.","Items removed: $($items-$skipped)","Items skipped (in use, locked or out of time): $skipped","Space reclaimed: $mb MB"
            }
            default { throw 'Unknown test outcome.' }
        }
    }
    if ($code -ne $wantCode -or ($lines -join '|') -cne ($want -join '|')) { throw "Wrong result in $label (exit $code): $($lines -join '|')" }
}
try {
    New-Folder $volume
    New-Folder $outside
    New-Canary (Join-Path $outside 'keep.txt')
    $used = [IO.Directory]::GetLogicalDrives()
    $letter = 90..68 | ForEach-Object { [string][char]$_ } | Where-Object { ($_+':\') -notin $used } | Select-Object -First 1
    if (!$letter) { throw 'No free subst drive letter.' }
    $drive = $letter+':'
    & subst.exe $drive $volume
    if ($LASTEXITCODE -ne 0) { throw 'Could not create the temporary subst drive.' }
    $mapped = $true
    $body = (node $renderer $letter | ConvertFrom-Json).body
    if ($LASTEXITCODE -ne 0 -or !$body) { throw 'Could not render test drive.' }
    $mode = 'normal'; $product = 1; $afterFree = $beforeFree + 1.5MB
    if ($PrefixOnly) {
        $prefix = [regex]::Match($body,"(?ms)\A.*?^'MP-PRESTATE-V1 [^\r\n]+").Value
        if (!$prefix) { throw 'Missing pre-state marker.' }
        # The normal suffix releases both directory handles. Do the same for the isolated prefix.
        [IO.File]::WriteAllText($scriptFile, $prefix + [char]10 + '$binHandle.Dispose(); $driveHandle.Dispose()' + [char]10 + 'exit 0')
        Reset-Bin; New-Pair 'old'
        Test-Result 'exact executable prefix' 1 1GB prefix
        return
    }
    [IO.File]::WriteAllText($scriptFile,$body)
    Reset-Bin; New-Folder $otherUser
    New-Pair 'old' -version 1; New-Pair 'young' -age 2
    New-Pair 'tree' -parent $otherUser -Tree
    $tree = Join-Path $otherUser '$Rtree'
    $nested = Join-Path $tree 'nested'
    New-Folder $nested
    $readOnly = Join-Path $nested 'read-only.txt'
    New-Canary $readOnly; [IO.File]::SetAttributes($readOnly,[IO.FileAttributes]::ReadOnly)
    $gone = @((Join-Path $userFolder '$Iold'),(Join-Path $userFolder '$Rold'),(Join-Path $otherUser '$Itree'),$tree,$nested,$readOnly)
    Test-Result 'old file and nested folder, both SID formats' 2 2GB success $gone

    Reset-Bin; New-Pair 'busy' -Tree
    $sharedTree = Join-Path $userFolder '$Rbusy'
    $first = Join-Path $sharedTree 'first'; $second = Join-Path $sharedTree 'second'
    New-Canary $first; New-Canary $second
    $arrivals = foreach ($directory in $userFolder,$bin) {
        $sourceFile = Join-Path $outside ([IO.Path]::GetFileName($directory)+'-incoming')
        New-Canary $sourceFile
        [pscustomobject]@{Source=$sourceFile; Target=(Join-Path $directory 'incoming'); Created=(Join-Path $directory 'created')}
    }
    $pinnedAncestors = [ref]0
    $mode = 'incoming'
    $gone = @($sharedTree,$first,$second,(Join-Path $userFolder '$Ibusy')) + $arrivals.Source
    Test-Result 'rename into and create in both shared directories during removal' 1 1GB success $gone 0 ($arrivals.Target + $arrivals.Created)
    if ($pinnedAncestors.Value -ne 2) { throw 'Both ancestor renames must have been checked during removal.' }
    foreach ($arrival in $arrivals) {
        if ([IO.File]::ReadAllText($arrival.Target) -cne 'outside contents' -or [IO.File]::ReadAllText($arrival.Created) -cne 'created during cleanup') { throw 'Incoming contents changed.' }
    }
    $mode = 'normal'

    # Hold an independent listing/write/delete handle in the test process and share all three rights.
    Add-Type -TypeDefinition @'
using System;
using System.Runtime.InteropServices;
using Microsoft.Win32.SafeHandles;
public static class RecycleDirectoryFixture {
    [DllImport("kernel32.dll", CharSet = CharSet.Unicode, ExactSpelling = true, SetLastError = true)]
    public static extern SafeFileHandle CreateFileW(string path, uint access, uint share,
        IntPtr security, uint disposition, uint flags, IntPtr template);
}
'@
    foreach ($watched in $userFolder,$bin) {
        Reset-Bin; New-Pair 'watched'
        $watch = [RecycleDirectoryFixture]::CreateFileW($watched,0x10003,7,[IntPtr]::Zero,3,0x02200000,[IntPtr]::Zero)
        if ($watch.IsInvalid) { throw [ComponentModel.Win32Exception]::new([Runtime.InteropServices.Marshal]::GetLastWin32Error()) }
        try {
            Test-Result 'another application holds this directory for the whole cleanup' 1 1GB success @((Join-Path $userFolder '$Iwatched'),(Join-Path $userFolder '$Rwatched'))
        } finally { $watch.Dispose() }
    }

    foreach ($mode in 'relocateBin','relocateSid') {
        Reset-Bin; New-Pair 'same'
        $relocatedParent = Join-Path $outside $mode
        $added = @($relocatedParent)
        $breakpoint = $null
        if ($mode -eq 'relocateBin') {
            $originalParent = $bin
            $relocatedSid = Join-Path $relocatedParent ([IO.Path]::GetFileName($userFolder))
            $added += $relocatedSid
        } else {
            $originalParent = $userFolder
            $relocatedSid = $relocatedParent
            # Move the actual open SID after its first ID check, just before the metadata open.
            $line = @(Select-String -LiteralPath $scriptFile -SimpleMatch '$info = Open-Entry $folder $pair.Info.Name 0x10001')
            if ($line.Count -ne 1) { throw 'Cannot locate the candidate metadata open.' }
            $breakpoint = Set-PSBreakpoint -Script $scriptFile -Line $line[0].LineNumber -Action { Move-ScannedFolder }
        }
        $added += (Join-Path $relocatedSid '$Isame'),(Join-Path $relocatedSid '$Rsame')
        try { Test-Result $mode 1 1GB locked -added $added }
        finally { if ($breakpoint) { Remove-PSBreakpoint -Breakpoint $breakpoint } }
    }
    $mode = 'normal'

    foreach ($linkKind in 'Junction','HardLink') {
        Reset-Bin; New-Pair 'links' -Tree
        $tree = Join-Path $userFolder '$Rlinks'
        $link = Join-Path $tree 'linked'
        $target = if ($linkKind -eq 'HardLink') { Join-Path $outside 'keep.txt' } else { $outside }
        [void](New-Item -ItemType $linkKind -Path $link -Target $target)
        $originalAttrs = [IO.File]::GetAttributes($target)
        try {
            if ($linkKind -eq 'HardLink') { [IO.File]::SetAttributes($target,$originalAttrs -bor 1) }
            Test-Result $linkKind 1 1GB success @((Join-Path $userFolder '$Ilinks'),$tree,$link)
            if ($linkKind -eq 'HardLink' -and !([IO.File]::GetAttributes($target) -band 1)) { throw 'Outside hard link lost its read-only attribute.' }
        } finally { if ($linkKind -eq 'HardLink') { [IO.File]::SetAttributes($target,$originalAttrs) } }
    }
    Reset-Bin; New-Pair 'direct' -Tree
    $topLink = Join-Path $userFolder '$Rdirect'
    [IO.Directory]::Delete($topLink,$false)
    [void](New-Item -ItemType Junction -Path $topLink -Target $outside)
    Test-Result 'paired data is itself a junction' 1 1GB success @((Join-Path $userFolder '$Idirect'),$topLink)
    Reset-Bin; New-Pair 'swap' -Tree; New-Pair 'ordinary'
    [void](New-Item -ItemType Junction -Path (Join-Path $userFolder 'replacement') -Target $outside)
    $mode = 'swapData'
    Test-Result 'data replaced by a junction after the marker' 2 2GB success @((Join-Path $userFolder '$Iordinary'),(Join-Path $userFolder '$Rordinary')) 1
    if (!([IO.File]::GetAttributes((Join-Path $userFolder '$Rswap')) -band 1024)) { throw 'Expected the actual replacement to survive.' }
    $mode = 'normal'
    foreach ($case in @('freshMetadata','freshHeader','future','exactly30','orphanInfo','orphanData','short','long','version','negative','otherName','invalidSid','sidJunction','infoLink','infoHardLink')) {
        Reset-Bin; New-Pair 'eligible'
        switch ($case) {
            'freshMetadata' { New-Pair 'keep' -written 0 }
            'freshHeader' { New-Pair 'keep' -age 1 }
            'future' { New-Pair 'keep' -age -1 }
            'exactly30' { New-Pair 'keep' -age 30; New-Pair 'alsoKeep' -written 30 }
            'orphanInfo' { New-Pair 'keep'; [IO.File]::Delete((Join-Path $userFolder '$Rkeep')) }
            'orphanData' { New-Pair 'keep'; [IO.File]::Delete((Join-Path $userFolder '$Ikeep')) }
            'short' { New-Pair 'keep' -length 23 }
            'long' { New-Pair 'keep' -length 1049 }
            'version' { New-Pair 'keep' -version 3 }
            'negative' { New-Pair 'keep' -bytes -1 }
            'otherName' { $bad = Join-Path $bin 'S-1-5-21-no-user'; New-Folder $bad; New-Pair 'keep' -parent $bad }
            'invalidSid' { $bad = Join-Path $bin 'S-1-5-21-9999999999-2-3-1001'; New-Folder $bad; New-Pair 'keep' -parent $bad }
            'sidJunction' {
                New-Pair 'outside' -parent $outside
                [void](New-Item -ItemType Junction -Path $otherUser -Target $outside)
            }
            'infoLink' {
                [void](New-Item -ItemType Junction -Path (Join-Path $userFolder '$Ilink') -Target $outside)
                New-Canary (Join-Path $userFolder '$Rlink')
            }
            'infoHardLink' {
                New-Pair 'outsideInfo' -parent $outside
                [void](New-Item -ItemType HardLink -Path (Join-Path $userFolder '$Ilink') -Target (Join-Path $outside '$IoutsideInfo'))
                New-Canary (Join-Path $userFolder '$Rlink')
            }
        }
        Test-Result $case 1 1GB success @((Join-Path $userFolder '$Ieligible'),(Join-Path $userFolder '$Religible'))
    }
    Reset-Bin; New-Pair 'small' -bytes (1GB-1)
    Test-Result 'one byte below threshold' 1 (1GB-1) small
    Reset-Bin; New-Pair 'enough'
    foreach ($product in 2,3) { Test-Result 'server' 1 1GB server }
    $product = 1
    foreach ($mode in 'missing','diskError','removable','fat','badFree','noOS') { Test-Result $mode 0 0 unreadable }
    $mode = 'normal'
    $originalDrive = $env:SystemDrive
    try { $env:SystemDrive=$drive; Test-Result 'system drive' 0 0 unreadable } finally { $env:SystemDrive=$originalDrive }
    Remove-FixtureEntry $bin; Test-Result 'absent root' 0 0 unreadable
    New-Canary $bin; Test-Result 'root file' 0 0 unreadable
    Remove-FixtureEntry $bin
    [void](New-Item -ItemType Junction -Path $bin -Target $outside)
    Test-Result 'root junction' 0 0 unreadable
    Reset-Bin; New-Pair 'locked'
    $lock = [IO.File]::Open((Join-Path $userFolder '$Rlocked'),'Open','Read','None')
    try {
        Test-Result 'nothing removable' 1 1GB locked
        New-Pair 'available'; $afterFree = $beforeFree-1MB
        Test-Result 'one locked file, one removed, free space fell' 2 2GB success @((Join-Path $userFolder '$Iavailable'),(Join-Path $userFolder '$Ravailable')) 1
    } finally { $lock.Dispose() }
    Reset-Bin; New-Pair 'lockedTree' -Tree
    $nestedLock = Join-Path (Join-Path $userFolder '$RlockedTree') 'open'
    New-Canary $nestedLock
    $lock = [IO.File]::Open($nestedLock,'Open','Read','None')
    try { Test-Result 'locked child preserves its tree and metadata' 1 1GB locked } finally { $lock.Dispose() }
    Reset-Bin; New-Pair 'measured'
    $normalSize = $diskSize; $normalFree = $beforeFree
    $diskSize = [IO.DriveInfo]::new($drive).TotalSize; $beforeFree = $diskSize; $afterFree = $beforeFree
    $mode = 'finalDiskError'
    Test-Result 'real volume measurement when final CIM fails' 1 1GB success @((Join-Path $userFolder '$Imeasured'),(Join-Path $userFolder '$Rmeasured'))
    $diskSize = $normalSize; $beforeFree = $normalFree; $afterFree = $beforeFree + 1.5MB
    Reset-Bin; New-Pair 'one'; New-Pair 'two'; $mode='deadline'
    Test-Result 'exactly 210 seconds' 2 2GB success @() 1
    'PASS data-drive Recycle Bin files, receipts, links, refusals and deadline'
} finally {
    try {
        if ($mapped) {
            & subst.exe $drive /D
            if ($LASTEXITCODE -ne 0) { throw 'Could not release the temporary subst drive.' }
        }
    } finally { if ([IO.Directory]::Exists($fixture)) { Remove-FixtureEntry $fixture } }
}
