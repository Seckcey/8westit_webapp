using System;
using System.Diagnostics;
using System.IO;
using System.Runtime.InteropServices;
using System.Security.Cryptography.X509Certificates;

namespace EightWest.DesktopSecurity
{
    // Shared by the two native peers. No test bypass is exposed at runtime.
    internal static class DesktopCompanionTrust
    {
        [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
        private static extern bool QueryFullProcessImageName(IntPtr process, uint flags, System.Text.StringBuilder name, ref uint length);
        [DllImport("kernel32.dll", SetLastError = true)] private static extern IntPtr OpenProcess(uint access, bool inherit, uint id);
        [DllImport("kernel32.dll")] private static extern bool CloseHandle(IntPtr handle);
        [DllImport("wintrust.dll", CharSet = CharSet.Unicode, ExactSpelling = true)]
        private static extern int WinVerifyTrust(IntPtr window, ref Guid action, ref TrustData data);
        [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)] private struct TrustFile
        { public uint Size; [MarshalAs(UnmanagedType.LPWStr)] public string Path; public IntPtr File, Subject; }
        [StructLayout(LayoutKind.Sequential)] private struct TrustData
        { public uint Size; public IntPtr Policy, Sip; public uint UI, Revocation, Choice; public IntPtr File;
          public uint StateAction; public IntPtr State, Url; public uint Flags, Context; public IntPtr Signature; }

        internal static string AgentPath => Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.ProgramFiles),
            "8 West IT", "Agent", "EightWestAgent.exe");
        internal static string CompanionPath => Path.Combine(Path.GetDirectoryName(AgentPath), "Westy", "WestyDesktop.exe");
        internal static void RequirePeer(uint pid, string expectedPath, string ownPath, int requiredSession)
        {
            using (var process = Process.GetProcessById((int)pid))
                if (process.SessionId != requiredSession) throw new InvalidOperationException("peer_session");
            var processHandle = OpenProcess(0x1000, false, pid);
            if (processHandle == IntPtr.Zero) throw new InvalidOperationException("peer_unreadable");
            try
            {
                var path = new System.Text.StringBuilder(32768); uint size = (uint)path.Capacity;
                if (!QueryFullProcessImageName(processHandle, 0, path, ref size)) throw new InvalidOperationException("peer_path");
                RequirePath(path.ToString(), expectedPath);
            }
            finally { CloseHandle(processHandle); }
            RequireSignedFiles(expectedPath, ownPath);
        }
        internal static void RequirePath(string actual, string expected)
        {
            if (string.IsNullOrEmpty(actual) || !string.Equals(Path.GetFullPath(actual), Path.GetFullPath(expected), StringComparison.OrdinalIgnoreCase))
                throw new InvalidOperationException("peer_path");
        }
        internal static void RequireSignedFiles(string expectedPath, string ownPath)
        {
            VerifyFile(expectedPath); VerifyFile(ownPath);
            using (var peer = new X509Certificate2(X509Certificate.CreateFromSignedFile(expectedPath)))
            using (var own = new X509Certificate2(X509Certificate.CreateFromSignedFile(ownPath)))
                RequirePublisher(peer.Thumbprint, own.Thumbprint);
        }
        internal static void RequirePublisher(string peer, string own)
        {
            if (string.IsNullOrEmpty(peer) || string.IsNullOrEmpty(own) || !string.Equals(peer, own, StringComparison.OrdinalIgnoreCase))
                throw new InvalidOperationException("peer_publisher");
        }
        private static void VerifyFile(string path)
        {
            var item = new FileInfo(path);
            if (!item.Exists || (item.Attributes & FileAttributes.ReparsePoint) != 0) throw new InvalidOperationException("peer_file");
            for (var directory = item.Directory; directory != null; directory = directory.Parent)
                if ((directory.Attributes & FileAttributes.ReparsePoint) != 0) throw new InvalidOperationException("peer_reparse");
            var file = new TrustFile { Size = (uint)Marshal.SizeOf(typeof(TrustFile)), Path = path };
            var pointer = Marshal.AllocHGlobal(Marshal.SizeOf(typeof(TrustFile)));
            Marshal.StructureToPtr(file, pointer, false);
            var data = new TrustData { Size = (uint)Marshal.SizeOf(typeof(TrustData)), UI = 2, Revocation = 1,
                Choice = 1, File = pointer, StateAction = 1, Flags = 0x80 };
            var action = new Guid("00AAC56B-CD44-11d0-8CC2-00C04FC295EE");
            try { if (WinVerifyTrust(new IntPtr(-1), ref action, ref data) != 0) throw new InvalidOperationException("peer_signature"); }
            finally
            {
                data.StateAction = 2; WinVerifyTrust(new IntPtr(-1), ref action, ref data);
                Marshal.DestroyStructure(pointer, typeof(TrustFile)); Marshal.FreeHGlobal(pointer);
            }
        }
    }
}
