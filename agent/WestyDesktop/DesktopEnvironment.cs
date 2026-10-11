using System;
using System.Runtime.InteropServices;
using System.Security.Principal;
using System.Text;
using EightWest.DesktopSecurity;

namespace EightWest.Desktop
{
    internal static class DesktopEnvironment
    {
        public static bool IsDefaultDesktop()
        {
            var desktop = NativeMethods.OpenInputDesktop(0, false, 1);
            if (desktop == IntPtr.Zero) return false;
            try
            {
                var name = new StringBuilder(128);
                return NativeMethods.GetUserObjectInformation(desktop, 2, name, 256, out var _)
                    && name.ToString().Equals("Default", StringComparison.OrdinalIgnoreCase);
            }
            finally { NativeMethods.CloseDesktop(desktop); }
        }

        public static bool IsOrdinaryProcess(int id)
        {
            if (id <= 0) return false;
            var handle = NativeMethods.OpenProcess(0x1000, false, (uint)id);
            if (handle == IntPtr.Zero) return false;
            try
            {
                if (!NativeMethods.OpenProcessToken(handle, 8, out var token)) return false;
                try
                {
                    if (!NativeMethods.GetTokenInformation(token, 20, out NativeMethods.TokenElevation elevation,
                        Marshal.SizeOf(typeof(NativeMethods.TokenElevation)), out var size)
                        || size != Marshal.SizeOf(typeof(NativeMethods.TokenElevation)) || elevation.Elevated != 0) return false;
                    using (var target = new WindowsIdentity(token))
                    using (var current = WindowsIdentity.GetCurrent())
                    {
                        if (current.IsSystem || target.IsSystem
                            || !NativeMethods.GetTokenInformation(current.Token, 20, out elevation,
                                Marshal.SizeOf(typeof(NativeMethods.TokenElevation)), out size)
                            || size != Marshal.SizeOf(typeof(NativeMethods.TokenElevation)) || elevation.Elevated != 0
                            || !NativeMethods.GetTokenInformation(current.Token, 12, out int ownSession, sizeof(int), out size) || size != sizeof(int)
                            || !NativeMethods.GetTokenInformation(token, 12, out int targetSession, sizeof(int), out size) || size != sizeof(int)) return false;
                        // WindowsIdentity.Groups excludes SE_GROUP_LOGON_ID. Query
                        // the same validated native record already used for pairing.
                        return SameLogon(current.User, DesktopPairingIdentity.ReadLogonSid(current), ownSession,
                            target.User, DesktopPairingIdentity.ReadLogonSid(target), targetSession);
                    }
                }
                finally { NativeMethods.CloseHandle(token); }
            }
            catch (Exception error) when (error is InvalidOperationException || error is ArgumentException
                || error is UnauthorizedAccessException || error is System.Security.SecurityException) { return false; }
            finally { NativeMethods.CloseHandle(handle); }
        }

        internal static bool SameLogon(SecurityIdentifier ownUser, string ownLogon, int ownSession,
            SecurityIdentifier targetUser, string targetLogon, int targetSession)
            => ownUser != null && targetUser != null && ownUser == targetUser
                && !string.IsNullOrEmpty(ownLogon) && string.Equals(ownLogon, targetLogon, StringComparison.Ordinal)
                && ownSession >= 0 && ownSession == targetSession;

    }
}
