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
