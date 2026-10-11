using System;
using System.Diagnostics;
using System.IO;
using System.Linq;
using System.Reflection;
using System.Runtime.InteropServices;
using System.Security;
using System.Security.Principal;
using EightWest.DesktopSecurity;

public static class CompanionLaunchIdentityTests
{
    [DllImport("kernel32.dll", SetLastError = true)] private static extern IntPtr OpenProcess(uint access, bool inherit, uint pid);
    [DllImport("advapi32.dll", SetLastError = true)] private static extern bool OpenProcessToken(IntPtr process, uint access, out IntPtr token);
    [DllImport("kernel32.dll")] private static extern bool CloseHandle(IntPtr handle);
    [DllImport("advapi32.dll", SetLastError = true, CharSet = CharSet.Unicode)]
    private static extern bool LogonUser(string user, string domain, IntPtr password, int kind, int provider, out IntPtr token);
    [DllImport("advapi32.dll", SetLastError = true)]
    private static extern bool GetTokenInformation(IntPtr token, int kind, out int value, int size, out int needed);

    private static WindowsIdentity ProcessIdentity(int pid)
    {
        var process = OpenProcess(0x1000, false, (uint)pid);
        if (process == IntPtr.Zero) throw new Exception("fixture_process_unavailable");
        try
        {
            if (!OpenProcessToken(process, 8, out var token)) throw new Exception("fixture_token_unavailable");
            try
            {
                return new WindowsIdentity(token);
            }
            finally { CloseHandle(token); }
        }
        finally { CloseHandle(process); }
    }

    private static int TokenValue(WindowsIdentity identity, int kind)
    {
        if (!GetTokenInformation(identity.Token, kind, out var value, sizeof(int), out var size) || size != sizeof(int))
            throw new Exception("fixture_token_information_unavailable");
        return value;
    }

    // Called in-process by Windows PowerShell 5.1, using only the fixture's
    // ephemeral account and SecureString. No credential crosses a process boundary.
    public static void CrossLogon(string companion, int targetPid, string user, SecureString password)
    {
        var observer = Observer(companion);
        using (var original = WindowsIdentity.GetCurrent())
        {
            var originalLogon = DesktopPairingIdentity.ReadLogonSid(original);
            IntPtr token;
            var secret = Marshal.SecureStringToGlobalAllocUnicode(password);
            try
            {
                // INTERACTIVE creates a genuine logon SID. Credential process
                // launches can instead reuse their caller's desktop logon SID.
                if (!LogonUser(user, ".", secret, 2, 0, out token)) throw new Exception("fixture_logon_failed");
            }
            finally { Marshal.ZeroFreeGlobalAllocUnicode(secret); }
            try
            {
                using (WindowsIdentity.Impersonate(token))
                using (var current = WindowsIdentity.GetCurrent())
                using (var target = ProcessIdentity(targetPid))
                {
                    var ownLogon = DesktopPairingIdentity.ReadLogonSid(current);
                    var targetLogon = DesktopPairingIdentity.ReadLogonSid(target);
                    var ordinary = !current.IsSystem && !target.IsSystem
                        && TokenValue(current, 20) == 0 && TokenValue(target, 20) == 0;
                    var sameUser = current.User == target.User;
                    var sameSession = TokenValue(current, 12) == TokenValue(target, 12);
                    var validLogons = new SecurityIdentifier(ownLogon).IsWellKnown(WellKnownSidType.LogonIdsSid)
                        && new SecurityIdentifier(targetLogon).IsWellKnown(WellKnownSidType.LogonIdsSid);
                    var sameLogon = ownLogon == targetLogon;
                    Console.WriteLine("IDENTITY cross-logon witness ordinary=" + ordinary + " sameUser=" + sameUser
                        + " sameSession=" + sameSession + " validLogons=" + validLogons + " sameLogon=" + sameLogon);
                    Program.Check(ordinary && sameUser && sameSession && validLogons && !sameLogon,
                        "real distinct-logon fixture preconditions");
                    Program.Check(!Allows(observer, targetPid), "compiled guard rejects genuine different logon with same ordinary user/session");
                }
            }
            finally { CloseHandle(token); }
            using (var restored = WindowsIdentity.GetCurrent())
                Program.Check(original.User == restored.User && originalLogon == DesktopPairingIdentity.ReadLogonSid(restored),
                    "fixture impersonation reverted");
        }
        Console.WriteLine("PASS genuine cross-logon compiled guard refusal and restored caller identity");
    }

