# Read-only NTFS and Restart Manager evidence for the disposable installer fixtures.
function Get-ModuleFileIdentity([string]$Path) {
    $result = (& fsutil file queryfileid $Path | Out-String).Trim()
    if ($LASTEXITCODE -ne 0 -or $result -notmatch '0x[0-9a-fA-F]+') { throw "NTFS file identity unavailable for $Path." }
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
