# Reviewed customer recipe v1. No input paths, recursion, profiles, shell expansion,
# link traversal or path-based deletion. Approval binds the preview manifest.
$ErrorActionPreference = 'Stop'
# Windows PowerShell's encoded-command host serializes first-use module progress
# to stderr as CLIXML. JobRunner merges that stream with stdout; keep this
# structured-result producer quiet without hiding warnings or errors.
$ProgressPreference = 'SilentlyContinue'
$mode = '__MODE__'
$approvedCutoff = '__CUTOFF__'
$approvedManifest = '__MANIFEST__'
$root = 'C:\Windows\Temp'
$clock = [Diagnostics.Stopwatch]::StartNew()
$handles = [Collections.Generic.List[object]]::new()
$anchors = [Collections.Generic.List[object]]::new()
Add-Type -TypeDefinition @'
using System;
using System.IO;
using System.Text;
using System.Runtime.InteropServices;
using Microsoft.Win32.SafeHandles;
public static class WestyTempHandles {
  [StructLayout(LayoutKind.Sequential)] public struct Info {
    public uint Attributes; public System.Runtime.InteropServices.ComTypes.FILETIME Creation;
    public System.Runtime.InteropServices.ComTypes.FILETIME Access;
    public System.Runtime.InteropServices.ComTypes.FILETIME Write;
    public uint Volume, SizeHigh, SizeLow, Links, IndexHigh, IndexLow;
  }
  [DllImport("kernel32.dll", CharSet=CharSet.Unicode, SetLastError=true)]
  public static extern SafeFileHandle CreateFileW(string path,uint access,uint share,IntPtr security,uint disposition,uint flags,IntPtr template);
  [DllImport("kernel32.dll", SetLastError=true)]
  public static extern bool GetFileInformationByHandle(SafeFileHandle handle,out Info info);
  [DllImport("kernel32.dll", CharSet=CharSet.Unicode, SetLastError=true)]
  public static extern uint GetFinalPathNameByHandleW(SafeFileHandle handle,StringBuilder name,uint length,uint flags);
  [DllImport("kernel32.dll", SetLastError=true)]
  public static extern bool SetFileInformationByHandle(SafeFileHandle handle,int kind,ref byte delete,uint size);
  public static string Path(SafeFileHandle handle) {
    var b=new StringBuilder(32768); uint n=GetFinalPathNameByHandleW(handle,b,(uint)b.Capacity,0);
    if(n==0 || n>=b.Capacity) throw new IOException("Path verification failed");
    return b.ToString();
  }
  public static long Size(Info i) {return ((long)i.SizeHigh<<32)|i.SizeLow;}
  public static long Written(Info i) {return ((long)i.Write.dwHighDateTime<<32)|(uint)i.Write.dwLowDateTime;}
}
'@
try {
  # Holding every ordinary parent without FILE_SHARE_DELETE prevents a path-swap
  # while files are enumerated/opened. OPEN_REPARSE_POINT never follows a link.
  foreach ($path in @('C:\', 'C:\Windows', $root)) {
    $h=[WestyTempHandles]::CreateFileW($path,0x80,3,[IntPtr]::Zero,3,0x02200000,[IntPtr]::Zero)
    if($h.IsInvalid){$h.Dispose();throw 'Temporary folder unavailable.'}
    $anchors.Add($h)
    $info=[WestyTempHandles+Info]::new()
    if(-not [WestyTempHandles]::GetFileInformationByHandle($h,[ref]$info) -or ($info.Attributes -band 0x400) -ne 0 -or ($info.Attributes -band 0x10) -eq 0){throw 'Linked temporary folder refused.'}
    if(-not [String]::Equals([WestyTempHandles]::Path($h).TrimEnd('\'),('\\?\'+$path).TrimEnd('\'),[StringComparison]::OrdinalIgnoreCase)){throw 'Temporary folder path mismatch.'}
  }
  $cutoff=[DateTime]::UtcNow.AddDays(-7)
  if($mode -eq 'cleanup'){
    $cutoff=[DateTime]::ParseExact($approvedCutoff,'yyyy-MM-ddTHH:mm:ssZ',[Globalization.CultureInfo]::InvariantCulture,[Globalization.DateTimeStyles]::AssumeUniversal).ToUniversalTime()
    if($cutoff -gt [DateTime]::UtcNow.AddDays(-7) -or $cutoff -lt [DateTime]::UtcNow.AddDays(-8) -or $approvedManifest -notmatch '^[a-f0-9]{64}$'){throw 'Cleanup approval unavailable.'}
  } elseif($mode -ne 'preview'){throw 'Unknown cleanup mode.'}
  $cutoffText=$cutoff.ToString('yyyy-MM-ddTHH:mm:ssZ')
  $cutoff=[DateTime]::ParseExact($cutoffText,'yyyy-MM-ddTHH:mm:ssZ',[Globalization.CultureInfo]::InvariantCulture,[Globalization.DateTimeStyles]::AssumeUniversal).ToUniversalTime()
  $bytes=0L;$examined=0;$skipped=0;$bounded=$false
  foreach($path in [IO.Directory]::EnumerateFiles($root)){
    if($clock.Elapsed.TotalSeconds -gt 20 -or $examined -ge 5000 -or $handles.Count -ge 200){$bounded=$true;break}
    $examined++
    # Share=0 also skips files with active read/write handles. No forced closing.
    # GENERIC_READ is required for Windows sharing checks; metadata-only access
    # can otherwise open an actively used file despite Share=0.
    [uint32]$access=2147483776;if($mode -eq 'cleanup'){$access=$access -bor 0x10000}
    $h=[WestyTempHandles]::CreateFileW($path,$access,0,[IntPtr]::Zero,3,0x00200000,[IntPtr]::Zero)
    if($h.IsInvalid){$h.Dispose();$skipped++;continue}
    $keep=$false
    try {
      $info=[WestyTempHandles+Info]::new()
      if(-not [WestyTempHandles]::GetFileInformationByHandle($h,[ref]$info)){continue}
      $length=[WestyTempHandles]::Size($info)
      $written=[WestyTempHandles]::Written($info)
      if(($info.Attributes -band 0x410) -ne 0 -or $info.Links -ne 1 -or $length -gt 16777216 -or $written -ge $cutoff.ToFileTimeUtc()){continue}
      $final=[WestyTempHandles]::Path($h)
      if(-not [String]::Equals([IO.Path]::GetDirectoryName($final),'\\?\'+$root,[StringComparison]::OrdinalIgnoreCase)){throw 'File escaped temporary folder.'}
      if($bytes+$length -gt 268435456){$bounded=$true;break}
      $handles.Add([pscustomobject]@{Handle=$h;Size=$length;Path=$final;Written=$written;Identity=('{0}:{1}:{2}' -f $info.Volume,$info.IndexHigh,$info.IndexLow)})
      $bytes+=$length;$keep=$true
    } finally {if(-not $keep){$h.Dispose();$skipped++}}
  }
  $manifestRows=@($handles | ForEach-Object { $_.Path+'|'+$_.Identity+'|'+$_.Size+'|'+$_.Written })
  [Array]::Sort($manifestRows,[StringComparer]::Ordinal)
  $sha=[Security.Cryptography.SHA256]::Create()
  try {$manifest=([BitConverter]::ToString($sha.ComputeHash([Text.Encoding]::UTF8.GetBytes($cutoffText+"`n"+($manifestRows -join "`n"))))).Replace('-','').ToLowerInvariant()} finally {$sha.Dispose()}
  if($mode -eq 'preview'){
    [ordered]@{version=1;kind='temp_preview';observed_at=[DateTime]::UtcNow.ToString('yyyy-MM-ddTHH:mm:ssZ');cutoff=$cutoffText;manifest_sha256=$manifest;eligible_files=$handles.Count;eligible_bytes=$bytes;bounded=$bounded} | ConvertTo-Json -Compress
  } else {
    # No file is deleted unless the same fixed, bounded set still matches review.
    if($manifest -cne $approvedManifest){throw 'Temporary files changed since preview. Nothing deleted.'}
    $deleted=0;$freed=0L;$processed=0
    foreach($file in $handles){
      if($clock.Elapsed.TotalSeconds -gt 25){$skipped+=$handles.Count-$processed;break}
      $processed++
      [byte]$delete=1
      if([WestyTempHandles]::SetFileInformationByHandle($file.Handle,4,[ref]$delete,1)){$deleted++;$freed+=$file.Size}else{$skipped++}
      $file.Handle.Dispose()
    }
    [ordered]@{version=1;kind='temp_cleanup';observed_at=[DateTime]::UtcNow.ToString('yyyy-MM-ddTHH:mm:ssZ');manifest_sha256=$manifest;deleted_files=$deleted;deleted_bytes=$freed;skipped_files=$skipped} | ConvertTo-Json -Compress
  }
} catch {
  # Never expose local paths, file names or exception details to the customer/model.
  'Temporary-file operation could not complete. Support review required.'
  exit 1
} finally {
  foreach($file in $handles){$file.Handle.Dispose()}
  foreach($anchor in $anchors){$anchor.Dispose()}
}