    // Load the built production assembly and invoke only its token predicate.
    // Never run its entry point, construct a window, pair or start an app service.
    private static Type Observer(string companion)
        // In-memory loading preserves the exact compiled bytes without locking
        // the temporary image during the PowerShell host's cleanup.
        => Assembly.Load(File.ReadAllBytes(companion)).GetType("EightWest.Desktop.DesktopEnvironment", true);

    private static bool Allows(Type observer, int pid)
        => (bool)observer.GetMethod("IsOrdinaryProcess", BindingFlags.Public | BindingFlags.Static)
            .Invoke(null, new object[] { pid });

    internal static void Elevated(string companion)
    {
        using (var identity = WindowsIdentity.GetCurrent())
        {
            Program.Check(new WindowsPrincipal(identity).IsInRole(WindowsBuiltInRole.Administrator), "actual elevated fixture context");
            Program.Check(!Allows(Observer(companion), Process.GetCurrentProcess().Id), "compiled guard rejects actual elevated caller");
        }
    }

    internal static void Ordinary(string companion, int differentUserPid)
    {
        var observer = Observer(companion);
        using (var identity = WindowsIdentity.GetCurrent())
        using (var self = Process.GetCurrentProcess())
        {
            Program.Check(!identity.IsSystem && !new WindowsPrincipal(identity).IsInRole(WindowsBuiltInRole.Administrator), "actual ordinary fixture context");
            Program.Check(!identity.Groups.Cast<IdentityReference>().Any(g => g.Value.StartsWith("S-1-5-5-", StringComparison.Ordinal)),
                "real .NET Framework reproduces missing managed logon SID");
            var logon = DesktopPairingIdentity.ReadLogonSid(identity);
            Program.Check(new SecurityIdentifier(logon).IsWellKnown(WellKnownSidType.LogonIdsSid), "same real identity has valid native logon SID");
            Program.Check(Allows(observer, self.Id), "compiled production guard accepts actual ordinary identity despite managed SID omission");
            Program.Check(!Allows(observer, 0) && !Allows(observer, -1) && !Allows(observer, int.MaxValue), "invalid or unavailable process is refused");
            Program.Check(!Allows(observer, differentUserPid), "actual other-user elevated process is refused");

            // A child started without alternate credentials inherits this logon.
            using (var child = Process.Start(new ProcessStartInfo(Assembly.GetExecutingAssembly().Location, "--ordinary-identity-hold")
                { UseShellExecute = false, CreateNoWindow = true }))
            {
                try
                {
                    Program.Check(!child.HasExited && Allows(observer, child.Id), "compiled guard accepts another process in the same user/logon/session");
                }
                finally { if (!child.HasExited) { child.Kill(); child.WaitForExit(); } }
            }

            var matches = observer.GetMethod("SameLogon", BindingFlags.NonPublic | BindingFlags.Static);
            Func<SecurityIdentifier, string, int, bool> match = (user, sid, session) => (bool)matches.Invoke(null,
                new object[] { identity.User, logon, self.SessionId, user, sid, session });
            Program.Check(match(identity.User, logon, self.SessionId), "same validated identity tuple accepted");
            Program.Check(!match(new SecurityIdentifier(WellKnownSidType.LocalSystemSid, null), logon, self.SessionId), "different user with matching logon/session refused");
            Program.Check(!match(identity.User, logon, self.SessionId + 1), "different Windows session with matching user/logon refused");
            Program.Check(!match(identity.User, null, self.SessionId) && !match(null, logon, self.SessionId), "missing identity refused");
            Program.Check(!match(identity.User, logon + "-different", self.SessionId), "different logon with matching user/session refused");
        }
        // The runner can host this token test in session zero. Main separately
        // rejects session zero/noninteractive launches; this proves no UI acceptance.
    }
}
