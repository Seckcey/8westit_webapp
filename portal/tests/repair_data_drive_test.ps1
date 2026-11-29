# The data-drive Recycle Bin script runs against REAL files on a temporary subst drive.
# Only the disk reading, the operating-system reading and the clock are synthetic.
$ErrorActionPreference = 'Stop'
if ($PSVersionTable.PSVersion.Major -ne 5 -or $PSVersionTable.PSVersion.Minor -ne 1) { throw 'Use Windows PowerShell 5.1.' }

# Scaffold. Each case below must become a real check of: the exit code, the exact output lines
# (including the MP-PRESTATE-V1 line), and exactly which files and folders exist afterwards.
$required = @(
    'removes an old file pair and an old folder pair (nested files, a read-only file); keeps a young pair; exit 0',
    'a junction inside an old recycled folder is removed as a link; its target folder and file survive',
    'a file symbolic link or hard link inside an old recycled folder never deletes the target content',
    'header older than 30 days but $I written recently: kept',
    '$I written long ago but header younger than 30 days: kept',
    'header time in the future: kept',
    'exactly 30 days old: kept',
    'orphan $R without $I: kept and not counted',
    'orphan $I without $R: kept and not counted',
    'malformed $I (too short, too long, version 3, negative size): kept and not counted',
    'candidates under 1 GB by header size: marker, fixed sentence, nothing removed, exit 1',
    'server (ProductType 2 and 3): marker with workstation false, fixed sentence, nothing removed, exit 1',
    'drive missing, not fixed, not NTFS, free above size: no marker, nothing removed, non-zero exit',
    'the drive is the Windows system drive: no marker, nothing removed, non-zero exit',
    '$RECYCLE.BIN missing, a file, or a junction: no marker, nothing removed, non-zero exit',
    'a SID folder that is a junction is ignored; its target is untouched',
    'a folder whose name is not a user SID is ignored',
    'a locked $R file is skipped and counted; its $I stays; other items are still removed',
    'nothing removable (every candidate locked): fixed sentence, exit 1',
    'the time limit stops new items after 210 seconds (synthetic clock): remaining items stay and are counted as skipped',
    'output contains no file name, no SID and no path below the Recycle Bin root',
    'the five shipped bodies equal the template rendered for D, E, F, G and H',
    'the pre-state guard accepts the five shipped bodies and rejects a body that deletes before the marker'
)
throw "Scaffold: $($required.Count) data-drive cases are not built yet."
