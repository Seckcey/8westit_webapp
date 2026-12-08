$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
$cutoff = (Get-Date).AddHours(-24)
$root = 'C:\Windows\Temp'
foreach ($parent in @('C:\', 'C:\Windows', $root)) {
  $item = Get-Item -LiteralPath $parent -Force
  if (-not $item.PSIsContainer -or ($item.Attributes -band [IO.FileAttributes]::ReparsePoint)) {
    throw 'System temp location is not an ordinary directory.'
  }
}
$disk = Get-CimInstance Win32_LogicalDisk -Filter "DeviceID='C:'" -ErrorAction Stop
if ($null -eq $disk.FreeSpace -or $null -eq $disk.Size -or $disk.FreeSpace -lt 0 -or $disk.FreeSpace -gt $disk.Size -or $disk.Size -gt 9007199254740992L) {
  throw 'System drive space is unavailable.'
}
[int64]$candidateFiles = 0
[int64]$candidateBytes = 0
Get-ChildItem -LiteralPath $root -Force -File | Where-Object {
  $_.LastWriteTime -lt $cutoff -and -not ($_.Attributes -band [IO.FileAttributes]::ReparsePoint)
} | ForEach-Object {
  if ($null -eq $_.Length -or $_.Length -lt 0) { throw 'System temp file length is unavailable.' }
  $candidateFiles += 1
  $candidateBytes += [int64]$_.Length
}
if ($candidateBytes -gt 9007199254740992L -or $candidateFiles -gt 9007199254740992L) { throw 'System temp totals exceed the supported range.' }
$prestate = [ordered]@{
  free_bytes = [int64]$disk.FreeSpace
  size_bytes = [int64]$disk.Size
  candidate_files = $candidateFiles
  candidate_bytes = $candidateBytes
}
'MP-PRESTATE-V1 {0}' -f ($prestate | ConvertTo-Json -Compress -ErrorAction Stop)
$freed = 0L; $failed = 0
# No recursion: nested folders and user-controlled directory links are never traversed.
foreach ($file in Get-ChildItem -LiteralPath $root -Force -File) {
  if ($file.LastWriteTime -ge $cutoff -or ($file.Attributes -band [IO.FileAttributes]::ReparsePoint)) { continue }
  try {
    $current = Get-Item -LiteralPath $file.FullName -Force
    if ($current.PSIsContainer -or ($current.Attributes -band [IO.FileAttributes]::ReparsePoint) -or $current.LastWriteTime -ge $cutoff) { continue }
    if (-not [String]::Equals($current.DirectoryName, $root, [StringComparison]::OrdinalIgnoreCase)) { throw 'Unexpected temp file location.' }
    $len = $current.Length
    Remove-Item -LiteralPath $current.FullName -Force -ErrorAction Stop
    $freed += $len
  } catch {
    $failed++
  }
}
"System temp cleanup complete. Subfolders and user profiles were not changed."
"Space reclaimed : {0:N1} MB" -f ($freed / 1MB)
"Files skipped (in use/locked): $failed"
exit 0