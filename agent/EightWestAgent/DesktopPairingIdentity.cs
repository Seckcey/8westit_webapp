using System;
using System.IO.Pipes;
using System.Runtime.InteropServices;
using System.Security.Principal;

namespace EightWest.DesktopSecurity
{
    internal sealed class DesktopPairingIdentity
    {
        internal string UserSid { get; private set; }
        internal string LogonSid { get; private set; }
        private const int TokenSessionId = 12, TokenLogonSid = 28, InsufficientBuffer = 122;
        private const uint LogonId = 0xC0000000, Enabled = 4, DenyOnly = 16;

        [StructLayout(LayoutKind.Sequential)]
        private struct SidAndAttributes { internal IntPtr Sid; internal uint Attributes; }
        [StructLayout(LayoutKind.Sequential)]
        private struct TokenGroups { internal uint Count; internal SidAndAttributes Group; }
        [DllImport("advapi32.dll", SetLastError = true)]
        private static extern bool GetTokenInformation(IntPtr token, int kind, IntPtr buffer, int length, out int needed);

        internal static DesktopPairingIdentity Read(NamedPipeServerStream pipe, int expectedSession)
        {
            DesktopPairingIdentity result = null;
            // Call only after the bounded pair request is read. The caller keeps
            // the verified pipe/process/session; the body supplies no identity.
            pipe.RunAsClient(() =>
            {
                using (var identity = WindowsIdentity.GetCurrent(true))
                {
                    if (identity == null || identity.IsSystem || identity.IsAnonymous || identity.User == null)
                        throw new InvalidOperationException("pairing_identity_unavailable");
                    var session = Marshal.AllocHGlobal(sizeof(int));
                    try
                    {
                        if (!GetTokenInformation(identity.Token, TokenSessionId, session, sizeof(int), out var length)
                            || length != sizeof(int) || Marshal.ReadInt32(session) != expectedSession)
                            throw new InvalidOperationException("pairing_identity_unavailable");
                    }
                    finally { Marshal.FreeHGlobal(session); }
                    result = new DesktopPairingIdentity { UserSid = identity.User.Value, LogonSid = ReadLogonSid(identity) };
                }
            });
            if (result == null) throw new InvalidOperationException("pairing_identity_unavailable");
            return result;
        }

        internal static string ReadLogonSid(WindowsIdentity identity)
        {
            // WindowsIdentity.Groups intentionally excludes SE_GROUP_LOGON_ID.
            // TokenLogonSid (28) returns the dedicated kernel TOKEN_GROUPS record.
            if (identity == null || GetTokenInformation(identity.Token, TokenLogonSid, IntPtr.Zero, 0, out var needed)
                || Marshal.GetLastWin32Error() != InsufficientBuffer || needed < Marshal.SizeOf(typeof(TokenGroups)) || needed > 65536)
                throw new InvalidOperationException("pairing_identity_unavailable");
            var buffer = Marshal.AllocHGlobal(needed);
            try
            {
                if (!GetTokenInformation(identity.Token, TokenLogonSid, buffer, needed, out var returned) || returned > needed)
                    throw new InvalidOperationException("pairing_identity_unavailable");
                return DecodeLogonSid(buffer, returned);
            }
            finally { Marshal.FreeHGlobal(buffer); GC.KeepAlive(identity); }
        }

        internal static string DecodeLogonSid(IntPtr buffer, int length)
        {
            if (buffer == IntPtr.Zero || length < Marshal.SizeOf(typeof(TokenGroups)) || length > 65536)
                throw new InvalidOperationException("pairing_identity_unavailable");
            var groups = (TokenGroups)Marshal.PtrToStructure(buffer, typeof(TokenGroups));
            var offset = groups.Group.Sid.ToInt64() - buffer.ToInt64();
            // A logon SID is exactly S-1-5-5-X-Y (revision 1, three subauthorities).
            if (groups.Count != 1 || (groups.Group.Attributes & (LogonId | Enabled | DenyOnly)) != (LogonId | Enabled)
                || offset < Marshal.SizeOf(typeof(TokenGroups)) || offset > length - 20
                || Marshal.ReadByte(groups.Group.Sid) != 1 || Marshal.ReadByte(groups.Group.Sid, 1) != 3)
                throw new InvalidOperationException("pairing_identity_unavailable");
            var sid = new SecurityIdentifier(groups.Group.Sid);
            if (!sid.IsWellKnown(WellKnownSidType.LogonIdsSid)) throw new InvalidOperationException("pairing_identity_unavailable");
            return sid.Value;
        }
    }
}
